<?php

namespace App\Support;

use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class FilenameSanitizer
{
    /**
     * Produce a Flysystem-safe, readable, collision-resistant filename from an uploaded file.
     * Strips invisible Unicode control/format characters (\p{C}, e.g. U+2060 Word Joiner,
     * U+200B Zero Width Space, BOM) that trigger League\Flysystem\CorruptedPathDetected.
     */
    public static function fromUploadedFile(TemporaryUploadedFile $file, int $maxBaseLength = 120): string
    {
        $originalName = (string) $file->getClientOriginalName();
        $fallbackExt = strtolower((string) ($file->guessExtension() ?: 'pdf'));

        return self::sanitize($originalName, $fallbackExt, $maxBaseLength);
    }

    /**
     * Sanitize an arbitrary filename string into a safe ASCII filename.
     */
    public static function sanitize(?string $originalName, string $fallbackExtension = 'pdf', int $maxBaseLength = 120): string
    {
        $originalName = (string) ($originalName ?? '');
        // Strip all Unicode control/format/invisible characters first (e.g. U+2060, U+200B, U+FEFF)
        $clean = preg_replace('/\p{C}+/u', '', $originalName) ?? '';

        $rawExt = pathinfo($clean, PATHINFO_EXTENSION);
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $rawExt) ?? '');
        if ($ext === '') {
            $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fallbackExtension) ?? '') ?: 'pdf';
        }

        $base = (string) pathinfo($clean, PATHINFO_FILENAME);

        // Normalize common Unicode dashes/hyphens to ASCII hyphen before transliteration
        $base = preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $base) ?? $base;

        // Transliterate accented/non-ASCII characters to ASCII
        $base = Str::ascii($base);

        // Keep only safe characters: alphanumeric, space, underscore, hyphen
        $base = preg_replace('/[^a-zA-Z0-9 _-]+/', ' ', $base) ?? '';

        // Collapse whitespace and trim stray punctuation/spaces
        $base = trim(preg_replace('/\s+/', ' ', $base) ?? '', " ._-");

        // Cap length well below filesystem 255-byte limits
        if (strlen($base) > $maxBaseLength) {
            $base = trim(substr($base, 0, $maxBaseLength), " ._-");
        }

        if ($base === '') {
            $base = 'document';
        }

        $suffix = Str::lower(Str::random(6));

        return "{$base}-{$suffix}.{$ext}";
    }
}
