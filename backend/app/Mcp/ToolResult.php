<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * What a tool call returns to the agent.
 *
 * MCP results carry two forms of the same answer:
 *   content            Text for the model (and a person) to read.
 *   structuredContent  The same facts as JSON, for programs.
 * isError marks a failed call; the text then explains what went wrong.
 */
final readonly class ToolResult
{
    /**
     * @param  array<string, mixed>|null  $structured
     */
    public function __construct(
        public string $text,
        public ?array $structured = null,
        public bool $isError = false,
    ) {}

    public static function error(string $message): self
    {
        return new self($message, null, true);
    }

    /**
     * The "result" of a tools/call response.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'content' => [['type' => 'text', 'text' => $this->text]],
            'isError' => $this->isError,
        ];
        if ($this->structured !== null) {
            $result['structuredContent'] = $this->structured;
        }

        return $result;
    }
}
