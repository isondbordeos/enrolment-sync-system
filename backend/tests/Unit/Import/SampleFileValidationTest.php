<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Csv\CsvReader;
use App\Import\Reason;
use App\Import\Validation\RowValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Reader + validator together, on the real starter sample file.
 *
 * Expected results, worked out by reading the sample by hand:
 *  - line 5:  john@example.com@example.com  -> invalid_email
 *  - line 10: user10 has an empty last_name -> missing_field
 *  - every other line passes validation. (Line 16, USER15@EXAMPLE.COM, is
 *    valid on its own; its role conflict with line 15 is a cross-row check
 *    that comes in step 4.)
 */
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

        // Every line is Ok, except the two known bad ones.
        $expected = array_fill(1, 36, Reason::Ok);
        $expected[5] = Reason::InvalidEmail;
        $expected[10] = Reason::MissingField;

        $this->assertSame($expected, $reasons);
    }
}
