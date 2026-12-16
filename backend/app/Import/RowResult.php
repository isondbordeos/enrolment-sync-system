<?php

declare(strict_types=1);

namespace App\Import;

final readonly class RowResult
{
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public string $message,
        public array $raw = [],
    ) {}

    public function toJsonArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}
