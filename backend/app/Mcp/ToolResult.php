<?php

declare(strict_types=1);

namespace App\Mcp;

final readonly class ToolResult
{
    public function __construct(
        public string $text,
        public ?array $structured = null,
        public bool $isError = false,
    ) {}

    public static function error(string $message): self
    {
        return new self($message, null, true);
    }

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
