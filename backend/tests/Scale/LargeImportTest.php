<?php

declare(strict_types=1);

namespace Tests\Scale;

use App\Import\ImportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The brief's scale requirement: a 200,000-row file must import within
 * memory_limit=128M. This proves it end to end, on both entry points.
 *
 * These tests take about a minute, so they're in the "scale" group, which
 * phpunit.xml leaves out of normal runs. Run them on purpose with:
 *
 *   docker compose exec backend php artisan test --group=scale
 *
 * SCALE_ROWS=500000 (an environment variable) tries a different size.
 *
 * The generated file has every kind of row (valid, messy, invalid,
 * duplicate, stale, conflict) at fixed rates; see
 * scripts/generate-enrolments.php. For 200,000 rows it produces exactly the
 * counts asserted below, because the generator is deterministic.
 */
#[Group('scale')]
final class LargeImportTest extends TestCase
{
    /** Where the generated files are written. */
    private string $dir;

    private int $rows;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests delete data: make sure it's the test database.
        $expected = getenv('TEST_DB_DATABASE') ?: 'app_test';
        $this->assertSame($expected, DB::scalar('SELECT current_database()'), 'Refusing to delete data outside the test database.');

        $this->artisan('migrate', ['--force' => true]);
        $this->emptyTables();

        $this->rows = (int) (getenv('SCALE_ROWS') ?: 200_000);
        $this->dir = sys_get_temp_dir().'/scale-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->emptyTables();
        // Remove the generated files.
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    #[Test]
    public function the_cli_imports_a_large_file_within_128_mb(): void
    {
        $v1 = $this->generate('v1.csv');

        // First import: everything valid is created.
        $first = $this->import($v1);
        $this->assertStringEndsWith($this->summary(creates: 191_225, written: 191_225), $first['summary']);
        $this->assertSame(191_225, DB::table('enrolments')->count());
        $this->assertLessThan(128, $first['peak_mb']);

        // Same file again: nothing changes (the idempotency rule, at scale).
        $again = $this->import($v1);
        $this->assertStringEndsWith($this->summary(unchanged: 191_225), $again['summary']);

        // A later export with 10% of rows changed: those become updates.
        $changed = $this->import($this->generate('v2.csv', changed: 10));
        $this->assertStringEndsWith($this->summary(updates: 19_259, unchanged: 171_966, written: 19_259), $changed['summary']);

        // Print the measurements, so a run of this test doubles as a benchmark.
        fwrite(STDERR, sprintf(
            "\n  %d rows: first import %.1fs / %.1f MB, repeat %.1fs / %.1f MB, changed %.1fs / %.1f MB\n",
            $this->rows, $first['seconds'], $first['peak_mb'], $again['seconds'], $again['peak_mb'], $changed['seconds'], $changed['peak_mb'],
        ));
    }

    #[Test]
    public function the_web_workflow_handles_a_large_file(): void
    {
        // The service behind the HTTP API: upload (preview) -> browse -> rejects -> apply.
        // It runs inside this test process, which php.ini also limits to 128M.
        Storage::fake('local');
        $service = $this->app->make(ImportService::class);

        $import = $service->upload($this->generate('v1.csv'), 'big.csv');
        $this->assertSame(191_225, $import->preview_counts['create']);
        $this->assertSame(200_000, DB::table('import_rows')->where('import_id', $import->id)->count());

        // A filtered page deep into the file comes back quickly thanks to the index.
        $page = $service->rows($import, [], null, page: 1_000, perPage: 100);
        $this->assertCount(100, $page->items());
        $this->assertSame(99_901, $page->items()[0]['line']);

        // rejects.csv: header + 5,970 validation failures (1,983 invalid_email,
        // 1,998 missing_field, 996 bad_date, 993 ends_before_start) + 796
        // conflicts. Duplicates (1,011) and stale rows (998) aren't rejects:
        // there's nothing to fix.
        $out = fopen('php://temp', 'w+b');
        $service->writeRejects($import, $out);
        rewind($out);
        $lines = 0;
        while (fgets($out) !== false) {
            $lines++;
        }
        $this->assertSame(1 + 5_970 + 796, $lines);

        $applied = $service->apply($import);
        $this->assertSame(191_225, $applied->result_counts['create']);
        $this->assertSame(191_225, DB::table('enrolments')->count());
    }

    // --- Helpers ----------------------------------------------------------------------

    /** Generate a CSV with the scale generator; returns its path. */
    private function generate(string $name, int $changed = 0): string
    {
        $path = $this->dir.'/'.$name;
        $process = new Process([PHP_BINARY, base_path('scripts/generate-enrolments.php'), "--rows={$this->rows}", "--changed={$changed}", "--out={$path}"]);
        $process->setTimeout(300)->mustRun(); // mustRun throws if it fails.

        return $path;
    }

    /**
     * Run a real `bin/sync import` with memory_limit=128M, like production.
     *
     * @return array{summary: string, seconds: float, peak_mb: float}
     */
    private function import(string $file): array
    {
        $process = new Process([
            PHP_BINARY,
            '-d', 'memory_limit=128M',
            // Prints "peak_memory_mb=..." to stderr when the process ends.
            '-d', 'auto_prepend_file='.base_path('scripts/report-peak-memory.php'),
            base_path('bin/sync'), 'import', '--file', $file,
        ], base_path());

        $start = microtime(true);
        // The default timeout is 60 seconds; allow more on a slow machine.
        $process->setTimeout(600)->run();
        $seconds = microtime(true) - $start;

        // If PHP ran out of memory, the exit code is 255 and stderr says so.
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertMatchesRegularExpression('/peak_memory_mb=([\d.]+)/', $process->getErrorOutput());
        preg_match('/peak_memory_mb=([\d.]+)/', $process->getErrorOutput(), $m);

        return [
            'summary' => trim($process->getOutput()),
            'seconds' => $seconds,
            'peak_mb' => (float) $m[1],
        ];
    }

    /** The summary line `bin/sync import` prints, for the generated file. */
    private function summary(int $creates = 0, int $updates = 0, int $unchanged = 0, int $written = 0): string
    {
        return sprintf(
            'Import: %d rows — %d create, %d update, %d unchanged, 7979 skip, 796 conflict. %d enrolments written.',
            $this->rows, $creates, $updates, $unchanged, $written,
        );
    }

    /** TRUNCATE empties tables at once (much faster than DELETE for 200k rows). */
    private function emptyTables(): void
    {
        DB::statement('TRUNCATE enrolments, people, import_rows, import_deletions, imports');
    }
}
