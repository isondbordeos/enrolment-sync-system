<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\Action;
use App\Import\Importer;
use App\Import\Reason;
use App\Import\RowResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

/**
 * Tests the dry-run classification ("diff preview") of the import core.
 *
 * Each test writes a small CSV, optionally puts some data in the database
 * first, runs Importer::preview() and checks the action + reason given to
 * every line. These are feature tests: they use the real PostgreSQL test
 * database, because the classification is done in SQL.
 *
 * Reminder of the CSV time zone: the files use Pacific/Auckland local time.
 * In March that's UTC+13, so "2026-03-11T09:00:00" in a file equals
 * '2026-03-11 09:00:00+13' when inserted into the database directly.
 */
final class PreviewTest extends TestCase
{
    // RefreshDatabase: each test runs in a transaction that is rolled back
    // afterwards. TempFiles: the tempFile() helper (see tests/Unit/Import).
    use RefreshDatabase;
    use TempFiles;

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    // --- The sample file ---------------------------------------------------------

    #[Test]
    public function the_sample_file_on_an_empty_database(): void
    {
        $results = $this->previewFile(base_path('sample/enrolments_sample.csv'));

        // Expected, worked out by reading the sample by hand:
        //   5      invalid email (two @ signs)
        //   10     empty last_name
        //   15, 16 user15@example.com and USER15@EXAMPLE.COM: the same person
        //          (once normalised), same course ENG120, roles assistant and
        //          teacher -> both rows are conflicts
        //   others new rows -> create
        $expected = [];
        foreach (range(1, 36) as $line) {
            $expected[$line] = ['create', 'ok'];
        }
        $expected[5] = ['skip', 'invalid_email'];
        $expected[10] = ['skip', 'missing_field'];
        $expected[15] = ['conflict', 'role_conflict_in_file'];
        $expected[16] = ['conflict', 'role_conflict_in_file'];

        $this->assertSame($expected, $this->actionsAndReasons($results));
    }

    // --- Checks across rows of the same file ----------------------------------

    #[Test]
    public function a_later_identical_key_is_a_duplicate_and_the_first_row_wins(): void
    {
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]);

        $this->assertSame([1 => ['create', 'ok'], 2 => ['skip', 'duplicate_in_file']], $this->actionsAndReasons($results));
        $this->assertSame('same email, course and role as line 1', $results[2]->message);
    }

    #[Test]
    public function a_later_row_with_an_older_source_timestamp_is_stale(): void
    {
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-01-01T08:00:00',
        ]);

        $this->assertSame([1 => ['create', 'ok'], 2 => ['skip', 'stale_source']], $this->actionsAndReasons($results));
        $this->assertStringContainsString('older than line 1', $results[2]->message);
    }

    #[Test]
    public function a_later_row_with_a_newer_source_timestamp_is_still_a_duplicate(): void
    {
        // The brief: "The first occurrence wins and the later row is
        // skipped." A newer later row is not stale_source (that's only for
        // OLDER), so it's duplicate_in_file. See DECISIONS.md.
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-20T08:00:00',
        ]);

        $this->assertSame([1 => ['create', 'ok'], 2 => ['skip', 'duplicate_in_file']], $this->actionsAndReasons($results));
    }

    #[Test]
    public function every_row_of_a_role_conflict_is_a_conflict(): void
    {
        // Three rows for one email + course: two say student, one says
        // teacher. All three are conflicts. Even the two that agree can't be
        // trusted while the file contradicts itself.
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'b@example.com,Bob,Ray,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'A@Example.com,Ann,Lee,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]);

        $this->assertSame([
            1 => ['conflict', 'role_conflict_in_file'],
            2 => ['create', 'ok'],
            3 => ['conflict', 'role_conflict_in_file'],
            4 => ['conflict', 'role_conflict_in_file'],
        ], $this->actionsAndReasons($results));
        $this->assertSame('same email and course on lines 1, 3, 4 with different roles (student, teacher)', $results[1]->message);
    }

    #[Test]
    public function the_same_person_in_different_courses_is_not_a_conflict(): void
    {
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,MATH200,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]);

        $this->assertSame([1 => ['create', 'ok'], 2 => ['create', 'ok']], $this->actionsAndReasons($results));
    }

    #[Test]
    public function an_invalid_row_takes_no_part_in_the_cross_row_checks(): void
    {
        // Row 2 would conflict with row 1 (different role), but its date is
        // invalid, so it's skipped as bad_date and row 1 is created normally.
        $results = $this->preview([
            'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'a@example.com,Ann,Lee,CS101,teacher,not-a-date,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]);

        $this->assertSame([1 => ['create', 'ok'], 2 => ['skip', 'bad_date']], $this->actionsAndReasons($results));
    }

    // --- Comparison with what's already stored ---------------------------------------

    #[Test]
    public function a_row_identical_to_the_stored_data_is_unchanged(): void
    {
        $this->storeAnnInCs101();

        $results = $this->preview([self::annRow()]);

        $this->assertSame([1 => ['unchanged', 'ok']], $this->actionsAndReasons($results));
    }

    #[Test]
    public function a_changed_row_is_an_update_and_the_message_lists_the_changes(): void
    {
        $this->storeAnnInCs101();

        // Status changed, and the row is newer.
        $results = $this->preview([self::annRow(status: 'suspended', updatedAt: '2026-02-20T08:00:00')]);

        $this->assertSame([1 => ['update', 'ok']], $this->actionsAndReasons($results));
        $this->assertSame(
            'status active -> suspended; source_updated_at 2026-02-11T08:00:00 -> 2026-02-20T08:00:00',
            $results[1]->message,
        );
    }

    #[Test]
    public function a_row_older_than_the_stored_data_is_skipped_as_stale(): void
    {
        $this->storeAnnInCs101();

        // Different status, but older: "never overwrite stored data with older data".
        $results = $this->preview([self::annRow(status: 'suspended', updatedAt: '2026-01-01T08:00:00')]);

        $this->assertSame([1 => ['skip', 'stale_source']], $this->actionsAndReasons($results));
        $this->assertSame(
            'the database has a newer version (source_updated_at 2026-02-11T08:00:00, file has 2026-01-01T08:00:00)',
            $results[1]->message,
        );
    }

    #[Test]
    public function a_new_course_for_a_known_person_is_a_create(): void
    {
        $this->storeAnnInCs101();

        $results = $this->preview([str_replace('CS101', 'MATH200', self::annRow())]);

        $this->assertSame([1 => ['create', 'ok']], $this->actionsAndReasons($results));
        $this->assertSame('new enrolment', $results[1]->message);
    }

    #[Test]
    public function a_newer_name_is_an_update(): void
    {
        $this->storeAnnInCs101();

        $results = $this->preview([self::annRow(lastName: 'Smith', updatedAt: '2026-02-20T08:00:00')]);

        $this->assertSame([1 => ['update', 'ok']], $this->actionsAndReasons($results));
        $this->assertStringContainsString('last_name Lee -> Smith', $results[1]->message);
    }

    #[Test]
    public function the_newest_row_for_a_person_decides_their_name(): void
    {
        $this->storeAnnInCs101();

        // Two rows for Ann, in two courses, with different last names. The
        // newer row (line 2) owns the name, so only its name counts.
        // Line 1's enrolment is unchanged apart from its stale-looking name.
        $results = $this->preview([
            self::annRow(lastName: 'Old'),
            str_replace('CS101', 'MATH200', self::annRow(lastName: 'Smith', updatedAt: '2026-02-20T08:00:00')),
        ]);

        $this->assertSame([1 => ['unchanged', 'ok'], 2 => ['create', 'ok']], $this->actionsAndReasons($results));
        $this->assertSame('new enrolment; last_name Lee -> Smith', $results[2]->message);
    }

    // --- Safety -------------------------------------------------------------------

    #[Test]
    public function a_preview_writes_nothing(): void
    {
        $this->storeAnnInCs101();
        $before = $this->snapshot();

        $this->preview([
            self::annRow(status: 'suspended', updatedAt: '2026-02-20T08:00:00'), // would update
            'new@example.com,New,Person,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00', // would create
        ]);

        $this->assertSame($before, $this->snapshot());
        // And the temporary staging table is gone too.
        $this->assertNull(DB::scalar("SELECT to_regclass('pg_temp.sync_staging')"));
    }

    #[Test]
    public function a_preview_works_before_the_schema_exists(): void
    {
        // Reviewers may dry-run against a brand-new database. PostgreSQL can
        // undo DDL too, so this DROP is rolled back after the test.
        DB::statement('DROP TABLE enrolments');
        DB::statement('DROP TABLE people');

        $results = $this->preview([self::annRow()]);

        $this->assertSame([1 => ['create', 'ok']], $this->actionsAndReasons($results));
    }

    #[Test]
    public function the_report_counts_each_action(): void
    {
        $report = $this->app->make(Importer::class)->preview(base_path('sample/enrolments_sample.csv'), static function (): void {});

        $this->assertTrue($report->dryRun);
        $this->assertSame(36, $report->total());
        $this->assertSame(32, $report->count(Action::Create));
        $this->assertSame(2, $report->count(Action::Skip));
        $this->assertSame(2, $report->count(Action::Conflict));
        $this->assertSame(0, $report->count(Action::Update));
    }

    #[Test]
    public function a_header_only_file_has_no_rows(): void
    {
        $this->assertSame([], $this->preview([]));
    }

    // --- Helpers ----------------------------------------------------------------

    /**
     * Ann Lee in CS101, as a CSV row. Named arguments let a test change just
     * one value: self::annRow(status: 'suspended').
     */
    private static function annRow(string $status = 'active', string $updatedAt = '2026-02-11T08:00:00', string $lastName = 'Lee'): string
    {
        return "ann@example.com,Ann,{$lastName},CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,{$status},{$updatedAt}";
    }

    /**
     * Store exactly what annRow() describes, so it compares as unchanged.
     * Times are written with Auckland's March offset (+13), the same moments
     * the CSV's local times convert to.
     */
    private function storeAnnInCs101(): void
    {
        $personId = DB::table('people')->insertGetId([
            'email' => 'ann@example.com',
            'first_name' => 'Ann',
            'last_name' => 'Lee',
            'source_updated_at' => '2026-02-11 08:00:00+13',
        ]);

        DB::table('enrolments')->insert([
            'person_id' => $personId,
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'starts_at' => '2026-03-11 09:00:00+13',
            'ends_at' => '2026-11-11 17:00:00+13',
            'source_updated_at' => '2026-02-11 08:00:00+13',
        ]);
    }

    /**
     * Run a preview of the given data rows (the header is added).
     *
     * @param  list<string>  $rows
     * @return array<int, RowResult> Results keyed by line number.
     */
    private function preview(array $rows): array
    {
        return $this->previewFile($this->tempFile(implode("\n", [self::HEADER, ...$rows])."\n"));
    }

    /** @return array<int, RowResult> */
    private function previewFile(string $path): array
    {
        $results = [];

        // $this->app->make() asks Laravel's container for an Importer, with
        // its database connection filled in, as the CLI command gets it.
        $this->app->make(Importer::class)->preview($path, function (RowResult $row) use (&$results): void {
            $results[$row->line] = $row;
        });

        return $results;
    }

    /**
     * @param  array<int, RowResult>  $results
     * @return array<int, array{string, string}> line => [action, reason], easy to compare
     */
    private function actionsAndReasons(array $results): array
    {
        return array_map(static fn (RowResult $r): array => [$r->action->value, $r->reason->value], $results);
    }

    /**
     * Everything in both tables, as plain arrays, to compare before and after.
     *
     * @return array{people: list<array<string, mixed>>, enrolments: list<array<string, mixed>>}
     */
    private function snapshot(): array
    {
        $rows = static fn (string $table): array => array_map(
            static fn (object $row): array => (array) $row,
            DB::table($table)->orderBy('id')->get()->all(),
        );

        return ['people' => $rows('people'), 'enrolments' => $rows('enrolments')];
    }
}
