<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\McpServer;

/**
 * php bin/sync mcp: run the MCP server over stdio.
 *
 * Not meant to be run by hand: an MCP client (an AI agent's app) starts
 * it and talks to it through standard input and output. For example, with
 * Docker:
 *
 *   docker compose exec -T backend php bin/sync mcp
 *
 * The loop reads one JSON-RPC message per line from stdin, hands it to
 * McpServer, and writes the answer as one line to stdout, until the client
 * closes stdin (which ends the server).
 *
 * stdout carries ONLY protocol messages: anything else printed there would
 * corrupt the conversation. So PHP's warnings are sent to stderr, which
 * clients show as a log.
 */
final class McpCommand extends SyncCommand
{
    protected $signature = 'mcp';

    protected $description = 'Run the MCP server over stdio (preview_import, apply_import) for AI agents';

    public function handle(McpServer $server): int
    {
        // On the command line PHP prints errors to stdout by default. Keep
        // stdout clean for the protocol.
        ini_set('display_errors', 'stderr');

        $in = fopen('php://stdin', 'rb');
        $out = fopen('php://stdout', 'wb');
        if ($in === false || $out === false) {
            $this->error('Cannot open standard input/output.');

            return ExitCode::FAILURE;
        }

        // fgets waits for the next line, and returns false when stdin is closed.
        while (($line = fgets($in)) !== false) {
            $response = $server->handleLine($line);
            if ($response !== null) {
                fwrite($out, $response."\n");
                // Send it now, not when PHP's buffer fills: the client is waiting.
                fflush($out);
            }
        }

        return ExitCode::OK;
    }
}
