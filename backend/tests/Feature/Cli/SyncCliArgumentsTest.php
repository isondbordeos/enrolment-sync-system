<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Tests how bin/sync handles bad command lines.
 *
 * These tests run the real bin/sync script as a separate process, the same
 * way a user would, instead of calling the command class directly. That way
 * they also check:
 *   - the process exit code (0 / 1 / 2), and
 *   - which stream each message goes to (stdout or stderr).
 *
 * Each public method marked #[Test] is one test case. PHPUnit runs them all.
 * Each test follows "arrange, act, assert": set up, run the thing, check
 * the result.
 */
final class SyncCliArgumentsTest extends TestCase
{
    #[Test]
    public function import_without_file_is_a_usage_error(): void
    {
        $process = $this->sync(['import']);

        // assertSame compares with === (value and type must match).
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('--file option is required', $process->getErrorOutput());
        // Nothing should appear on stdout, or it would corrupt --format=json output.
        // The last argument is the message PHPUnit shows if the assertion fails.
        $this->assertSame('', $process->getOutput(), 'stdout must stay clean');
    }

    #[Test]
    public function import_with_unknown_format_is_a_usage_error(): void
    {
        // base_path() is a Laravel helper: the absolute path to the backend folder.
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--format=xml']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('Invalid --format "xml"', $process->getErrorOutput());
    }

    #[Test]
    public function import_of_missing_file_fails_with_a_clear_message(): void
    {
        $process = $this->sync(['import', '--file', '/no/such/file.csv', '--dry-run']);

        // 1 = runtime failure: the command line was fine, but the file isn't there.
        $this->assertSame(1, $process->getExitCode());
        // The message names the file, so the user knows which path was wrong.
        $this->assertStringContainsString('File not found: /no/such/file.csv', $process->getErrorOutput());
    }

    #[Test]
    public function unknown_command_fails(): void
    {
        $process = $this->sync(['explode']);

        // Symfony Console chooses the exact code. All that matters here is
        // that it isn't success.
        $this->assertNotSame(0, $process->getExitCode());
    }

    #[Test]
    public function only_the_sync_commands_are_exposed(): void
    {
        // `list --raw` prints one command per line with no colours or headings.
        $process = $this->sync(['list', '--raw']);

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('import', $process->getOutput());
        $this->assertStringContainsString('create-schema', $process->getOutput());
        $this->assertStringContainsString('mcp', $process->getOutput());
        // Artisan commands such as "migrate" must not leak into bin/sync.
        $this->assertStringNotContainsString('migrate', $process->getOutput());
    }

    /**
     * Helper: run `php bin/sync <arguments>` and wait for it to finish.
     *
     * Passing the command as an array (not one string) means no shell is
     * involved, so arguments with spaces or quotes can't be misread.
     *
     * @param  list<string>  $arguments  Command-line arguments after "bin/sync".
     */
    private function sync(array $arguments): Process
    {
        // PHP_BINARY is the path of the PHP executable running the tests,
        // so the child process uses the same PHP version and php.ini.
        // "..." spreads the array into separate elements.
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path());
        $process->run();

        return $process;
    }
}
