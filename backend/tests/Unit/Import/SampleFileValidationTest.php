<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Csv\CsvReader;
use App\Import\Reason;
use App\Import\Validation\RowValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SampleFileValidationTest extends TestCase
{
    #[Test]
    public function the_sample_file_validates_as_expected(): void
    {
        $reader = CsvReader::open(dirname(__DIR__, 3).'/sample/enrolments_sample.csv');
        $validator = new RowValidator;

        $reasons = [];
        foreach ($reader->records() as $record) {
            $reasons[$record->line] = $validator->validate($record)->reason();
        }

        $expected = array_fill(1, 36, Reason::Ok);
        $expected[5] = Reason::InvalidEmail;
        $expected[10] = Reason::MissingField;

        $this->assertSame($expected, $reasons);
    }
}
