<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

class ImportException extends RuntimeException
{
    public static function schemaMissing(): self
    {
        return new self('The database tables do not exist yet. Run `php bin/sync create-schema` first.');
    }
}
