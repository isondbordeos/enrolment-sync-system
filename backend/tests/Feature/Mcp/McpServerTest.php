<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\McpServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

/**
 * Tests the MCP server's protocol handling and its two tools, by passing
 * JSON-RPC lines straight to McpServer::handleLine() (no process needed).
 * McpStdioTest checks the real `bin/sync mcp` process.
 *
 * The rule under test above all: apply_import refuses to run without a
 * token that preview_import issued for the same file.
 */
final class McpServerTest extends TestCase
{
    use RefreshDatabase;
    use TempFiles;

    private McpServer $server;

    /** Request ids just need to be unique within a test. */
    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local'); // Previews copy the file: keep copies out of real storage.
        $this->server = $this->app->make(McpServer::class);
    }

    // --- Protocol -----------------------------------------------------------------------

    #[Test]
    public function initialize_agrees_the_clients_protocol_version_when_supported(): void
    {
        $result = $this->request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);

        $this->assertSame('2025-06-18', $result['protocolVersion']);
        $this->assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        $this->assertSame('enrolment-sync', $result['serverInfo']['name']);
    }

    #[Test]
    public function initialize_offers_the_newest_version_for_an_unknown_one(): void
    {
        $result = $this->request('initialize', ['protocolVersion' => '1999-01-01']);

        $this->assertSame(McpServer::PROTOCOL_VERSIONS[0], $result['protocolVersion']);
    }

    #[Test]
    public function notifications_and_blank_lines_get_no_reply(): void
    {
        $this->assertNull($this->server->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        $this->assertNull($this->server->handleLine("\n"));
    }

    #[Test]
    public function ping_answers_with_an_empty_object(): void
    {
        $this->assertSame('{"jsonrpc":"2.0","id":7,"result":{}}', $this->server->handleLine('{"jsonrpc":"2.0","id":7,"method":"ping"}'));
    }

    /**
     * Malformed messages get the standard JSON-RPC error codes.
     *
     * @return array<string, array{string, int}>
     */
    public static function badMessages(): array
    {
        return [
            'not JSON' => ['{oops', -32700],
            'a batch (JSON array)' => ['[{"jsonrpc":"2.0","id":1,"method":"ping"}]', -32600],
            'wrong jsonrpc version' => ['{"jsonrpc":"1.0","id":1,"method":"ping"}', -32600],
            'unknown method' => ['{"jsonrpc":"2.0","id":1,"method":"resources/list"}', -32601],
            'unknown tool' => ['{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"delete_everything"}}', -32602],
        ];
    }

    #[Test]
    #[DataProvider('badMessages')]
    public function malformed_messages_get_json_rpc_errors(string $line, int $code): void
    {
        $response = json_decode((string) $this->server->handleLine($line), true);

        $this->assertSame($code, $response['error']['code']);
    }

    #[Test]
    public function tools_list_describes_both_tools_and_their_arguments(): void
    {
        $tools = array_column($this->request('tools/list')['tools'], null, 'name');

        $this->assertSame(['preview_import', 'apply_import'], array_keys($tools));
        $this->assertSame(['file'], $tools['preview_import']['inputSchema']['required']);
        $this->assertSame(['file', 'token'], $tools['apply_import']['inputSchema']['required']);
        $this->assertTrue($tools['preview_import']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['apply_import']['annotations']['readOnlyHint']);
    }

    // --- preview_import -------------------------------------------------------------------

    #[Test]
    public function preview_reports_counts_and_problems_and_writes_nothing(): void
    {
        $result = $this->callTool('preview_import', ['file' => $this->sampleFile()]);

        $this->assertFalse($result['isError']);
        $this->assertSame(['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2], $result['structuredContent']['counts']);
        $this->assertSame([5, 10, 15, 16], array_column($result['structuredContent']['problems'], 'line'));
        $this->assertStringContainsString('line 5: skip invalid_email', $result['content'][0]['text']);
        $this->assertStringContainsString('token: '.$result['structuredContent']['token'], $result['content'][0]['text']);
        $this->assertSame(0, DB::table('enrolments')->count());
    }

    #[Test]
    public function preview_warns_about_deletions_and_apply_reports_them(): void
    {
        $sample = $this->sampleFile();
        $this->callTool('apply_import', ['file' => $sample, 'token' => $this->previewToken($sample)]);

        // A newer export with only the first data row (re-dated): 31 left out.
        $lines = file($sample);
        $smaller = $this->tempFile($lines[0].str_replace('2026-02-11T08:00:00', '2026-06-01T08:00:00', $lines[1]));
        $preview = $this->callTool('preview_import', ['file' => $smaller]);

        $this->assertStringContainsString('Stored enrolments NOT in this file: 31 would be DELETED', $preview['content'][0]['text']);
        $this->assertSame(31, $preview['structuredContent']['deletions']['delete']);

        $applied = $this->callTool('apply_import', ['file' => $smaller, 'token' => $preview['structuredContent']['token']]);
        $this->assertStringStartsWith('Applied ', $applied['content'][0]['text']);
        $this->assertStringContainsString('1 enrolments written, 31 deleted', $applied['content'][0]['text']);
    }

    #[Test]
    public function preview_of_a_missing_file_is_a_tool_error(): void
    {
        $result = $this->callTool('preview_import', ['file' => '/nowhere/enrolments.csv']);

        $this->assertTrue($result['isError']);
        $this->assertStringStartsWith('File not found: /nowhere/enrolments.csv', $result['content'][0]['text']);
    }

    #[Test]
    public function preview_of_a_file_that_cannot_be_imported_is_a_tool_error(): void
    {
        $result = $this->callTool('preview_import', ['file' => $this->tempFile("name\nAnn\n")]);

        $this->assertTrue($result['isError']);
        $this->assertStringStartsWith('Missing required column(s):', $result['content'][0]['text']);
    }

    // --- apply_import: the token rule -----------------------------------------------------

    #[Test]
    public function apply_with_the_previews_token_writes_the_data(): void
    {
        $file = $this->sampleFile();
        $token = $this->previewToken($file);

        $result = $this->callTool('apply_import', ['file' => $file, 'token' => $token]);

        $this->assertFalse($result['isError'], $result['content'][0]['text']);
        $this->assertSame(32, $result['structuredContent']['written']);
        $this->assertSame(32, DB::table('enrolments')->count());
    }

    #[Test]
    public function apply_without_a_token_is_refused(): void
    {
        $result = $this->callTool('apply_import', ['file' => $this->sampleFile()]);

        $this->assertRefused($result, 'The "token" argument is required.');
    }

    #[Test]
    public function apply_with_a_made_up_or_altered_token_is_refused(): void
    {
        $file = $this->sampleFile();
        $token = $this->previewToken($file);

        // Change the last character of the signature.
        $altered = substr($token, 0, -1).(str_ends_with($token, 'A') ? 'B' : 'A');

        $this->assertRefused($this->callTool('apply_import', ['file' => $file, 'token' => $altered]), 'This token was not issued by preview_import.');
        $this->assertRefused($this->callTool('apply_import', ['file' => $file, 'token' => 'let-me-in']), 'This token was not issued by preview_import.');
    }

    #[Test]
    public function apply_with_a_token_for_another_file_is_refused(): void
    {
        $token = $this->previewToken($this->sampleFile());
        $other = $this->tempFile("email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            ."ann@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        $this->assertRefused($this->callTool('apply_import', ['file' => $other, 'token' => $token]), 'This token was issued for a different file');
    }

    #[Test]
    public function apply_after_the_file_changed_is_refused(): void
    {
        $file = $this->sampleFile();
        $token = $this->previewToken($file);
        // Someone edits the file after the preview was looked at.
        file_put_contents($file, "user99@example.com,Zed,Zee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n", FILE_APPEND);

        $this->assertRefused($this->callTool('apply_import', ['file' => $file, 'token' => $token]), 'This token was issued for a different file, or the file has changed');
    }

    #[Test]
    public function a_token_can_only_be_used_once(): void
    {
        $file = $this->sampleFile();
        $token = $this->previewToken($file);
        $this->callTool('apply_import', ['file' => $file, 'token' => $token]);

        $this->assertRefused($this->callTool('apply_import', ['file' => $file, 'token' => $token]), 'This token has already been used');
    }

    #[Test]
    public function an_expired_token_is_refused(): void
    {
        $file = $this->sampleFile();
        $token = $this->previewToken($file);

        // travel() moves Laravel's clock forward, as if time had passed.
        $this->travel(61)->minutes();

        $this->assertRefused($this->callTool('apply_import', ['file' => $file, 'token' => $token]), 'This token has expired (tokens are valid for 60 minutes).');
    }

    // --- Helpers ----------------------------------------------------------------------------

    /**
     * Send a request and return its "result" (failing the test on an error response).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        $line = json_encode(['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => (object) $params]);
        $response = json_decode((string) $this->server->handleLine($line), true);

        $this->assertArrayHasKey('result', $response, json_encode($response));

        return $response['result'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $arguments): array
    {
        return $this->request('tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    /** Preview a file and return the token. */
    private function previewToken(string $file): string
    {
        return $this->callTool('preview_import', ['file' => $file])['structuredContent']['token'];
    }

    /**
     * Assert a tool call was refused with the given message, and nothing was written.
     *
     * @param  array<string, mixed>  $result
     */
    private function assertRefused(array $result, string $messageStart): void
    {
        $this->assertTrue($result['isError']);
        $this->assertStringStartsWith($messageStart, $result['content'][0]['text']);
        // Nothing written by the refused call (a test may have applied earlier: 32).
        $this->assertContains(DB::table('enrolments')->count(), [0, 32]);
    }

    /** A copy of the sample file that a test may modify. */
    private function sampleFile(): string
    {
        return $this->tempFile((string) file_get_contents(base_path('sample/enrolments_sample.csv')));
    }
}
