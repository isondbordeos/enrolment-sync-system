<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Reason;

/**
 * The result of validating one CSV row: either a valid record, or the list
 * of problems that make the row invalid. Never both.
 *
 * It keeps the original values too, so rejects.csv can give the user back
 * the row exactly as they sent it, with the problems alongside.
 */
final readonly class ValidatedRow
{
    /**
     * Private constructor: create one only through valid() or invalid()
     * below. These "named constructors" make it impossible to build a row
     * that is both valid and has problems.
     *
     * @param  int  $line  1-based data row number (the header is not counted).
     * @param  array<string, string>  $raw  The original values, keyed by column name.
     * @param  EnrolmentRecord|null  $record  Set when the row is valid.
     * @param  list<Problem>  $problems  Set when the row is invalid (at least one).
     */
    private function __construct(
        public int $line,
        public array $raw,
        public ?EnrolmentRecord $record,
        public array $problems,
    ) {}

    /** @param  array<string, string>  $raw */
    public static function valid(int $line, array $raw, EnrolmentRecord $record): self
    {
        return new self($line, $raw, $record, []);
    }

    /**
     * @param  array<string, string>  $raw
     * @param  non-empty-list<Problem>  $problems
     */
    public static function invalid(int $line, array $raw, array $problems): self
    {
        return new self($line, $raw, null, $problems);
    }

    /** True when the row passed validation (so $record is set). */
    public function isValid(): bool
    {
        return $this->record !== null;
    }

    /**
     * The single reason code for this row's validation result: Ok if
     * valid, otherwise the highest-priority problem (see
     * Reason::validationPriority).
     */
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

    /** All problems as one line: "email: ...; starts_at: ..." (for text output and rejects.csv). */
    public function message(): string
    {
        return implode('; ', array_map(static fn (Problem $p): string => (string) $p, $this->problems));
    }
}
