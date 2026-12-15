<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A stored enrolment that the file no longer contains.
 *
 * The file is the source of truth, so applying it deletes such
 * enrolments, unless the stored one is newer than anything in the file
 * (then it's kept: see StagingTable::markDeletions for all the rules).
 * Previews list these too, so nothing is deleted without being shown first.
 */
final readonly class Deletion
{
    /**
     * @param  bool  $deleted  True: deleted (or, in a preview, will be).
     *                         False: kept, and $message says why.
     * @param  bool  $removesPerson  True if the person has no enrolments
     *                               left afterwards and is removed too.
     * @param  string  $message  e.g. "not in the file".
     */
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

    /** @return array<string, string|bool> */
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
