<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

final class JsonRpcError extends RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
