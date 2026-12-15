<?php

declare(strict_types=1);

/*
 * Generate a large, realistic enrolment CSV for scale testing.
 *
 *   php scripts/generate-enrolments.php --rows=200000 --out=/tmp/big.csv
 *   php scripts/generate-enrolments.php --rows=200000 --changed=10 --out=/tmp/big-v2.csv
 *
 * Options:
 *   --rows=N      Data rows to write (default 200000). The header is extra.
 *   --out=PATH    Where to write (default: standard output).
 *   --seed=S      Any text; a different seed gives different data (default "1").
 *   --changed=P   Percent of normal rows to change, as a later SIS export
 *                 would: status flipped, source_updated_at 30 days later.
 *                 Use it for a second file that produces "update" rows.
 *
 * The file mixes in, at fixed rates, every kind of row the importer must
 * handle: messy-but-valid values (spaces, capitals, accents), invalid emails,
 * missing fields, impossible dates, end before start, exact duplicates,
 * older copies (stale), and role conflicts.
 *
 * Deterministic: every value comes from a hash of (seed, row number), not
 * from a running random generator. So the same options always give the
 * same file, and --changed only alters the rows it picks: everything else
 * is byte-for-byte identical to the unchanged file.
 *
 * Memory: rows are written one at a time, so even millions of rows use
 * almost no memory.
 */

// --- Options -------------------------------------------------------------------

// getopt reads "--name=value" options from the command line.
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

// --- Deterministic "randomness" -----------------------------------------------

/**
 * A number from 0 to 999 that depends only on the seed, the row and a
 * purpose label. crc32 is a fast checksum: tiny input changes give very
 * different outputs, which is all we need here (not security).
 */
function roll(string $seed, int $row, string $purpose): int
{
    return crc32("{$seed}|{$row}|{$purpose}") % 1000;
}

/** Pick one element of a list, deterministically. */
function pick(array $list, string $seed, int $row, string $purpose): mixed
{
    return $list[crc32("{$seed}|{$row}|{$purpose}") % count($list)];
}

// --- Building blocks -----------------------------------------------------------------

const FIRST_NAMES = ['Aroha', 'Linh', 'Omar', 'Mei', 'Minh', 'John', 'Sione', 'Priya', 'José', 'Zoë', 'Chloé', 'Liam', 'Ngaio', 'Hēmi', 'Fatima', 'Wei'];
const LAST_NAMES = ['Smith', 'Nakamura', 'Doe', "O'Brien", 'Ngata', 'Patel', 'Müller', 'Tūhoe', 'van der Berg', 'Kim', 'García', 'Wong', 'Taufa', 'MacDonald'];
const ROLES = ['student', 'student', 'student', 'student', 'teacher', 'assistant']; // Mostly students, like real courses.

/** Number of different courses. Each person takes 4 of them. */
const COURSES = 400;

/** Rows per person: rows 0-3 are person 0, rows 4-7 person 1, and so on. */
const ROWS_PER_PERSON = 4;

/**
 * The "normal" (valid, unique) row number $i would be.
 *
 * Person p's k-th row is in course (p*13 + k*101) mod 400. For k = 0..3
 * those four courses always differ, so no (email, course) pair repeats by
 * accident: repeats only happen where we add them on purpose.
 *
 * @return array<string, string>
 */
function normalRow(string $seed, int $i, float $changedPercent): array
{
    $person = intdiv($i, ROWS_PER_PERSON);
    $k = $i % ROWS_PER_PERSON;
    $course = ($person * 13 + $k * 101) % COURSES;

    // Dates: courses start on one of 60 days in 2026, at 09:00 local time,
    // and end 8 months later at 17:00.
    $day = (new DateTimeImmutable('2026-02-01'))->modify('+'.(crc32("{$seed}|c{$course}") % 60).' days');
    $start = $day->format('Y-m-d').'T09:00:00';
    $end = $day->modify('+8 months')->format('Y-m-d').'T17:00:00';

    // Each person's details are derived from the person number, so all four
    // of their rows agree on their name.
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

    // A later export: some rows changed status and have a newer timestamp.
    if ($changedPercent > 0 && roll($seed, $i, 'changed') < $changedPercent * 10) {
        $row['status'] = $row['status'] === 'active' ? 'suspended' : 'active';
        $row['source_updated_at'] = $day->modify('+20 days')->format('Y-m-d').'T08:00:00';
    }

    // Messy but valid input, which the importer must normalise: ~3% each.
    $mess = roll($seed, $i, 'mess');
    if ($mess < 30) {
        $row['email'] = '  '.strtoupper($email).' ';
    } elseif ($mess < 60) {
        $row['first_name'] = mb_strtoupper($first);
        $row['last_name'] = mb_strtoupper($last);
    }

    return $row;
}

// --- Write the file --------------------------------------------------------------

$header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'];
fputcsv($out, $header, escape: '');

$previous = null; // The last normal row, used for duplicates/stale/conflicts.

for ($i = 0; $i < $rows; $i++) {
    $row = normalRow($seed, $i, $changedPercent);
    $kind = roll($seed, $i, 'kind'); // 0-999: decides if this row is "special".

    // Rates per 1,000 rows. Repeats need a previous row to copy.
    if ($kind < 10) {
        $row['email'] = 'user'.$i.'@@example.test';                  // 1.0% invalid_email
    } elseif ($kind < 20) {
        $row['last_name'] = '';                                        // 1.0% missing_field
    } elseif ($kind < 25) {
        $row['starts_at'] = '2026-02-30T09:00:00';                     // 0.5% bad_date
    } elseif ($kind < 30) {
        [$row['starts_at'], $row['ends_at']] = [$row['ends_at'], $row['starts_at']]; // 0.5% ends_before_start
    } elseif ($kind < 35 && $previous !== null) {
        $row = $previous;                                              // 0.5% duplicate_in_file
    } elseif ($kind < 40 && $previous !== null) {
        $row = $previous;                                              // 0.5% stale_source
        $row['source_updated_at'] = '2025-01-01T08:00:00';
    } elseif ($kind < 42 && $previous !== null) {
        $row = $previous;                                              // 0.2% role_conflict_in_file
        $row['role'] = $row['role'] === 'teacher' ? 'student' : 'teacher';
    } else {
        $previous = $row;
    }

    // array_values: write the values only, in header order.
    fputcsv($out, array_values($row), escape: '');
}

fclose($out);
