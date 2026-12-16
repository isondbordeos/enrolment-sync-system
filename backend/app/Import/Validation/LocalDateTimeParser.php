<?php

declare(strict_types=1);

namespace App\Import\Validation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class LocalDateTimeParser
{
    private const string PATTERN = '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})'
        .'(?:[T ](?<hour>\d{2}):(?<minute>\d{2})(?::(?<second>\d{2})(?:[.,](?<fraction>\d{1,9}))?)?'
        .'(?<offset>Z|[+-]\d{2}:?\d{2})?)?$/';

    private readonly DateTimeZone $localZone;

    private readonly DateTimeZone $utc;

    public function __construct(string $timezone = 'Pacific/Auckland')
    {
        $this->localZone = new DateTimeZone($timezone);
        $this->utc = new DateTimeZone('UTC');
    }

    public function parse(string $value): DateTimeImmutable
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidArgumentException(
                "'{$value}' is not an ISO-8601 date-time (expected e.g. 2026-03-11T09:00:00)",
            );
        }

        $year = (int) $m['year'];
        $month = (int) $m['month'];
        $day = (int) $m['day'];
        $hour = (int) ($m['hour'] ?? 0);
        $minute = (int) ($m['minute'] ?? 0);
        $second = (int) (($m['second'] ?? '') !== '' ? $m['second'] : 0);
        $micro = (int) substr(str_pad($m['fraction'] ?? '', 6, '0'), 0, 6);
        $offset = $m['offset'] ?? '';

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidArgumentException("'{$value}' is not a real date and time");
        }

        $wallClock = sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $hour, $minute, $second, $micro);

        if ($offset !== '') {
            return $this->create($wallClock, $this->offsetZone($offset, $value))->setTimezone($this->utc);
        }

        $local = $this->create($wallClock, $this->localZone);

        if ($local->format('Y-m-d H:i:s.u') !== $wallClock) {
            throw new InvalidArgumentException(sprintf(
                "'%s' does not exist in %s: clocks skip that hour for daylight saving",
                $value,
                $this->localZone->getName(),
            ));
        }

        $hourEarlier = DateTimeImmutable::createFromFormat(
            'U.u',
            sprintf('%d.%06d', $local->getTimestamp() - 3600, $micro),
        );
        $hourEarlier = $hourEarlier === false ? null : $hourEarlier->setTimezone($this->localZone);

        if ($hourEarlier !== null && $hourEarlier->format('Y-m-d H:i:s.u') === $wallClock) {
            $local = $hourEarlier;
        }

        return $local->setTimezone($this->utc);
    }

    private function offsetZone(string $offset, string $value): DateTimeZone
    {
        if ($offset === 'Z') {
            return $this->utc;
        }

        $digits = str_replace(':', '', $offset);
        $hours = (int) substr($digits, 1, 2);
        $minutes = (int) substr($digits, 3, 2);

        if ($hours > 14 || $minutes > 59) {
            throw new InvalidArgumentException("'{$value}' has an impossible UTC offset ({$offset})");
        }

        return new DateTimeZone($digits);
    }

    private function create(string $wallClock, DateTimeZone $zone): DateTimeImmutable
    {
        $result = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $wallClock, $zone);

        if ($result === false) {
            throw new InvalidArgumentException("'{$wallClock}' could not be read as a date");
        }

        return $result;
    }
}
