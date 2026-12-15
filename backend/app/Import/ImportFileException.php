<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A problem with the file as a whole, as opposed to with one row: it is
 * missing or unreadable, empty, lacks required columns, and so on. Nothing
 * in such a file can be imported, so the import stops with this message.
 *
 * Row-level problems are not exceptions. They become Problem objects on
 * the row, and the import carries on with the other rows.
 *
 * It extends ImportException (an expected failure with a user-facing
 * message), so callers can catch "bad file" on its own, or every expected
 * import failure together.
 */
final class ImportFileException extends ImportException {}
