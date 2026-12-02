<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Native persistence barriers for the signed source-transition protocol.
 *
 * These barriers prove only that the running kernel accepted fsync for the
 * exact file or directory stream. Storage/controller behavior and recovery
 * after externally injected power loss require a separate witnessed drill.
 */
final class SourceFilesystemDurability
{
    public static function syncFile(string $path): void
    {
        self::sync($path, false);
    }

    public static function syncDirectory(string $path): void
    {
        self::sync($path, true);
    }

    /** @param list<string> $paths */
    public static function syncDirectories(array $paths): void
    {
        foreach (array_values(array_unique($paths)) as $path) {
            self::syncDirectory($path);
        }
    }

    private static function sync(string $path, bool $directory): void
    {
        if (!function_exists('fsync')) {
            throw new RuntimeException('Native filesystem synchronization is unavailable.');
        }
        clearstatcache(true, $path);
        $metadata = @lstat($path);
        $real = realpath($path);
        $expectedType = $directory ? 0040000 : 0100000;
        if (!is_array($metadata) || $real !== $path
            || ($metadata['mode'] & 0170000) !== $expectedType) {
            throw new RuntimeException('Unsafe filesystem synchronization target.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open filesystem synchronization target.');
        }
        try {
            if (!@fsync($handle)) {
                throw new RuntimeException('Filesystem synchronization failed.');
            }
        } finally {
            fclose($handle);
        }
        clearstatcache(true, $path);
        $after = @lstat($path);
        if (!is_array($after) || realpath($path) !== $path) {
            throw new RuntimeException('Filesystem synchronization target changed.');
        }
        foreach (['dev', 'ino', 'mode', 'uid', 'gid'] as $field) {
            if ($metadata[$field] !== $after[$field]) {
                throw new RuntimeException('Filesystem synchronization target changed.');
            }
        }
    }
}
