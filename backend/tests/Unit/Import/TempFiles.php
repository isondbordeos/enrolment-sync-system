<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use PHPUnit\Framework\Attributes\After;

/**
 * A trait for tests that need real files on disk (the CSV reader reads
 * files, not strings).
 *
 * A trait is a reusable set of methods. A test class that says
 * `use TempFiles;` gets these methods as if it had written them itself.
 */
trait TempFiles
{
    /** @var list<string> Files created by this test, deleted afterwards. */
    private array $tempFiles = [];

    /**
     * Write $contents to a new temporary file and return its path.
     * The contents are written byte-for-byte, so tests can include BOMs,
     * CRLF line endings or other encodings exactly.
     */
    protected function tempFile(string $contents, string $suffix = '.csv'): string
    {
        // tempnam() creates a unique empty "placeholder" file in the system
        // temp folder. We write to placeholder + suffix, and delete both later.
        $placeholder = (string) tempnam(sys_get_temp_dir(), 'sync-test-');
        $path = $placeholder.$suffix;
        file_put_contents($path, $contents);
        array_push($this->tempFiles, $placeholder, $path);

        return $path;
    }

    /**
     * PHPUnit's #[After] attribute runs this after every test (like
     * tearDown(), but a trait can't safely override tearDown()).
     */
    #[After]
    protected function deleteTempFiles(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path); // "@": no warning if a test already removed it
        }
        $this->tempFiles = [];
    }
}
