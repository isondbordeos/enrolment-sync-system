<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

/**
 * Tests `php bin/sync import --dry-run` end to end, by running the real
 * script as a separate process, exactly the way reviewers will.
 *
 * No RefreshDatabase: the child process has its own database connection,
 * so it can't see a transaction opened here. These tests only read from
 * the database, and they check that the dry run left it untouched.
 */
final class ImportCommandTest extends TestCase
{
    use TempFiles;

    protected function setUp(): void
    {
        parent::setUp();

        // Make sure the tables exist (a no-op if they already do), so the
        // before/after row counts below can be taken.
        $this->artisan('migrate', ['--force' => true]);
    }

    #[Test]
    public function json_output_has_exactly_the_shape_from_the_brief(): void
    {
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run', '--format=json']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput(), 'nothing may be mixed into the output');

        // Build the expected document by hand, then compare the raw text.
        // Comparing text (not decoded arrays) also checks the key order and
        // that there are no extra keys or spaces.
        $rows = [];
        foreach (range(1, 36) as $line) {
            [$action, $reason] = match ($line) {
                5 => ['skip', 'invalid_email'],
                10 => ['skip', 'missing_field'],
                15, 16 => ['conflict', 'role_conflict_in_file'],
                default => ['create', 'ok'],
            };
            $rows[] = sprintf('{"line":%d,"action":"%s","reason":"%s"}', $line, $action, $reason);
        }
        $expected = '{"rows":['.implode(',', $rows).']}'."\n";

        $this->assertSame($expected, $process->getOutput());
    }

    #[Test]
    public function json_output_for_a_header_only_file_is_an_empty_list(): void
    {
        $file = $this->tempFile("email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");

        $process = $this->sync(['import', '--file', $file, '--dry-run', '--format=json']);

        $this->assertSame("{\"rows\":[]}\n", $process->getOutput());
    }

    #[Test]
    public function text_output_explains_each_row_and_ends_with_totals(): void
    {
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $output = $process->getOutput();
        // The row with the bad email names the problem and the value.
        $this->assertMatchesRegularExpression("/\s5  skip\s+invalid_email\s+email: 'john@example.com@example.com' is not a valid email address/", $output);
        $this->assertStringContainsString('Dry run: 36 rows — 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict. Nothing was written.', $output);
    }

    #[Test]
    public function a_dry_run_does_not_modify_the_database(): void
    {
        $before = [DB::table('people')->count(), DB::table('enrolments')->count()];

        $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run', '--format=json']);

        $this->assertSame($before, [DB::table('people')->count(), DB::table('enrolments')->count()]);
    }

    #[Test]
    public function a_file_without_the_required_columns_fails_cleanly(): void
    {
        $file = $this->tempFile("name,course\nAnn,CS101\n");

        $process = $this->sync(['import', '--file', $file, '--dry-run', '--format=json']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Missing required column(s): email, first_name', $process->getErrorOutput());
        // No half-written JSON on stdout.
        $this->assertSame('', $process->getOutput());
    }

    #[Test]
    public function an_unreachable_database_fails_cleanly(): void
    {
        $process = $this->sync(
            ['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run', '--format=json'],
            ['DB_HOST' => 'nowhere.invalid'],
        );

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Database error:', $process->getErrorOutput());
        $this->assertStringNotContainsString('Stack trace', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
    }

    /**
     * Run `php bin/sync <arguments>` as a child process and wait for it.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env  Extra environment variables for the child.
     */
    private function sync(array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path(), $env);
        $process->run();

        return $process;
    }
}
