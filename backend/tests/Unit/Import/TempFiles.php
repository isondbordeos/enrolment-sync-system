<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use PHPUnit\Framework\Attributes\After;

trait TempFiles
{
    private array $tempFiles = [];

    protected function tempFile(string $contents, string $suffix = '.csv'): string
    {
        $placeholder = (string) tempnam(sys_get_temp_dir(), 'sync-test-');
        $path = $placeholder.$suffix;
        file_put_contents($path, $contents);
        array_push($this->tempFiles, $placeholder, $path);

        return $path;
    }

    #[After]
    protected function deleteTempFiles(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
    }
}
