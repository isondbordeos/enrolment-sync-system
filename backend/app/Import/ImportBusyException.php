<?php

declare(strict_types=1);

namespace App\Import;

final class ImportBusyException extends ImportException
{
    public static function afterWaiting(int $seconds): self
    {
        return new self(sprintf(
            'Another import is already running (waited %d seconds). Try again when it has finished.',
            $seconds,
        ));
    }
}
