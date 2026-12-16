<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Validation\LocalDateTimeParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LocalDateTimeParserTest extends TestCase
{
    public static function validValues(): array
    {
        return [
            'documented format, summer' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00.000000Z'],
            'winter' => ['2026-07-01T09:00:00', '2026-06-30T21:00:00.000000Z'],
            'space instead of T' => ['2026-03-11 09:00:00', '2026-03-10T20:00:00.000000Z'],
            'no seconds' => ['2026-03-11T09:00', '2026-03-10T20:00:00.000000Z'],
            'fractional seconds' => ['2026-03-11T09:00:00.5', '2026-03-10T20:00:00.500000Z'],
            'date only = local midnight' => ['2026-03-11', '2026-03-10T11:00:00.000000Z'],
            'leap day' => ['2028-02-29T12:00:00', '2028-02-28T23:00:00.000000Z'],
            'explicit Z' => ['2026-03-11T09:00:00Z', '2026-03-11T09:00:00.000000Z'],
            'explicit offset' => ['2026-03-11T09:00:00+13:00', '2026-03-10T20:00:00.000000Z'],
            'explicit offset, no colon' => ['2026-03-11T09:00:00-0500', '2026-03-11T14:00:00.000000Z'],
            'just before the gap' => ['2026-09-27T01:59:59', '2026-09-26T13:59:59.000000Z'],
            'just after the gap' => ['2026-09-27T03:00:00', '2026-09-26T14:00:00.000000Z'],
            'overlap start, first occurrence' => ['2026-04-05T02:00:00', '2026-04-04T13:00:00.000000Z'],
            'overlap middle, first occurrence' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00.000000Z'],
            'overlap end, first occurrence' => ['2026-04-05T02:59:59', '2026-04-04T13:59:59.000000Z'],
            'after the overlap' => ['2026-04-05T03:00:00', '2026-04-04T15:00:00.000000Z'],
        ];
    }

    #[Test]
    #[DataProvider('validValues')]
    public function it_converts_local_time_to_utc(string $input, string $expectedUtc): void
    {
        $result = (new LocalDateTimeParser)->parse($input);

        $this->assertSame('UTC', $result->getTimezone()->getName());
        $this->assertSame($expectedUtc, $result->format('Y-m-d\TH:i:s.u\Z'));
    }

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
            'inside the DST gap' => ['2026-09-27T02:30:00', 'does not exist in Pacific/Auckland'],
            'start of the DST gap' => ['2026-09-27T02:00:00', 'does not exist in Pacific/Auckland'],
        ];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function it_rejects_invalid_values_with_a_clear_message(string $input, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new LocalDateTimeParser)->parse($input);
    }

    #[Test]
    public function the_error_message_quotes_the_bad_value(): void
    {
        $this->expectExceptionMessage("'2026-02-30T09:00:00'");

        (new LocalDateTimeParser)->parse('2026-02-30T09:00:00');
    }
}
