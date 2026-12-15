<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Why a row was classified the way it was. The values are the exact reason
 * codes the brief requires in `--format=json` output.
 *
 * An "enum" (PHP 8.1+) is a type with a fixed list of possible values. A
 * function that takes a Reason can only ever receive one of these cases,
 * never a misspelt string like "invalid_emial".
 *
 * ": string" makes it a "backed" enum: each case has a string value
 * (Reason::InvalidEmail->value === 'invalid_email'), and
 * Reason::from('invalid_email') turns a string back into the case.
 */
enum Reason: string
{
    /** The row is valid and will be written. */
    case Ok = 'ok';

    // --- Validation failures (action "skip"). Checked first, row by row. ---

    /** The email address is not a valid address. */
    case InvalidEmail = 'invalid_email';

    /**
     * A required value is empty or unusable. Also used for a role or status
     * outside the allowed list, because the brief has no separate code for
     * that (see DECISIONS.md).
     */
    case MissingField = 'missing_field';

    /** A date can't be parsed, doesn't exist, or falls in a daylight-saving gap. */
    case BadDate = 'bad_date';

    /** ends_at is earlier than starts_at. */
    case EndsBeforeStart = 'ends_before_start';

    // --- Checks across rows of the same file (step 4). ---

    /** Same email and course as another row, but a different role (action "conflict"). */
    case RoleConflictInFile = 'role_conflict_in_file';

    /** A later duplicate row with an older source_updated_at (action "skip"). */
    case StaleSource = 'stale_source';

    /** A later row with the same email, course and role (action "skip"). */
    case DuplicateInFile = 'duplicate_in_file';

    /**
     * Did the row fail validation on its own (bad email, missing value, bad
     * date, ends before start)? Those rows, plus conflicts, are the ones a
     * user has to fix, so they're what rejects.csv contains.
     */
    public function isValidationFailure(): bool
    {
        return $this->validationPriority() < 99;
    }

    /**
     * Which validation failure to report when a row has several problems.
     * Lower number = reported first. The row's other problems still appear
     * in its messages; this only picks the single reason code.
     *
     * Order: a missing value makes other checks meaningless, so it comes
     * first, then the identity (email), then the dates, and the date
     * comparison last because it needs both dates to be valid.
     */
    public function validationPriority(): int
    {
        // "match" is like switch, but it's an expression that returns a
        // value, compares strictly, and throws if no arm matches.
        return match ($this) {
            self::MissingField => 1,
            self::InvalidEmail => 2,
            self::BadDate => 3,
            self::EndsBeforeStart => 4,
            // Non-validation reasons are never compared, so they sort last.
            default => 99,
        };
    }
}
