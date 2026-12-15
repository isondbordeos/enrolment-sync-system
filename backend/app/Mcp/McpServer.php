<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\ImportException;
use Illuminate\Database\QueryException;
use JsonException;
use PDOException;
use stdClass;
use Throwable;

/**
 * A Model Context Protocol (MCP) server, for the stdio transport.
 *
 * MCP lets AI agents (Claude Desktop, IDE assistants...) use tools. Over
 * stdio, the agent's app starts this program and they exchange JSON-RPC 2.0
 * messages, one JSON object per line: requests on our standard input,
 * responses on our standard output.
 *
 * This class handles one line at a time: handleLine() takes the incoming
 * line and returns the line to send back (or null when no answer is due).
 * It never reads or writes streams itself, so tests can call it directly;
 * McpCommand does the actual reading and writing.
 *
 * Supported methods:
 *   initialize    the handshake: agree a protocol version, say what we offer
 *   ping          "are you there?"
 *   tools/list    describe our tools
 *   tools/call    run a tool
 * Notifications (messages without an "id", like notifications/initialized)
 * need no answer and are ignored.
 *
 * Written by hand instead of with an MCP library: the protocol needed for
 * two tools is small, and this way every line of it can be explained.
 */
final class McpServer
{
    /** Protocol versions we can speak, newest first. */
    public const array PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    // Standard JSON-RPC error codes.
    private const int PARSE_ERROR = -32700;

    private const int INVALID_REQUEST = -32600;

    private const int METHOD_NOT_FOUND = -32601;

    private const int INVALID_PARAMS = -32602;

    /** @var array<string, Tool> Tools by name. */
    private array $tools = [];

    /**
     * @param  iterable<Tool>  $tools
     */
    public function __construct(iterable $tools, private readonly string $version = '0.1.0')
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * Handle one line of input.
     *
     * @return string|null The JSON line to send back, or null if none is due.
     */
    public function handleLine(string $line): ?string
    {
        if (trim($line) === '') {
            return null; // Blank lines are not messages.
        }

        try {
            $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // We can't know the request's id, so JSON-RPC says to use null.
            return $this->error(null, self::PARSE_ERROR, 'Parse error: the message is not valid JSON.');
        }

        // A JSON-RPC message is a JSON object. (A JSON array would be a
        // "batch", which MCP no longer uses.)
        if (! is_array($message) || array_is_list($message)) {
            return $this->error(null, self::INVALID_REQUEST, 'Invalid request: expected a JSON-RPC message object.');
        }

        // No "id" = a notification: the sender expects no answer, even on error.
        $isNotification = ! array_key_exists('id', $message);
        $id = $message['id'] ?? null;

        // A message with "result" or "error" and no "method" is a response
        // to a request of ours. We never send requests, so ignore it.
        if (! isset($message['method']) && (isset($message['result']) || isset($message['error']))) {
            return null;
        }

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return $isNotification ? null : $this->error($id, self::INVALID_REQUEST, 'Invalid request: "jsonrpc" must be "2.0" and "method" a string.');
        }

        if ($isNotification) {
            return null; // e.g. notifications/initialized, notifications/cancelled
        }

        $params = $message['params'] ?? [];
        if (! is_array($params)) {
            return $this->error($id, self::INVALID_PARAMS, 'Invalid params: "params" must be an object.');
        }

        try {
            // match: pick the handler for the method, like a switch that returns a value.
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new stdClass, // An empty object, {}.
                'tools/list' => ['tools' => array_values(array_map($this->describe(...), $this->tools))],
                'tools/call' => $this->callTool($params),
                default => throw new JsonRpcError(self::METHOD_NOT_FOUND, "Method not found: {$message['method']}"),
            };
        } catch (JsonRpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage());
        }

        return $this->encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /**
     * The handshake. The client says which protocol version it wants; we
     * agree if we support it, or offer our newest and let the client decide.
     *
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            // We offer tools, and the list never changes while running.
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'enrolment-sync', 'title' => 'Enrolment Sync', 'version' => $this->version],
            // Guidance the client may show to its model.
            'instructions' => 'Imports enrolment CSV files into the enrolment database. Always run preview_import '
                .'first and show the user what will change; only call apply_import, with the token from that '
                .'preview, once the user has agreed.',
        ];
    }

    /**
     * A tool as listed by tools/list.
     *
     * @return array<string, mixed>
     */
    private function describe(Tool $tool): array
    {
        return [
            'name' => $tool->name(),
            'title' => $tool->annotations()['title'] ?? $tool->name(),
            'description' => $tool->description(),
            'inputSchema' => $tool->inputSchema(),
            'annotations' => $tool->annotations(),
        ];
    }

    /**
     * Run a tool. Problems with the call itself (unknown tool) are protocol
     * errors. Problems while running (missing file, bad token, busy...)
     * become a result with isError: true, which the agent's model reads and
     * can react to.
     *
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $tool = is_string($name) ? ($this->tools[$name] ?? null) : null;
        if ($tool === null) {
            throw new JsonRpcError(self::INVALID_PARAMS, 'Unknown tool: '.(is_string($name) ? $name : '(none)'));
        }

        $arguments = $params['arguments'] ?? [];
        if (! is_array($arguments)) {
            return ToolResult::error('"arguments" must be an object.')->toArray();
        }

        try {
            $result = $tool->call($arguments);
        } catch (ToolError|ImportException $e) {
            // Expected problems, with messages written for the user.
            $result = ToolResult::error($e->getMessage());
        } catch (QueryException|PDOException $e) {
            // First line only: the rest is the SQL, which isn't useful here.
            $result = ToolResult::error('Database error: '.strtok($e->getMessage(), "\n"));
        } catch (Throwable $e) {
            // A bug. Log it in full (storage/logs) and keep the server running.
            report($e);
            $result = ToolResult::error('Internal error ('.$e::class.'). Details are in the server log.');
        }

        return $result->toArray();
    }

    /** A JSON-RPC error response. */
    private function error(mixed $id, int $code, string $message): string
    {
        return $this->encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /**
     * Encode a message as one line of JSON. JSON never contains a raw
     * newline (newlines in strings become \n), so one message is always
     * exactly one line, as the stdio transport requires.
     *
     * @param  array<string, mixed>  $message
     */
    private function encode(array $message): string
    {
        return json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
