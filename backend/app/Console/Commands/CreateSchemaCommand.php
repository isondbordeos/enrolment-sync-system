<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * `php bin/sync create-schema`: creates the database tables the import needs.
 *
 * The schema itself lives in database/migrations/. This command runs those
 * migrations, the same as `php artisan migrate`. Laravel records which
 * migrations have run, so:
 *   - on an empty database it creates every table;
 *   - on an up-to-date database it does nothing ("Nothing to migrate");
 *   - after an upgrade it applies only the new migrations.
 * That makes it safe to run as often as you like.
 *
 * The Docker entrypoint already runs migrations when the backend container
 * starts. This command is for running the CLI outside Docker, or against
 * another database.
 */
final class CreateSchemaCommand extends SyncCommand
{
    /** @var string */
    protected $signature = 'create-schema';

    /** @var string */
    protected $description = 'Create (or update) the database tables used by the import';

    /**
     * The console kernel is injected by Laravel's container: handle()'s
     * parameters are resolved automatically when the command runs.
     */
    public function handle(ConsoleKernel $artisan): int
    {
        try {
            // Run artisan's "migrate" command from inside our command.
            //   --force    don't ask for confirmation (it would ask in production)
            //   $this->output   print migrate's progress lines to our terminal
            // migrate isn't registered in bin/sync (only import and
            // create-schema are), so we go through artisan's kernel, which
            // knows every command.
            $exitCode = $artisan->call('migrate', ['--force' => true], $this->output);
        } catch (QueryException|PDOException $e) {
            // QueryException: Laravel's wrapper for a failed SQL statement.
            // PDOException: raised by PHP's database layer, e.g. when the
            // connection itself fails (server down, wrong password).
            // "A|B" catches either type in one block.
            $this->error('Could not create the schema: database error.');
            $this->error($this->describe($e));

            return ExitCode::FAILURE;
        }

        if ($exitCode !== 0) {
            $this->error('Could not create the schema: migrate failed.');

            return ExitCode::FAILURE;
        }

        $this->info('Schema is up to date.');

        return ExitCode::OK;
    }

    /**
     * A one-line explanation of a database error for the terminal.
     *
     * Laravel's QueryException message includes the whole SQL statement and
     * connection details. The underlying PDO error (the "previous" exception)
     * is shorter and says what went wrong, so prefer it when there is one.
     */
    private function describe(QueryException|PDOException $e): string
    {
        $cause = $e->getPrevious() ?? $e;

        // Collapse newlines so the message stays on one line.
        return trim((string) preg_replace('/\s+/', ' ', $cause->getMessage()));
    }
}
