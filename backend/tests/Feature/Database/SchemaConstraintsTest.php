<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tests the database's own safety net: the constraints in the
 * people/enrolments migration.
 *
 * The importer is meant to stop bad data before it reaches the database.
 * These tests check that if it ever didn't, the database itself would refuse
 * to store the data.
 *
 * RefreshDatabase: migrates the test database once, then wraps each test in
 * a transaction that is rolled back afterwards, so every test starts with
 * empty tables and tests can't affect each other.
 */
final class SchemaConstraintsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_valid_person_and_enrolment_are_stored(): void
    {
        $personId = $this->insertPerson();
        $this->insertEnrolment($personId);

        $this->assertSame(1, DB::table('people')->count());
        $this->assertSame(1, DB::table('enrolments')->count());
    }

    #[Test]
    public function the_connection_uses_utc(): void
    {
        // current_setting('TimeZone') is this session's time zone.
        $this->assertSame('UTC', DB::scalar("SELECT current_setting('TimeZone')"));
    }

    #[Test]
    public function timestamps_are_stored_and_read_back_in_utc(): void
    {
        $personId = $this->insertPerson();

        // 09:00 in Auckland in March is NZDT (UTC+13), so it's 20:00 UTC the
        // previous day. Write the moment with its offset and read it back.
        $this->insertEnrolment($personId, ['starts_at' => '2026-03-11 09:00:00+13:00']);

        $stored = DB::scalar("SELECT to_char(starts_at, 'YYYY-MM-DD HH24:MI:SSOF') FROM enrolments");

        $this->assertSame('2026-03-10 20:00:00+00', $stored);
    }

    /**
     * One test method run once per row of data from the provider below.
     * Each case breaks exactly one rule and names the constraint that
     * should reject it.
     *
     * @return array<string, array{string, \Closure(self): void}>
     */
    public static function violations(): array
    {
        return [
            'duplicate email' => ['people_email_unique', function (self $test): void {
                $test->insertPerson(['email' => 'same@example.com']);
                $test->insertPerson(['email' => 'same@example.com']);
            }],
            'email not lowercase' => ['people_email_normalised', fn (self $test) => $test->insertPerson(['email' => 'User@Example.com'])],
            'email with spaces' => ['people_email_normalised', fn (self $test) => $test->insertPerson(['email' => ' user@example.com'])],
            'blank last name' => ['people_names_not_blank', fn (self $test) => $test->insertPerson(['last_name' => '  '])],
            'unknown role' => ['enrolments_role_valid', fn (self $test) => $test->insertEnrolment($test->insertPerson(), ['role' => 'admin'])],
            'unknown status' => ['enrolments_status_valid', fn (self $test) => $test->insertEnrolment($test->insertPerson(), ['status' => 'deleted'])],
            'ends before start' => ['enrolments_ends_after_start', fn (self $test) => $test->insertEnrolment($test->insertPerson(), [
                'starts_at' => '2026-03-11 09:00:00+00',
                'ends_at' => '2026-03-10 09:00:00+00',
            ])],
            'same person enrolled twice in a course' => ['enrolments_person_course_unique', function (self $test): void {
                $personId = $test->insertPerson();
                $test->insertEnrolment($personId, ['role' => 'student']);
                $test->insertEnrolment($personId, ['role' => 'teacher']);
            }],
            'enrolment for a missing person' => ['enrolments_person_id_fkey', fn (self $test) => $test->insertEnrolment(999999)],
        ];
    }

    /**
     * @param  \Closure(self): void  $breakTheRule
     */
    #[Test]
    #[DataProvider('violations')]
    public function the_database_rejects_invalid_data(string $constraint, \Closure $breakTheRule): void
    {
        try {
            $breakTheRule($this);
        } catch (QueryException $e) {
            // Postgres names the violated constraint in its error message.
            $this->assertStringContainsString($constraint, $e->getMessage());

            return;
        }

        $this->fail("Expected the database to reject this via {$constraint}.");
    }

    /**
     * Insert a person, with valid defaults for any column not given.
     * Public so the data provider's closures can call it.
     *
     * @param  array<string, mixed>  $overrides
     * @return int The new person's id.
     */
    public function insertPerson(array $overrides = []): int
    {
        return DB::table('people')->insertGetId([
            'email' => 'user'.uniqid().'@example.com',
            'first_name' => 'Aroha',
            'last_name' => 'Smith',
            'source_updated_at' => '2026-02-11 08:00:00+00',
            ...$overrides,
        ]);
    }

    /**
     * Insert an enrolment, with valid defaults for any column not given.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function insertEnrolment(int $personId, array $overrides = []): void
    {
        DB::table('enrolments')->insert([
            'person_id' => $personId,
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'starts_at' => '2026-03-11 09:00:00+00',
            'ends_at' => '2026-11-11 17:00:00+00',
            'source_updated_at' => '2026-02-11 08:00:00+00',
            ...$overrides,
        ]);
    }
}
