<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\CsvReader;
use App\Import\Staging\StagingTable;
use App\Import\Validation\RowValidator;
use Illuminate\Database\Connection;
use Throwable;

/**
 * The import core: the one place that runs an import. The CLI, the HTTP
 * API and the MCP server all call this class, so they behave identically.
 *
 * The pipeline, as in the brief ("Upload -> Parse -> Validate -> Diff
 * preview -> Apply"):
 *
 *   CsvReader ──► RowValidator ──► StagingTable ──► classify ──► results
 *   (parse)       (validate)       (temp table)     (diff)       (onRow callback)
 *
 * Everything happens inside ONE database transaction. For a dry run the
 * transaction is rolled back at the end, so the database is exactly as it
 * was, guaranteed by PostgreSQL itself rather than by our care. (Applying
 * the import comes in step 5.)
 */
final class Importer
{
    public function __construct(
        private readonly Connection $db,
        private readonly RowValidator $validator = new RowValidator,
    ) {}

    /**
     * Classify every row of a file without changing the database.
     *
     * @param  string  $path  The CSV file.
     * @param  callable(RowResult): void  $onRow  Called once per data row, in
     *                                            line order. Rows are passed
     *                                            one at a time (not returned
     *                                            as an array) so 200,000
     *                                            results never sit in memory.
     * @return ImportReport Totals per action.
     *
     * @throws ImportFileException If the file can't be read at all.
     */
    public function preview(string $path, callable $onRow): ImportReport
    {
        // Open the file BEFORE starting a transaction: a missing file or bad
        // header is reported without touching the database at all.
        $reader = CsvReader::open($path);

        $this->db->beginTransaction();

        try {
            $staging = new StagingTable($this->db);
            $staging->create();

            // Parse + validate, one row at a time, straight into the temp table.
            foreach ($reader->records() as $record) {
                $staging->add($this->validator->validate($record));
            }

            $staging->classify($this->schemaExists());
            $staging->eachResult($onRow);

            return ImportReport::fromCounts(dryRun: true, found: $staging->counts());
        } finally {
            // "finally" runs whether the code above returned normally or
            // threw, so the transaction is always rolled back: the temp
            // table disappears and nothing is ever written.
            $this->rollBackQuietly();
        }
    }

    /**
     * Do the people and enrolments tables exist yet? to_regclass() returns
     * NULL for a table that doesn't exist, instead of raising an error.
     *
     * Reviewers may try a dry run on a brand-new database. Rather than fail
     * with "relation does not exist", the preview then treats the database
     * as empty, which is the truth.
     */
    private function schemaExists(): bool
    {
        return (bool) $this->db->scalar(
            "SELECT to_regclass('public.people') IS NOT NULL AND to_regclass('public.enrolments') IS NOT NULL",
        );
    }

    /**
     * Roll back, but never let a failing rollback (e.g. the connection
     * dropped) hide the original error that got us here.
     */
    private function rollBackQuietly(): void
    {
        try {
            $this->db->rollBack();
        } catch (Throwable) {
            // The connection is gone; the database discards the transaction
            // on its own when a connection closes.
        }
    }
}
