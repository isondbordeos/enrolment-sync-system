<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\ImportException;
use Illuminate\Database\QueryException;
use JsonException;
use PDOException;
use stdClass;
use Throwable;

final class McpServer
{
    public const array PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const int PARSE_ERROR = -32700;

    private const int INVALID_REQUEST = -32600;

    private const int METHOD_NOT_FOUND = -32601;

    private const int INVALID_PARAMS = -32602;

    private array $tools = [];

    public function __construct(iterable $tools, private readonly string $version = '0.1.0')
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function handleLine(string $line): ?string
    {
        if (trim($line) === '') {
            return null;
        }

        try {
            $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->error(null, self::PARSE_ERROR, 'Parse error: the message is not valid JSON.');
        }

        if (! is_array($message) || array_is_list($message)) {
            return $this->error(null, self::INVALID_REQUEST, 'Invalid request: expected a JSON-RPC message object.');
        }

        $isNotification = ! array_key_exists('id', $message);
        $id = $message['id'] ?? null;

        if (! isset($message['method']) && (isset($message['result']) || isset($message['error']))) {
            return null;
        }

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return $isNotification ? null : $this->error($id, self::INVALID_REQUEST, 'Invalid request: "jsonrpc" must be "2.0" and "method" a string.');
        }

        if ($isNotification) {
            return null;
        }

        $params = $message['params'] ?? [];
        if (! is_array($params)) {
            return $this->error($id, self::INVALID_PARAMS, 'Invalid params: "params" must be an object.');
        }

        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new stdClass,
                'tools/list' => ['tools' => array_values(array_map($this->describe(...), $this->tools))],
                'tools/call' => $this->callTool($params),
                default => throw new JsonRpcError(self::METHOD_NOT_FOUND, "Method not found: {$message['method']}"),
            };
        } catch (JsonRpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage());
        }

        return $this->encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'enrolment-sync', 'title' => 'Enrolment Sync', 'version' => $this->version],
            'instructions' => 'Imports enrolment CSV files into the enrolment database. Always run preview_import '
                .'first and show the user what will change; only call apply_import, with the token from that '
                .'preview, once the user has agreed.',
        ];
    }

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
            $result = ToolResult::error($e->getMessage());
        } catch (QueryException|PDOException $e) {
            $result = ToolResult::error('Database error: '.strtok($e->getMessage(), "\n"));
        } catch (Throwable $e) {
            report($e);
            $result = ToolResult::error('Internal error ('.$e::class.'). Details are in the server log.');
        }

        return $result->toArray();
    }

    private function error(mixed $id, int $code, string $message): string
    {
        return $this->encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    private function encode(array $message): string
    {
        return json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
