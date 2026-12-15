<?php

declare(strict_types=1);

namespace App\Import\Store;

use App\Import\RowResult;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Collects an import's row results in a temporary FILE, then saves them to
 * the import_rows table in batches.
 *
 * Why not insert straight into import_rows as the results arrive? A preview
 * runs inside a transaction that is always rolled back (that's what
 * guarantees it writes nothing), and rows inserted in that transaction
 * would be rolled back too. So the results are parked on disk first, and
 * saved by saveTo() after the preview's transaction has ended.
 *
 * Why a file and not a PHP array? 200,000 results in an array would use a
 * lot of the 128 MB memory limit. A file costs almost no memory, however
 * many rows there are.
 *
 * Format: one JSON object per line ("NDJSON"), easy to write and read back
 * one line at a time.
 */
final class ResultBuffer
{
    /** Rows per INSERT when saving (6 columns x 1,000 = 6,000 bound values). */
    private const int BATCH_SIZE = 1000;

    /** @var resource The temporary file. */
    private $file;

    public function __construct()
    {
        // tmpfile() creates a file that is deleted automatically when it's
        // closed or when PHP exits, so nothing is ever left behind.
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not create a temporary file for import results.');
        }
        $this->file = $file;
    }

    /**
     * Append one result. Pass it as the Importer's onRow callback:
     *   $importer->preview($path, $buffer->add(...));
     * ("$buffer->add(...)" is PHP's first-class callable syntax: it turns
     * the method into a callable value without calling it.)
     */
    public function add(RowResult $row): void
    {
        fwrite($this->file, json_encode([
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
            'message' => $row->message,
            'raw' => $row->raw,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    }

    /**
     * Insert every buffered result into import_rows for the given import.
     * Call it inside a transaction, so the rows appear all at once or not at all.
     */
    public function saveTo(Connection $db, string $importId): void
    {
        rewind($this->file); // Back to the start of the file to read it.

        $batch = [];
        while (($line = fgets($this->file)) !== false) {
            /** @var array{line: int, action: string, reason: string, message: string, raw: array<string, string>} $row */
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            $batch[] = [
                'import_id' => $importId,
                'line' => $row['line'],
                'action' => $row['action'],
                'reason' => $row['reason'],
                'message' => $row['message'],
                // The query builder sends strings, so the JSONB column gets JSON text.
                'raw' => json_encode($row['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];

            if (count($batch) === self::BATCH_SIZE) {
                $db->table('import_rows')->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $db->table('import_rows')->insert($batch);
        }
    }

    /** Close (and so delete) the temporary file when the buffer is no longer used. */
    public function __destruct()
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }
}
