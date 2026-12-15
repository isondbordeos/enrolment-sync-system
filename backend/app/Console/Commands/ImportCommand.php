<?php

declare(strict_types=1);

namespace App\Console\Commands;

/**
 * `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`
 *
 * Imports an enrolments CSV file into the database. With --dry-run it only
 * reports what would change and writes nothing.
 *
 * So far this checks the command-line arguments and that the file exists.
 * The parsing, validation, preview and apply steps come later, in the shared
 * import core that the CLI, API and UI will all use.
 */
final class ImportCommand extends SyncCommand
{
    /**
     * The allowed values for --format. "private" means only this class can see it.
     *
     * @var list<string>
     */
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
     * Run the command. Returns the process exit code (see ExitCode).
     *
     * The checks run from cheapest to most expensive: first the arguments
     * themselves, then the filesystem.
     */
    public function handle(): int
    {
        // option() returns mixed (string, bool, null or array), so the
        // checks below confirm the type before the values are used.
        $file = $this->option('file');
        $format = $this->option('format');

        // 1. --file must be present and not empty.
        if (! is_string($file) || $file === '') {
            return $this->usage('The --file option is required.');
        }

        // 2. --format must be one of the allowed values. The "true" argument
        //    makes in_array use strict comparison (===), so no type juggling.
        if (! is_string($format) || ! in_array($format, self::FORMATS, true)) {
            return $this->usage(sprintf(
                'Invalid --format "%s". Use one of: %s.',
                is_string($format) ? $format : '',
                implode(', ', self::FORMATS),
            ));
        }

        // 3. The file must exist and be a regular file (not a directory).
        //    These are runtime problems, not usage mistakes, so they exit
        //    with FAILURE (1) rather than USAGE (2).
        if (! is_file($file)) {
            $this->error(sprintf('File not found: %s', $file));

            return ExitCode::FAILURE;
        }

        // 4. ...and this process must be allowed to read it.
        if (! is_readable($file)) {
            $this->error(sprintf('File is not readable: %s', $file));

            return ExitCode::FAILURE;
        }

        // Implemented in the import steps.
        $this->error('import is not implemented yet.');

        return ExitCode::FAILURE;
    }

    /**
     * Shortcut for a usage error that shows this command's usage line.
     */
    private function usage(string $message): int
    {
        return $this->usageError($message, 'php bin/sync import --file <csv> [--dry-run] [--format=json|text]');
    }
}
