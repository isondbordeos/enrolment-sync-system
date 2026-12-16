<?php

declare(strict_types=1);

namespace App\Import;

enum Status: string
{
    case Active = 'active';
    case Suspended = 'suspended';

    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
