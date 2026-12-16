<?php

declare(strict_types=1);

namespace App\Import;

enum Reason: string
{
    case Ok = 'ok';

    case InvalidEmail = 'invalid_email';

    case MissingField = 'missing_field';

    case BadDate = 'bad_date';

    case EndsBeforeStart = 'ends_before_start';

    case RoleConflictInFile = 'role_conflict_in_file';

    case StaleSource = 'stale_source';

    case DuplicateInFile = 'duplicate_in_file';

    public function isValidationFailure(): bool
    {
        return $this->validationPriority() < 99;
    }

    public function validationPriority(): int
    {
        return match ($this) {
            self::MissingField => 1,
            self::InvalidEmail => 2,
            self::BadDate => 3,
            self::EndsBeforeStart => 4,
            default => 99,
        };
    }
}
