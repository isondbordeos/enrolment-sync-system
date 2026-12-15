<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Reason;

/**
 * One thing wrong with one row, e.g. "starts_at: 2026-02-30T09:00:00 is not
 * a real date". A row can have several problems, and all of them are shown
 * to the user, so one file fix can address them all.
 *
 * "final readonly class": every property is read-only (set once in the
 * constructor, never changed) and nobody can subclass it. Such
 * "value objects" are safe to pass around because no code can alter them
 * behind your back.
 */
final readonly class Problem
{
    /**
     * "Constructor property promotion": declaring the properties in the
     * constructor's parameter list both declares and assigns them.
     *
     * @param  Reason  $reason  The reason code this problem maps to.
     * @param  string  $field  The CSV column it concerns, e.g. "email".
     * @param  string  $message  A human-readable explanation.
     */
    public function __construct(
        public Reason $reason,
        public string $field,
        public string $message,
    ) {}

    /** "email: 'x@' is not a valid email address" */
    public function __toString(): string
    {
        return "{$this->field}: {$this->message}";
    }
}
