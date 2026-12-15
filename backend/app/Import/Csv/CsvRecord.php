<?php

declare(strict_types=1);

namespace App\Import\Csv;

/**
 * One data row read from the CSV file, before any validation.
 */
final readonly class CsvRecord
{
    /**
     * @param  int  $line  1-based data row number. The header is not counted,
     *                     so the first row after the header is line 1 (as
     *                     the brief's JSON output requires).
     * @param  array<string, string>  $values  Column name => value, for every
     *                                         column in the header. Columns
     *                                         missing from a short row are "".
     *                                         Always valid UTF-8.
     */
    public function __construct(
        public int $line,
        public array $values,
    ) {}

    /** The value of one column ("" if the column isn't in the file). */
    public function get(string $column): string
    {
        return $this->values[$column] ?? '';
    }
}
