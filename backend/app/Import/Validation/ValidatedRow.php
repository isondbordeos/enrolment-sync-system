<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Reason;

final readonly class ValidatedRow
{
    private function __construct(
        public int $line,
        public array $raw,
        public ?EnrolmentRecord $record,
        public array $problems,
    ) {}

    public static function valid(int $line, array $raw, EnrolmentRecord $record): self
    {
        return new self($line, $raw, $record, []);
    }

    public static function invalid(int $line, array $raw, array $problems): self
    {
        return new self($line, $raw, null, $problems);
    }

    public function isValid(): bool
    {
        return $this->record !== null;
    }

    public function reason(): Reason
    {
        if ($this->problems === []) {
            return Reason::Ok;
        }

        $best = $this->problems[0]->reason;
        foreach ($this->problems as $problem) {
            if ($problem->reason->validationPriority() < $best->validationPriority()) {
                $best = $problem->reason;
            }
        }

        return $best;
    }

    public function message(): string
    {
        return implode('; ', array_map(static fn (Problem $p): string => (string) $p, $this->problems));
    }
}
