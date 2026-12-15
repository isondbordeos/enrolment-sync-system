<?php

declare(strict_types=1);

namespace App\Import\Csv;

use App\Import\Columns;
use App\Import\ImportFileException;
use Generator;
use LogicException;

/**
 * Reads an enrolments CSV file one row at a time.
 *
 * MEMORY: the brief requires a 200,000-row file to import within PHP's
 * 128 MB limit. Loading the whole file into an array would take several
 * hundred MB, so this reader never does. records() is a "generator": each
 * loop iteration reads one row from disk, hands it over, and forgets it.
 * Memory use stays the same whether the file has 10 rows or 10 million.
 *
 * MESSY FILES: the files "come from several exporting systems", so the
 * reader copes with:
 *   - a UTF-8 byte-order mark (BOM), as Excel writes;
 *   - UTF-16 files (Excel's "Unicode text"), with or without a BOM;
 *   - Windows-1252 / Latin-1 text (e.g. "José" saved by an older system);
 *   - comma, semicolon, tab or pipe delimiters (European Excel uses ";");
 *   - Windows (CRLF) or Unix (LF) line endings;
 *   - quoted fields containing delimiters, quotes ("") or line breaks;
 *   - header names in any case or spacing ("First Name" = "first_name"),
 *     in any order, with extra columns;
 *   - blank lines and short rows.
 *
 * Problems that make the whole file unusable (missing, empty, a required
 * column missing, not a text file) throw ImportFileException when the file
 * is opened. Problems in single rows are left to validation.
 */
final class CsvReader
{
    /** Delimiters we try, in order of preference when counts tie. */
    private const array DELIMITERS = [',', ';', "\t", '|'];

    /** The UTF-8 byte-order mark: 3 invisible bytes some editors put at the start. */
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    /** True once records() has started: a file is read once, top to bottom. */
    private bool $started = false;

    /**
     * Private: use CsvReader::open(), which checks the file and reads the
     * header before an object exists. So every CsvReader is in a valid state.
     *
     * @param  resource  $handle  The open file, positioned just after the header row.
     * @param  string  $delimiter  The detected delimiter.
     * @param  list<string>  $columns  Normalised header names, in file order.
     * @param  string  $encoding  The detected encoding, for display ("UTF-8", "UTF-16LE"...).
     */
    private function __construct(
        private $handle,
        private readonly string $delimiter,
        private readonly array $columns,
        private readonly string $encoding,
    ) {}

    /**
     * Open a CSV file and read its header row.
     *
     * @param  string  $path  Path to the file.
     * @param  list<string>  $requiredColumns  Header names that must be present.
     *
     * @throws ImportFileException If the file can't be used at all.
     */
    public static function open(string $path, array $requiredColumns = Columns::REQUIRED): self
    {
        // Check the common problems first, so each gets its own clear message.
        if (is_dir($path)) {
            throw new ImportFileException("'{$path}' is a directory, not a file.");
        }
        if (! is_file($path)) {
            throw new ImportFileException("File not found: {$path}");
        }
        if (! is_readable($path)) {
            throw new ImportFileException("File is not readable: {$path}");
        }

        // "rb" = read-only, binary (no line-ending translation on Windows).
        // "@" silences PHP's warning: we report the failure ourselves.
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportFileException("File could not be opened: {$path}");
        }

        $encoding = self::detectEncoding($handle);

        // UTF-16 uses 2 bytes per character, so it can't be parsed as UTF-8
        // directly. A "stream filter" converts the bytes to UTF-8 as they're
        // read, so everything below only ever sees UTF-8.
        if ($encoding === 'UTF-16LE' || $encoding === 'UTF-16BE') {
            stream_filter_append($handle, "convert.iconv.{$encoding}/UTF-8", STREAM_FILTER_READ);
        }

        // The first line is the header. fgets reads up to and including "\n".
        $headerLine = fgets($handle);
        if ($headerLine === false || trim($headerLine) === '') {
            fclose($handle);
            throw new ImportFileException('The file is empty: it has no header row.');
        }

        // Remove the UTF-8 BOM if there is one (a UTF-16 BOM becomes the same
        // bytes after conversion). Otherwise the first column would be named
        // "\xEF\xBB\xBFemail" and never match "email".
        if (str_starts_with($headerLine, self::UTF8_BOM)) {
            $headerLine = substr($headerLine, strlen(self::UTF8_BOM));
        }

        // A NUL byte never appears in a text CSV. It's what you see when
        // someone uploads an Excel workbook (.xlsx is a zip file) or a PDF.
        if (str_contains($headerLine, "\0")) {
            fclose($handle);
            throw new ImportFileException('This does not look like a CSV text file. If it is an Excel workbook, save it as CSV first.');
        }

        // Old Mac files end lines with "\r" alone, so fgets would return the
        // whole file as one "line". A "\r" not followed by "\n" before the
        // end of the line gives that away. These are rare, so we reject them
        // with a clear message rather than guess.
        if (preg_match('/\r(?!\n|$)/', $headerLine) === 1) {
            fclose($handle);
            throw new ImportFileException('The file uses old Mac (CR-only) line endings. Save it with Windows or Unix line endings.');
        }

        $headerLine = rtrim($headerLine, "\r\n");
        $delimiter = self::detectDelimiter($headerLine);

        // str_getcsv splits one line of CSV text into fields. The last
        // argument ('') turns off PHP's non-standard backslash escape, so
        // quoting follows RFC 4180 (a quote inside a field is written "").
        $rawHeader = str_getcsv($headerLine, $delimiter, '"', '');
        $columns = array_map(
            static fn (?string $name): string => self::normaliseHeader(self::toUtf8($name ?? '')),
            $rawHeader,
        );

        self::checkColumns($columns, $requiredColumns, $handle);

        return new self($handle, $delimiter, $columns, $encoding);
    }

    /**
     * Read the data rows, one at a time.
     *
     * Used in a foreach: `foreach ($reader->records() as $record) { ... }`.
     * "yield" hands one record to the loop and pauses this function until
     * the loop asks for the next one. That pausing is what keeps memory flat.
     *
     * Blank lines are skipped but still counted, so line numbers keep
     * matching the file's own rows (see DECISIONS.md).
     *
     * @return Generator<int, CsvRecord>
     */
    public function records(): Generator
    {
        // A generator can only run once, and the file position has moved.
        // Refusing a second pass turns a confusing bug into a clear error.
        if ($this->started) {
            throw new LogicException('CsvReader::records() can only be read once. Open the file again.');
        }
        $this->started = true;

        $line = 0;

        // fgetcsv reads one CSV record. A quoted field can contain line
        // breaks, so one record may span several physical lines. It returns
        // false at the end of the file.
        while (($fields = fgetcsv($this->handle, null, $this->delimiter, '"', '')) !== false) {
            $line++;

            // A completely blank line comes back as [null]. Whitespace-only
            // lines are blank too, even though fgetcsv sees one field.
            if ($fields === [null] || (count($fields) === 1 && trim((string) $fields[0]) === '')) {
                continue;
            }

            yield new CsvRecord($line, $this->mapToColumns($fields));
        }
    }

    /** @return list<string> The normalised header names, in file order. */
    public function columns(): array
    {
        return $this->columns;
    }

    /** The detected delimiter: ",", ";", "\t" or "|". */
    public function delimiter(): string
    {
        return $this->delimiter;
    }

    /** The detected encoding: "UTF-8", "UTF-16LE" or "UTF-16BE" (Windows-1252 is fixed field by field). */
    public function encoding(): string
    {
        return $this->encoding;
    }

    /**
     * Close the file when the reader is no longer used. PHP calls
     * __destruct() automatically when the last reference to the object goes away.
     */
    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /**
     * Turn a row's list of fields into column name => value.
     *
     *  - A short row (fewer fields than columns): the missing values become
     *    "", and validation reports them as missing.
     *  - A long row (more fields than columns): the extra fields have no
     *    column name, so they're ignored. Usually it's an unquoted comma in
     *    the last, free-text column (see DECISIONS.md).
     *  - A column name that appears twice: the first one wins.
     *
     * @param  array<int, string|null>  $fields
     * @return array<string, string>
     */
    private function mapToColumns(array $fields): array
    {
        $values = [];
        foreach ($this->columns as $index => $column) {
            // Skip unnamed columns (e.g. from a trailing delimiter in the
            // header) and later duplicates.
            if ($column === '' || array_key_exists($column, $values)) {
                continue;
            }
            $values[$column] = self::toUtf8((string) ($fields[$index] ?? ''));
        }

        return $values;
    }

    /**
     * Work out the file's encoding from its first bytes, then rewind.
     *
     * A BOM states the encoding outright. Without one, UTF-16 shows itself
     * through NUL bytes: plain English text in UTF-16LE is "e\0m\0a\0...".
     * Anything else is read as UTF-8, and toUtf8() repairs single-byte
     * (Windows-1252) values one field at a time.
     *
     * @param  resource  $handle
     */
    private static function detectEncoding($handle): string
    {
        $start = (string) fread($handle, 4);
        rewind($handle); // Back to the start: the BOM is handled by the caller.

        return match (true) {
            str_starts_with($start, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($start, "\xFE\xFF") => 'UTF-16BE',
            strlen($start) >= 2 && $start[0] !== "\0" && $start[1] === "\0" => 'UTF-16LE',
            strlen($start) >= 2 && $start[0] === "\0" && $start[1] !== "\0" => 'UTF-16BE',
            default => 'UTF-8',
        };
    }

    /**
     * Guess the delimiter from the header row: the candidate that appears
     * most often wins. The header is the most reliable line for this, since
     * it's short, never empty, and holds at least nine column names. On a
     * tie, or if none appears, the earlier candidate in DELIMITERS wins
     * (comma first).
     */
    private static function detectDelimiter(string $headerLine): string
    {
        $best = self::DELIMITERS[0];
        $bestCount = 0;

        foreach (self::DELIMITERS as $candidate) {
            $count = substr_count($headerLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * "First Name" / " FIRST-NAME " / "first_name" -> "first_name".
     * Lowercase, trim, and turn spaces and hyphens into underscores.
     */
    private static function normaliseHeader(string $name): string
    {
        $name = mb_strtolower(trim($name), 'UTF-8');

        return (string) preg_replace('/[\s\-]+/u', '_', $name);
    }

    /**
     * Check the header has every required column, each exactly once.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $required
     * @param  resource  $handle  Closed before throwing, so no file handle leaks.
     */
    private static function checkColumns(array $columns, array $required, $handle): void
    {
        // array_diff: values in the first array that aren't in the second.
        $missing = array_values(array_diff($required, $columns));
        if ($missing !== []) {
            fclose($handle);
            throw new ImportFileException(sprintf(
                'Missing required column(s): %s. Found: %s.',
                implode(', ', $missing),
                implode(', ', array_filter($columns, static fn (string $c): bool => $c !== '')) ?: '(none)',
            ));
        }

        // array_count_values: how many times each name appears.
        foreach (array_count_values($columns) as $name => $count) {
            if ($count > 1 && in_array($name, $required, true)) {
                fclose($handle);
                throw new ImportFileException("Column '{$name}' appears {$count} times in the header, so it's unclear which to use.");
            }
        }
    }

    /**
     * Make sure a value is valid UTF-8.
     *
     * Bytes that aren't valid UTF-8 almost always come from a Windows-1252
     * (Western European) export, e.g. "é" saved as the single byte 0xE9.
     * Converting from Windows-1252 recovers the right characters. Checking
     * each field separately also copes with files that mix both encodings.
     */
    private static function toUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
