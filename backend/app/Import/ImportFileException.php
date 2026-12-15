<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/**
 * A problem with the file as a whole, as opposed to with one row: it is
 * missing or unreadable, empty, lacks required columns, and so on. Nothing
 * in such a file can be imported, so the import stops with this message.
 *
 * Row-level problems are not exceptions. They become Problem objects on
 * the row, and the import carries on with the other rows.
 *
 * Extending RuntimeException (PHP's base class for errors that only show up
 * at runtime) lets callers catch this one type to report "bad file"
 * separately from real bugs.
 */
final class ImportFileException extends RuntimeException {}
