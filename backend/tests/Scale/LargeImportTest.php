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

#[Group('scale')]
final class LargeImportTest extends TestCase
{
    private string $dir;

    private int $rows;

    protected function setUp(): void
    {
        parent::setUp();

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
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    #[Test]
    public function the_cli_imports_a_large_file_within_128_mb(): void
    {
        $v1 = $this->generate('v1.csv');

        $first = $this->import($v1);
        $this->assertStringEndsWith($this->summary(creates: 191_225, written: 191_225), $first['summary']);
        $this->assertSame(191_225, DB::table('enrolments')->count());
        $this->assertLessThan(128, $first['peak_mb']);

        $again = $this->import($v1);
        $this->assertStringEndsWith($this->summary(unchanged: 191_225), $again['summary']);

        $changed = $this->import($this->generate('v2.csv', changed: 10));
        $this->assertStringEndsWith($this->summary(updates: 19_259, unchanged: 171_966, written: 19_259), $changed['summary']);

        fwrite(STDERR, sprintf(
            "\n  %d rows: first import %.1fs / %.1f MB, repeat %.1fs / %.1f MB, changed %.1fs / %.1f MB\n",
            $this->rows, $first['seconds'], $first['peak_mb'], $again['seconds'], $again['peak_mb'], $changed['seconds'], $changed['peak_mb'],
        ));
    }

    #[Test]
    public function the_web_workflow_handles_a_large_file(): void
    {
        Storage::fake('local');
        $service = $this->app->make(ImportService::class);

        $import = $service->upload($this->generate('v1.csv'), 'big.csv');
        $this->assertSame(191_225, $import->preview_counts['create']);
        $this->assertSame(200_000, DB::table('import_rows')->where('import_id', $import->id)->count());

        $page = $service->rows($import, [], null, page: 1_000, perPage: 100);
        $this->assertCount(100, $page->items());
        $this->assertSame(99_901, $page->items()[0]['line']);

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

    private function generate(string $name, int $changed = 0): string
    {
        $path = $this->dir.'/'.$name;
        $process = new Process([PHP_BINARY, base_path('scripts/generate-enrolments.php'), "--rows={$this->rows}", "--changed={$changed}", "--out={$path}"]);
        $process->setTimeout(300)->mustRun();

        return $path;
    }

    private function import(string $file): array
    {
        $process = new Process([
            PHP_BINARY,
            '-d', 'memory_limit=128M',
            '-d', 'auto_prepend_file='.base_path('scripts/report-peak-memory.php'),
            base_path('bin/sync'), 'import', '--file', $file,
        ], base_path());

        $start = microtime(true);
        $process->setTimeout(600)->run();
        $seconds = microtime(true) - $start;

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertMatchesRegularExpression('/peak_memory_mb=([\d.]+)/', $process->getErrorOutput());
        preg_match('/peak_memory_mb=([\d.]+)/', $process->getErrorOutput(), $m);

        return [
            'summary' => trim($process->getOutput()),
            'seconds' => $seconds,
            'peak_mb' => (float) $m[1],
        ];
    }

    private function summary(int $creates = 0, int $updates = 0, int $unchanged = 0, int $written = 0): string
    {
        return sprintf(
            'Import: %d rows — %d create, %d update, %d unchanged, 7979 skip, 796 conflict. %d enrolments written.',
            $this->rows, $creates, $updates, $unchanged, $written,
        );
    }

    private function emptyTables(): void
    {
        DB::statement('TRUNCATE enrolments, people, import_rows, import_deletions, imports');
    }
}
