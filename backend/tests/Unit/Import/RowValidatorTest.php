<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Csv\CsvRecord;
use App\Import\Reason;
use App\Import\Role;
use App\Import\Status;
use App\Import\Validation\Problem;
use App\Import\Validation\RowValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for validating one row: which reason code each kind of bad
 * data gets, and what the valid, normalised record looks like.
 *
 * The rows are built in memory (no files), because the reader is tested
 * separately. This keeps each test about validation only.
 */
final class RowValidatorTest extends TestCase
{
    #[Test]
    public function a_valid_row_becomes_a_normalised_record(): void
    {
        $row = (new RowValidator)->validate($this->record([
            'email' => '  Jane.Doe@Example.COM ',
            'first_name' => 'JANE',
            'last_name' => "o'brien",
            'course_code' => 'cs101',
            'role' => 'Student',
            'status' => 'ACTIVE',
        ]));

        $this->assertTrue($row->isValid());
        $this->assertSame(Reason::Ok, $row->reason());
        $this->assertSame([], $row->problems);

        // "?->" (nullsafe operator) gives null instead of an error if
        // $row->record is null. assertTrue above already proved it isn't.
        $record = $row->record;
        $this->assertSame('jane.doe@example.com', $record?->email);
        $this->assertSame('Jane', $record?->firstName);
        $this->assertSame("O'Brien", $record?->lastName);
        $this->assertSame('CS101', $record?->courseCode);
        $this->assertSame(Role::Student, $record?->role);
        $this->assertSame(Status::Active, $record?->status);
        // 09:00 Auckland (UTC+13 in March) is 20:00 UTC the day before.
        $this->assertSame('2026-03-10 20:00:00', $record?->startsAt->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_original_values_are_kept_for_rejects_csv(): void
    {
        $row = (new RowValidator)->validate($this->record(['email' => 'not-an-email']));

        $this->assertSame('not-an-email', $row->raw['email']);
    }

    /**
     * One bad value per case: the reason code it must produce.
     *
     * @return array<string, array{array<string, string>, Reason}>
     */
    public static function singleProblems(): array
    {
        return [
            'invalid email (sample row 5)' => [['email' => 'john@example.com@example.com'], Reason::InvalidEmail],
            'empty email' => [['email' => ''], Reason::MissingField],
            'empty last name (sample row 10)' => [['last_name' => ''], Reason::MissingField],
            'placeholder first name' => [['first_name' => '-'], Reason::MissingField],
            'empty course' => [['course_code' => '  '], Reason::MissingField],
            'empty role' => [['role' => ''], Reason::MissingField],
            'unknown role' => [['role' => 'admin'], Reason::MissingField],
            'unknown status' => [['status' => 'deleted'], Reason::MissingField],
            'empty start date' => [['starts_at' => ''], Reason::MissingField],
            'unparseable start date' => [['starts_at' => '11/03/2026'], Reason::BadDate],
            'impossible end date' => [['ends_at' => '2026-02-30T09:00:00'], Reason::BadDate],
            'bad source_updated_at' => [['source_updated_at' => 'yesterday'], Reason::BadDate],
            'date in the DST gap' => [['starts_at' => '2026-09-27T02:30:00'], Reason::BadDate],
            'ends before start' => [['ends_at' => '2026-03-01T09:00:00'], Reason::EndsBeforeStart],
        ];
    }

    /** @param  array<string, string>  $overrides */
    #[Test]
    #[DataProvider('singleProblems')]
    public function each_problem_gets_its_reason_code(array $overrides, Reason $expected): void
    {
        $row = (new RowValidator)->validate($this->record($overrides));

        $this->assertFalse($row->isValid());
        $this->assertNull($row->record);
        $this->assertSame($expected, $row->reason());
    }

    #[Test]
    public function ending_at_the_same_moment_it_starts_is_allowed(): void
    {
        $row = (new RowValidator)->validate($this->record([
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-03-11T09:00:00',
        ]));

        $this->assertTrue($row->isValid());
    }

    #[Test]
    public function every_problem_is_reported_and_the_highest_priority_one_is_the_reason(): void
    {
        $row = (new RowValidator)->validate($this->record([
            'email' => 'broken@',         // invalid_email
            'last_name' => '',            // missing_field (highest priority)
            'starts_at' => 'not a date',  // bad_date
        ]));

        // The single reason code: missing_field outranks the others.
        $this->assertSame(Reason::MissingField, $row->reason());

        // But all three problems are listed, with their columns.
        $fields = array_map(static fn (Problem $p): string => $p->field, $row->problems);
        $this->assertSame(['email', 'last_name', 'starts_at'], $fields);

        // And the message names each problem clearly.
        $this->assertStringContainsString("email: 'broken@' is not a valid email address", $row->message());
        $this->assertStringContainsString('last_name: is empty', $row->message());
        $this->assertStringContainsString("starts_at: 'not a date' is not an ISO-8601 date-time", $row->message());
    }

    #[Test]
    public function ends_before_start_is_not_checked_when_a_date_is_invalid(): void
    {
        // With a broken start date, "ends before start" can't be judged, so
        // only the bad_date problem is reported.
        $row = (new RowValidator)->validate($this->record(['starts_at' => 'garbage']));

        $this->assertSame(Reason::BadDate, $row->reason());
        $this->assertCount(1, $row->problems);
    }

    #[Test]
    public function an_invalid_role_message_lists_the_allowed_values(): void
    {
        $row = (new RowValidator)->validate($this->record(['role' => 'Admin']));

        $this->assertSame("role: 'admin' is not a valid role (expected one of: student, teacher, assistant)", $row->message());
    }

    /**
     * A validator whose clock always says 2026-12-15 00:00 UTC
     * (13:00 the same day in Auckland, which is on daylight time, +13:00).
     */
    private function validatorAtFixedTime(): RowValidator
    {
        return new RowValidator(clock: static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-15T00:00:00Z'));
    }

    #[Test]
    public function a_source_updated_at_in_the_future_is_a_bad_date(): void
    {
        $row = $this->validatorAtFixedTime()->validate($this->record(['source_updated_at' => '2062-02-11T08:00:00']));

        $this->assertFalse($row->isValid());
        $this->assertSame(Reason::BadDate, $row->reason());
        $this->assertSame("source_updated_at: '2062-02-11T08:00:00' is in the future", $row->message());
    }

    /**
     * The edge of the tolerance. "Now" is 2026-12-15 13:00 Auckland time;
     * one day later is 2026-12-16 13:00. Up to that moment is accepted,
     * one second after it is not.
     *
     * @return array<string, array{string, bool}>
     */
    public static function nearTheTolerance(): array
    {
        return [
            'an hour ahead (clock drift)' => ['2026-12-15T14:00:00', true],
            'exactly one day ahead' => ['2026-12-16T13:00:00', true],
            'one second past the tolerance' => ['2026-12-16T13:00:01', false],
        ];
    }

    #[Test]
    #[DataProvider('nearTheTolerance')]
    public function a_little_clock_drift_is_tolerated(string $updatedAt, bool $valid): void
    {
        $row = $this->validatorAtFixedTime()->validate($this->record(['source_updated_at' => $updatedAt]));

        $this->assertSame($valid, $row->isValid());
    }

    #[Test]
    public function future_course_dates_are_fine(): void
    {
        // Courses are often enrolled before they start: only
        // source_updated_at can't be in the future.
        $row = $this->validatorAtFixedTime()->validate($this->record([
            'starts_at' => '2030-02-01T09:00:00',
            'ends_at' => '2030-06-30T17:00:00',
        ]));

        $this->assertTrue($row->isValid());
    }

    /**
     * Build a valid row, then replace the given columns.
     *
     * @param  array<string, string>  $overrides
     */
    private function record(array $overrides = [], int $line = 1): CsvRecord
    {
        return new CsvRecord($line, [
            'email' => 'jane@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
            ...$overrides,
        ]);
    }
}
