<?php

declare(strict_types=1);

namespace App\Import;

/**
 * The import is not in a state that allows what was asked: applying an
 * import that is already applied, or that another request is applying
 * right now (e.g. a double-click on "Apply").
 */
final class ImportStateException extends ImportException
{
    public static function cannotApply(string $status): self
    {
        return new self($status === 'applied'
            ? 'This import has already been applied.'
            : 'This import is being applied right now.');
    }
}
