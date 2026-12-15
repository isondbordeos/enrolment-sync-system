<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * A problem with a tool call that the caller can fix, such as a missing
 * argument or a file that doesn't exist. McpServer turns it into a tool
 * result with isError: true, so the agent reads the message and can try
 * again, instead of a protocol-level error.
 */
final class ToolError extends RuntimeException {}
