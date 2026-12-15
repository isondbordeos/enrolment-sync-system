<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs the real `php bin/sync mcp` process and talks to it over stdin and
 * stdout, as an MCP client (an AI agent's app) would.
 *
 * Child processes commit for real and store real copies of the file, so
 * this test empties the tables and deletes the copies itself.
 */
final class McpStdioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests delete data: make sure it's the test database.
        $expected = getenv('TEST_DB_DATABASE') ?: 'app_test';
        $this->assertSame($expected, DB::scalar('SELECT current_database()'), 'Refusing to delete data outside the test database.');

        $this->artisan('migrate', ['--force' => true]);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();

        parent::tearDown();
    }

    #[Test]
    public function an_agent_can_preview_and_then_apply_with_the_token(): void
    {
        $file = base_path('sample/enrolments_sample.csv');

        // Session 1: handshake, list the tools, preview.
        $first = $this->runSession([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'preview_import', 'arguments' => ['file' => $file]]],
        ]);

        // Three requests -> three responses (the notification gets none), in order.
        $this->assertSame([1, 2, 3], array_column($first, 'id'));
        $this->assertSame('2025-06-18', $first[0]['result']['protocolVersion']);
        $this->assertCount(2, $first[1]['result']['tools']);
        $token = $first[2]['result']['structuredContent']['token'];
        $this->assertSame(0, DB::table('enrolments')->count(), 'The preview must not write enrolments.');

        // Session 2 (a new process, as when the agent's app restarts the
        // server): apply with the token from the first.
        $second = $this->runSession([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'apply_import', 'arguments' => ['file' => $file, 'token' => $token]]],
        ]);

        $this->assertFalse($second[0]['result']['isError'], $second[0]['result']['content'][0]['text']);
        $this->assertStringStartsWith('Applied enrolments_sample.csv: 32 enrolments written, 0 deleted.', $second[0]['result']['content'][0]['text']);
        $this->assertSame(32, DB::table('enrolments')->count());
    }

    #[Test]
    public function apply_without_a_preview_is_refused_and_writes_nothing(): void
    {
        $responses = $this->runSession([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'apply_import', 'arguments' => ['file' => base_path('sample/enrolments_sample.csv'), 'token' => 'guess']]],
        ]);

        $this->assertTrue($responses[0]['result']['isError']);
        $this->assertSame(0, DB::table('enrolments')->count());
    }

    /**
     * Run one server session: send each message as a line, close stdin
     * (which ends the server), and return the responses.
     *
     * Also checks the stdio rules: exit code 0, and EVERY stdout line is a
     * JSON-RPC message (a stray warning or echo there would break clients).
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private function runSession(array $messages): array
    {
        $input = implode('', array_map(static fn (array $m): string => json_encode($m)."\n", $messages));

        $process = new Process([PHP_BINARY, base_path('bin/sync'), 'mcp'], base_path());
        $process->setInput($input)->setTimeout(60)->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $responses = [];
        foreach (explode("\n", rtrim($process->getOutput(), "\n")) as $line) {
            $message = json_decode($line, true);
            $this->assertIsArray($message, "stdout must only contain JSON-RPC messages, got: {$line}");
            $this->assertSame('2.0', $message['jsonrpc']);
            $responses[] = $message;
        }

        return $responses;
    }

    /** Empty the tables and delete stored copies of previewed files. */
    private function cleanUp(): void
    {
        foreach (Import::query()->pluck('stored_path') as $path) {
            Storage::disk('local')->delete($path);
        }
        DB::statement('TRUNCATE enrolments, people, import_rows, import_deletions, imports');
    }
}
