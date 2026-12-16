<?php

declare(strict_types=1);

$options = getopt('', ['rows::', 'out::', 'seed::', 'changed::']);
$rows = (int) ($options['rows'] ?? 200_000);
$seed = (string) ($options['seed'] ?? '1');
$changedPercent = (float) ($options['changed'] ?? 0);
$outPath = $options['out'] ?? 'php://stdout';

if ($rows < 0 || $changedPercent < 0 || $changedPercent > 100) {
    fwrite(STDERR, "Usage: php scripts/generate-enrolments.php [--rows=N] [--out=PATH] [--seed=S] [--changed=PERCENT]\n");
    exit(2);
}

$out = fopen((string) $outPath, 'wb');
if ($out === false) {
    fwrite(STDERR, "Cannot write to {$outPath}\n");
    exit(1);
}

function roll(string $seed, int $row, string $purpose): int
{
    return crc32("{$seed}|{$row}|{$purpose}") % 1000;
}

function pick(array $list, string $seed, int $row, string $purpose): mixed
{
    return $list[crc32("{$seed}|{$row}|{$purpose}") % count($list)];
}

const FIRST_NAMES = ['Aroha', 'Linh', 'Omar', 'Mei', 'Minh', 'John', 'Sione', 'Priya', 'José', 'Zoë', 'Chloé', 'Liam', 'Ngaio', 'Hēmi', 'Fatima', 'Wei'];
const LAST_NAMES = ['Smith', 'Nakamura', 'Doe', "O'Brien", 'Ngata', 'Patel', 'Müller', 'Tūhoe', 'van der Berg', 'Kim', 'García', 'Wong', 'Taufa', 'MacDonald'];
const ROLES = ['student', 'student', 'student', 'student', 'teacher', 'assistant'];

const COURSES = 400;

const ROWS_PER_PERSON = 4;

function normalRow(string $seed, int $i, float $changedPercent): array
{
    $person = intdiv($i, ROWS_PER_PERSON);
    $k = $i % ROWS_PER_PERSON;
    $course = ($person * 13 + $k * 101) % COURSES;

    $day = (new DateTimeImmutable('2026-02-01'))->modify('+'.(crc32("{$seed}|c{$course}") % 60).' days');
    $start = $day->format('Y-m-d').'T09:00:00';
    $end = $day->modify('+8 months')->format('Y-m-d').'T17:00:00';

    $first = pick(FIRST_NAMES, $seed, $person, 'first');
    $last = pick(LAST_NAMES, $seed, $person, 'last');
    $email = "user{$person}@example.test";

    $row = [
        'email' => $email,
        'first_name' => $first,
        'last_name' => $last,
        'course_code' => sprintf('CRS%03d', $course),
        'role' => pick(ROLES, $seed, $i, 'role'),
        'starts_at' => $start,
        'ends_at' => $end,
        'status' => roll($seed, $i, 'status') < 900 ? 'active' : 'suspended',
        'source_updated_at' => $day->modify('-10 days')->format('Y-m-d').'T08:00:00',
    ];

    if ($changedPercent > 0 && roll($seed, $i, 'changed') < $changedPercent * 10) {
        $row['status'] = $row['status'] === 'active' ? 'suspended' : 'active';
        $row['source_updated_at'] = $day->modify('+20 days')->format('Y-m-d').'T08:00:00';
    }

    $mess = roll($seed, $i, 'mess');
    if ($mess < 30) {
        $row['email'] = '  '.strtoupper($email).' ';
    } elseif ($mess < 60) {
        $row['first_name'] = mb_strtoupper($first);
        $row['last_name'] = mb_strtoupper($last);
    }

    return $row;
}

$header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'];
fputcsv($out, $header, escape: '');

$previous = null;

for ($i = 0; $i < $rows; $i++) {
    $row = normalRow($seed, $i, $changedPercent);
    $kind = roll($seed, $i, 'kind');

    if ($kind < 10) {
        $row['email'] = 'user'.$i.'@@example.test';
    } elseif ($kind < 20) {
        $row['last_name'] = '';
    } elseif ($kind < 25) {
        $row['starts_at'] = '2026-02-30T09:00:00';
    } elseif ($kind < 30) {
        [$row['starts_at'], $row['ends_at']] = [$row['ends_at'], $row['starts_at']];
    } elseif ($kind < 35 && $previous !== null) {
        $row = $previous;
    } elseif ($kind < 40 && $previous !== null) {
        $row = $previous;
        $row['source_updated_at'] = '2025-01-01T08:00:00';
    } elseif ($kind < 42 && $previous !== null) {
        $row = $previous;
        $row['role'] = $row['role'] === 'teacher' ? 'student' : 'teacher';
    } else {
        $previous = $row;
    }

    fputcsv($out, array_values($row), escape: '');
}

fclose($out);
