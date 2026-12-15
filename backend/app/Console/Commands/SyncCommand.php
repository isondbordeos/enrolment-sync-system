<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Base class for the bin/sync commands.
 *
 * A program has two output streams:
 *   - stdout ("standard output") for the result
 *   - stderr ("standard error") for errors and diagnostics
 * They can be redirected separately, for example
 *   php bin/sync import --file x.csv --format=json > result.json
 * puts only stdout in result.json, while errors still show in the terminal.
 *
 * Laravel's $this->error() writes to stdout by default. That would break
 * `--format=json`, because an error message mixed into the output makes it
 * invalid JSON. This class sends every error to stderr instead.
 *
 * "abstract" means this class can't be used on its own, only extended.
 */
abstract class SyncCommand extends Command
{
    /**
     * Write an error message to stderr.
     *
     * This overrides (replaces) Laravel's error() method, so every existing
     * call to $this->error() in our commands goes to stderr automatically.
     * The parameters keep the parent's untyped signature, because PHP requires
     * an override to stay compatible with the method it replaces.
     *
     * @param  string  $string  The message.
     * @param  int|string|null  $verbosity  Only show the message at this verbosity (-v, -vv) or above.
     */
    public function error($string, $verbosity = null): void
    {
        // getErrorStyle() returns an output object bound to stderr.
        // <error>...</error> is a Symfony Console tag that colours the text red.
        $this->output->getErrorStyle()->writeln("<error>{$string}</error>", $this->parseVerbosity($verbosity));
    }

    /**
     * Report a wrong command line: show the problem and the correct usage,
     * and return the exit code for usage errors.
     *
     * "protected" means only this class and its subclasses can call it.
     *
     * @param  string  $message  What was wrong, e.g. "The --file option is required."
     * @param  string  $usage  How the command should be called.
     * @return int Always ExitCode::USAGE, so callers can `return $this->usageError(...)`.
     */
    protected function usageError(string $message, string $usage): int
    {
        $this->error($message);
        $this->output->getErrorStyle()->writeln('Usage: '.$usage);

        return ExitCode::USAGE;
    }
}
