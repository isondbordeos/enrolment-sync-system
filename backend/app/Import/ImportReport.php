<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ImportReport
{
    public function __construct(
        public bool $dryRun,
        public array $counts,
        public array $columns = [],
        public array $deletions = ['delete' => 0, 'kept' => 0, 'people' => 0],
    ) {}

    public static function fromCounts(bool $dryRun, array $found, array $columns = [], array $deletions = ['delete' => 0, 'kept' => 0, 'people' => 0]): self
    {
        $counts = [];
        foreach (Action::cases() as $action) {
            $counts[$action->value] = $found[$action->value] ?? 0;
        }

        return new self($dryRun, $counts, $columns, $deletions);
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    public function deletes(): int
    {
        return $this->deletions['delete'];
    }

    public function count(Action $action): int
    {
        return $this->counts[$action->value];
    }
}
