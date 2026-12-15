<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Totals for one import run: how many rows got each action.
 * Shown at the end of the text output and in the web UI.
 */
final readonly class ImportReport
{
    /**
     * @param  bool  $dryRun  True if nothing was written (a preview).
     * @param  array<string, int>  $counts  Action value => number of rows,
     *                                      with every action present (0 if none).
     * @param  list<string>  $columns  The file's header columns, in file order.
     */
    public function __construct(
        public bool $dryRun,
        public array $counts,
        public array $columns = [],
    ) {}

    /**
     * Build a report from database counts, filling in 0 for actions that
     * didn't occur, so callers never have to check whether a key exists.
     *
     * @param  array<string, int>  $found  Action value => count, only for actions that occurred.
     * @param  list<string>  $columns  The file's header columns.
     */
    public static function fromCounts(bool $dryRun, array $found, array $columns = []): self
    {
        $counts = [];
        foreach (Action::cases() as $action) {
            $counts[$action->value] = $found[$action->value] ?? 0;
        }

        return new self($dryRun, $counts, $columns);
    }

    /** Total number of data rows classified. */
    public function total(): int
    {
        return array_sum($this->counts);
    }

    /** Rows of one action, e.g. $report->count(Action::Create). */
    public function count(Action $action): int
    {
        return $this->counts[$action->value];
    }
}
