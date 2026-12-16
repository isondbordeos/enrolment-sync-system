<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Import\Action;
use App\Import\Deletion;
use App\Import\Importer;
use App\Import\ImportException;
use App\Import\ImportReport;
use App\Import\RowResult;
use Illuminate\Database\QueryException;
use PDOException;

final class ImportCommand extends SyncCommand
{
    /** @var list<string> */
    private const array FORMATS = ['json', 'text'];

    /**
     *
     * @var string
     */
    protected $signature = 'import
        {--file= : Path to the enrolments CSV file}
        {--dry-run : Show what would change without writing to the database}
        {--format=text : Output format: json or text}';

    /** @var string */
    protected $description = 'Import an enrolments CSV file';

    public function handle(Importer $importer): int
    {
        $file = $this->option('file');
        $format = $this->option('format');

        if (! is_string($file) || $file === '') {
            return $this->usage('The --file option is required.');
        }

        if (! is_string($format) || ! in_array($format, self::FORMATS, true)) {
            return $this->usage(sprintf(
                'Invalid --format "%s". Use one of: %s.',
                is_string($format) ? $format : '',
                implode(', ', self::FORMATS),
            ));
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $format === 'json'
                ? $this->printJson($importer, $file, $dryRun)
                : $this->printText($importer, $file, $dryRun);
        } catch (ImportException $e) {
            // An expected failure with a message written for the user: the
            // file is unusable, another import is running, or the tables
            // don't exist yet. Nothing was written (the import is all or nothing).
            $this->error($e->getMessage());

            return ExitCode::FAILURE;
        } catch (QueryException|PDOException $e) {
            // The database is unreachable or refused a query.
            $this->error('Database error: '.$this->firstLine(($e->getPrevious() ?? $e)->getMessage()));

            return ExitCode::FAILURE;
        }

        return ExitCode::OK;
    }

    private function printJson(Importer $importer, string $file, bool $dryRun): void
    {
        $first = true;

        $report = $this->runImport($importer, $file, $dryRun, function (RowResult $row) use (&$first): void {
            $this->output->write(($first ? '{"rows":[' : ',').json_encode($row->toJsonArray(), JSON_THROW_ON_ERROR));
            $first = false;
        });

        $this->output->writeln($first ? '{"rows":[]}' : ']}');

        $this->deletionNote($report);
    }

    private function deletionNote(ImportReport $report): void
    {
        ['delete' => $delete, 'kept' => $kept] = $report->deletions;
        if ($delete === 0 && $kept === 0) {
            return;
        }

        $this->output->getErrorStyle()->writeln(sprintf(
            'Note: the file leaves out %d stored %s: %d %s, %d kept because the stored version is newer. '
            .'The JSON lists file rows only; use --format=text to see them.',
            $delete + $kept,
            $delete + $kept === 1 ? 'enrolment' : 'enrolments',
            $delete,
            $report->dryRun ? 'would be deleted' : 'deleted',
            $kept,
        ));
    }

    private function printText(Importer $importer, string $file, bool $dryRun): void
    {
        $first = true;
        $firstDeletion = true;

        $report = $this->runImport(
            $importer,
            $file,
            $dryRun,
            function (RowResult $row) use (&$first): void {
                if ($first) {
                    $this->line(sprintf('%6s  %-9s  %-21s  %s', 'line', 'action', 'reason', 'details'));
                    $first = false;
                }
                $this->line(sprintf(
                    '%6d  %-9s  %-21s  %s',
                    $row->line,
                    $row->action->value,
                    $row->reason->value,
                    $row->message,
                ));
            },
            // Deletions arrive after all the rows. Each is printed as it
            // arrives (not collected first), so even a file that leaves out
            // most of the database uses no extra memory.
            function (Deletion $d) use (&$firstDeletion): void {
                if ($firstDeletion) {
                    $this->newLine();
                    $this->line('Not in the file:');
                    $firstDeletion = false;
                }
                $this->line(sprintf('  %-6s  %-30s  %-10s  %-9s  %s', $d->deleted ? 'delete' : 'keep', $d->email, $d->courseCode, $d->role, $d->message));
            },
        );

        $this->printSummary($report);
    }

    /**
     * @param  callable(RowResult): void  $onRow
     * @param  (callable(Deletion): void)|null  $onDeletion
     */
    private function runImport(Importer $importer, string $file, bool $dryRun, callable $onRow, ?callable $onDeletion = null): ImportReport
    {
        return $dryRun
            ? $importer->preview($file, $onRow, $onDeletion)
            : $importer->apply($file, $onRow, $onDeletion);
    }

    /**
     * "Dry run: 36 rows — 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict. Nothing was written."
     * "Import: 36 rows — 32 create, ... . 32 enrolments written."
     * When the file leaves stored enrolments out, a last sentence says so:
     * "... Not in the file: 3 enrolments deleted (1 person removed), 1 kept as newer."
     */
    private function printSummary(ImportReport $report): void
    {
        // array_map over the enum cases builds "32 create", "0 update", ...
        $parts = array_map(
            static fn (Action $action): string => $report->count($action).' '.$action->value,
            Action::cases(),
        );

        $this->newLine();
        $this->line(sprintf(
            '%s: %d rows — %s. %s',
            $report->dryRun ? 'Dry run' : 'Import',
            $report->total(),
            implode(', ', $parts),
            $report->dryRun
                ? 'Nothing was written.'
                : sprintf('%d enrolments written.', $report->count(Action::Create) + $report->count(Action::Update)),
        ).$this->deletionSentence($report));
    }

    /** " Not in the file: ..." or "" when nothing is left out. */
    private function deletionSentence(ImportReport $report): string
    {
        ['delete' => $delete, 'kept' => $kept, 'people' => $people] = $report->deletions;
        if ($delete === 0 && $kept === 0) {
            return '';
        }

        return sprintf(
            ' Not in the file: %s %s%s, %d kept as newer.',
            $this->enrolments($delete),
            $report->dryRun ? 'to delete' : 'deleted',
            $people > 0 ? sprintf(' (%d %s removed)', $people, $people === 1 ? 'person' : 'people') : '',
            $kept,
        );
    }

    /** "1 enrolment" / "3 enrolments". */
    private function enrolments(int $n): string
    {
        return $n.' enrolment'.($n === 1 ? '' : 's');
    }

    /** Database messages can span several lines; the first one says what went wrong. */
    private function firstLine(string $message): string
    {
        return trim(strtok($message, "\n") ?: $message);
    }

    /** Shortcut for a usage error that shows this command's usage line. */
    private function usage(string $message): int
    {
        return $this->usageError($message, 'php bin/sync import --file <csv> [--dry-run] [--format=json|text]');
    }
}
