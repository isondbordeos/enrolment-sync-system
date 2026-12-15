<?php

declare(strict_types=1);

namespace App\Console\Commands;

final class CreateSchemaCommand extends SyncCommand
{
    protected $signature = 'create-schema';

    protected $description = 'Create (or update) the database tables used by the import';

    public function handle(): int
    {
        // Implemented in the schema step.
        $this->error('create-schema is not implemented yet.');

        return ExitCode::FAILURE;
    }
}
