<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\ToolError;

/**
 * Reads and checks the "file" argument both tools take.
 *
 * A "trait" is a set of methods that classes can include ("use"), so the
 * two tools share this code without needing a common parent class.
 */
trait FileArgument
{
    /** The JSON Schema for the "file" argument. */
    private static function fileSchema(): array
    {
        return [
            'type' => 'string',
            'description' => 'Path to the CSV file, on the machine running this server. Relative paths are relative to its working directory.',
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return string The absolute path of a readable file.
     *
     * @throws ToolError With a message the agent can act on.
     */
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

        // realpath: the absolute path with no "..", for clear messages.
        return (string) realpath($path);
    }
}
