<?php

declare(strict_types=1);

namespace App\Import\Csv;

use App\Import\Columns;
use App\Import\ImportFileException;
use Generator;
use LogicException;

final class CsvReader
{
    private const array DELIMITERS = [',', ';', "\t", '|'];

    private const string UTF8_BOM = "\xEF\xBB\xBF";

    private bool $started = false;

    private function __construct(
        private $handle,
        private readonly string $delimiter,
        private readonly array $columns,
        private readonly string $encoding,
    ) {}

    public static function open(string $path, array $requiredColumns = Columns::REQUIRED): self
    {
        if (is_dir($path)) {
            throw new ImportFileException("'{$path}' is a directory, not a file.");
        }
        if (! is_file($path)) {
            throw new ImportFileException("File not found: {$path}");
        }
        if (! is_readable($path)) {
            throw new ImportFileException("File is not readable: {$path}");
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportFileException("File could not be opened: {$path}");
        }

        $encoding = self::detectEncoding($handle);

        if ($encoding === 'UTF-16LE' || $encoding === 'UTF-16BE') {
            stream_filter_append($handle, "convert.iconv.{$encoding}/UTF-8", STREAM_FILTER_READ);
        }

        $headerLine = fgets($handle);
        if ($headerLine === false || trim($headerLine) === '') {
            fclose($handle);
            throw new ImportFileException('The file is empty: it has no header row.');
        }

        if (str_starts_with($headerLine, self::UTF8_BOM)) {
            $headerLine = substr($headerLine, strlen(self::UTF8_BOM));
        }

        if (str_contains($headerLine, "\0")) {
            fclose($handle);
            throw new ImportFileException('This does not look like a CSV text file. If it is an Excel workbook, save it as CSV first.');
        }

        if (preg_match('/\r(?!\n|$)/', $headerLine) === 1) {
            fclose($handle);
            throw new ImportFileException('The file uses old Mac (CR-only) line endings. Save it with Windows or Unix line endings.');
        }

        $headerLine = rtrim($headerLine, "\r\n");
        $delimiter = self::detectDelimiter($headerLine);

        $rawHeader = str_getcsv($headerLine, $delimiter, '"', '');
        $columns = array_map(
            static fn (?string $name): string => self::normaliseHeader(self::toUtf8($name ?? '')),
            $rawHeader,
        );

        self::checkColumns($columns, $requiredColumns, $handle);

        return new self($handle, $delimiter, $columns, $encoding);
    }

    public function records(): Generator
    {
        if ($this->started) {
            throw new LogicException('CsvReader::records() can only be read once. Open the file again.');
        }
        $this->started = true;

        $line = 0;

        while (($fields = fgetcsv($this->handle, null, $this->delimiter, '"', '')) !== false) {
            $line++;

            if ($fields === [null] || (count($fields) === 1 && trim((string) $fields[0]) === '')) {
                continue;
            }

            yield new CsvRecord($line, $this->mapToColumns($fields));
        }
    }

    public function columns(): array
    {
        return $this->columns;
    }

    public function delimiter(): string
    {
        return $this->delimiter;
    }

    public function encoding(): string
    {
        return $this->encoding;
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    private function mapToColumns(array $fields): array
    {
        $values = [];
        foreach ($this->columns as $index => $column) {
            if ($column === '' || array_key_exists($column, $values)) {
                continue;
            }
            $values[$column] = self::toUtf8((string) ($fields[$index] ?? ''));
        }

        return $values;
    }

    private static function detectEncoding($handle): string
    {
        $start = (string) fread($handle, 4);
        rewind($handle);

        return match (true) {
            str_starts_with($start, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($start, "\xFE\xFF") => 'UTF-16BE',
            strlen($start) >= 2 && $start[0] !== "\0" && $start[1] === "\0" => 'UTF-16LE',
            strlen($start) >= 2 && $start[0] === "\0" && $start[1] !== "\0" => 'UTF-16BE',
            default => 'UTF-8',
        };
    }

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

    private static function normaliseHeader(string $name): string
    {
        $name = mb_strtolower(trim($name), 'UTF-8');

        return (string) preg_replace('/[\s\-]+/u', '_', $name);
    }

    private static function checkColumns(array $columns, array $required, $handle): void
    {
        $missing = array_values(array_diff($required, $columns));
        if ($missing !== []) {
            fclose($handle);
            throw new ImportFileException(sprintf(
                'Missing required column(s): %s. Found: %s.',
                implode(', ', $missing),
                implode(', ', array_filter($columns, static fn (string $c): bool => $c !== '')) ?: '(none)',
            ));
        }

        foreach (array_count_values($columns) as $name => $count) {
            if ($count > 1 && in_array($name, $required, true)) {
                fclose($handle);
                throw new ImportFileException("Column '{$name}' appears {$count} times in the header, so it's unclear which to use.");
            }
        }
    }

    private static function toUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
