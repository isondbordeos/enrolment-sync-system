<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Whether an enrolment is currently in effect. The values match the CSV and
 * the database CHECK constraint enrolments_status_valid.
 */
enum Status: string
{
    case Active = 'active';
    case Suspended = 'suspended';

    /** @return list<string> All allowed values, for error messages. */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
