<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Base class for bin/sync commands.
 *
 * Errors and usage hints go to stderr so that stdout carries only the
 * command's result (for example the JSON document of `import --format=json`).
 */
abstract class SyncCommand extends Command
{
    public function error($string, $verbosity = null): void
    {
        $this->output->getErrorStyle()->writeln("<error>{$string}</error>", $this->parseVerbosity($verbosity));
    }

    protected function usageError(string $message, string $usage): int
    {
        $this->error($message);
        $this->output->getErrorStyle()->writeln('Usage: '.$usage);

        return ExitCode::USAGE;
    }
}
