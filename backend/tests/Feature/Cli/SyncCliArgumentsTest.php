<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs the real bin/sync entry point as a separate process, so these tests
 * cover exit codes and which stream each message goes to.
 */
final class SyncCliArgumentsTest extends TestCase
{
    #[Test]
    public function import_without_file_is_a_usage_error(): void
    {
        $process = $this->sync(['import']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('--file option is required', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput(), 'stdout must stay clean');
    }

    #[Test]
    public function import_with_unknown_format_is_a_usage_error(): void
    {
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--format=xml']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('Invalid --format "xml"', $process->getErrorOutput());
    }

    #[Test]
    public function import_of_missing_file_fails_with_a_clear_message(): void
    {
        $process = $this->sync(['import', '--file', '/no/such/file.csv']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('File not found: /no/such/file.csv', $process->getErrorOutput());
    }

    #[Test]
    public function unknown_command_fails(): void
    {
        $process = $this->sync(['explode']);

        $this->assertNotSame(0, $process->getExitCode());
    }

    #[Test]
    public function only_the_sync_commands_are_exposed(): void
    {
        $process = $this->sync(['list', '--raw']);

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('import', $process->getOutput());
        $this->assertStringContainsString('create-schema', $process->getOutput());
        $this->assertStringNotContainsString('migrate', $process->getOutput());
    }

    /**
     * @param  list<string>  $arguments
     */
    private function sync(array $arguments): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path());
        $process->run();

        return $process;
    }
}
