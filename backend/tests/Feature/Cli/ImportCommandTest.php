<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

final class ImportCommandTest extends TestCase
{
    use TempFiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--force' => true]);
    }

    #[Test]
    public function json_output_has_exactly_the_shape_from_the_brief(): void
    {
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run', '--format=json']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput(), 'nothing may be mixed into the output');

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

    private function sync(array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path(), $env);
        $process->run();

        return $process;
    }
}
