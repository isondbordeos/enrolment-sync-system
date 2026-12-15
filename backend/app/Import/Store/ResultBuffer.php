<?php

declare(strict_types=1);

namespace App\Import\Store;

use App\Import\Deletion;
use App\Import\RowResult;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Collects an import's results in a temporary FILE, then saves them to the
 * database in batches: row results to import_rows, deletions (stored
 * enrolments the file no longer contains) to import_deletions.
 *
 * Why not insert straight into those tables as the results arrive? A
 * preview runs inside a transaction that is always rolled back (that's what
 * guarantees it writes nothing), and rows inserted in that transaction
 * would be rolled back too. So the results are parked on disk first, and
 * saved by saveTo() after the preview's transaction has ended.
 *
 * Why a file and not a PHP array? 200,000 results in an array would use a
 * lot of the 128 MB memory limit. A file costs almost no memory, however
 * many rows there are.
 *
 * Format: one JSON object per line ("NDJSON"), easy to write and read back
 * one line at a time. "t" says which kind of result the line is.
 */
final class ResultBuffer
{
    /** Rows per INSERT when saving (at most 11 columns x 1,000 = 11,000 bound values). */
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
     * Append one row result. Pass it as the Importer's onRow callback:
     *   $importer->preview($path, $buffer->add(...), $buffer->addDeletion(...));
     * ("$buffer->add(...)" is PHP's first-class callable syntax: it turns
     * the method into a callable value without calling it.)
     */
    public function add(RowResult $row): void
    {
        $this->write([
            't' => 'row',
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
            'message' => $row->message,
            'raw' => $row->raw,
        ]);
    }

    /** Append one deletion. Pass it as the Importer's onDeletion callback. */
    public function addDeletion(Deletion $deletion): void
    {
        $this->write(['t' => 'del', ...$deletion->toArray()]);
    }

    /**
     * Insert everything buffered for the given import. Call it inside a
     * transaction, so the results appear all at once or not at all.
     */
    public function saveTo(Connection $db, string $importId): void
    {
        rewind($this->file); // Back to the start of the file to read it.

        $rows = [];
        $deletions = [];
        $position = 0; // Deletions are numbered in the order they arrive.

        while (($line = fgets($this->file)) !== false) {
            /** @var array<string, mixed> $item */
            $item = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if ($item['t'] === 'row') {
                $rows[] = [
                    'import_id' => $importId,
                    'line' => $item['line'],
                    'action' => $item['action'],
                    'reason' => $item['reason'],
                    'message' => $item['message'],
                    // The query builder sends strings, so the JSONB column gets JSON text.
                    'raw' => json_encode($item['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ];
            } else {
                $deletions[] = [
                    'import_id' => $importId,
                    'position' => ++$position,
                    'email' => $item['email'],
                    'first_name' => $item['first_name'],
                    'last_name' => $item['last_name'],
                    'course_code' => $item['course_code'],
                    'role' => $item['role'],
                    'status' => $item['status'],
                    'deleted' => $item['deleted'],
                    'removes_person' => $item['removes_person'],
                    'message' => $item['message'],
                ];
            }

            // Write a full batch as soon as there is one, to keep memory flat.
            $this->insertIfFull($db, 'import_rows', $rows);
            $this->insertIfFull($db, 'import_deletions', $deletions);
        }

        // The last, partly filled batches.
        if ($rows !== []) {
            $db->table('import_rows')->insert($rows);
        }
        if ($deletions !== []) {
            $db->table('import_deletions')->insert($deletions);
        }
    }

    /** Close (and so delete) the temporary file when the buffer is no longer used. */
    public function __destruct()
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    /** @param array<string, mixed> $item */
    private function write(array $item): void
    {
        fwrite($this->file, json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    }

    /**
     * Insert and empty $batch once it holds BATCH_SIZE rows.
     * "&$batch" passes the array by reference, so emptying it here empties
     * the caller's array.
     *
     * @param  list<array<string, mixed>>  $batch
     */
    private function insertIfFull(Connection $db, string $table, array &$batch): void
    {
        if (count($batch) === self::BATCH_SIZE) {
            $db->table($table)->insert($batch);
            $batch = [];
        }
    }
}
