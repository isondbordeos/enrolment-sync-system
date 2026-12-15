<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Validation\Normaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Normaliser: pure functions, so no database and no Laravel.
 * This class extends PHPUnit's plain TestCase (not Tests\TestCase, which
 * boots the whole application), so these tests run in milliseconds.
 *
 * Most tests use data providers: a table of "input => expected output",
 * with the test running once per row. Adding a new messy case means adding
 * one line to a table.
 */
final class NormaliserTest extends TestCase
{
    private Normaliser $normaliser;

    /** Runs before each test: a fresh object, so tests can't affect each other. */
    protected function setUp(): void
    {
        $this->normaliser = new Normaliser;
    }

    /** @return array<string, array{string, string}> description => [input, expected] */
    public static function emails(): array
    {
        return [
            'already normal' => ['user1@example.com', 'user1@example.com'],
            'uppercase (sample row 16)' => ['USER15@EXAMPLE.COM', 'user15@example.com'],
            'mixed case' => ['Jane.Doe@Example.Com', 'jane.doe@example.com'],
            'surrounding spaces' => ['  user@example.com  ', 'user@example.com'],
            'non-breaking space from Excel' => ["\u{00A0}user@example.com", 'user@example.com'],
            'zero-width space from copy-paste' => ["user@example.com\u{200B}", 'user@example.com'],
            // Gmail-only rules are deliberately NOT applied: on most
            // providers, a.b@ and ab@ are different mailboxes.
            'dots and plus tags kept' => ['a.b+tag@example.com', 'a.b+tag@example.com'],
        ];
    }

    #[Test]
    #[DataProvider('emails')]
    public function it_normalises_emails(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->normaliser->email($input));
    }

    /** @return array<string, array{string, bool}> */
    public static function emailValidity(): array
    {
        return [
            'simple' => ['user@example.com', true],
            'subdomain' => ['user@mail.school.nz', true],
            'plus tag' => ['user+course@example.com', true],
            'non-ASCII local part' => ['josé@example.com', true],
            'two @ signs (sample row 5)' => ['john@example.com@example.com', false],
            'no @' => ['jane.example.com', false],
            'no domain' => ['jane@', false],
            'no local part' => ['@example.com', false],
            'domain without a dot' => ['user@localhost', false],
            'space inside' => ['jane doe@example.com', false],
            'display-name form' => ['jane <jane@example.com>', false],
            'empty' => ['', false],
            'too long' => [str_repeat('a', 250).'@example.com', false],
        ];
    }

    #[Test]
    #[DataProvider('emailValidity')]
    public function it_validates_emails(string $email, bool $valid): void
    {
        $this->assertSame($valid, $this->normaliser->isValidEmail($email));
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'already fine' => ['Aroha', 'Aroha'],
            'all caps' => ['JANE', 'Jane'],
            'all lowercase' => ['jane', 'Jane'],
            'apostrophe, lowercase' => ["o'brien", "O'Brien"],
            'apostrophe, caps' => ["O'BRIEN", "O'Brien"],
            'curly apostrophe made straight' => ["O\u{2019}Brien", "O'Brien"],
            'hyphenated' => ['MARY-JANE', 'Mary-Jane'],
            'two words' => ['ANNA MARIA', 'Anna Maria'],
            // Mixed case is deliberate, so it's kept as typed.
            'mixed case kept: Mc' => ['McDonald', 'McDonald'],
            'mixed case kept: particles' => ['van der Berg', 'van der Berg'],
            'extra spaces collapsed' => ['  Mary   Jane  ', 'Mary Jane'],
            'tab inside' => ["Mary\tJane", 'Mary Jane'],
            // NFC: "o" + combining macron becomes the single character "ō".
            'decomposed macron composed' => ["Po\u{0304}tae", "P\u{014D}tae"],
            'macron, all caps' => ['NGĀTI', 'Ngāti'],
            'no letters: placeholder' => ['-', ''],
            'no letters: dots' => ['...', ''],
            'only spaces' => ['   ', ''],
            'empty' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('names')]
    public function it_normalises_names(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->normaliser->name($input));
    }

    #[Test]
    public function it_normalises_course_codes(): void
    {
        $this->assertSame('CS101', $this->normaliser->courseCode(' cs101 '));
        $this->assertSame('CS 101', $this->normaliser->courseCode('cs   101'));
    }

    #[Test]
    public function it_normalises_keywords(): void
    {
        $this->assertSame('student', $this->normaliser->keyword(' Student '));
        $this->assertSame('active', $this->normaliser->keyword('ACTIVE'));
    }

    #[Test]
    public function clean_removes_control_characters(): void
    {
        // "\x07" is the "bell" control character: junk from a broken export.
        $this->assertSame('abc', $this->normaliser->clean("a\x07bc"));
    }
}
