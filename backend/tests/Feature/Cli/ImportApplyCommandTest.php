<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Tests a real (non-dry-run) `php bin/sync import`, including two imports
 * running at the same time.
 *
 * Child processes commit for real, so RefreshDatabase can't undo their
 * writes. Instead every test empties the two tables before and after.
 */
final class ImportApplyCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests delete data: make sure it's the test database.
        $expected = getenv('TEST_DB_DATABASE') ?: 'app_test';
        $this->assertSame($expected, DB::scalar('SELECT current_database()'), 'Refusing to delete data outside the test database.');

        $this->artisan('migrate', ['--force' => true]);
        $this->emptyTables();
    }

    protected function tearDown(): void
    {
        $this->emptyTables();

        parent::tearDown();
    }

    #[Test]
    public function an_import_writes_and_reports_in_the_same_json_shape(): void
    {
        $process = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv'), '--format=json']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringStartsWith('{"rows":[{"line":1,"action":"create","reason":"ok"}', $process->getOutput());
        $this->assertSame(32, DB::table('enrolments')->count());
    }

    #[Test]
    public function a_second_identical_import_reports_unchanged(): void
    {
        $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv')]);

        $second = $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv')]);

        $this->assertStringContainsString('0 create, 0 update, 32 unchanged, 2 skip, 2 conflict. 0 enrolments written.', $second->getOutput());
    }

    #[Test]
    public function enrolments_left_out_of_the_file_are_shown_and_deleted(): void
    {
        $this->sync(['import', '--file', base_path('sample/enrolments_sample.csv')]);

        // A newer export with just the sample's first data row (re-dated, as
        // a fresh export would be): the other 31 stored enrolments are gone
        // from it. Being newer than all of them, none is kept as newer.
        $lines = file(base_path('sample/enrolments_sample.csv'));
        $smaller = tempnam(sys_get_temp_dir(), 'sync').'.csv';
        file_put_contents($smaller, $lines[0].str_replace('2026-02-11T08:00:00', '2026-06-01T08:00:00', $lines[1]));

        try {
            // Text: a "Not in the file" section, and the summary says so.
            $text = $this->sync(['import', '--file', $smaller, '--dry-run']);
            $this->assertStringContainsString("\nNot in the file:\n  delete  ", $text->getOutput());
            $this->assertMatchesRegularExpression('/Not in the file: 31 enrolments to delete \(\d+ people removed\), 0 kept as newer\.$/', trim($text->getOutput()));

            // JSON: stdout keeps the brief's exact shape; the note goes to stderr.
            $json = $this->sync(['import', '--file', $smaller, '--format=json']);
            $this->assertSame('{"rows":[{"line":1,"action":"update","reason":"ok"}]}'."\n", $json->getOutput());
            $this->assertStringStartsWith('Note: the file leaves out 31 stored enrolments: 31 deleted, 0 kept', $json->getErrorOutput());
            $this->assertSame(1, DB::table('enrolments')->count());
        } finally {
            @unlink($smaller);
        }
    }

    #[Test]
    public function two_imports_at_the_same_time_do_not_corrupt_data(): void
    {
        // start() launches a process WITHOUT waiting for it, so both imports
        // really run at the same time. The import lock makes the second wait
        // for the first to commit, after which it sees everything as
        // unchanged. Without the lock, both could try to create the same
        // people and one would fail on the unique email constraint.
        $file = base_path('sample/enrolments_sample.csv');
        $a = $this->startSync(['import', '--file', $file, '--format=json']);
        $b = $this->startSync(['import', '--file', $file, '--format=json']);
        $a->wait();
        $b->wait();

        $this->assertSame(0, $a->getExitCode(), $a->getErrorOutput());
        $this->assertSame(0, $b->getExitCode(), $b->getErrorOutput());

        // Exactly one of them created the rows; the other found them unchanged.
        $creates = substr_count($a->getOutput(), '"create"') + substr_count($b->getOutput(), '"create"');
        $unchanged = substr_count($a->getOutput(), '"unchanged"') + substr_count($b->getOutput(), '"unchanged"');
        $this->assertSame(32, $creates);
        $this->assertSame(32, $unchanged);

        // And the data is exactly one copy of the file.
        $this->assertSame(32, DB::table('people')->count());
        $this->assertSame(32, DB::table('enrolments')->count());
    }

    #[Test]
    public function an_import_gives_up_cleanly_when_another_keeps_the_lock(): void
    {
        // Hold the import lock from this test's own connection, playing the
        // part of a long-running import. pg_advisory_lock (no "xact") is held
        // until it's explicitly unlocked, even outside a transaction.
        DB::select('SELECT pg_advisory_lock(4215001)');

        try {
            $process = $this->sync(
                ['import', '--file', base_path('sample/enrolments_sample.csv')],
                ['SYNC_LOCK_WAIT_SECONDS' => '1'], // wait 1 second, not 30
            );
        } finally {
            // Always release, even if an assertion above failed.
            DB::select('SELECT pg_advisory_unlock(4215001)');
        }

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Another import is already running (waited 1 seconds)', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertSame(0, DB::table('enrolments')->count(), 'nothing may be written');
    }

    #[Test]
    public function a_dry_run_does_not_wait_for_the_lock(): void
    {
        // Previews only read, so a running import must not block them.
        DB::select('SELECT pg_advisory_lock(4215001)');

        try {
            $process = $this->sync(
                ['import', '--file', base_path('sample/enrolments_sample.csv'), '--dry-run'],
                ['SYNC_LOCK_WAIT_SECONDS' => '1'],
            );
        } finally {
            DB::select('SELECT pg_advisory_unlock(4215001)');
        }

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /** Delete all enrolments, then all people (enrolments reference people). */
    private function emptyTables(): void
    {
        DB::table('enrolments')->delete();
        DB::table('people')->delete();
    }

    /**
     * Run bin/sync and wait for it.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    private function sync(array $arguments, array $env = []): Process
    {
        $process = $this->startSync($arguments, $env);
        $process->wait();

        return $process;
    }

    /**
     * Start bin/sync in the background and return immediately.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    private function startSync(array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path(), $env);
        $process->start();

        return $process;
    }
}
