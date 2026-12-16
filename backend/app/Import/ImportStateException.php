<?php

declare(strict_types=1);

namespace App\Import;

final class ImportStateException extends ImportException
{
    public static function cannotApply(string $status): self
    {
        return new self($status === 'applied'
            ? 'This import has already been applied.'
            : 'This import is being applied right now.');
    }
}
