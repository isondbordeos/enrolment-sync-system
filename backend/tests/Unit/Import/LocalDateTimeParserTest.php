<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Validation\LocalDateTimeParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for converting the CSV's Pacific/Auckland local times to UTC.
 *
 * New Zealand's daylight saving dates used below (2026):
 *  - Starts: Sunday 27 September, 02:00 NZST -> 03:00 NZDT (a 1-hour gap).
 *  - Ends:   Sunday 5 April, 03:00 NZDT -> 02:00 NZST (a 1-hour overlap).
 * NZST (standard time) is UTC+12; NZDT (daylight time) is UTC+13.
 */
final class LocalDateTimeParserTest extends TestCase
{
    /** @return array<string, array{string, string}> description => [input, expected UTC] */
    public static function validValues(): array
    {
        return [
            // March: daylight time, +13, so 09:00 local = 20:00 UTC the day before.
            'documented format, summer' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00.000000Z'],
            // July: standard time, +12.
            'winter' => ['2026-07-01T09:00:00', '2026-06-30T21:00:00.000000Z'],
            'space instead of T' => ['2026-03-11 09:00:00', '2026-03-10T20:00:00.000000Z'],
            'no seconds' => ['2026-03-11T09:00', '2026-03-10T20:00:00.000000Z'],
            'fractional seconds' => ['2026-03-11T09:00:00.5', '2026-03-10T20:00:00.500000Z'],
            'date only = local midnight' => ['2026-03-11', '2026-03-10T11:00:00.000000Z'],
            'leap day' => ['2028-02-29T12:00:00', '2028-02-28T23:00:00.000000Z'],
            // An explicit offset states the exact moment, so it's used as given.
            'explicit Z' => ['2026-03-11T09:00:00Z', '2026-03-11T09:00:00.000000Z'],
            'explicit offset' => ['2026-03-11T09:00:00+13:00', '2026-03-10T20:00:00.000000Z'],
            'explicit offset, no colon' => ['2026-03-11T09:00:00-0500', '2026-03-11T14:00:00.000000Z'],
            // Either side of the September gap.
            'just before the gap' => ['2026-09-27T01:59:59', '2026-09-26T13:59:59.000000Z'],
            'just after the gap' => ['2026-09-27T03:00:00', '2026-09-26T14:00:00.000000Z'],
            // The April overlap: 02:00-02:59 happens twice. We take the first
            // (still +13). This is the case PHP gets "wrong" on its own; see
            // the comment in LocalDateTimeParser::parse().
            'overlap start, first occurrence' => ['2026-04-05T02:00:00', '2026-04-04T13:00:00.000000Z'],
            'overlap middle, first occurrence' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00.000000Z'],
            'overlap end, first occurrence' => ['2026-04-05T02:59:59', '2026-04-04T13:59:59.000000Z'],
            // 03:00 that day only happens once, after the clocks went back (+12).
            'after the overlap' => ['2026-04-05T03:00:00', '2026-04-04T15:00:00.000000Z'],
        ];
    }

    #[Test]
    #[DataProvider('validValues')]
    public function it_converts_local_time_to_utc(string $input, string $expectedUtc): void
    {
        $result = (new LocalDateTimeParser)->parse($input);

        // The result must actually be in UTC, not just represent the right moment.
        $this->assertSame('UTC', $result->getTimezone()->getName());
        // "u" = microseconds, "\Z" = a literal Z.
        $this->assertSame($expectedUtc, $result->format('Y-m-d\TH:i:s.u\Z'));
    }

    /** @return array<string, array{string, string}> description => [input, part of the expected message] */
    public static function invalidValues(): array
    {
        return [
            'day/month order is ambiguous' => ['11/03/2026', 'not an ISO-8601 date-time'],
            'words' => ['next Tuesday', 'not an ISO-8601 date-time'],
            'two-digit year' => ['26-03-11T09:00:00', 'not an ISO-8601 date-time'],
            'trailing junk' => ['2026-03-11T09:00:00abc', 'not an ISO-8601 date-time'],
            'no such day' => ['2026-02-30T09:00:00', 'not a real date'],
            'not a leap year' => ['2026-02-29T09:00:00', 'not a real date'],
            'month 13' => ['2026-13-01T09:00:00', 'not a real date'],
            'hour 24' => ['2026-03-11T24:00:00', 'not a real date'],
            'minute 60' => ['2026-03-11T09:60:00', 'not a real date'],
            'impossible offset' => ['2026-03-11T09:00:00+99:00', 'impossible UTC offset'],
            // In the September gap: this local time never happened.
            'inside the DST gap' => ['2026-09-27T02:30:00', 'does not exist in Pacific/Auckland'],
            'start of the DST gap' => ['2026-09-27T02:00:00', 'does not exist in Pacific/Auckland'],
        ];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function it_rejects_invalid_values_with_a_clear_message(string $input, string $expectedMessage): void
    {
        // expectException must come BEFORE the code that throws: it tells
        // PHPUnit "the next exception is expected, so pass if it happens".
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new LocalDateTimeParser)->parse($input);
    }

    #[Test]
    public function the_error_message_quotes_the_bad_value(): void
    {
        // The user must be able to find the value in their file.
        $this->expectExceptionMessage("'2026-02-30T09:00:00'");

        (new LocalDateTimeParser)->parse('2026-02-30T09:00:00');
    }
}
