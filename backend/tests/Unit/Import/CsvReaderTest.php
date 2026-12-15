<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Csv\CsvReader;
use App\Import\Csv\CsvRecord;
use App\Import\ImportFileException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the CSV reader: the many shapes a "CSV file" comes in.
 *
 * Each test writes a small file with exactly the bytes it needs (a BOM, CRLF
 * line endings, UTF-16...) and checks what the reader makes of it.
 */
final class CsvReaderTest extends TestCase
{
    use TempFiles;

    /** The required header, in the brief's order. */
    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** One valid data row matching HEADER. */
    private const string ROW = 'jane@example.com,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00';

    // --- The happy path ------------------------------------------------------

    #[Test]
    public function it_reads_rows_keyed_by_column_name(): void
    {
        $records = $this->read(self::HEADER."\n".self::ROW."\n");

        $this->assertCount(1, $records);
        $this->assertSame(1, $records[0]->line, 'the first row after the header is line 1');
        $this->assertSame('jane@example.com', $records[0]->get('email'));
        $this->assertSame('2026-02-11T08:00:00', $records[0]->get('source_updated_at'));
    }

    #[Test]
    public function it_reads_the_starter_sample_file(): void
    {
        // The real sample: CRLF line endings, an extra "notes" column.
        $reader = CsvReader::open(dirname(__DIR__, 3).'/sample/enrolments_sample.csv');
        $records = iterator_to_array($reader->records(), false);

        $this->assertCount(36, $records);
        $this->assertSame(36, $records[35]->line);
        $this->assertContains('notes', $reader->columns());
        // CRLF: the "\r" must not stick to the last value of each line.
        $this->assertSame('', $records[0]->get('notes'));
        $this->assertSame('2026-02-11T08:00:00', $records[0]->get('source_updated_at'));
    }

    #[Test]
    public function a_file_with_only_a_header_has_no_rows(): void
    {
        $this->assertSame([], $this->read(self::HEADER."\n"));
    }

    // --- Encodings -------------------------------------------------------------

    #[Test]
    public function it_strips_a_utf8_byte_order_mark(): void
    {
        // Without stripping, the first column would be "\xEF\xBB\xBFemail".
        $records = $this->read("\xEF\xBB\xBF".self::HEADER."\n".self::ROW."\n");

        $this->assertSame('jane@example.com', $records[0]->get('email'));
    }

    #[Test]
    public function it_reads_utf16_little_endian_with_a_bom(): void
    {
        // Excel's "Unicode Text" export. mb_convert_encoding produces the
        // UTF-16 bytes; "\xFF\xFE" is the little-endian BOM.
        $utf8 = self::HEADER."\r\n".str_replace('Jane,Doe', 'José,Pōtae', self::ROW)."\r\n";
        $path = $this->tempFile("\xFF\xFE".mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8'));

        $reader = CsvReader::open($path);
        $records = iterator_to_array($reader->records(), false);

        $this->assertSame('UTF-16LE', $reader->encoding());
        $this->assertSame('José', $records[0]->get('first_name'));
        $this->assertSame('Pōtae', $records[0]->get('last_name'));
    }

    #[Test]
    public function it_reads_utf16_without_a_bom(): void
    {
        $utf8 = self::HEADER."\n".self::ROW."\n";
        $reader = CsvReader::open($this->tempFile(mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8')));

        $this->assertSame('UTF-16LE', $reader->encoding());
        $this->assertSame('jane@example.com', iterator_to_array($reader->records(), false)[0]->get('email'));
    }

    #[Test]
    public function it_repairs_windows_1252_text(): void
    {
        // "\xE9" is "é" in Windows-1252, but on its own it's invalid UTF-8.
        $records = $this->read(self::HEADER."\n".str_replace('Jane', "Ren\xE9e", self::ROW)."\n");

        $this->assertSame('Renée', $records[0]->get('first_name'));
    }

    // --- Delimiters and quoting --------------------------------------------------

    #[Test]
    public function it_detects_semicolons(): void
    {
        // European Excel uses ";" because "," is the decimal separator there.
        $records = $this->read(str_replace(',', ';', self::HEADER."\n".self::ROW."\n"));

        $this->assertSame('Doe', $records[0]->get('last_name'));
    }

    #[Test]
    public function it_detects_tabs(): void
    {
        $records = $this->read(str_replace(',', "\t", self::HEADER."\n".self::ROW."\n"));

        $this->assertSame('CS101', $records[0]->get('course_code'));
    }

    #[Test]
    public function it_handles_quoted_fields_with_commas_quotes_and_line_breaks(): void
    {
        // RFC 4180 quoting: a field in quotes may contain the delimiter, a
        // line break, and a quote written twice ("").
        $row = '"jane@example.com","Jane ""JJ""","Doe, Jr","CS101",student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,"line one'."\n".'line two"';
        $records = $this->read(self::HEADER.",notes\n".$row."\n".self::ROW.",\n");

        $this->assertCount(2, $records);
        $this->assertSame('Jane "JJ"', $records[0]->get('first_name'));
        $this->assertSame('Doe, Jr', $records[0]->get('last_name'));
        $this->assertSame("line one\nline two", $records[0]->get('notes'));
        // The second record spans one line, but it's still data row 2.
        $this->assertSame(2, $records[1]->line);
    }

    #[Test]
    public function a_backslash_is_not_an_escape_character(): void
    {
        // PHP's default CSV escape is "\", which would mis-read this field.
        // Standard CSV has no backslash escaping.
        $records = $this->read(self::HEADER.",notes\n".self::ROW.',"C:\\temp\\"'."\n");

        $this->assertSame('C:\\temp\\', $records[0]->get('notes'));
    }

    // --- Header variations -----------------------------------------------------

    #[Test]
    public function headers_are_matched_by_name_in_any_order_case_and_spacing(): void
    {
        $header = 'Status,Source Updated At,ROLE,course-code,Last Name,First Name,EMAIL,ends_at,Starts_At';
        $row = 'active,2026-02-11T08:00:00,student,CS101,Doe,Jane,jane@example.com,2026-11-11T17:00:00,2026-03-11T09:00:00';

        $records = $this->read($header."\n".$row."\n");

        $this->assertSame('jane@example.com', $records[0]->get('email'));
        $this->assertSame('Doe', $records[0]->get('last_name'));
        $this->assertSame('2026-02-11T08:00:00', $records[0]->get('source_updated_at'));
    }

    // --- Messy rows --------------------------------------------------------------

    #[Test]
    public function blank_lines_are_skipped_but_still_counted(): void
    {
        $records = $this->read(self::HEADER."\n".self::ROW."\n\n   \n".self::ROW."\n");

        $this->assertCount(2, $records);
        // Lines 2 and 3 were blank, so the second record is line 4. Line
        // numbers keep matching the file.
        $this->assertSame([1, 4], array_map(static fn (CsvRecord $r): int => $r->line, $records));
    }

    #[Test]
    public function a_short_row_gets_empty_values_for_missing_columns(): void
    {
        $records = $this->read(self::HEADER."\njane@example.com,Jane\n");

        $this->assertSame('Jane', $records[0]->get('first_name'));
        $this->assertSame('', $records[0]->get('last_name'));
        $this->assertSame('', $records[0]->get('source_updated_at'));
    }

    #[Test]
    public function extra_fields_beyond_the_header_are_ignored(): void
    {
        $records = $this->read(self::HEADER."\n".self::ROW.",surplus,values\n");

        $this->assertSame('2026-02-11T08:00:00', $records[0]->get('source_updated_at'));
        $this->assertCount(9, $records[0]->values);
    }

    // --- Files that can't be imported at all -------------------------------------

    #[Test]
    public function a_missing_file_is_reported(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('File not found: /no/such/file.csv');

        CsvReader::open('/no/such/file.csv');
    }

    #[Test]
    public function a_directory_is_reported(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('is a directory');

        CsvReader::open(sys_get_temp_dir());
    }

    #[Test]
    public function an_empty_file_is_reported(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('The file is empty');

        CsvReader::open($this->tempFile(''));
    }

    #[Test]
    public function missing_columns_are_named(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('Missing required column(s): role, status.');

        CsvReader::open($this->tempFile("email,first_name,last_name,course_code,starts_at,ends_at,source_updated_at\n"));
    }

    #[Test]
    public function a_duplicated_required_column_is_reported(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage("Column 'email' appears 2 times");

        CsvReader::open($this->tempFile(self::HEADER.",Email\n"));
    }

    #[Test]
    public function a_binary_file_is_reported(): void
    {
        // An .xlsx file is a zip archive: it starts with "PK" and has NUL bytes.
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('does not look like a CSV text file');

        CsvReader::open($this->tempFile("PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00", '.xlsx'));
    }

    #[Test]
    public function old_mac_line_endings_are_reported(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('CR-only');

        CsvReader::open($this->tempFile(self::HEADER."\r".self::ROW."\r"));
    }

    #[Test]
    public function records_can_only_be_read_once(): void
    {
        $reader = CsvReader::open($this->tempFile(self::HEADER."\n".self::ROW."\n"));
        iterator_to_array($reader->records());

        $this->expectException(LogicException::class);
        // A generator's code only starts running when it's iterated, so
        // iterate again to trigger the check.
        iterator_to_array($reader->records());
    }

    /**
     * Helper: write $contents to a temp file, open it and return every record.
     * iterator_to_array runs the generator to the end and collects the results.
     * Fine for tiny test files; real imports never do this (it would load every row).
     *
     * @return list<CsvRecord>
     */
    private function read(string $contents): array
    {
        return iterator_to_array(CsvReader::open($this->tempFile($contents))->records(), false);
    }
}
