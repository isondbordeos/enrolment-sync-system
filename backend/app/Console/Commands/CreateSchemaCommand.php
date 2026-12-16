<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\QueryException;
use PDOException;

final class CreateSchemaCommand extends SyncCommand
{
    protected $signature = 'create-schema';

    protected $description = 'Create (or update) the database tables used by the import';

    public function handle(ConsoleKernel $artisan): int
    {
        try {
            $exitCode = $artisan->call('migrate', ['--force' => true], $this->output);
        } catch (QueryException|PDOException $e) {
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

    private function describe(QueryException|PDOException $e): string
    {
        $cause = $e->getPrevious() ?? $e;

        return trim((string) preg_replace('/\s+/', ' ', $cause->getMessage()));
    }
}
