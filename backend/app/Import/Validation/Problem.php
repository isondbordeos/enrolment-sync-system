<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Reason;

final readonly class Problem
{
    public function __construct(
        public Reason $reason,
        public string $field,
        public string $message,
    ) {}

    public function __toString(): string
    {
        return "{$this->field}: {$this->message}";
    }
}
