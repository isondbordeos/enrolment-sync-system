<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\CsvReader;
use App\Import\Staging\StagingTable;
use App\Import\Validation\RowValidator;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * The import core: the one place that runs an import. The CLI, the HTTP
 * API and the MCP server all call this class, so they behave identically.
 *
 * The pipeline, as in the brief ("Upload -> Parse -> Validate -> Diff
 * preview -> Apply"):
 *
 *   CsvReader ──► RowValidator ──► StagingTable ──► classify ──► apply? ──► results
 *   (parse)       (validate)       (temp table)     (diff)       (write)    (onRow callback)
 *
 * preview() and apply() share the same steps. The only differences:
 *
 *   preview()  never takes the lock, and ROLLS BACK at the end, so the
 *              database is exactly as before (PostgreSQL guarantees it).
 *   apply()    takes the import lock before comparing with the database,
 *              writes, COMMITS, then reports. A failure at any point rolls
 *              back everything: an import is all or nothing.
 */
final class Importer
{
    /**
     * Key of the PostgreSQL "advisory lock" that lets only one import write
     * at a time. An advisory lock is a named lock with no table attached:
     * the database only promises that two connections can't hold the same
     * key at once. The number itself is arbitrary; it just has to be the
     * same in every process.
     */
    private const int LOCK_KEY = 4_215_001;

    /** SQLSTATE PostgreSQL reports when lock_timeout expires ("lock not available"). */
    private const string SQLSTATE_LOCK_TIMEOUT = '55P03';

    /**
     * @param  string  $timezone  Institution time zone, for messages (config import.timezone).
     * @param  int  $lockWaitSeconds  How long apply() waits for another import (config import.lock_wait_seconds).
     */
    public function __construct(
        private readonly Connection $db,
        private readonly RowValidator $validator = new RowValidator,
        private readonly string $timezone = 'Pacific/Auckland',
        private readonly int $lockWaitSeconds = 30,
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
     * @param  (callable(Deletion): void)|null  $onDeletion  Called for each
     *                                                       stored enrolment the
     *                                                       file no longer
     *                                                       contains (what apply
     *                                                       would delete or keep).
     * @return ImportReport Totals per action, and of deletions.
     *
     * @throws ImportFileException If the file can't be read at all.
     */
    public function preview(string $path, callable $onRow, ?callable $onDeletion = null): ImportReport
    {
        return $this->run($path, write: false, onRow: $onRow, onDeletion: $onDeletion);
    }

    /**
     * Classify every row and write the creates and updates.
     *
     * @param  callable(RowResult): void  $onRow  Called per row AFTER the
     *                                            data is committed, so it
     *                                            only ever reports what
     *                                            really happened.
     * @param  (callable(Deletion): void)|null  $onDeletion  Called, also after
     *                                                       commit, for each stored
     *                                                       enrolment the file no
     *                                                       longer contains.
     *
     * @throws ImportFileException If the file can't be read at all.
     * @throws ImportBusyException If another import kept the lock too long.
     * @throws ImportException If the tables don't exist yet.
     */
    public function apply(string $path, callable $onRow, ?callable $onDeletion = null): ImportReport
    {
        return $this->run($path, write: true, onRow: $onRow, onDeletion: $onDeletion);
    }

    /**
     * The shared pipeline.
     *
     * @param  callable(RowResult): void  $onRow
     * @param  (callable(Deletion): void)|null  $onDeletion
     */
    private function run(string $path, bool $write, callable $onRow, ?callable $onDeletion): ImportReport
    {
        // Open the file BEFORE starting a transaction: a missing file or bad
        // header is reported without touching the database at all.
        $reader = CsvReader::open($path);
        $staging = new StagingTable($this->db, $this->timezone);

        $this->db->beginTransaction();

        try {
            $staging->create();

            // Parse + validate, one row at a time, straight into the temp
            // table. This is the slow part for a big file, and it needs no
            // lock, since it only reads the file.
            foreach ($reader->records() as $record) {
                $staging->add($this->validator->validate($record));
            }
            $staging->flush();

            $schemaExists = $this->schemaExists();

            if ($write) {
                if (! $schemaExists) {
                    throw ImportException::schemaMissing();
                }
                // Lock BEFORE comparing with the database: from here until
                // COMMIT no other import can write, so what classify() sees
                // is exactly what apply() overwrites.
                $this->acquireImportLock();
            }

            $staging->classify($schemaExists);

            if (! $write) {
                // Preview: report from inside the transaction, then roll back.
                $staging->eachResult($onRow);
                if ($onDeletion !== null) {
                    $staging->eachDeletion($onDeletion);
                }
                $report = ImportReport::fromCounts(dryRun: true, found: $staging->counts(), columns: $reader->columns(), deletions: $staging->deletionCounts());
                $this->rollBackQuietly();

                return $report;
            }

            $staging->apply();
            $this->db->commit(); // The data is saved, and the lock is released.
        } catch (Throwable $e) {
            // Anything went wrong (bad SQL, lost connection, lock timeout):
            // undo the whole import, then let the caller report the error.
            $this->rollBackQuietly();
            throw $e;
        }

        // Report what was written. The temp table outlived COMMIT, so it can
        // be read in a short read-only transaction (needed for the cursor).
        try {
            return $this->db->transaction(function () use ($staging, $onRow, $onDeletion, $reader): ImportReport {
                $staging->eachResult($onRow);
                if ($onDeletion !== null) {
                    $staging->eachDeletion($onDeletion);
                }

                return ImportReport::fromCounts(dryRun: false, found: $staging->counts(), columns: $reader->columns(), deletions: $staging->deletionCounts());
            });
        } finally {
            $this->dropQuietly($staging);
        }
    }

    /**
     * Wait for the import lock, for at most $lockWaitSeconds.
     *
     * pg_advisory_xact_lock waits until the lock is free and holds it until
     * this transaction ends (COMMIT or ROLLBACK), so it's never left behind,
     * even if PHP crashes. lock_timeout limits the wait: PostgreSQL then
     * cancels the statement with SQLSTATE 55P03.
     *
     * @throws ImportBusyException If the wait times out.
     */
    private function acquireImportLock(): void
    {
        // set_config(name, value, true) is SET LOCAL: it only lasts for this
        // transaction. A timeout of 0 means "wait forever", which we never want.
        $milliseconds = max(1, $this->lockWaitSeconds) * 1000;
        $this->db->select("SELECT set_config('lock_timeout', ?, true)", [$milliseconds.'ms']);

        try {
            $this->db->select('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
        } catch (QueryException $e) {
            if ($e->getCode() === self::SQLSTATE_LOCK_TIMEOUT) {
                throw ImportBusyException::afterWaiting($this->lockWaitSeconds);
            }
            throw $e;
        }

        // Back to the normal setting for the rest of the transaction.
        $this->db->statement('RESET lock_timeout');
    }

    /**
     * Do the people and enrolments tables exist yet? to_regclass() returns
     * NULL for a table that doesn't exist, instead of raising an error.
     *
     * Reviewers may try a dry run on a brand-new database. Rather than fail
     * with "relation does not exist", the preview then treats the database
     * as empty, which is the truth. A real import refuses instead.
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

    /** Drop the temp table without hiding an earlier error (same reasoning as above). */
    private function dropQuietly(StagingTable $staging): void
    {
        try {
            $staging->drop();
        } catch (Throwable) {
            // A temp table is dropped anyway when the connection closes.
        }
    }
}
