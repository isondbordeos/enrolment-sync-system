<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\ToolError;

trait FileArgument
{
    private static function fileSchema(): array
    {
        return [
            'type' => 'string',
            'description' => 'Path to the CSV file, on the machine running this server. Relative paths are relative to its working directory.',
        ];
    }

    private function file(array $arguments): string
    {
        $path = $arguments['file'] ?? null;
        if (! is_string($path) || trim($path) === '') {
            throw new ToolError('The "file" argument is required: the path to a CSV file.');
        }

        if (is_dir($path)) {
            throw new ToolError("{$path} is a directory, not a file.");
        }
        if (! is_file($path)) {
            throw new ToolError("File not found: {$path} (working directory: ".getcwd().').');
        }
        if (! is_readable($path)) {
            throw new ToolError("File is not readable: {$path}");
        }

        return (string) realpath($path);
    }
}
