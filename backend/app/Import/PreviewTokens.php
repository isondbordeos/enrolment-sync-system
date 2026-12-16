<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Import;

final class PreviewTokens
{
    public function __construct(
        private readonly string $key,
        private readonly int $ttlMinutes,
    ) {
        if ($key === '') {
            throw new \RuntimeException('APP_KEY is not set: cannot sign preview tokens.');
        }
    }

    public function issue(Import $import): string
    {
        return $import->id.'.'.$this->sign($import->id, $import->file_sha256);
    }

    public function verify(string $token, string $filePath): Import
    {
        [$id, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw PreviewTokenException::invalid();
        }

        $import = Import::query()->find($id);

        if ($import === null || ! hash_equals($this->sign($import->id, $import->file_sha256), $signature)) {
            throw PreviewTokenException::invalid();
        }

        if ($import->status === Import::STATUS_APPLIED) {
            throw PreviewTokenException::alreadyUsed();
        }

        if ($import->created_at->copy()->addMinutes($this->ttlMinutes)->isPast()) {
            throw PreviewTokenException::expired($this->ttlMinutes);
        }

        $actual = is_file($filePath) ? hash_file('sha256', $filePath) : false;
        if ($actual !== $import->file_sha256) {
            throw PreviewTokenException::differentFile();
        }

        return $import;
    }

    private function sign(string $importId, string $fileSha256): string
    {
        $mac = hash_hmac('sha256', $importId.'|'.$fileSha256, $this->key, binary: true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }
}
