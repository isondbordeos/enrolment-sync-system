<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Import;

/**
 * Tokens that link apply_import to an earlier preview_import (MCP server).
 *
 * The brief: apply must refuse to run without a token that preview issued
 * for the same file, so someone has to look at the preview first.
 *
 * A token looks like "<import id>.<signature>":
 *
 *   import id   The saved preview (an Import row, as in the web UI). It
 *               records the file's SHA-256 fingerprint and when it was made.
 *   signature   HMAC-SHA256 of the id and the fingerprint, with the app's
 *               secret key (APP_KEY). Only this server knows the key, so a
 *               token can't be made up or edited: change one character and
 *               the signature no longer matches.
 *
 * verify() then checks, in order: the signature, that the import exists,
 * that it hasn't expired, and that the file given to apply has exactly the
 * previewed bytes. "Single use" comes from ImportService::apply(), which
 * refuses an import that's already applied.
 */
final class PreviewTokens
{
    /**
     * @param  string  $key  Secret for signing (the app key).
     * @param  int  $ttlMinutes  How long a token stays valid.
     */
    public function __construct(
        private readonly string $key,
        private readonly int $ttlMinutes,
    ) {
        if ($key === '') {
            throw new \RuntimeException('APP_KEY is not set: cannot sign preview tokens.');
        }
    }

    /** Make the token for a previewed import. */
    public function issue(Import $import): string
    {
        return $import->id.'.'.$this->sign($import->id, $import->file_sha256);
    }

    /**
     * Check a token against the file about to be applied.
     *
     * @param  string  $token  What the caller passed to apply_import.
     * @param  string  $filePath  The file the caller wants to apply.
     * @return Import The previewed import to apply.
     *
     * @throws PreviewTokenException If the token must be refused (the message says why).
     */
    public function verify(string $token, string $filePath): Import
    {
        // explode with a limit of 2: everything after the first "." is the signature.
        [$id, $signature] = array_pad(explode('.', $token, 2), 2, '');

        // Ids are UUIDs. Check the shape before querying, because Postgres
        // rejects a malformed UUID with an SQL error rather than "not found".
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw PreviewTokenException::invalid();
        }

        // The signature covers the stored file fingerprint, so the import has
        // to be loaded before the signature can be checked.

        $import = Import::query()->find($id);

        // hash_equals compares in constant time, so an attacker can't learn
        // the signature byte by byte from how long the comparison takes.
        if ($import === null || ! hash_equals($this->sign($import->id, $import->file_sha256), $signature)) {
            throw PreviewTokenException::invalid();
        }

        if ($import->status === Import::STATUS_APPLIED) {
            throw PreviewTokenException::alreadyUsed();
        }

        if ($import->created_at->copy()->addMinutes($this->ttlMinutes)->isPast()) {
            throw PreviewTokenException::expired($this->ttlMinutes);
        }

        // "The same file": the same bytes, not just the same name. The file
        // could have been edited since the preview.
        $actual = is_file($filePath) ? hash_file('sha256', $filePath) : false;
        if ($actual !== $import->file_sha256) {
            throw PreviewTokenException::differentFile();
        }

        return $import;
    }

    /** Base64url-encoded HMAC-SHA256 of the import id and file fingerprint. */
    private function sign(string $importId, string $fileSha256): string
    {
        $mac = hash_hmac('sha256', $importId.'|'.$fileSha256, $this->key, binary: true);

        // Base64url: base64 with URL-safe characters and no "=" padding.
        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }
}
