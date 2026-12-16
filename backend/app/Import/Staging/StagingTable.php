<?php

declare(strict_types=1);

namespace App\Import\Staging;

use App\Import\Action;
use App\Import\Deletion;
use App\Import\Reason;
use App\Import\RowResult;
use App\Import\Validation\Normaliser;
use App\Import\Validation\ValidatedRow;
use Illuminate\Database\Connection;

final class StagingTable
{
    public const string TABLE = 'sync_staging';

    public const string DELETIONS = 'sync_deletions';

    private const int BATCH_SIZE = 1000;

    private const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.uP';

    private const int FETCH_SIZE = 2000;

    private array $buffer = [];

    public function __construct(
        private readonly Connection $db,
        private readonly string $timezone = 'Pacific/Auckland',
        private readonly Normaliser $normaliser = new Normaliser,
    ) {}

    public function create(): void
    {
        $this->drop();

        $this->db->statement('CREATE TEMPORARY TABLE '.self::TABLE.' (
            line INTEGER PRIMARY KEY,
            email TEXT,
            first_name TEXT,
            last_name TEXT,
            course_code TEXT,
            role TEXT,
            status TEXT,
            starts_at TIMESTAMPTZ,
            ends_at TIMESTAMPTZ,
            source_updated_at TIMESTAMPTZ,
            raw JSONB NOT NULL,
            action TEXT,
            reason TEXT,
            message TEXT NOT NULL DEFAULT \'\',
            sets_name BOOLEAN NOT NULL DEFAULT false,
            ref_email TEXT,
            ref_course TEXT
        )');

        $this->db->statement('CREATE TEMPORARY TABLE '.self::DELETIONS.' (
            enrolment_id BIGINT PRIMARY KEY,
            person_id BIGINT NOT NULL,
            email TEXT NOT NULL,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            course_code TEXT NOT NULL,
            role TEXT NOT NULL,
            status TEXT NOT NULL,
            source_updated_at TIMESTAMPTZ NOT NULL,
            deleted BOOLEAN NOT NULL,
            removes_person BOOLEAN NOT NULL DEFAULT false,
            message TEXT NOT NULL
        )');
    }

    public function drop(): void
    {
        $this->db->statement('DROP TABLE IF EXISTS pg_temp.'.self::TABLE.', pg_temp.'.self::DELETIONS);
    }

    public function add(ValidatedRow $row): void
    {
        $record = $row->record;

        $this->buffer[] = [
            'line' => $row->line,
            'email' => $record?->email,
            'first_name' => $record?->firstName,
            'last_name' => $record?->lastName,
            'course_code' => $record?->courseCode,
            'role' => $record?->role->value,
            'status' => $record?->status->value,
            'starts_at' => $record?->startsAt->format(self::TIMESTAMP_FORMAT),
            'ends_at' => $record?->endsAt->format(self::TIMESTAMP_FORMAT),
            'source_updated_at' => $record?->sourceUpdatedAt->format(self::TIMESTAMP_FORMAT),
            'raw' => json_encode($row->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'action' => $row->isValid() ? null : Action::Skip->value,
            'reason' => $row->isValid() ? null : $row->reason()->value,
            'message' => $row->message(),
            'ref_email' => $record?->email ?? $this->mentioned($row->raw['email'] ?? '', $this->normaliser->email(...)),
            'ref_course' => $record?->courseCode ?? $this->mentioned($row->raw['course_code'] ?? '', $this->normaliser->courseCode(...)),
        ];

        if (count($this->buffer) >= self::BATCH_SIZE) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $this->db->table(self::TABLE)->insert($this->buffer);
        $this->buffer = [];
    }

    public function classify(bool $compareWithDatabase): void
    {
        $this->flush();
        $this->markRoleConflicts();
        $this->markDuplicates();
        $this->compareWithStoredData($compareWithDatabase);
        if ($compareWithDatabase) {
            $this->markDeletions();
        }
    }

    private function mentioned(string $raw, callable $normalise): ?string
    {
        $value = $normalise($raw);

        return $value === '' ? null : $value;
    }

    private function markRoleConflicts(): void
    {
        $this->db->statement('
            UPDATE '.self::TABLE.' AS r
            SET action = ?, reason = ?,
                message = format(
                    \'same email and course on lines %s with different roles (%s)\',
                    g.lines, g.roles
                )
            FROM (
                SELECT email, course_code,
                       string_agg(line::text, \', \' ORDER BY line) AS lines,
                       string_agg(DISTINCT role, \', \' ORDER BY role) AS roles
                FROM '.self::TABLE.'
                WHERE action IS NULL
                GROUP BY email, course_code
                HAVING count(DISTINCT role) > 1
            ) AS g
            WHERE r.action IS NULL
              AND r.email = g.email
              AND r.course_code = g.course_code
        ', [Action::Conflict->value, Reason::RoleConflictInFile->value]);
    }

    private function markDuplicates(): void
    {
        $this->db->statement('
            UPDATE '.self::TABLE.' AS r
            SET action = ?,
                reason = CASE WHEN r.source_updated_at < f.source_updated_at THEN ? ELSE ? END,
                message = CASE
                    WHEN r.source_updated_at < f.source_updated_at THEN format(
                        \'older than line %s (source_updated_at %s is before %s)\',
                        f.line, '.$this->local('r.source_updated_at').', '.$this->local('f.source_updated_at').'
                    )
                    ELSE format(\'same email, course and role as line %s\', f.line)
                END
            FROM (
                SELECT DISTINCT ON (email, course_code) line, email, course_code, source_updated_at
                FROM '.self::TABLE.'
                WHERE action IS NULL
                ORDER BY email, course_code, line
            ) AS f
            WHERE r.action IS NULL
              AND r.email = f.email
              AND r.course_code = f.course_code
              AND r.line <> f.line
        ', [Action::Skip->value, Reason::StaleSource->value, Reason::DuplicateInFile->value]);
    }

    private function compareWithStoredData(bool $compareWithDatabase): void
    {
        $people = $compareWithDatabase
            ? 'people'
            : '(SELECT NULL::bigint AS id, NULL::text AS email, NULL::text AS first_name, NULL::text AS last_name, NULL::timestamptz AS source_updated_at WHERE false)';
        $enrolments = $compareWithDatabase
            ? 'enrolments'
            : '(SELECT NULL::bigint AS person_id, NULL::text AS course_code, NULL::text AS role, NULL::text AS status, NULL::timestamptz AS starts_at, NULL::timestamptz AS ends_at, NULL::timestamptz AS source_updated_at WHERE false)';

        $namesApply = 'w.owns_name AND (p.source_updated_at IS NULL OR w.source_updated_at >= p.source_updated_at)';

        $enrolmentChanges = "concat_ws('; ',
            CASE WHEN e.role IS DISTINCT FROM w.role THEN format('role %s -> %s', e.role, w.role) END,
            CASE WHEN e.status IS DISTINCT FROM w.status THEN format('status %s -> %s', e.status, w.status) END,
            CASE WHEN e.starts_at IS DISTINCT FROM w.starts_at THEN format('starts_at %s -> %s', {$this->local('e.starts_at')}, {$this->local('w.starts_at')}) END,
            CASE WHEN e.ends_at IS DISTINCT FROM w.ends_at THEN format('ends_at %s -> %s', {$this->local('e.ends_at')}, {$this->local('w.ends_at')}) END,
            CASE WHEN e.source_updated_at IS DISTINCT FROM w.source_updated_at THEN format('source_updated_at %s -> %s', {$this->local('e.source_updated_at')}, {$this->local('w.source_updated_at')}) END
        )";
        $nameChanges = "concat_ws('; ',
            CASE WHEN p.id IS NOT NULL AND {$namesApply} AND p.first_name IS DISTINCT FROM w.first_name THEN format('first_name %s -> %s', p.first_name, w.first_name) END,
            CASE WHEN p.id IS NOT NULL AND {$namesApply} AND p.last_name IS DISTINCT FROM w.last_name THEN format('last_name %s -> %s', p.last_name, w.last_name) END
        )";

        $this->db->statement('
            UPDATE '.self::TABLE." AS r
            SET sets_name = d.owns_name,
                action = CASE
                    WHEN d.enrolment_exists IS FALSE THEN ?
                    WHEN d.stored_is_newer THEN ?
                    WHEN d.enrolment_changes <> '' OR d.name_changes <> '' THEN ?
                    ELSE ?
                END,
                reason = CASE WHEN d.enrolment_exists AND d.stored_is_newer THEN ? ELSE ? END,
                message = CASE
                    WHEN d.enrolment_exists IS FALSE THEN
                        concat_ws('; ', CASE WHEN d.person_exists THEN 'new enrolment' ELSE 'new person and enrolment' END, NULLIF(d.name_changes, ''))
                    WHEN d.stored_is_newer THEN
                        format('the database has a newer version (source_updated_at %s, file has %s)', d.stored_at, d.file_at)
                    ELSE concat_ws('; ', NULLIF(d.enrolment_changes, ''), NULLIF(d.name_changes, ''))
                END
            FROM (
                SELECT
                    w.line,
                    w.owns_name,
                    p.id IS NOT NULL AS person_exists,
                    e.person_id IS NOT NULL AS enrolment_exists,
                    COALESCE(w.source_updated_at < e.source_updated_at, false) AS stored_is_newer,
                    {$this->local('e.source_updated_at')} AS stored_at,
                    {$this->local('w.source_updated_at')} AS file_at,
                    {$enrolmentChanges} AS enrolment_changes,
                    {$nameChanges} AS name_changes
                FROM (
                    SELECT s.*,
                           row_number() OVER (PARTITION BY s.email ORDER BY s.source_updated_at DESC, s.line) = 1 AS owns_name
                    FROM ".self::TABLE." AS s
                    WHERE s.action IS NULL
                ) AS w
                LEFT JOIN {$people} AS p ON p.email = w.email
                LEFT JOIN {$enrolments} AS e ON e.person_id = p.id AND e.course_code = w.course_code
            ) AS d
            WHERE r.line = d.line
        ", [
            Action::Create->value,
            Action::Skip->value,
            Action::Update->value,
            Action::Unchanged->value,
            Reason::StaleSource->value,
            Reason::Ok->value,
        ]);
    }

    private function markDeletions(): void
    {
        $this->db->statement('
            INSERT INTO '.self::DELETIONS.' (enrolment_id, person_id, email, first_name, last_name,
                course_code, role, status, source_updated_at, deleted, message)
            SELECT e.id, e.person_id, p.email, p.first_name, p.last_name,
                   e.course_code, e.role, e.status, e.source_updated_at,
                   e.source_updated_at <= f.newest,
                   CASE WHEN e.source_updated_at <= f.newest THEN \'not in the file\'
                        ELSE format(\'kept: not in the file, but the stored version (source_updated_at %s) is newer than anything in the file (newest %s)\',
                                    '.$this->local('e.source_updated_at').', '.$this->local('f.newest').')
                   END
            FROM enrolments AS e
            JOIN people AS p ON p.id = e.person_id
            CROSS JOIN (
                SELECT max(source_updated_at) AS newest,
                       count(*) FILTER (WHERE email IS NOT NULL) AS valid_rows
                FROM '.self::TABLE.'
            ) AS f
            WHERE f.valid_rows > 0
              AND NOT EXISTS (
                  SELECT 1 FROM '.self::TABLE.' AS s
                  WHERE s.ref_email = p.email AND s.ref_course = e.course_code
              )
        ');

        $this->db->statement('
            UPDATE '.self::DELETIONS.' AS d
            SET removes_person = true,
                message = d.message || \'; the person has no enrolments left and is removed\'
            WHERE d.deleted
              AND NOT EXISTS (
                  SELECT 1 FROM enrolments AS e
                  WHERE e.person_id = d.person_id
                    AND e.id NOT IN (SELECT enrolment_id FROM '.self::DELETIONS.' WHERE deleted)
              )
              AND NOT EXISTS (SELECT 1 FROM '.self::TABLE.' AS s WHERE s.ref_email = d.email)
        ');
    }

    public function apply(): void
    {
        $writes = "('".Action::Create->value."', '".Action::Update->value."')";

        $this->db->statement('
            INSERT INTO people (email, first_name, last_name, source_updated_at)
            SELECT email, first_name, last_name, source_updated_at
            FROM '.self::TABLE.'
            WHERE sets_name AND action IN '.$writes.'
            ON CONFLICT (email) DO UPDATE
            SET first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = now()
            WHERE people.source_updated_at <= EXCLUDED.source_updated_at
              AND (people.first_name, people.last_name) IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name)
        ');

        $this->db->statement('
            INSERT INTO enrolments (person_id, course_code, role, status, starts_at, ends_at, source_updated_at)
            SELECT p.id, s.course_code, s.role, s.status, s.starts_at, s.ends_at, s.source_updated_at
            FROM '.self::TABLE.' AS s
            JOIN people AS p ON p.email = s.email
            WHERE s.action IN '.$writes.'
            ON CONFLICT (person_id, course_code) DO UPDATE
            SET role = EXCLUDED.role,
                status = EXCLUDED.status,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = now()
            WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
        ');

        $this->db->statement('
            DELETE FROM enrolments AS e
            USING '.self::DELETIONS.' AS d
            WHERE e.id = d.enrolment_id AND d.deleted
              AND e.source_updated_at = d.source_updated_at
        ');

        $this->db->statement('
            DELETE FROM people AS p
            WHERE p.id IN (SELECT person_id FROM '.self::DELETIONS.' WHERE removes_person)
              AND NOT EXISTS (SELECT 1 FROM enrolments AS e WHERE e.person_id = p.id)
        ');
    }

    public function eachResult(callable $onRow): void
    {
        $this->db->statement('DECLARE sync_results NO SCROLL CURSOR FOR
            SELECT line, action, reason, message, raw FROM '.self::TABLE.' ORDER BY line');

        do {
            $rows = $this->db->select('FETCH FORWARD '.self::FETCH_SIZE.' FROM sync_results');
            foreach ($rows as $row) {
                $onRow(new RowResult(
                    line: (int) $row->line,
                    action: Action::from($row->action),
                    reason: Reason::from($row->reason),
                    message: $row->message,
                    raw: json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR),
                ));
            }
        } while (count($rows) === self::FETCH_SIZE);

        $this->db->statement('CLOSE sync_results');
    }

    public function eachDeletion(callable $onDeletion): void
    {
        $this->db->statement('DECLARE sync_deletions_cursor NO SCROLL CURSOR FOR
            SELECT * FROM '.self::DELETIONS.' ORDER BY email, course_code');

        do {
            $rows = $this->db->select('FETCH FORWARD '.self::FETCH_SIZE.' FROM sync_deletions_cursor');
            foreach ($rows as $row) {
                $onDeletion(new Deletion(
                    email: $row->email,
                    firstName: $row->first_name,
                    lastName: $row->last_name,
                    courseCode: $row->course_code,
                    role: $row->role,
                    status: $row->status,
                    deleted: (bool) $row->deleted,
                    removesPerson: (bool) $row->removes_person,
                    message: $row->message,
                ));
            }
        } while (count($rows) === self::FETCH_SIZE);

        $this->db->statement('CLOSE sync_deletions_cursor');
    }

    public function deletionCounts(): array
    {
        $row = $this->db->selectOne('
            SELECT count(*) FILTER (WHERE deleted) AS delete,
                   count(*) FILTER (WHERE NOT deleted) AS kept,
                   count(DISTINCT person_id) FILTER (WHERE removes_person) AS people
            FROM '.self::DELETIONS);

        return ['delete' => (int) $row->delete, 'kept' => (int) $row->kept, 'people' => (int) $row->people];
    }

    public function counts(): array
    {
        $counts = [];
        foreach ($this->db->select('SELECT action, count(*) AS n FROM '.self::TABLE.' GROUP BY action') as $row) {
            $counts[$row->action] = (int) $row->n;
        }

        return $counts;
    }

    private function local(string $column): string
    {
        $zone = str_replace("'", "''", $this->timezone);

        return "to_char({$column} AT TIME ZONE '{$zone}', 'YYYY-MM-DD\"T\"HH24:MI:SS')";
    }
}
