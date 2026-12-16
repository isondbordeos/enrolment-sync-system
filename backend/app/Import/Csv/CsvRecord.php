<?php

declare(strict_types=1);

namespace App\Import\Csv;

final readonly class CsvRecord
{
    public function __construct(
        public int $line,
        public array $values,
    ) {}

    public function get(string $column): string
    {
        return $this->values[$column] ?? '';
    }
}
