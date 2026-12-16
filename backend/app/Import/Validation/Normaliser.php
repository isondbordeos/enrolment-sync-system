<?php

declare(strict_types=1);

namespace App\Import\Validation;

use Normalizer as UnicodeNormalizer;

final class Normaliser
{
    public function clean(string $value): string
    {
        $value = UnicodeNormalizer::normalize($value, UnicodeNormalizer::FORM_C) ?: $value;

        $value = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value);

        $value = (string) preg_replace('/\s+/u', ' ', $value);

        $value = (string) preg_replace('/\p{Cc}/u', '', $value);

        return trim($value);
    }

    public function email(string $value): string
    {
        return mb_strtolower($this->clean($value), 'UTF-8');
    }

    public function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 254) {
            return false;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return false;
        }

        $domain = (string) strrchr($email, '@');

        return str_contains($domain, '.');
    }

    public function name(string $value): string
    {
        $value = $this->clean($value);
        $value = str_replace(["\u{2019}", "\u{02BC}"], "'", $value);

        if (preg_match('/\p{L}/u', $value) !== 1) {
            return '';
        }

        $isAllUpper = mb_strtoupper($value, 'UTF-8') === $value;
        $isAllLower = mb_strtolower($value, 'UTF-8') === $value;

        return ($isAllUpper || $isAllLower) ? $this->titleCase($value) : $value;
    }

    public function courseCode(string $value): string
    {
        return mb_strtoupper($this->clean($value), 'UTF-8');
    }

    public function keyword(string $value): string
    {
        return mb_strtolower($this->clean($value), 'UTF-8');
    }

    private function titleCase(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');

        return (string) preg_replace_callback(
            "/(^|[\\s\\-'])(\\p{L})/u",
            static fn (array $m): string => $m[1].mb_strtoupper($m[2], 'UTF-8'),
            $lower,
        );
    }
}
