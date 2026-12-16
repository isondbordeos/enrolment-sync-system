<?php

declare(strict_types=1);

namespace App\Import;

final readonly class Deletion
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public string $status,
        public bool $deleted,
        public bool $removesPerson,
        public string $message,
    ) {}

    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'course_code' => $this->courseCode,
            'role' => $this->role,
            'status' => $this->status,
            'deleted' => $this->deleted,
            'removes_person' => $this->removesPerson,
            'message' => $this->message,
        ];
    }
}
