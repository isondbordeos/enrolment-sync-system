<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\Deletion;
use App\Import\Importer;
use App\Import\ImportReport;
use App\Import\RowResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\Import\TempFiles;

/**
 * Deletions: the file is the source of truth, so applying it deletes stored
 * enrolments it no longer contains, with safety rules (StagingTable::markDeletions):
 *
 *   - a row that mentions the enrolment protects it, even if the row is invalid;
 *   - a file with no valid rows deletes nothing;
 *   - an enrolment stored with newer data than anything in the file is kept;
 *   - a person left with no enrolments, and not in the file, is removed.
 */
final class DeletionTest extends TestCase
{
    use RefreshDatabase;
    use TempFiles;

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** Ann takes CS101 and BIO150; Ben takes CS101. Applied in setUp. */
    private const array START = [
        'ann@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        'ann@example.com,Ann,Lee,BIO150,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        'ben@example.com,Ben,Ng,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->apply($this->csv(self::START));
        $this->assertSame(3, DB::table('enrolments')->count());
    }

    #[Test]
    public function an_enrolment_left_out_of_the_file_is_deleted(): void
    {
        // Ann's BIO150 is gone from the export.
        $report = $this->apply($this->csv([self::START[0], self::START[2]]), $deletions);

        $this->assertSame(['delete' => 1, 'kept' => 0, 'people' => 0], $report->deletions);
        $this->assertSame(2, DB::table('enrolments')->count());
        $this->assertFalse(DB::table('enrolments')->where('course_code', 'BIO150')->exists());

        // What was reported is exactly what was deleted.
        $this->assertCount(1, $deletions);
        $this->assertTrue($deletions[0]->deleted);
        $this->assertSame('not in the file', $deletions[0]->message);
    }

    #[Test]
    public function a_person_with_nothing_left_who_is_not_in_the_file_is_removed(): void
    {
        // Ben is gone from the export entirely.
        $report = $this->apply($this->csv([self::START[0], self::START[1]]), $deletions);

        $this->assertSame(['delete' => 1, 'kept' => 0, 'people' => 1], $report->deletions);
        $this->assertFalse(DB::table('people')->where('email', 'ben@example.com')->exists());
        $this->assertTrue($deletions[0]->removesPerson);
        $this->assertStringEndsWith('the person has no enrolments left and is removed', $deletions[0]->message);
    }

    #[Test]
    public function a_person_still_in_the_file_is_kept_even_if_all_old_enrolments_go(): void
    {
        // Ben moves from CS101 to MATH200: the old enrolment goes, Ben stays.
        $report = $this->apply($this->csv([self::START[0], self::START[1],
            'ben@example.com,Ben,Ng,MATH200,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00']));

        $this->assertSame(['delete' => 1, 'kept' => 0, 'people' => 0], $report->deletions);
        $this->assertTrue(DB::table('people')->where('email', 'ben@example.com')->exists());
    }

    #[Test]
    public function an_invalid_row_still_protects_its_enrolment(): void
    {
        // Ben's row now has an impossible date (and a shouty email). It's
        // skipped as bad_date, but it clearly refers to his CS101
        // enrolment, so that is NOT deleted: fix the row, don't lose data.
        $report = $this->apply($this->csv([self::START[0], self::START[1],
            '  BEN@EXAMPLE.COM ,Ben,Ng,cs101,teacher,2026-02-30T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00']));

        $this->assertSame(['delete' => 0, 'kept' => 0, 'people' => 0], $report->deletions);
        $this->assertSame(3, DB::table('enrolments')->count());
    }

    #[Test]
    public function a_file_with_no_valid_rows_deletes_nothing(): void
    {
        // Every row invalid (e.g. a broken export): must not empty the database.
        $report = $this->apply($this->csv([
            'nobody@,X,Y,ZZZ100,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]));

        $this->assertSame(['delete' => 0, 'kept' => 0, 'people' => 0], $report->deletions);
        $this->assertSame(3, DB::table('enrolments')->count());
    }

    #[Test]
    public function a_header_only_file_deletes_nothing(): void
    {
        $report = $this->apply($this->csv([]));

        $this->assertSame(0, $report->deletes());
        $this->assertSame(3, DB::table('enrolments')->count());
    }

    #[Test]
    public function an_enrolment_newer_than_the_file_is_kept(): void
    {
        // Ben's enrolment was updated in March (after this export was made in February).
        $this->apply($this->csv([self::START[0], self::START[1],
            'ben@example.com,Ben,Ng,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-03-20T08:00:00']));

        // The February export doesn't have Ben. Its newest timestamp is
        // 2026-02-11, older than Ben's stored 2026-03-20: keep him.
        $report = $this->apply($this->csv([self::START[0], self::START[1]]), $deletions);

        $this->assertSame(['delete' => 0, 'kept' => 1, 'people' => 0], $report->deletions);
        $this->assertTrue(DB::table('people')->where('email', 'ben@example.com')->exists());
        $this->assertFalse($deletions[0]->deleted);
        $this->assertStringStartsWith('kept: not in the file, but the stored version (source_updated_at 2026-03-20T08:00:00) is newer', $deletions[0]->message);
    }

    #[Test]
    public function a_preview_lists_deletions_but_deletes_nothing(): void
    {
        $deletions = [];
        $report = $this->app->make(Importer::class)->preview(
            $this->csv([self::START[0]]),
            static function (RowResult $row): void {},
            static function (Deletion $d) use (&$deletions): void {
                $deletions[] = $d->courseCode.' '.$d->email;
            },
        );

        $this->assertSame(['delete' => 2, 'kept' => 0, 'people' => 1], $report->deletions);
        // Ordered by email, then course.
        $this->assertSame(['BIO150 ann@example.com', 'CS101 ben@example.com'], $deletions);
        $this->assertSame(3, DB::table('enrolments')->count(), 'A preview must not delete.');
    }

    #[Test]
    public function applying_the_same_smaller_file_twice_deletes_only_once(): void
    {
        $file = $this->csv([self::START[0]]);
        $this->assertSame(2, $this->apply($file)->deletes());

        // The idempotency rule: the second run changes nothing.
        $this->assertSame(0, $this->apply($file)->deletes());
        $this->assertSame(1, DB::table('enrolments')->count());
    }

    // --- Helpers ---------------------------------------------------------------------

    /** @param list<string> $rows */
    private function csv(array $rows): string
    {
        return $this->tempFile(implode("\n", [self::HEADER, ...$rows])."\n");
    }

    /**
     * Apply a file; $deletions is filled with what was deleted or kept.
     *
     * @param  list<Deletion>|null  $deletions
     */
    private function apply(string $path, ?array &$deletions = null): ImportReport
    {
        $deletions = [];

        return $this->app->make(Importer::class)->apply(
            $path,
            static function (RowResult $row): void {},
            static function (Deletion $d) use (&$deletions): void {
                $deletions[] = $d;
            },
        );
    }
}
