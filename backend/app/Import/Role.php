<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A person's role in a course. The values match the CSV and the database
 * CHECK constraint enrolments_role_valid.
 */
enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Assistant = 'assistant';

    /**
     * All allowed values as strings, for error messages
     * ("must be one of: student, teacher, assistant").
     *
     * @return list<string>
     */
    public static function values(): array
    {
        // cases() returns every case of the enum. array_map turns each into
        // its string value. "static fn" is a closure that doesn't capture
        // $this (slightly cheaper, and there's no object here anyway).
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
