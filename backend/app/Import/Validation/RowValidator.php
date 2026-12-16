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

final class RowValidator
{
    public const int FUTURE_TOLERANCE_SECONDS = 86_400;

    public function __construct(
        private readonly Normaliser $normaliser = new Normaliser,
        private readonly LocalDateTimeParser $dates = new LocalDateTimeParser,
        private readonly ?Closure $clock = null,
    ) {}

    public function validate(CsvRecord $record): ValidatedRow
    {
        $problems = [];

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

        $startsAt = $this->parseDate($record, Columns::STARTS_AT, $problems);
        $endsAt = $this->parseDate($record, Columns::ENDS_AT, $problems);
        $sourceUpdatedAt = $this->parseDate($record, Columns::SOURCE_UPDATED_AT, $problems);

        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            $problems[] = new Problem(
                Reason::EndsBeforeStart,
                Columns::ENDS_AT,
                sprintf("'%s' is before starts_at '%s'", trim($record->get(Columns::ENDS_AT)), trim($record->get(Columns::STARTS_AT))),
            );
        }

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

    private function isInTheFuture(DateTimeImmutable $moment): bool
    {
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable;

        return $moment->getTimestamp() > $now->getTimestamp() + self::FUTURE_TOLERANCE_SECONDS;
    }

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
            $problems[] = new Problem(Reason::BadDate, $column, $e->getMessage());

            return null;
        }
    }

    private function missing(string $column): Problem
    {
        return new Problem(Reason::MissingField, $column, 'is empty');
    }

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
