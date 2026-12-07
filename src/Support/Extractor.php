<?php

namespace Rechnerei\Inquiries\Support;

/**
 * Best-effort, regex-based extraction of contact details from free-form
 * email text (form notification emails rarely have a stable structure, so
 * this is deliberately forgiving rather than strict).
 *
 * Intentionally framework-agnostic (no Laravel/Statamic calls) so it can be
 * unit tested and reasoned about in isolation.
 */
class Extractor
{
    public static function plainText(string $html): string
    {
        try {
            $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
            $text = preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/li>/i', "\n", (string) $text);
            $text = strip_tags((string) $text);
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            $text = preg_replace('/[ \t]+/', ' ', $text);
            $text = preg_replace('/\n{3,}/', "\n\n", (string) $text);
            return trim((string) $text);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function extractEmail(string $text): ?string
    {
        if (!preg_match_all('/[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+/', $text, $matches)) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            if (preg_match('/^(no-?reply|do-?not-?reply|postmaster|mailer-daemon)@/i', $candidate)) {
                continue;
            }
            return $candidate;
        }

        return $matches[0][0] ?? null;
    }

    public static function extractPhone(string $text): ?string
    {
        $text = preg_replace('/[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', ' ', $text);

        if (!preg_match_all('/(?<![\d.\-\/])(\+?\d[\d\s().\/-]{5,18}\d)(?![\d])/', (string) $text, $matches)) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            $digits = preg_replace('/\D/', '', $candidate);
            $digitCount = strlen($digits);

            if ($digitCount < 6 || $digitCount > 15) {
                continue;
            }

            if (preg_match('/^\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4}$/', trim($candidate))) {
                continue; // looks like a date
            }
            if (preg_match('/^\d+([.,]\d{2})$/', trim($candidate))) {
                continue; // looks like a price
            }

            return (str_starts_with($candidate, '+') ? '+' : '') . $digits;
        }

        return null;
    }

    public static function extractDate(string $text): ?string
    {
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $text, $m)) {
            if ($date = self::toValidDate($m[1], $m[2], $m[3])) {
                return $date;
            }
        }

        if (preg_match('/\b(\d{1,2})[.\/](\d{1,2})[.\/](\d{4}|\d{2})\b/', $text, $m)) {
            $year = strlen($m[3]) === 2 ? ('20' . $m[3]) : $m[3];
            if ($date = self::toValidDate($year, $m[2], $m[1])) {
                return $date;
            }
        }

        $months = [
            'januar' => 1, 'january' => 1, 'jän' => 1, 'jan' => 1,
            'februar' => 2, 'february' => 2, 'feb' => 2,
            'märz' => 3, 'march' => 3, 'mär' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'mai' => 5, 'may' => 5,
            'juni' => 6, 'june' => 6, 'jun' => 6,
            'juli' => 7, 'july' => 7, 'jul' => 7,
            'august' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'sept' => 9,
            'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11,
            'dezember' => 12, 'december' => 12, 'dez' => 12, 'dec' => 12,
        ];
        $monthPattern = implode('|', array_map('preg_quote', array_keys($months)));

        if (preg_match('/\b(\d{1,2})\.?\s+(' . $monthPattern . ')\.?\s+(\d{4})\b/iu', $text, $m)) {
            if ($month = $months[strtolower($m[2])] ?? null) {
                if ($date = self::toValidDate($m[3], $month, $m[1])) {
                    return $date;
                }
            }
        }

        if (preg_match('/\b(' . $monthPattern . ')\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})\b/iu', $text, $m)) {
            if ($month = $months[strtolower($m[1])] ?? null) {
                if ($date = self::toValidDate($m[3], $month, $m[2])) {
                    return $date;
                }
            }
        }

        return null;
    }

    /**
     * Finds the customer's name in "Label: value" style text. Handles labels
     * worded freely ("Eure Namen", "Dein Name", "Name des Brautpaars",
     * "Vor- und Nachname", ...), values on the same line as the label or on
     * the next non-empty line (Statamic's default form email puts them on
     * separate lines), and separate first/last name fields, which are joined.
     */
    public static function extractName(string $text): ?string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $full = null;
        $first = null;
        $last = null;

        foreach ($lines as $i => $line) {
            if (!preg_match('/^\s*([^:\n]{1,60}?)\s*(?::|\s-\s)\s*(.*)$/u', $line, $m)) {
                continue;
            }

            $kind = self::nameLabelKind($m[1]);
            if ($kind === null) {
                continue;
            }

            $value = trim($m[2]);
            if ($value === '') {
                $value = self::nextValueLine($lines, $i);
            }

            $value = self::cleanName($value);
            if ($value === null) {
                continue;
            }

            if ($kind === 'full') {
                $full ??= $value;
            } elseif ($kind === 'first') {
                $first ??= $value;
            } else {
                $last ??= $value;
            }
        }

        if ($full !== null) {
            return $full;
        }

        $joined = trim(($first ?? '') . ' ' . ($last ?? ''));

        return $joined !== '' ? $joined : null;
    }

    /**
     * Whether a form label refers to a person's name: "full" for labels
     * like "Name", "Eure Namen", "Vor- und Nachname"; "first"/"last" for
     * separate first/last name fields; null for anything else, including
     * names of things rather than people ("Firmenname", "Name der Location").
     */
    public static function nameLabelKind(string $label): ?string
    {
        $label = mb_strtolower(trim($label));

        if (!preg_match('/\b(?:vor|nach|ruf|familien)?namen?\b|\bnames?\b|\bsurname\b/u', $label)) {
            return null;
        }

        if (preg_match('/firma|firmen|company|unternehmen|business|organi[sz]ation|location|venue|lokal|hotel|\bort\b|benutzer|user|login|datei|file|event|veranstaltung|projekt|project|hund|haustier|\bpet\b|stra[ßs]e|street|bank/u', $label)) {
            return null;
        }

        if (preg_match('/^(?:dein|ihr|your)?\s*(?:vorname|rufname|first\s*name|given\s*name)$/u', $label)) {
            return 'first';
        }

        if (preg_match('/^(?:dein|ihr|your)?\s*(?:nachname|familienname|last\s*name|surname|family\s*name)$/u', $label)) {
            return 'last';
        }

        return 'full';
    }

    /**
     * Returns the next non-empty line after $index, unless that line is
     * itself the next "Label:" (meaning the field was left empty).
     *
     * @param string[] $lines
     */
    protected static function nextValueLine(array $lines, int $index): string
    {
        for ($j = $index + 1, $n = count($lines); $j < $n; $j++) {
            $candidate = trim($lines[$j]);
            if ($candidate === '') {
                continue;
            }

            return preg_match('/^[^:]{1,60}:$/u', $candidate) ? '' : $candidate;
        }

        return '';
    }

    protected static function cleanName(string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value), " \t,;-");

        if ($value === '' || mb_strlen($value) > 255) {
            return null;
        }

        // An email address, URL or phone number is not a name.
        if (str_contains($value, '@') || preg_match('#https?://#i', $value) || !preg_match('/\p{L}/u', $value)) {
            return null;
        }

        return $value;
    }

    /**
     * Each rule is either a plain, case-insensitive substring, or (if
     * wrapped in slashes, e.g. "/foo.*bar/i") a full PCRE pattern.
     *
     * @param string[] $rules
     */
    public static function matchesIgnoreList(string $subject, string $body, array $rules): bool
    {
        $haystack = $subject . "\n" . $body;

        foreach ($rules as $rule) {
            $rule = trim($rule);
            if ($rule === '') {
                continue;
            }

            if (preg_match('/^\/.*\/[a-zA-Z]*$/', $rule)) {
                if (@preg_match($rule, $haystack) === 1) {
                    return true;
                }
                continue;
            }

            if (mb_stripos($haystack, $rule) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function toValidDate($year, $month, $day): ?string
    {
        $year = (int) $year;
        $month = (int) $month;
        $day = (int) $day;

        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
