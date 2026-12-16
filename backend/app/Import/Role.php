<?php

declare(strict_types=1);

namespace App\Import;

enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Assistant = 'assistant';

    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
