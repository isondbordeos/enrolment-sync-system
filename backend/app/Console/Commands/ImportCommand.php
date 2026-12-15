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

/**
 * `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`
 *
 * Imports an enrolments CSV file. With --dry-run it only reports what would
 * change and writes nothing.
 *
 * This command is a thin layer: it reads the options, calls the shared
 * Importer, and formats what comes back. All import logic lives in
 * App\Import, so the web UI and API behave identically.
 */
final class ImportCommand extends SyncCommand
{
    /** @var list<string> Allowed values for --format. */
    private const array FORMATS = ['json', 'text'];

    /**
     * Laravel's signature syntax. Each {...} declares one input:
     *   {--file=}         an option that takes a value: --file=x.csv or --file x.csv
     *   {--dry-run}       a flag: true if given, false if not
     *   {--format=text}   an option with a default value, "text"
     * The text after " : " is the help line shown by `php bin/sync help import`.
     *
     * @var string
     */
    protected $signature = 'import
        {--file= : Path to the enrolments CSV file}
        {--dry-run : Show what would change without writing to the database}
        {--format=text : Output format: json or text}';

    /** @var string */
    protected $description = 'Import an enrolments CSV file';

    /**
     * Run the command. Laravel's container passes in the Importer, already
     * wired to the database connection.
     */
    public function handle(Importer $importer): int
    {
        // option() returns mixed, so the checks below confirm the types.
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

        // A flag option is true when given, false when not.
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

    /**
     * Print exactly the shape the brief requires:
     *   {"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}
     *
     * The JSON is written piece by piece as rows arrive, rather than built
     * as one big array and passed to json_encode at the end. A 200,000-row
     * array would use a lot of memory; streaming uses almost none.
     */
    private function printJson(Importer $importer, string $file, bool $dryRun): void
    {
        // Nothing reaches stdout until the file has been opened and checked,
        // because the Importer opens it before calling onRow. So a bad file
        // never leaves half a JSON document behind.
        $first = true;

        $report = $this->runImport($importer, $file, $dryRun, function (RowResult $row) use (&$first): void {
            // "use (&$first)" lets the closure change the outer $first variable.
            // write() (unlike writeln) adds no newline, so the output is
            // compact JSON with no whitespace, exactly as in the brief.
            $this->output->write(($first ? '{"rows":[' : ',').json_encode($row->toJsonArray(), JSON_THROW_ON_ERROR));
            $first = false;
        });

        // A file with only a header has no rows: still a valid document.
        $this->output->writeln($first ? '{"rows":[]}' : ']}');

        // The brief fixes the JSON shape to file rows only, so deletions
        // (stored enrolments with no row) can't appear in it. Say so on
        // stderr, which doesn't disturb the JSON on stdout.
        $this->deletionNote($report);
    }

    /** The stderr note for --format=json when the file leaves enrolments out. */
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

    /**
     * Human-readable output: one line per row, then totals.
     *
     *    line  action     reason                 details
     *       1  create     ok                     new person and enrolment
     *       5  skip       invalid_email          email: 'john@...' is not a valid email address
     */
    private function printText(Importer $importer, string $file, bool $dryRun): void
    {
        // The column headings are printed with the first row, not before the
        // import starts, so a failed import leaves stdout empty.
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
     * Preview or apply, depending on --dry-run. Either way the rows arrive
     * through $onRow in line order. For a real import they arrive only after
     * the data has been committed, so the output never claims a write that
     * didn't happen.
     *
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
