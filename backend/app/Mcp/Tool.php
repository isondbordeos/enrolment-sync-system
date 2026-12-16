<?php

declare(strict_types=1);

namespace App\Mcp;

interface Tool
{
    public function name(): string;

    public function description(): string;

    public function inputSchema(): array;

    public function annotations(): array;

    public function call(array $arguments): ToolResult;
}
