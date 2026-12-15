<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/**
 * Base class for EXPECTED import failures: problems a user can fix, with a
 * message written for them (a bad file, another import running, tables not
 * created yet).
 *
 * The CLI, the API and the MCP server catch this one type and show the
 * message as-is. Anything else that is thrown is an unexpected bug or
 * outage, and is handled more cautiously.
 *
 * Not "final": the specific exceptions below extend it, so a caller can
 * catch either one particular case or all of them at once.
 */
class ImportException extends RuntimeException
{
    /** The people/enrolments tables don't exist, so nothing can be written. */
    public static function schemaMissing(): self
    {
        // "static" factory method: a named way to create a common error,
        // so the message is written in one place.
        return new self('The database tables do not exist yet. Run `php bin/sync create-schema` first.');
    }
}
