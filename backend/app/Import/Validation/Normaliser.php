<?php

declare(strict_types=1);

namespace App\Import\Validation;

use Normalizer as UnicodeNormalizer;

/**
 * Turns messy text from the CSV into one canonical form.
 *
 * Why this matters: an import compares the file with the database. If the
 * same name could be stored as "JANE", "Jane" and "Jane " (with a trailing
 * space), every re-import would report changes that aren't real changes,
 * and the "import twice changes nothing" rule would break.
 *
 * Every method is "pure": the output depends only on the input, with no
 * database, clock or global state. That makes them easy to unit-test.
 *
 * (PHP has a built-in class called Normalizer, from the intl extension, for
 * Unicode normalisation. It's imported above as UnicodeNormalizer so it
 * can't be confused with this class.)
 */
final class Normaliser
{
    /**
     * Clean any text value: the first step for every field.
     *
     *  1. Unicode NFC: the same letter can be one code point ("ō", U+014D)
     *     or two ("o" + combining macron U+0304). They look identical but
     *     compare as different strings. NFC always picks the single-code-point
     *     form. This matters for names like "Pōtae" or "Ngāti".
     *  2. Remove invisible characters that sneak in from copy-paste and
     *     spreadsheets: zero-width spaces/joiners and the byte-order mark.
     *  3. Turn every kind of whitespace (tabs, line breaks, non-breaking
     *     spaces) into a plain space, then collapse runs of spaces into one.
     *  4. Remove other control characters.
     *  5. Trim spaces from both ends.
     */
    public function clean(string $value): string
    {
        // normalize() returns false for invalid UTF-8. The CSV reader has
        // already converted everything to valid UTF-8, so false shouldn't
        // happen, but "?:" keeps the original value just in case.
        $value = UnicodeNormalizer::normalize($value, UnicodeNormalizer::FORM_C) ?: $value;

        // Regular expressions with the "u" flag work on Unicode characters
        // instead of bytes.
        //   \x{200B}-\x{200D}  zero-width space / non-joiner / joiner
        //   \x{2060}           word joiner
        //   \x{FEFF}           byte-order mark (also used as zero-width no-break space)
        $value = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value);

        //   \s with the "u" flag matches every Unicode space, including the
        //   non-breaking space (U+00A0) that spreadsheets often insert.
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        //   \p{Cc} = Unicode "control" characters (e.g. NUL, bell). Whitespace
        //   controls became spaces above, so anything left is junk.
        $value = (string) preg_replace('/\p{Cc}/u', '', $value);

        return trim($value);
    }

    /**
     * Normalise an email address: clean, then lowercase.
     *
     * The domain part is case-insensitive by definition. The local part
     * (before the @) technically may be case-sensitive, but in practice no
     * mail system treats Jane@ and jane@ as different people, and the brief
     * says email identifies a person. So the whole address is lowercased,
     * which makes USER15@EXAMPLE.COM and user15@example.com one person.
     *
     * Not done (see DECISIONS.md): removing dots or "+tags" (Gmail-only
     * rules that would merge different people on other providers).
     */
    public function email(string $value): string
    {
        // mb_strtolower understands Unicode (strtolower only handles A-Z).
        return mb_strtolower($this->clean($value), 'UTF-8');
    }

    /**
     * Is this (already normalised) email address valid?
     *
     * Uses PHP's built-in validator (an RFC 5322-style check). The
     * FILTER_FLAG_EMAIL_UNICODE flag allows non-ASCII letters before the @.
     * It also requires a dot in the domain: "user@localhost" is technically
     * valid but never a real student's address. And addresses longer than
     * 254 characters (the SMTP limit) are rejected.
     *
     * Examples rejected: "john@example.com@example.com" (two @),
     * "jane.example.com" (no @), "jane@" (no domain).
     */
    public function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 254) {
            return false;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return false;
        }

        // strrchr returns the text from the last "@" onwards, e.g. "@example.com".
        $domain = (string) strrchr($email, '@');

        return str_contains($domain, '.');
    }

    /**
     * Normalise a display name (first or last name).
     *
     * Rules:
     *  - Clean it (see clean()). Curly apostrophes (’) and the modifier
     *    letter apostrophe (ʼ) become a straight ', so O’Brien and O'Brien
     *    from two different exporting systems are the same name.
     *  - If the name is ALL CAPS or all lowercase, the exporting system
     *    probably changed its case, so rebuild it: "JANE" -> "Jane",
     *    "o'brien" -> "O'Brien", "mary-jane" -> "Mary-Jane".
     *  - Mixed case is left alone. "McDonald", "van der Berg" and "DeShawn"
     *    are already deliberate, and a title-caser would ruin them
     *    ("Mcdonald", "Van Der Berg").
     *  - A value with no letters at all ("-", ".", "???") is a placeholder,
     *    not a name, so it becomes "" and validation reports it as missing.
     */
    public function name(string $value): string
    {
        $value = $this->clean($value);
        $value = str_replace(["\u{2019}", "\u{02BC}"], "'", $value);

        // \p{L} = any Unicode letter, in any alphabet.
        if (preg_match('/\p{L}/u', $value) !== 1) {
            return '';
        }

        $isAllUpper = mb_strtoupper($value, 'UTF-8') === $value;
        $isAllLower = mb_strtolower($value, 'UTF-8') === $value;

        return ($isAllUpper || $isAllLower) ? $this->titleCase($value) : $value;
    }

    /**
     * Normalise a course code: clean and uppercase, so "cs101" and "CS101"
     * are the same course. Inner spaces are kept (collapsed to one), because
     * "CS 101" vs "CS101" might be a real difference in some systems.
     */
    public function courseCode(string $value): string
    {
        return mb_strtoupper($this->clean($value), 'UTF-8');
    }

    /**
     * Normalise a value that must match a fixed list (role, status): clean
     * and lowercase, so "Student", " STUDENT " and "student" all match.
     */
    public function keyword(string $value): string
    {
        return mb_strtolower($this->clean($value), 'UTF-8');
    }

    /**
     * "o'brien-smith jr" -> "O'Brien-Smith Jr"
     *
     * Lowercase everything, then uppercase the first letter of each part.
     * A new part starts at the beginning, after a space, after a hyphen, and
     * after an apostrophe.
     *
     * PHP's own mb_convert_case(..., MB_CASE_TITLE) gives "O'brien", which
     * is why this is done by hand.
     */
    private function titleCase(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');

        // preg_replace_callback finds every match of the pattern and replaces
        // it with what the function returns.
        //   (^|[\s\-'])  group 1: start of string, or a separator character
        //   (\p{L})      group 2: the letter right after it
        return (string) preg_replace_callback(
            "/(^|[\\s\\-'])(\\p{L})/u",
            static fn (array $m): string => $m[1].mb_strtoupper($m[2], 'UTF-8'),
            $lower,
        );
    }
}
