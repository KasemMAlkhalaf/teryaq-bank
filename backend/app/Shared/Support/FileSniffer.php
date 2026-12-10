<?php

namespace App\Shared\Support;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * What an uploaded file really is, read from its first bytes (libmagic), not
 * from the name or Content-Type the client sent. Used as the last check
 * before anything is stored, on top of the request validation.
 */
final class FileSniffer
{
    /** Allowed real types => the extension we store them under. */
    public const DOCUMENTS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public static function mime(UploadedFile $file): string
    {
        return (new finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: 'application/octet-stream';
    }

    /**
     * @param  array<string, string>  $allowed  mime => extension
     * @return array{0: string, 1: string} [mime, extension]
     *
     * @throws ValidationException when the content isn't one of [$allowed]
     */
    public static function assert(UploadedFile $file, array $allowed, string $field, string $message): array
    {
        $mime = self::mime($file);
        if (! isset($allowed[$mime])) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return [$mime, $allowed[$mime]];
    }
}
