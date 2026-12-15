<?php

declare(strict_types=1);

namespace App\Import;

/**
 * The classification of one CSV row: the line it came from, what the
 * import does with it, why, and a human-readable explanation.
 *
 * The CLI's JSON output uses only line, action and reason (the exact shape
 * the brief specifies). The text output and the web UI also show the message.
 */
final readonly class RowResult
{
    /**
     * @param  int  $line  1-based data row number (header not counted).
     * @param  string  $message  e.g. "changes: status active -> suspended",
     *                           or "" when there's nothing more to say.
     * @param  array<string, string>  $raw  The row's original values, column
     *                                      => value. Used by the web UI and
     *                                      rejects.csv. Defaults to empty so
     *                                      callers that don't need it can
     *                                      leave it out.
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public string $message,
        public array $raw = [],
    ) {}

    /**
     * The row as the brief's JSON object. The key order is fixed:
     * line, action, reason.
     *
     * @return array{line: int, action: string, reason: string}
     */
    public function toJsonArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}
