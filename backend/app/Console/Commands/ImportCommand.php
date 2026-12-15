<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Import\Action;
use App\Import\Importer;
use App\Import\ImportFileException;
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

        if (! $this->option('dry-run')) {
            // Implemented in step 5.
            $this->error('Applying an import is not implemented yet. Use --dry-run to preview.');

            return ExitCode::FAILURE;
        }

        try {
            $format === 'json'
                ? $this->previewAsJson($importer, $file)
                : $this->previewAsText($importer, $file);
        } catch (ImportFileException $e) {
            // The file as a whole is unusable: missing, empty, wrong columns...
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
    private function previewAsJson(Importer $importer, string $file): void
    {
        // Nothing reaches stdout until the file has been opened and checked,
        // because the Importer opens it before calling onRow. So a bad file
        // never leaves half a JSON document behind.
        $first = true;

        $importer->preview($file, function (RowResult $row) use (&$first): void {
            // "use (&$first)" lets the closure change the outer $first variable.
            // write() (unlike writeln) adds no newline, so the output is
            // compact JSON with no whitespace, exactly as in the brief.
            $this->output->write(($first ? '{"rows":[' : ',').json_encode($row->toJsonArray(), JSON_THROW_ON_ERROR));
            $first = false;
        });

        // A file with only a header has no rows: still a valid document.
        $this->output->writeln($first ? '{"rows":[]}' : ']}');
    }

    /**
     * Human-readable output: one line per row, then totals.
     *
     *    line  action     reason                 details
     *       1  create     ok                     new person and enrolment
     *       5  skip       invalid_email          email: 'john@...' is not a valid email address
     */
    private function previewAsText(Importer $importer, string $file): void
    {
        $this->line(sprintf('%6s  %-9s  %-21s  %s', 'line', 'action', 'reason', 'details'));

        $report = $importer->preview($file, function (RowResult $row): void {
            $this->line(sprintf(
                '%6d  %-9s  %-21s  %s',
                $row->line,
                $row->action->value,
                $row->reason->value,
                $row->message,
            ));
        });

        $this->printSummary($report);
    }

    /** "Dry run: 36 rows — 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict. Nothing was written." */
    private function printSummary(ImportReport $report): void
    {
        // array_map over the enum cases builds "32 create", "0 update", ...
        $parts = array_map(
            static fn (Action $action): string => $report->count($action).' '.$action->value,
            Action::cases(),
        );

        $this->newLine();
        $this->line(sprintf(
            '%s: %d rows — %s.%s',
            $report->dryRun ? 'Dry run' : 'Import',
            $report->total(),
            implode(', ', $parts),
            $report->dryRun ? ' Nothing was written.' : '',
        ));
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
