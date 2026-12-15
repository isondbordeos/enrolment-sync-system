<?php

declare(strict_types=1);

namespace App\Import\Validation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Parses the CSV's date-time values and converts them to UTC.
 *
 * The brief: dates are "ISO-8601, local time of the institution, which is
 * Pacific/Auckland, no offset". So "2026-03-11T09:00:00" means 09:00 on a
 * clock in Auckland, and we must work out which moment in UTC that is.
 *
 * Accepted forms (anything else is a bad_date):
 *   2026-03-11T09:00:00         the documented format
 *   2026-03-11 09:00:00         space instead of "T" (common in exports)
 *   2026-03-11T09:00            seconds left out
 *   2026-03-11T09:00:00.123     fractional seconds
 *   2026-03-11                  date only: midnight local time
 *   2026-03-11T09:00:00Z        explicit UTC: used as given
 *   2026-03-11T09:00:00+13:00   explicit offset: used as given
 * Rejected, among others: 11/03/2026 (is that 11 March or 3 November?),
 * 2026-02-30 (no such day), and 25:00 (no such hour).
 *
 * Daylight saving (New Zealand moves its clocks twice a year):
 *  - The GAP. On the last Sunday of September, clocks jump from 02:00 to
 *    03:00, so 02:30 that day never happens. PHP would silently move it to
 *    03:30. Guessing what the exporter meant is unsafe, so it's rejected as
 *    a bad_date.
 *  - The OVERLAP. On the first Sunday of April, clocks go back from 03:00 to
 *    02:00, so 02:30 happens twice (first at +13:00, then at +12:00). We
 *    always choose the FIRST occurrence (the earlier moment). PHP on its own
 *    picks the second, so this is corrected below.
 */
final class LocalDateTimeParser
{
    /**
     * The pattern for the accepted forms. Read as:
     *   (\d{4})-(\d{2})-(\d{2})       year-month-day
     *   (?: [T ] hh:mm (:ss (.frac)?)? )?   optional time, "T" or space
     *   (Z|[+-]hh:?mm)?               optional explicit offset
     * "(?<name>...)" names a group so the code reads $m['year'] instead of $m[1].
     * "(?:...)" groups without capturing.
     */
    private const string PATTERN = '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})'
        .'(?:[T ](?<hour>\d{2}):(?<minute>\d{2})(?::(?<second>\d{2})(?:[.,](?<fraction>\d{1,9}))?)?'
        .'(?<offset>Z|[+-]\d{2}:?\d{2})?)?$/';

    private readonly DateTimeZone $localZone;

    private readonly DateTimeZone $utc;

    /**
     * @param  string  $timezone  The institution's time zone. Pacific/Auckland
     *                            per the brief; a parameter so tests (or
     *                            another institution) can use a different one.
     */
    public function __construct(string $timezone = 'Pacific/Auckland')
    {
        $this->localZone = new DateTimeZone($timezone);
        $this->utc = new DateTimeZone('UTC');
    }

    /**
     * Parse a value from the CSV.
     *
     * @param  string  $value  Already trimmed, never empty (validation checks for empty first).
     * @return DateTimeImmutable The moment, in UTC.
     *
     * @throws InvalidArgumentException With a message to show the user, if
     *                                  the value isn't a valid date-time.
     */
    public function parse(string $value): DateTimeImmutable
    {
        // 1. Shape: does it look like one of the accepted forms?
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidArgumentException(
                "'{$value}' is not an ISO-8601 date-time (expected e.g. 2026-03-11T09:00:00)",
            );
        }

        // Optional groups that didn't match are missing or "" in $m, so
        // "?? ''" plus the "!== ''" checks give them defaults.
        $year = (int) $m['year'];
        $month = (int) $m['month'];
        $day = (int) $m['day'];
        $hour = (int) ($m['hour'] ?? 0);
        $minute = (int) ($m['minute'] ?? 0);
        $second = (int) (($m['second'] ?? '') !== '' ? $m['second'] : 0);
        // Pad or cut the fraction to exactly 6 digits (microseconds, the
        // precision of both PHP and PostgreSQL). ".5" means 500000 µs.
        $micro = (int) substr(str_pad($m['fraction'] ?? '', 6, '0'), 0, 6);
        $offset = $m['offset'] ?? '';

        // 2. Range: is it a real calendar date and clock time?
        // checkdate() knows month lengths and leap years (2026-02-29 is false).
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidArgumentException("'{$value}' is not a real date and time");
        }

        // The parts, rebuilt in one fixed format for createFromFormat below.
        $wallClock = sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $hour, $minute, $second, $micro);

        // 3a. An explicit offset ("Z" or "+13:00") states the exact moment,
        // so there's nothing to guess. DateTimeZone understands both forms.
        if ($offset !== '') {
            return $this->create($wallClock, $this->offsetZone($offset, $value))->setTimezone($this->utc);
        }

        // 3b. Local time: interpret the wall-clock reading in the
        // institution's time zone.
        $local = $this->create($wallClock, $this->localZone);

        // Gap check: format the result back as a wall-clock reading. If PHP
        // had to move the time (02:30 -> 03:30), the two no longer match,
        // so that local time never existed.
        if ($local->format('Y-m-d H:i:s.u') !== $wallClock) {
            throw new InvalidArgumentException(sprintf(
                "'%s' does not exist in %s: clocks skip that hour for daylight saving",
                $value,
                $this->localZone->getName(),
            ));
        }

        // Overlap check: one hour earlier (in real time), does the clock
        // show the same reading? Then this reading happened twice, and PHP
        // picked the second one. Use the earlier one instead.
        // NZ shifts by exactly one hour; zones with other shift sizes would
        // need a more general check.
        //
        // "One hour earlier" must be in real elapsed time: 3600 seconds off
        // the Unix timestamp (seconds since 1970-01-01 UTC, which has no
        // daylight saving). $local->modify('-1 hour') is NOT the same here:
        // PHP applies it to the wall clock and lands back on the same
        // ambiguous reading. A test in LocalDateTimeParserTest guards this.
        $hourEarlier = DateTimeImmutable::createFromFormat(
            'U.u', // "U" = Unix timestamp, "u" = microseconds
            sprintf('%d.%06d', $local->getTimestamp() - 3600, $micro),
        );
        // createFromFormat('U...') always gives a UTC result; view it in local time.
        $hourEarlier = $hourEarlier === false ? null : $hourEarlier->setTimezone($this->localZone);

        if ($hourEarlier !== null && $hourEarlier->format('Y-m-d H:i:s.u') === $wallClock) {
            $local = $hourEarlier;
        }

        return $local->setTimezone($this->utc);
    }

    /**
     * Turn an explicit offset ("Z", "+13:00" or "+1300") into a time zone.
     *
     * Real offsets run from -12:00 to +14:00. Anything outside that (like
     * "+99:99") is a bad date. Checking first matters, because
     * DateTimeZone's constructor would otherwise throw its own exception,
     * which validation doesn't expect.
     *
     * @param  string  $offset  The offset part that the pattern matched.
     * @param  string  $value  The whole original value, for the error message.
     */
    private function offsetZone(string $offset, string $value): DateTimeZone
    {
        if ($offset === 'Z') {
            return $this->utc;
        }

        // Remove the optional colon, then read "+hhmm" as sign, hours, minutes.
        $digits = str_replace(':', '', $offset);
        $hours = (int) substr($digits, 1, 2);
        $minutes = (int) substr($digits, 3, 2);

        if ($hours > 14 || $minutes > 59) {
            throw new InvalidArgumentException("'{$value}' has an impossible UTC offset ({$offset})");
        }

        return new DateTimeZone($digits);
    }

    /**
     * Build a DateTimeImmutable from our fixed format.
     *
     * The "!" at the start of the format resets every field not in the
     * format to zero (otherwise PHP fills gaps from the current date and
     * time). "u" is microseconds.
     */
    private function create(string $wallClock, DateTimeZone $zone): DateTimeImmutable
    {
        $result = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $wallClock, $zone);

        // Can't happen after the checks above, but createFromFormat's
        // return type includes false, and strict code handles it.
        if ($result === false) {
            throw new InvalidArgumentException("'{$wallClock}' could not be read as a date");
        }

        return $result;
    }
}
