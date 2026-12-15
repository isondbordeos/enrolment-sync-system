<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Role;
use App\Import\Status;
use DateTimeImmutable;

/**
 * A fully validated and normalised CSV row: exactly what will be compared
 * with, and written to, the database.
 *
 * If you hold an EnrolmentRecord, its data is valid: the email is
 * normalised, the names are tidied, the role and status are real enum
 * cases, and every timestamp is in UTC. Later code never re-checks any of this.
 */
final readonly class EnrolmentRecord
{
    /**
     * @param  string  $email  Normalised: trimmed and lowercase.
     * @param  string  $firstName  Normalised display name.
     * @param  string  $lastName  Normalised display name.
     * @param  string  $courseCode  Trimmed and uppercase, e.g. "CS101".
     * @param  DateTimeImmutable  $startsAt  In UTC.
     * @param  DateTimeImmutable  $endsAt  In UTC, never before $startsAt.
     * @param  DateTimeImmutable  $sourceUpdatedAt  In UTC.
     */
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public Role $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public Status $status,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {}
}
