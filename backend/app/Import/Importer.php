<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\CsvReader;
use App\Import\Staging\StagingTable;
use App\Import\Validation\RowValidator;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

final class Importer
{
    private const int LOCK_KEY = 4_215_001;

    private const string SQLSTATE_LOCK_TIMEOUT = '55P03';

    public function __construct(
        private readonly Connection $db,
        private readonly RowValidator $validator = new RowValidator,
        private readonly string $timezone = 'Pacific/Auckland',
        private readonly int $lockWaitSeconds = 30,
    ) {}

    public function preview(string $path, callable $onRow, ?callable $onDeletion = null): ImportReport
    {
        return $this->run($path, write: false, onRow: $onRow, onDeletion: $onDeletion);
    }

    public function apply(string $path, callable $onRow, ?callable $onDeletion = null): ImportReport
    {
        return $this->run($path, write: true, onRow: $onRow, onDeletion: $onDeletion);
    }

    private function run(string $path, bool $write, callable $onRow, ?callable $onDeletion): ImportReport
    {
        $reader = CsvReader::open($path);
        $staging = new StagingTable($this->db, $this->timezone);

        $this->db->beginTransaction();

        try {
            $staging->create();

            foreach ($reader->records() as $record) {
                $staging->add($this->validator->validate($record));
            }
            $staging->flush();

            $schemaExists = $this->schemaExists();

            if ($write) {
                if (! $schemaExists) {
                    throw ImportException::schemaMissing();
                }
                $this->acquireImportLock();
            }

            $staging->classify($schemaExists);

            if (! $write) {
                $staging->eachResult($onRow);
                if ($onDeletion !== null) {
                    $staging->eachDeletion($onDeletion);
                }
                $report = ImportReport::fromCounts(dryRun: true, found: $staging->counts(), columns: $reader->columns(), deletions: $staging->deletionCounts());
                $this->rollBackQuietly();

                return $report;
            }

            $staging->apply();
            $this->db->commit();
        } catch (Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }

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

    private function acquireImportLock(): void
    {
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

        $this->db->statement('RESET lock_timeout');
    }

    private function schemaExists(): bool
    {
        return (bool) $this->db->scalar(
            "SELECT to_regclass('public.people') IS NOT NULL AND to_regclass('public.enrolments') IS NOT NULL",
        );
    }

    private function rollBackQuietly(): void
    {
        try {
            $this->db->rollBack();
        } catch (Throwable) {
        }
    }

    private function dropQuietly(StagingTable $staging): void
    {
        try {
            $staging->drop();
        } catch (Throwable) {
        }
    }
}
