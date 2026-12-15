<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A preview token was refused by apply: missing, forged, expired, already
 * used, or issued for a different file. The message says which, and what
 * to do instead.
 */
final class PreviewTokenException extends ImportException
{
    public static function invalid(): self
    {
        return new self('This token was not issued by preview_import. Run preview_import on the file first.');
    }

    public static function expired(int $minutes): self
    {
        return new self("This token has expired (tokens are valid for {$minutes} minutes). Run preview_import again: the data may have changed since.");
    }

    public static function differentFile(): self
    {
        return new self('This token was issued for a different file, or the file has changed since it was previewed. Run preview_import on the file as it is now.');
    }

    public static function alreadyUsed(): self
    {
        return new self('This token has already been used: the import was applied. Run preview_import again to import the file again.');
    }
}
