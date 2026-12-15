<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Another import held the import lock for longer than we were willing to
 * wait (config: import.lock_wait_seconds).
 *
 * Imports that write are run one at a time (see Importer::apply), so this is
 * not an error in the data: trying again later will work.
 */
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
