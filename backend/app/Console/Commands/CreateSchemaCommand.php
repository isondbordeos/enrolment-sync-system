<?php

declare(strict_types=1);

namespace App\Console\Commands;

/**
 * `php bin/sync create-schema`: creates the database tables the import needs.
 *
 * For now this is a placeholder. The real implementation comes in the
 * schema step (step 2).
 */
final class CreateSchemaCommand extends SyncCommand
{
    /**
     * Laravel reads the command's name, arguments and options from this
     * "signature" string. This command takes no arguments or options.
     *
     * @var string
     */
    protected $signature = 'create-schema';

    /**
     * Shown in `php bin/sync list` and `php bin/sync help create-schema`.
     *
     * @var string
     */
    protected $description = 'Create (or update) the database tables used by the import';

    /**
     * Laravel calls handle() when the command runs. The int it returns
     * becomes the process exit code.
     */
    public function handle(): int
    {
        // Implemented in the schema step.
        $this->error('create-schema is not implemented yet.');

        return ExitCode::FAILURE;
    }
}
