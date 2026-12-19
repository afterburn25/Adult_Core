<?php

declare(strict_types=1);

namespace AdultCore\Installer;

use RuntimeException;

/** Write secrets and completed state without exposing half-written files. */
final class AtomicFile
{
    public static function write(string $path, string $contents): void
    {
        $directory = dirname($path);
        clearstatcache(true, $directory);
        $parent = @lstat($directory);
        $canonicalDirectory = realpath($directory);
        if (!is_array($parent) || ($parent['mode'] & 0170000) !== 0040000
            || $canonicalDirectory === false || ($parent['mode'] & 0002) !== 0 || !is_writable($directory)
            || file_exists($path) || is_link($path)) {
            throw new RuntimeException('Secure configuration target unavailable.');
        }
        // This check lives at the final secret-write boundary, independently
        // of installer/host preflight. It rejects redirected or world-writable
        // parents even when an earlier capability check passed.
        $temporary = @tempnam($directory, '.ac-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create private temporary file.');
        }
        try {
            // PHP can allocate in the system temp directory when the target
            // directory cannot supply a file. Keep private bytes and the
            // eventual rename on the destination filesystem.
            $allocatedDirectory = dirname($temporary);
            clearstatcache(true, $allocatedDirectory);
            if (realpath($allocatedDirectory) !== $canonicalDirectory) {
                throw new RuntimeException('Private temporary file was created outside its destination directory.');
            }
            if (!chmod($temporary, 0600)) {
                throw new RuntimeException('Could not secure temporary file.');
            }
            // c+b cannot truncate a substituted pathname before verifying
            // that it is still the owner-private file tempnam() created.
            clearstatcache(true, $temporary);
            $before = @lstat($temporary);
            $handle = @fopen($temporary, 'c+b');
            if (!is_resource($handle)) {
                throw new RuntimeException('Could not open temporary file.');
            }
            try {
                $opened = fstat($handle);
                $regular = static fn($info): bool => is_array($info)
                    && ($info['mode'] & 0170000) === 0100000
                    && ($info['mode'] & 0077) === 0
                    && $info['nlink'] === 1;
                if (!$regular($before) || !$regular($opened) || $opened['size'] !== 0
                    || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                    || $opened['dev'] !== $parent['dev']) {
                    throw new RuntimeException('Private temporary configuration file was redirected.');
                }
                $written = 0;
                while ($written < strlen($contents)) {
                    $n = fwrite($handle, substr($contents, $written));
                    if ($n === false || $n === 0) {
                        throw new RuntimeException('Could not write configuration.');
                    }
                    $written += $n;
                }
                if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                    throw new RuntimeException('Could not flush private configuration.');
                }
                clearstatcache(true, $temporary);
                $named = @lstat($temporary);
                $after = fstat($handle);
                if (!$regular($named) || !$regular($after) || $after['size'] !== strlen($contents)) {
                    throw new RuntimeException('Private configuration changed while writing.');
                }
                foreach (['ino', 'dev', 'nlink', 'mode'] as $field) {
                    if ($opened[$field] !== $named[$field] || $opened[$field] !== $after[$field]) {
                        throw new RuntimeException('Private configuration identity changed while writing.');
                    }
                }
                clearstatcache(true, $directory);
                $currentParent = @lstat($directory);
                if (!is_array($currentParent) || ($currentParent['mode'] & 0170000) !== 0040000
                    || ($currentParent['mode'] & 0002) !== 0
                    || $currentParent['ino'] !== $parent['ino']
                    || $currentParent['dev'] !== $parent['dev']) {
                    throw new RuntimeException('Private configuration directory changed during write.');
                }
            } finally {
                fclose($handle);
            }
            // POSIX rename replaces an existing destination; the one-shot
            // installer lock serializes cooperating writers. There is still
            // no claim of atomicity across arbitrary same-owner attackers.
            if (file_exists($path) || is_link($path) || !rename($temporary, $path)) {
                throw new RuntimeException('Could not publish private configuration.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
