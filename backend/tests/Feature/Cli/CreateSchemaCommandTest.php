<?php

declare(strict_types=1);

namespace Tests\Feature\Cli;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Tests `php bin/sync create-schema` end to end, by running the real script
 * as a separate process, as a user would.
 *
 * The child process inherits this process's environment variables, including
 * the DB_DATABASE override from tests/bootstrap.php, so it also works on the
 * test database, never the app's.
 *
 * No RefreshDatabase here, unlike SchemaConstraintsTest. That trait hides
 * changes inside a transaction, but a transaction only exists within one
 * database connection, and the child process opens its own. These tests need
 * a truly empty database, so they drop the tables for real and rebuild them
 * afterwards.
 */
final class CreateSchemaCommandTest extends TestCase
{
    /**
     * setUp() runs before every test in this class. parent::setUp() must come
     * first: it boots Laravel, so DB and Schema work.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Safety guard: these tests drop every table. If the configuration
        // were ever wrong and pointed at the app database, this assertion
        // stops the test before any damage is done.
        $expected = getenv('TEST_DB_DATABASE') ?: 'app_test';
        $this->assertSame($expected, DB::scalar('SELECT current_database()'), 'Refusing to drop tables outside the test database.');

        // Start from an empty database (no tables at all, not even
        // Laravel's "migrations" table, which tracks what has run).
        Schema::dropAllTables();
    }

    /**
     * tearDown() runs after every test, even a failed one. It rebuilds the
     * schema so test classes that run later (which expect tables) still work.
     */
    protected function tearDown(): void
    {
        $this->sync(['create-schema']);

        parent::tearDown();
    }

    #[Test]
    public function it_creates_the_tables_on_an_empty_database(): void
    {
        $process = $this->sync(['create-schema']);

        // The third argument is shown if the assertion fails. Including
        // stderr means a failure explains itself.
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        // Schema::hasTable asks the database whether the table exists.
        $this->assertTrue(Schema::hasTable('people'));
        $this->assertTrue(Schema::hasTable('enrolments'));
    }

    /*
     * Idempotency: running the command again must change nothing. Reviewers
     * may run create-schema against a database that already has the tables.
     */
    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        $this->sync(['create-schema']);
        $tablesBefore = $this->tableNames();

        $second = $this->sync(['create-schema']);

        $this->assertSame(0, $second->getExitCode());
        // Laravel's migrator prints this when every migration has already run.
        $this->assertStringContainsString('Nothing to migrate', $second->getOutput());
        // And the set of tables is exactly the same as before.
        $this->assertSame($tablesBefore, $this->tableNames());
    }

    /*
     * The brief asks for graceful handling of database errors: a clear
     * message and a failure exit code, not a PHP crash with a stack trace.
     */
    #[Test]
    public function an_unreachable_database_is_reported_clearly(): void
    {
        // Point only the child process at a host that can't exist. ".invalid"
        // is a domain reserved for exactly this purpose (RFC 2606), so it
        // will never resolve.
        $process = $this->sync(['create-schema'], ['DB_HOST' => 'nowhere.invalid']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Could not create the schema: database error.', $process->getErrorOutput());
        // A raw exception would print "Stack trace". Ours must not.
        $this->assertStringNotContainsString('Stack trace', $process->getErrorOutput());
    }

    /**
     * Names of all tables in the "public" schema, sorted, so two calls can be
     * compared with assertSame. pg_tables is a built-in Postgres view.
     *
     * @return list<string>
     */
    private function tableNames(): array
    {
        return DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    }

    /**
     * Run `php bin/sync <arguments>` as a child process and wait for it.
     * (Same helper as in SyncCliArgumentsTest, plus extra environment variables.)
     *
     * @param  list<string>  $arguments  Arguments after "bin/sync".
     * @param  array<string, string>  $env  Extra environment variables for the
     *                                      child. They are added to the inherited
     *                                      ones and win on a clash.
     */
    private function sync(array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, base_path('bin/sync'), ...$arguments], base_path(), $env);
        $process->run();

        return $process;
    }
}
