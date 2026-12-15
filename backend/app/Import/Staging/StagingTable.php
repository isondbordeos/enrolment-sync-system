<?php

declare(strict_types=1);

namespace App\Import\Staging;

use App\Import\Action;
use App\Import\Reason;
use App\Import\RowResult;
use App\Import\Validation\ValidatedRow;
use Illuminate\Database\Connection;

/**
 * A temporary PostgreSQL table holding every row of the file being
 * imported, and the SQL that classifies them.
 *
 * WHY A DATABASE TABLE? Two of the brief's rules need to see the whole file
 * at once:
 *   - role_conflict_in_file marks EVERY row of a conflicting group,
 *     including the first one, which a single top-to-bottom pass has
 *     already passed by the time the conflict shows up;
 *   - each row must be compared with what's already stored.
 * Keeping 200,000 rows in PHP arrays would break the 128 MB memory limit.
 * PostgreSQL is built to sort, group and join millions of rows, using disk
 * when it has to. So PHP streams rows into this table in small batches, and
 * SQL does the classifying.
 *
 * "TEMPORARY" means the table belongs to this database connection only:
 * other connections (another import running at the same time) can't see
 * it, and PostgreSQL drops it when the connection closes at the latest.
 * A dry run rolls back the transaction that created it, which removes it
 * at once. A real import keeps it past COMMIT, so the results can be read
 * after the data is safely written, then drops it with drop().
 *
 * Classification happens in stages, each one an UPDATE that sets the
 * "action" column of the rows it decides on. Each stage only looks at rows
 * still undecided (action IS NULL), which gives the brief's order for free:
 *   1. validation failures: set as the rows are added (action "skip")
 *   2. role conflicts within the file (action "conflict")
 *   3. later duplicates of the same email + course + role ("skip")
 *   4. the remaining row of each email + course, compared with the
 *      database ("create", "update", "unchanged", or "skip" if stale)
 *
 * apply() then writes exactly what the classification decided: it reads
 * the action column, so a real import does precisely what its preview said.
 */
final class StagingTable
{
    /** The temporary table's name. Temporary tables can't clash between connections. */
    public const string TABLE = 'sync_staging';

    /**
     * Rows sent to the database per INSERT. Bigger batches mean fewer round
     * trips but more memory. 1,000 rows x 12 columns = 12,000 bound values,
     * well under PostgreSQL's limit of 65,535 per statement.
     */
    private const int BATCH_SIZE = 1000;

    /** Format used to send timestamps to PostgreSQL: ISO-8601 with microseconds and offset. */
    private const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.uP';

    /** Rows fetched per round trip when reading results back. */
    private const int FETCH_SIZE = 2000;

    /** @var list<array<string, mixed>> Rows waiting to be inserted. */
    private array $buffer = [];

    /**
     * @param  Connection  $db  The connection to use. Must already be inside
     *                          a transaction (see Importer).
     * @param  string  $timezone  Zone used to show times in messages, so
     *                            they read like the file's own values.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly string $timezone = 'Pacific/Auckland',
    ) {}

    /** Create the empty temporary table. */
    public function create(): void
    {
        // If an earlier import on this same connection left one behind
        // (possible in tests, where everything runs in one outer
        // transaction), start fresh.
        $this->db->statement('DROP TABLE IF EXISTS pg_temp.'.self::TABLE);

        // The typed columns are NULL for rows that failed validation.
        // raw keeps the original values for rejects.csv.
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
            -- Set in stage 4: true for the one row per email that decides the
            -- person\'s name (their newest row). apply() reads it, so names are
            -- written exactly as the preview reported.
            sets_name BOOLEAN NOT NULL DEFAULT false
        )');
    }

    /** Remove the table (after a real import has read its results). */
    public function drop(): void
    {
        $this->db->statement('DROP TABLE IF EXISTS pg_temp.'.self::TABLE);
    }

    /**
     * Queue one validated row. Rows are written in batches: call flush()
     * after the last one.
     *
     * Invalid rows are stored already decided (skip + their validation
     * reason), so the later stages, which only look at undecided rows, ignore
     * them. That's the brief's "a row that fails validation takes no part in
     * the checks below".
     */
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
            // JSON_THROW_ON_ERROR: fail loudly instead of silently storing false.
            'raw' => json_encode($row->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'action' => $row->isValid() ? null : Action::Skip->value,
            'reason' => $row->isValid() ? null : $row->reason()->value,
            'message' => $row->message(),
        ];

        if (count($this->buffer) >= self::BATCH_SIZE) {
            $this->flush();
        }
    }

    /** Write any queued rows. */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        // One multi-row INSERT: INSERT INTO ... VALUES (...), (...), ...
        $this->db->table(self::TABLE)->insert($this->buffer);
        $this->buffer = [];
    }

    /**
     * Run every classification stage. Afterwards every row has an action,
     * a reason and a message.
     *
     * @param  bool  $compareWithDatabase  False when the people/enrolments
     *                                     tables don't exist yet (a dry run
     *                                     before create-schema): the
     *                                     database is then treated as empty.
     */
    public function classify(bool $compareWithDatabase): void
    {
        $this->flush();
        $this->markRoleConflicts();
        $this->markDuplicates();
        $this->compareWithStoredData($compareWithDatabase);
    }

    /**
     * Stage 2: rows that share an email and course but name different
     * roles. The file contradicts itself, and we can't know which role is
     * right, so EVERY row of such a group is a conflict and none is applied.
     */
    private function markRoleConflicts(): void
    {
        // The subquery finds the conflicting groups: GROUP BY collapses rows
        // with the same email and course into one, and HAVING keeps the
        // groups with more than one distinct role. The UPDATE then marks
        // every undecided row of those groups.
        // format() builds the message; %s inserts a value as text.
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

    /**
     * Stage 3: later rows with the same email and course (and so, after
     * stage 2, the same role) as an earlier row. The brief: "The first
     * occurrence wins and the later row is skipped", as stale_source if its
     * source_updated_at is older than the first row's, otherwise as
     * duplicate_in_file.
     */
    private function markDuplicates(): void
    {
        // DISTINCT ON (email, course_code) ... ORDER BY email, course_code, line
        // is PostgreSQL's way to pick ONE row per group: the first by line,
        // i.e. the first occurrence in the file.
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

    /**
     * Stage 4: each remaining row is the only one for its email + course.
     * Compare it with the stored person and enrolment:
     *
     *   no stored enrolment                     -> create
     *   stored source_updated_at is newer       -> skip, stale_source
     *                                              ("never overwrite stored
     *                                              data with older data")
     *   any stored value differs                -> update (message lists the changes)
     *   everything equal                        -> unchanged
     *
     * NAMES belong to the person, not the enrolment, and one person can
     * have several rows (one per course). The row with the newest
     * source_updated_at for that email "owns" the name (owns_name, saved in
     * the sets_name column for apply()). Its
     * names are applied only if they're not older than the stored ones.
     */
    private function compareWithStoredData(bool $compareWithDatabase): void
    {
        // With no schema yet, stand-in subqueries that return no rows, with
        // the same column names and types, so the same SQL works either way.
        $people = $compareWithDatabase
            ? 'people'
            : '(SELECT NULL::bigint AS id, NULL::text AS email, NULL::text AS first_name, NULL::text AS last_name, NULL::timestamptz AS source_updated_at WHERE false)';
        $enrolments = $compareWithDatabase
            ? 'enrolments'
            : '(SELECT NULL::bigint AS person_id, NULL::text AS course_code, NULL::text AS role, NULL::text AS status, NULL::timestamptz AS starts_at, NULL::timestamptz AS ends_at, NULL::timestamptz AS source_updated_at WHERE false)';

        // "names_apply": this row owns the person's name and isn't older
        // than the stored name.
        $namesApply = 'w.owns_name AND (p.source_updated_at IS NULL OR w.source_updated_at >= p.source_updated_at)';

        // One "<field> old -> new" entry per changed value. concat_ws joins
        // the non-NULL entries with "; ". A CASE without ELSE gives NULL, so
        // unchanged fields simply drop out. IS DISTINCT FROM is "<>" that
        // also treats NULL properly.
        //
        // Enrolment and name changes are kept apart: for a NEW enrolment
        // every enrolment field "differs" from the missing stored row, which
        // isn't worth listing, but a name change on an existing person still is.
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

        // The inner query ("d") works out each remaining row's facts. The
        // outer UPDATE turns them into an action, reason and message.
        //   row_number() OVER (PARTITION BY email ORDER BY ...) numbers each
        //   person's rows, newest first. Number 1 owns the name.
        //   LEFT JOIN keeps the row even when no person/enrolment matches;
        //   the missing side's columns are then NULL.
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

    /**
     * Write the classified rows to the real tables: every "create" and
     * "update" row, and nothing else.
     *
     * Must run in the same transaction as classify(), while holding the
     * import lock (see Importer::apply), so the database can't change
     * between deciding and writing.
     *
     * Both statements are "upserts": INSERT ... ON CONFLICT DO UPDATE inserts
     * a new row, or updates the existing one if the unique key is already
     * taken. Their WHERE clauses are a second safety net for "never
     * overwrite stored data with older data": even if a stored row were
     * somehow newer than the classification saw, it wouldn't be overwritten.
     *
     * Running the same file twice changes nothing the second time: every
     * row is then "unchanged" (or skipped), so it isn't selected here, and
     * no updated_at timestamp moves.
     */
    public function apply(): void
    {
        $writes = "('".Action::Create->value."', '".Action::Update->value."')";

        // 1. People. For each email, only the row that owns the name
        //    (sets_name) is used. That's exactly one row per email, which
        //    matters: one upsert statement may not touch the same row twice.
        //    A new person is inserted; an existing person's names change
        //    only if they differ AND the row isn't older than the stored names.
        //    EXCLUDED means "the row we tried to insert".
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

        // 2. Enrolments. Stage 3 left exactly one row per email + course, so
        //    again no row is touched twice. The JOIN looks up each row's
        //    person id. Every person exists by now (created in step 1 or
        //    already stored).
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
    }

    /**
     * Read every row's result in line order, calling $onRow for each.
     *
     * A server-side CURSOR makes PostgreSQL hand the rows over in chunks of
     * FETCH_SIZE. A plain SELECT would make PHP's database driver load all
     * 200,000 results into memory at once. (DECLARE CURSOR only works inside
     * a transaction, which the Importer always has open.)
     *
     * @param  callable(RowResult): void  $onRow
     */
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
                    // raw comes back as JSON text; "true" decodes to an array.
                    raw: json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR),
                ));
            }
        } while (count($rows) === self::FETCH_SIZE);

        $this->db->statement('CLOSE sync_results');
    }

    /**
     * How many rows got each action.
     *
     * @return array<string, int> Action value => count (only actions that occur).
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->db->select('SELECT action, count(*) AS n FROM '.self::TABLE.' GROUP BY action') as $row) {
            $counts[$row->action] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * SQL that shows a TIMESTAMPTZ column as local time in the file's own
     * format (2026-03-11T09:00:00), for messages. "AT TIME ZONE" converts a
     * moment to the wall-clock reading in that zone.
     *
     * The zone comes from our own configuration, never from user input, so
     * putting it into the SQL text is safe. It's still escaped as a literal.
     */
    private function local(string $column): string
    {
        $zone = str_replace("'", "''", $this->timezone);

        return "to_char({$column} AT TIME ZONE '{$zone}', 'YYYY-MM-DD\"T\"HH24:MI:SS')";
    }
}
