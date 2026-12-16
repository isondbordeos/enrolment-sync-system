<?php

declare(strict_types=1);

namespace App\Import\Validation;

use App\Import\Columns;
use App\Import\Csv\CsvRecord;
use App\Import\Reason;
use App\Import\Role;
use App\Import\Status;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Checks one CSV row on its own and turns it into either a clean
 * EnrolmentRecord or a list of problems.
 *
 * This is the first stage of classification. The brief: "invalid_email,
 * missing_field, bad_date, ends_before_start ... These checks run first,
 * and a row that fails validation takes no part in the checks below"
 * (the checks across rows: duplicates, stale rows, role conflicts, which
 * come in step 4).
 *
 * Every problem in a row is collected, not just the first, so the user can
 * fix them all in one go. The row's single reason code is the
 * highest-priority problem (see Reason::validationPriority).
 *
 * The validator looks at one row at a time and keeps nothing between rows,
 * so it uses no memory as the file grows.
 */
final class RowValidator
{
    /**
     * How far in the future source_updated_at may be, in seconds (one day).
     * Exporting systems' clocks are not perfectly in sync, so a few minutes
     * or hours ahead is tolerated; years ahead is a typo.
     */
    public const int FUTURE_TOLERANCE_SECONDS = 86_400;

    /**
     * The dependencies are passed in ("dependency injection") rather than
     * created inside, so a test can pass a parser for another time zone.
     * The defaults keep normal use simple: new RowValidator().
     *
     * $clock returns "now"; null means the real clock. Tests pass a fixed
     * time, so they give the same result whatever day they run on.
     *
     * @param  (Closure(): DateTimeImmutable)|null  $clock
     */
    public function __construct(
        private readonly Normaliser $normaliser = new Normaliser,
        private readonly LocalDateTimeParser $dates = new LocalDateTimeParser,
        private readonly ?Closure $clock = null,
    ) {}

    public function validate(CsvRecord $record): ValidatedRow
    {
        /** @var list<Problem> $problems */
        $problems = [];

        // --- Identity and names -------------------------------------------
        $email = $this->normaliser->email($record->get(Columns::EMAIL));
        if ($email === '') {
            $problems[] = $this->missing(Columns::EMAIL);
        } elseif (! $this->normaliser->isValidEmail($email)) {
            $problems[] = new Problem(Reason::InvalidEmail, Columns::EMAIL, "'{$email}' is not a valid email address");
        }

        $firstName = $this->normaliser->name($record->get(Columns::FIRST_NAME));
        if ($firstName === '') {
            $problems[] = $this->missing(Columns::FIRST_NAME);
        }

        $lastName = $this->normaliser->name($record->get(Columns::LAST_NAME));
        if ($lastName === '') {
            $problems[] = $this->missing(Columns::LAST_NAME);
        }

        $courseCode = $this->normaliser->courseCode($record->get(Columns::COURSE_CODE));
        if ($courseCode === '') {
            $problems[] = $this->missing(Columns::COURSE_CODE);
        }

        // --- Fixed-list values ----------------------------------------------
        // tryFrom() returns the matching enum case, or null if the text isn't
        // one of the values. (from() would throw instead.)
        $roleText = $this->normaliser->keyword($record->get(Columns::ROLE));
        $role = Role::tryFrom($roleText);
        if ($role === null) {
            $problems[] = $this->notInList(Columns::ROLE, $roleText, Role::values());
        }

        $statusText = $this->normaliser->keyword($record->get(Columns::STATUS));
        $status = Status::tryFrom($statusText);
        if ($status === null) {
            $problems[] = $this->notInList(Columns::STATUS, $statusText, Status::values());
        }

        // --- Dates ----------------------------------------------------------
        // parseDate adds any problem to $problems itself. "&" passes the
        // array by reference, so the method can append to it.
        $startsAt = $this->parseDate($record, Columns::STARTS_AT, $problems);
        $endsAt = $this->parseDate($record, Columns::ENDS_AT, $problems);
        $sourceUpdatedAt = $this->parseDate($record, Columns::SOURCE_UPDATED_AT, $problems);

        // Comparing the dates only makes sense if both are valid. Ending at
        // the same moment it starts is allowed; ending earlier isn't.
        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            $problems[] = new Problem(
                Reason::EndsBeforeStart,
                Columns::ENDS_AT,
                sprintf("'%s' is before starts_at '%s'", trim($record->get(Columns::ENDS_AT)), trim($record->get(Columns::STARTS_AT))),
            );
        }

        // A record can't have been changed in the future. A typo like 2062
        // instead of 2026 would otherwise be stored, and then every later,
        // correct export would look OLDER and be skipped as stale_source
        // forever: the "never overwrite with older data" rule would protect
        // the typo. Only source_updated_at is checked; future course dates
        // (starts_at, ends_at) are normal.
        if ($sourceUpdatedAt !== null && $this->isInTheFuture($sourceUpdatedAt)) {
            $problems[] = new Problem(
                Reason::BadDate,
                Columns::SOURCE_UPDATED_AT,
                sprintf("'%s' is in the future", trim($record->get(Columns::SOURCE_UPDATED_AT))),
            );
        }

        if ($problems !== []) {
            return ValidatedRow::invalid($record->line, $record->values, $problems);
        }

        // No problems means every value above is set, but neither static
        // analysis tools nor a human reader can see that at a glance. This
        // assert states it explicitly (and fails loudly in development if a
        // future change ever breaks it).
        assert($role !== null && $status !== null && $startsAt !== null && $endsAt !== null && $sourceUpdatedAt !== null);

        return ValidatedRow::valid($record->line, $record->values, new EnrolmentRecord(
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $courseCode,
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
        ));
    }

    /**
     * Is this moment later than now plus the tolerance?
     *
     * Compared as Unix timestamps (seconds since 1970, always UTC), not with
     * DateTime::modify(): modify() does wall-clock arithmetic, which
     * daylight saving can shift by an hour.
     */
    private function isInTheFuture(DateTimeImmutable $moment): bool
    {
        // Read the clock on every call, not once in the constructor: the MCP
        // server keeps one validator alive for as long as it runs, so a "now"
        // saved at startup would grow more out of date every hour.
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable;

        return $moment->getTimestamp() > $now->getTimestamp() + self::FUTURE_TOLERANCE_SECONDS;
    }

    /**
     * Parse one date column. Returns null (and records a problem) if it's
     * empty or invalid.
     *
     * @param  list<Problem>  $problems  Appended to (passed by reference).
     */
    private function parseDate(CsvRecord $record, string $column, array &$problems): ?DateTimeImmutable
    {
        $value = $this->normaliser->clean($record->get($column));

        if ($value === '') {
            $problems[] = $this->missing($column);

            return null;
        }

        try {
            return $this->dates->parse($value);
        } catch (InvalidArgumentException $e) {
            // The parser's message already says what's wrong and quotes the value.
            $problems[] = new Problem(Reason::BadDate, $column, $e->getMessage());

            return null;
        }
    }

    private function missing(string $column): Problem
    {
        return new Problem(Reason::MissingField, $column, 'is empty');
    }

    /**
     * A role or status outside the allowed list. The brief has no reason
     * code for "invalid value", so it's reported as missing_field: the
     * column has no usable value (see DECISIONS.md).
     *
     * @param  list<string>  $allowed
     */
    private function notInList(string $column, string $value, array $allowed): Problem
    {
        if ($value === '') {
            return $this->missing($column);
        }

        return new Problem(
            Reason::MissingField,
            $column,
            sprintf("'%s' is not a valid %s (expected one of: %s)", $value, $column, implode(', ', $allowed)),
        );
    }
}
