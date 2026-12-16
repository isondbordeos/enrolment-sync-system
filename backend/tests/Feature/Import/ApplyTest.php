<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\Action;
use App\Import\Importer;
use App\Import\ImportException;
use App\Import\ImportReport;
use App\Import\RowResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

/**
 * Tests applying an import: what ends up in the database.
 *
 * The rules from the brief tested here:
 *  - the file is the source of truth (creates and updates are written)
 *  - never overwrite stored data with older data
 *  - names normalised, emails normalised, timestamps stored in UTC
 *  - invalid / duplicate / conflicting rows are not written
 *  - importing the same file twice changes nothing the second time
 *
 * RefreshDatabase wraps each test in a transaction. The Importer's own
 * BEGIN/COMMIT then become "savepoints" inside it (Laravel handles that),
 * so even committed imports are undone after each test.
 */
final class ApplyTest extends TestCase
{
    use RefreshDatabase;
    use TempFiles;

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    #[Test]
    public function the_sample_file_writes_its_valid_rows(): void
    {
        $report = $this->apply(base_path('sample/enrolments_sample.csv'));

        $this->assertFalse($report->dryRun);
        $this->assertSame(32, $report->count(Action::Create));
        // 32 creates, each a different person.
        $this->assertSame(32, DB::table('people')->count());
        $this->assertSame(32, DB::table('enrolments')->count());

        // The rows that were skipped or conflicting were NOT written.
        $this->assertFalse(DB::table('people')->where('email', 'like', 'john@%')->exists(), 'line 5: invalid email');
        $this->assertFalse(DB::table('people')->where('email', 'user10@example.com')->exists(), 'line 10: missing last name');
        $this->assertFalse(DB::table('people')->where('email', 'user15@example.com')->exists(), 'lines 15/16: role conflict');
    }

    #[Test]
    public function values_are_stored_normalised_and_in_utc(): void
    {
        $this->apply($this->csv([
            ' Ann.Lee@Example.COM ,ANN,o\'brien, cs101 ,Student,2026-03-11T09:00:00,2026-11-11T17:00:00,ACTIVE,2026-02-11T08:00:00',
        ]));

        $person = DB::table('people')->first();
        $this->assertSame('ann.lee@example.com', $person?->email);
        $this->assertSame('Ann', $person?->first_name);
        $this->assertSame("O'Brien", $person?->last_name);

        // to_char prints the stored moment in the connection's zone, UTC.
        // 09:00 in Auckland in March (UTC+13) is 20:00 UTC the day before.
        $enrolment = DB::selectOne("SELECT course_code, role, status, to_char(starts_at, 'YYYY-MM-DD HH24:MI:SSOF') AS starts FROM enrolments");
        $this->assertSame('CS101', $enrolment->course_code);
        $this->assertSame('student', $enrolment->role);
        $this->assertSame('active', $enrolment->status);
        $this->assertSame('2026-03-10 20:00:00+00', $enrolment->starts);
    }

    #[Test]
    public function importing_the_same_file_twice_changes_nothing_the_second_time(): void
    {
        $file = base_path('sample/enrolments_sample.csv');
        $this->apply($file);
        $afterFirst = $this->snapshot();

        $second = $this->apply($file);

        // Nothing created or updated, and every column of every row (including
        // the updated_at timestamps) exactly as before.
        $this->assertSame(0, $second->count(Action::Create));
        $this->assertSame(0, $second->count(Action::Update));
        $this->assertSame(32, $second->count(Action::Unchanged));
        $this->assertSame($afterFirst, $this->snapshot());
    }

    #[Test]
    public function a_newer_row_updates_the_stored_enrolment(): void
    {
        $this->apply($this->csv([self::annRow()]));

        $this->apply($this->csv([self::annRow(role: 'teacher', status: 'suspended', updatedAt: '2026-02-20T08:00:00')]));

        $enrolment = DB::table('enrolments')->first();
        $this->assertSame('teacher', $enrolment?->role);
        $this->assertSame('suspended', $enrolment?->status);
        $this->assertSame(1, DB::table('enrolments')->count(), 'updated in place, not duplicated');
    }

    #[Test]
    public function an_older_row_never_overwrites_newer_stored_data(): void
    {
        $this->apply($this->csv([self::annRow(status: 'active', updatedAt: '2026-02-20T08:00:00')]));
        $before = $this->snapshot();

        $results = [];
        $this->apply($this->csv([self::annRow(status: 'suspended', updatedAt: '2026-01-01T08:00:00')]), $results);

        $this->assertSame('skip', $results[1]->action->value);
        $this->assertSame('stale_source', $results[1]->reason->value);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function a_newer_name_updates_the_person(): void
    {
        $this->apply($this->csv([self::annRow()]));

        $this->apply($this->csv([self::annRow(lastName: 'Smith', updatedAt: '2026-02-20T08:00:00')]));

        $this->assertSame('Smith', DB::table('people')->value('last_name'));
    }

    #[Test]
    public function an_older_row_does_not_change_the_name(): void
    {
        $this->apply($this->csv([self::annRow(updatedAt: '2026-02-20T08:00:00')]));

        // A new course for Ann, with a different name but an older timestamp:
        // the enrolment is new, so it's created, but the name stays.
        $this->apply($this->csv([str_replace('CS101', 'MATH200', self::annRow(lastName: 'Old', updatedAt: '2026-01-01T08:00:00'))]));

        $this->assertSame('Lee', DB::table('people')->value('last_name'));
        $this->assertSame(2, DB::table('enrolments')->count());
    }

    #[Test]
    public function only_the_first_of_duplicate_rows_is_written(): void
    {
        $this->apply($this->csv([
            self::annRow(status: 'active'),
            self::annRow(status: 'suspended', updatedAt: '2026-02-20T08:00:00'), // duplicate_in_file: skipped
        ]));

        $this->assertSame('active', DB::table('enrolments')->value('status'));
    }

    #[Test]
    public function the_results_report_what_happened(): void
    {
        $results = [];
        $this->apply($this->csv([self::annRow(), 'bad-email,Bob,Ray,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00']), $results);

        $this->assertSame(['create', 'skip'], [$results[1]->action->value, $results[2]->action->value]);
        $this->assertSame('invalid_email', $results[2]->reason->value);
    }

    #[Test]
    public function applying_without_the_schema_is_refused_with_a_clear_message(): void
    {
        // Dropped inside the test transaction, so it's restored afterwards.
        DB::statement('DROP TABLE enrolments');
        DB::statement('DROP TABLE people');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Run `php bin/sync create-schema` first.');

        $this->apply($this->csv([self::annRow()]));
    }

    #[Test]
    public function the_staging_table_is_removed_after_an_import(): void
    {
        $this->apply($this->csv([self::annRow()]));

        $this->assertNull(DB::scalar("SELECT to_regclass('pg_temp.sync_staging')"));
    }

    #[Test]
    public function a_future_typo_can_no_longer_block_later_exports(): void
    {
        // An export with a typo: 2062 instead of 2026. It is rejected...
        $results = [];
        $this->apply($this->csv([self::annRow(updatedAt: '2062-02-11T08:00:00')]), $results);
        $this->assertSame('skip', $results[1]->action->value);
        $this->assertSame('bad_date', $results[1]->reason->value);
        $this->assertSame(0, DB::table('enrolments')->count());

        // ...so the next, correct export is applied normally, instead of
        // being skipped as "older" than the typo forever.
        $this->apply($this->csv([self::annRow(updatedAt: '2026-02-11T08:00:00')]), $results);
        $this->assertSame('create', $results[1]->action->value);
    }

    // --- Helpers ----------------------------------------------------------------

    private static function annRow(string $role = 'student', string $status = 'active', string $updatedAt = '2026-02-11T08:00:00', string $lastName = 'Lee'): string
    {
        return "ann@example.com,Ann,{$lastName},CS101,{$role},2026-03-11T09:00:00,2026-11-11T17:00:00,{$status},{$updatedAt}";
    }

    /**
     * Write a CSV with the standard header and the given rows; return its path.
     *
     * @param  list<string>  $rows
     */
    private function csv(array $rows): string
    {
        return $this->tempFile(implode("\n", [self::HEADER, ...$rows])."\n");
    }

    /**
     * Apply an import. If $results is passed, it's filled with line => RowResult.
     * ("&" passes the caller's own variable, so this method can fill it.)
     *
     * @param  array<int, RowResult>  $results
     */
    private function apply(string $path, array &$results = []): ImportReport
    {
        return $this->app->make(Importer::class)->apply($path, function (RowResult $row) use (&$results): void {
            $results[$row->line] = $row;
        });
    }

    /**
     * Every column of every row of both tables, to compare before and after.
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
