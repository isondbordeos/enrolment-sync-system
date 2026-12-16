<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Role;
use App\Import\Status;
use DateTimeImmutable;

final readonly class EnrolmentRecord
{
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
