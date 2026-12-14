<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ManuscriptStorage
{
    /**
     * Build the canonical relative path for a submission's manuscript PDF.
     * Always normalizes the file extension to lowercase to avoid Linux case-sensitivity mismatches.
     */
    public static function canonicalPath(int|string $submissionId, ?string $sourcePath = null): string
    {
        $rawExt = $sourcePath ? pathinfo($sourcePath, PATHINFO_EXTENSION) : '';
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $rawExt) ?? '');
        if ($ext === '') {
            $ext = 'pdf';
        }

        return "manuscripts/file-{$submissionId}.{$ext}";
    }

    /**
     * Safely move or replace a manuscript file on the given disk without ever deleting
     * the destination file before the new file is written and verified non-empty.
     *
     * Guarantees:
     * - Never overwrites an existing target with a missing or 0-byte source.
     * - Stages into a sibling temp file, verifies byte size matches source, then atomically renames.
     * - Sets 0644 permissions on local files so web server (e.g. www) can always serve them.
     * - Guards against case-insensitive filesystems deleting the target when source & target share the same inode/realpath.
     */
    public static function moveSafely(
        string $sourcePath,
        string $targetPath,
        string $disk = 'public',
        bool $deleteSource = true
    ): bool {
        $sourcePath = ltrim(str_replace('\\', '/', trim($sourcePath)), '/');
        $targetPath = ltrim(str_replace('\\', '/', trim($targetPath)), '/');

        if ($sourcePath === '' || $targetPath === '') {
            return false;
        }

        $storage = Storage::disk($disk);

        if ($sourcePath === $targetPath) {
            return $storage->exists($targetPath) && self::safeSize($storage, $targetPath) > 0;
        }

        if (!$storage->exists($sourcePath)) {
            Log::warning("ManuscriptStorage: Source file does not exist, aborting move.", [
                'disk' => $disk,
                'source' => $sourcePath,
                'target' => $targetPath,
            ]);
            return false;
        }

        $sourceSize = self::safeSize($storage, $sourcePath);
        if ($sourceSize <= 0) {
            Log::warning("ManuscriptStorage: Source file is empty (0 bytes), aborting move to protect target.", [
                'disk' => $disk,
                'source' => $sourcePath,
                'target' => $targetPath,
            ]);
            return false;
        }

        $targetDir = dirname($targetPath);
        $targetDirPrefix = ($targetDir === '.' || $targetDir === '') ? '' : ($targetDir . '/');
        $tmpPath = $targetDirPrefix . '.tmp-' . basename($targetPath) . '-' . Str::lower(Str::random(8));

        try {
            // Stage copy into sibling temp file first so existing target stays untouched if copy fails
            $copied = $storage->copy($sourcePath, $tmpPath);
            if (!$copied) {
                $stream = $storage->readStream($sourcePath);
                if (!is_resource($stream)) {
                    throw new \RuntimeException("Failed to open read stream for {$sourcePath}");
                }
                try {
                    $copied = $storage->writeStream($tmpPath, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            if (!$copied || !$storage->exists($tmpPath)) {
                throw new \RuntimeException("Staging copy to {$tmpPath} failed");
            }

            $stagedSize = self::safeSize($storage, $tmpPath);
            if ($stagedSize !== $sourceSize) {
                throw new \RuntimeException("Staged file size mismatch ({$stagedSize} vs {$sourceSize})");
            }

            // Atomically replace target using native rename() on local driver
            $tmpAbs = $storage->path($tmpPath);
            $targetAbs = $storage->path($targetPath);
            $sourceAbs = $storage->path($sourcePath);

            if (is_file($tmpAbs)) {
                $parentDir = dirname($targetAbs);
                if (!is_dir($parentDir)) {
                    @mkdir($parentDir, 0755, true);
                }

                @chmod($tmpAbs, 0644);

                $renamed = @rename($tmpAbs, $targetAbs);
                if (!$renamed) {
                    // Windows fallback when destination already exists & rename() is refused
                    if (@copy($tmpAbs, $targetAbs) && @filesize($targetAbs) === $sourceSize) {
                        @unlink($tmpAbs);
                        $renamed = true;
                    }
                }

                if (!$renamed) {
                    throw new \RuntimeException("Atomic rename from {$tmpAbs} to {$targetAbs} failed");
                }

                @chmod($targetAbs, 0644);
            } else {
                // Non-local filesystem fallback (e.g. S3)
                $stream = $storage->readStream($tmpPath);
                if (!is_resource($stream)) {
                    throw new \RuntimeException("Failed to read staged stream {$tmpPath}");
                }
                try {
                    if (!$storage->writeStream($targetPath, $stream)) {
                        throw new \RuntimeException("Failed to write stream to {$targetPath}");
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $storage->delete($tmpPath);
            }

            // Final verification that destination exists and matches expected byte size
            if (!$storage->exists($targetPath) || self::safeSize($storage, $targetPath) !== $sourceSize) {
                throw new \RuntimeException("Final verification failed for {$targetPath}");
            }

            // Only delete source after target is 100% verified, and guard against same-file case-insensitive FS
            if ($deleteSource && $sourcePath !== $targetPath) {
                $samePhysicalFile = false;
                $realSource = @realpath($sourceAbs);
                $realTarget = @realpath($targetAbs);
                if ($realSource !== false && $realTarget !== false && $realSource === $realTarget) {
                    $samePhysicalFile = true;
                }

                if (!$samePhysicalFile && $storage->exists($sourcePath)) {
                    $storage->delete($sourcePath);
                }
            }

            return true;
        } catch (\Throwable $e) {
            Log::error("ManuscriptStorage: Safe move failed (existing target preserved).", [
                'disk' => $disk,
                'source' => $sourcePath,
                'target' => $targetPath,
                'error' => $e->getMessage(),
            ]);

            if ($storage->exists($tmpPath)) {
                $storage->delete($tmpPath);
            }

            return false;
        }
    }

    protected static function safeSize($storage, string $path): int
    {
        try {
            $size = $storage->size($path);
            return is_numeric($size) ? (int) $size : 0;
        } catch (\Throwable $e) {
            $abs = $storage->path($path);
            if (is_file($abs)) {
                $size = @filesize($abs);
                return $size !== false ? (int) $size : 0;
            }
            return 0;
        }
    }
}
