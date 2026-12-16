<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\McpServer;

final class McpCommand extends SyncCommand
{
    protected $signature = 'mcp';

    protected $description = 'Run the MCP server over stdio (preview_import, apply_import) for AI agents';

    public function handle(McpServer $server): int
    {
        ini_set('display_errors', 'stderr');

        $in = fopen('php://stdin', 'rb');
        $out = fopen('php://stdout', 'wb');
        if ($in === false || $out === false) {
            $this->error('Cannot open standard input/output.');

            return ExitCode::FAILURE;
        }

        while (($line = fgets($in)) !== false) {
            $response = $server->handleLine($line);
            if ($response !== null) {
                fwrite($out, $response."\n");
                fflush($out);
            }
        }

        return ExitCode::OK;
    }
}
