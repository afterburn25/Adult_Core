<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use RuntimeException;

/**
 * Read a single private signed job receipt through one stable file descriptor.
 * This verifies only filesystem custody; each caller MUST verify the signed
 * envelope, per-receipt HMAC, timestamp and allowed state independently.
 */
final class ProReceiptFile
{
    public static function read(string $path): string
    {
        $parent = dirname($path);
        clearstatcache(true, $parent);
        $directory = @lstat($parent);
        $safeDirectory = static fn($info): bool => is_array($info)
            && ($info['mode'] & 0170000) === 0040000
            && ($info['mode'] & 0077) === 0;
        $safeFile = static fn($info): bool => is_array($info)
            && ($info['mode'] & 0170000) === 0100000
            && ($info['mode'] & 0077) === 0
            && $info['nlink'] === 1
            && $info['size'] >= 2
            && $info['size'] <= ProJobReceiptAudit::MAX_RECORD_BYTES;
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$safeDirectory($directory) || !$safeFile($before)) {
            throw new RuntimeException('Signed Pro receipt file or directory is unsafe.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open private signed Pro receipt.');
        }
        try {
            $opened = fstat($handle);
            if (!$safeFile($opened) || $opened['ino'] !== $before['ino']
                || $opened['dev'] !== $before['dev']
                || $opened['size'] !== $before['size']) {
                throw new RuntimeException('Signed Pro receipt was replaced before read.');
            }
            $contents = stream_get_contents($handle, ProJobReceiptAudit::MAX_RECORD_BYTES + 1);
            $after = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            clearstatcache(true, $parent);
            $directoryAfter = @lstat($parent);
            if (!is_string($contents) || strlen($contents) !== $opened['size']
                || !$safeFile($after) || !$safeFile($named)
                || !$safeDirectory($directoryAfter)
                || $directory['ino'] !== $directoryAfter['ino']
                || $directory['dev'] !== $directoryAfter['dev']) {
                throw new RuntimeException('Signed Pro receipt changed during read.');
            }
            foreach (['ino', 'dev', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
                if ($opened[$field] !== $before[$field]
                    || $opened[$field] !== $after[$field]
                    || $opened[$field] !== $named[$field]) {
                    throw new RuntimeException('Signed Pro receipt identity changed during read.');
                }
            }
            return $contents;
        } finally {
            fclose($handle);
        }
    }
}
