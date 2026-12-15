<?php

declare(strict_types=1);

namespace App\Console\Commands;

final class ImportCommand extends SyncCommand
{
    private const array FORMATS = ['json', 'text'];

    protected $signature = 'import
        {--file= : Path to the enrolments CSV file}
        {--dry-run : Show what would change without writing to the database}
        {--format=text : Output format: json or text}';

    protected $description = 'Import an enrolments CSV file';

    public function handle(): int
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

        if (! is_file($file)) {
            $this->error(sprintf('File not found: %s', $file));

            return ExitCode::FAILURE;
        }

        if (! is_readable($file)) {
            $this->error(sprintf('File is not readable: %s', $file));

            return ExitCode::FAILURE;
        }

        // Implemented in the import steps.
        $this->error('import is not implemented yet.');

        return ExitCode::FAILURE;
    }

    private function usage(string $message): int
    {
        return $this->usageError($message, 'php bin/sync import --file <csv> [--dry-run] [--format=json|text]');
    }
}
