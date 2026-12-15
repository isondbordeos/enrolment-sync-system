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
 * These are "feature" tests (they live in tests/Feature) because they use a
 * real database. "Unit" tests (tests/Unit) check small pieces of code alone,
 * with no database.
 */
final class SchemaConstraintsTest extends TestCase
{
    /*
     * RefreshDatabase is a Laravel "trait": a bundle of methods copied into
     * this class by the `use` line below. It:
     *   1. runs all migrations once at the start of the test run, and
     *   2. starts a database transaction before each test and rolls it back
     *      afterwards.
     * So every test starts with empty tables, and nothing one test inserts is
     * seen by another. Tests stay independent and can run in any order.
     */
    use RefreshDatabase;

    /*
     * The "happy path" first: valid data must be accepted. Without this, a
     * constraint that rejected everything would still pass every test below.
     */
    #[Test]
    public function a_valid_person_and_enrolment_are_stored(): void
    {
        // Arrange + act: insert one valid person and one valid enrolment.
        $personId = $this->insertPerson();
        $this->insertEnrolment($personId);

        // Assert: both rows are really there. DB::table('x')->count() runs
        // "SELECT count(*) FROM x".
        $this->assertSame(1, DB::table('people')->count());
        $this->assertSame(1, DB::table('enrolments')->count());
    }

    #[Test]
    public function the_connection_uses_utc(): void
    {
        // current_setting('TimeZone') returns this session's time zone, which
        // config/database.php sets to UTC each time a connection opens.
        // DB::scalar() runs a query and returns the first column of the first row.
        $this->assertSame('UTC', DB::scalar("SELECT current_setting('TimeZone')"));
    }

    #[Test]
    public function timestamps_are_stored_and_read_back_in_utc(): void
    {
        $personId = $this->insertPerson();

        // 09:00 in Auckland in March is NZDT (daylight saving time, UTC+13),
        // so the same moment is 20:00 UTC the previous day. Write the moment
        // with an explicit +13:00 offset...
        $this->insertEnrolment($personId, ['starts_at' => '2026-03-11 09:00:00+13:00']);

        // ...and read it back. to_char formats it as text in the session's
        // time zone. "OF" prints the UTC offset, so this also proves the
        // offset is +00.
        $stored = DB::scalar("SELECT to_char(starts_at, 'YYYY-MM-DD HH24:MI:SSOF') FROM enrolments");

        $this->assertSame('2026-03-10 20:00:00+00', $stored);
    }

    /**
     * A data provider: supplies inputs to a test method, which PHPUnit then
     * runs once per entry. Here, one test checks nine different rule breaks
     * without nine copies of the same code.
     *
     * Each entry is:  'name shown in output' => [constraint name, closure].
     * The closure (anonymous function) does the rule-breaking insert. It
     * receives the test object ($test) so it can call the insert helpers.
     *
     * Data providers must be "public static". PHPUnit calls them before any
     * test object exists, which is why the closures take $test as a parameter
     * instead of using $this.
     *
     * "fn (...) => expr" is PHP's short closure syntax for one expression.
     * "function (...) { ... }" is the long form, needed for several statements.
     *
     * @return array<string, array{string, \Closure(self): void}>
     */
    public static function violations(): array
    {
        return [
            // Two people with the same email would be two identities for one person.
            'duplicate email' => ['people_email_unique', function (self $test): void {
                $test->insertPerson(['email' => 'same@example.com']);
                $test->insertPerson(['email' => 'same@example.com']);
            }],
            // Emails must arrive normalised (lowercase, trimmed); see the migration's CHECK.
            'email not lowercase' => ['people_email_normalised', fn (self $test) => $test->insertPerson(['email' => 'User@Example.com'])],
            'email with spaces' => ['people_email_normalised', fn (self $test) => $test->insertPerson(['email' => ' user@example.com'])],
            // A name that is only spaces is as good as missing.
            'blank last name' => ['people_names_not_blank', fn (self $test) => $test->insertPerson(['last_name' => '  '])],
            // Only the values the brief lists are allowed.
            'unknown role' => ['enrolments_role_valid', fn (self $test) => $test->insertEnrolment($test->insertPerson(), ['role' => 'admin'])],
            'unknown status' => ['enrolments_status_valid', fn (self $test) => $test->insertEnrolment($test->insertPerson(), ['status' => 'deleted'])],
            // Matches the importer's ends_before_start rule.
            'ends before start' => ['enrolments_ends_after_start', fn (self $test) => $test->insertEnrolment($test->insertPerson(), [
                'starts_at' => '2026-03-11 09:00:00+00',
                'ends_at' => '2026-03-10 09:00:00+00',
            ])],
            // One person, one course, one row, even with a different role.
            'same person enrolled twice in a course' => ['enrolments_person_course_unique', function (self $test): void {
                $personId = $test->insertPerson();
                $test->insertEnrolment($personId, ['role' => 'student']);
                $test->insertEnrolment($personId, ['role' => 'teacher']);
            }],
            // The foreign key: an enrolment must point at a person that exists.
            // Postgres named this constraint itself (<table>_<column>_fkey).
            'enrolment for a missing person' => ['enrolments_person_id_fkey', fn (self $test) => $test->insertEnrolment(999999)],
        ];
    }

    /**
     * Runs once per entry in violations(). The #[DataProvider] attribute
     * connects them, and each entry's values arrive as this method's arguments.
     *
     * @param  string  $constraint  Name of the constraint that should reject the data.
     * @param  \Closure(self): void  $breakTheRule  Does the invalid insert.
     */
    #[Test]
    #[DataProvider('violations')]
    public function the_database_rejects_invalid_data(string $constraint, \Closure $breakTheRule): void
    {
        try {
            $breakTheRule($this);
        } catch (QueryException $e) {
            // Laravel wraps database errors in QueryException. Postgres names
            // the violated constraint in its message, so checking for the
            // name proves the *right* rule fired, not just any error (a typo
            // in a column name would also throw).
            $this->assertStringContainsString($constraint, $e->getMessage());

            return;
        }

        // Reaching this line means no exception was thrown: the database
        // accepted bad data, so the test must fail.
        $this->fail("Expected the database to reject this via {$constraint}.");

        // Note: after a failed statement, Postgres refuses further queries
        // in the same transaction. That's fine here: the failing insert is
        // always the last statement, and RefreshDatabase rolls back afterwards.
    }

    /**
     * Test helper: insert a person with valid defaults, overriding only the
     * columns a test cares about. Each test then shows just what matters to it.
     *
     * Public (not private) so the data provider's closures can call it
     * through $test.
     *
     * @param  array<string, mixed>  $overrides  Columns to set instead of the defaults.
     * @return int The new person's id (from Postgres's RETURNING id).
     */
    public function insertPerson(array $overrides = []): int
    {
        return DB::table('people')->insertGetId([
            // uniqid() makes a different email on each call, so calling this
            // twice doesn't trip the unique constraint by accident.
            'email' => 'user'.uniqid().'@example.com',
            'first_name' => 'Aroha',
            'last_name' => 'Smith',
            'source_updated_at' => '2026-02-11 08:00:00+00',
            // "..." spreads the overrides into this array. A key that appears
            // twice keeps its last value, so overrides replace the defaults above.
            ...$overrides,
        ]);
    }

    /**
     * Test helper: insert an enrolment with valid defaults (see insertPerson).
     *
     * @param  int  $personId  The person to enrol (a people.id).
     * @param  array<string, mixed>  $overrides  Columns to set instead of the defaults.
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
