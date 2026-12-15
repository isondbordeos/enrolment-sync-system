<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * One MCP tool: something an AI agent can call, like a function.
 *
 * The server sends name, description and inputSchema to the agent
 * (tools/list), so the agent knows what the tool does and which arguments
 * it takes. When the agent calls it (tools/call), call() runs.
 */
interface Tool
{
    /** The name agents call it by, e.g. "preview_import". */
    public function name(): string;

    /** What it does and when to use it, written for the agent to read. */
    public function description(): string;

    /**
     * The arguments, as a JSON Schema object.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Hints for clients, e.g. readOnlyHint: true (changes nothing), so they
     * can decide whether to ask the user before calling.
     *
     * @return array<string, bool|string>
     */
    public function annotations(): array;

    /**
     * Run the tool.
     *
     * @param  array<string, mixed>  $arguments  As sent by the agent: not yet validated.
     *
     * @throws ToolError For problems the agent should see and can fix (bad
     *                   arguments, missing file...). Other exceptions are
     *                   handled by McpServer.
     */
    public function call(array $arguments): ToolResult;
}
