<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Tests `php bin/sync create-schema` end to end, by running the real script.
 *
 * The child process inherits this process's environment, including the
 * DB_DATABASE override from tests/bootstrap.php, so it works on the test
 * database too.
 *
 * No RefreshDatabase here: these tests need a truly empty database, and a
 * transaction in this process can't hide tables from a separate process.
 */
final class CreateSchemaCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests drop every table. Refuse to run against anything but
        // the test database, in case the configuration is ever wrong.
        $expected = getenv('TEST_DB_DATABASE') ?: 'app_test';
        $this->assertSame($expected, DB::scalar('SELECT current_database()'), 'Refusing to drop tables outside the test database.');

        Schema::dropAllTables();
    }

    #[Test]
    public function it_creates_the_tables_on_an_empty_database(): void
    {
        $process = $this->sync(['create-schema']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertTrue(Schema::hasTable('people'));
        $this->assertTrue(Schema::hasTable('enrolments'));
    }

    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        $this->sync(['create-schema']);
        $tablesBefore = $this->tableNames();

        $second = $this->sync(['create-schema']);

        $this->assertSame(0, $second->getExitCode());
        $this->assertStringContainsString('Nothing to migrate', $second->getOutput());
        $this->assertSame($tablesBefore, $this->tableNames());
    }

    #[Test]
    public function an_unreachable_database_is_reported_clearly(): void
    {
        // Point the child process at a host that can't exist. ".invalid" is
        // a domain reserved for exactly this purpose (RFC 2606).
        $process = $this->sync(['create-schema'], ['DB_HOST' => 'nowhere.invalid']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Could not create the schema: database error.', $process->getErrorOutput());
        $this->assertStringNotContainsString('Stack trace', $process->getErrorOutput());
    }

    protected function tearDown(): void
    {
        // Leave the test database fully migrated for the other test classes.
        $this->sync(['create-schema']);

        parent::tearDown();
    }

    /** @return list<string> */
    private function tableNames(): array
    {
        return DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env  Extra environment variables for the child process.
     */
    private function sync(array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path(), $env);
        $process->run();

        return $process;
    }
}
