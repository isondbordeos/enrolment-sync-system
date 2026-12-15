<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * A protocol-level error (unknown method, unknown tool...), sent back as a
 * JSON-RPC "error" response. The exception code is the JSON-RPC error code.
 */
final class JsonRpcError extends RuntimeException
{
    /**
     * Code first, like a JSON-RPC error object ({"code":..., "message":...}).
     * (The parent RuntimeException takes them the other way round, so this
     * constructor puts them in the order the protocol uses.)
     */
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
