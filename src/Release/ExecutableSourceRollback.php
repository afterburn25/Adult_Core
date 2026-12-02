<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * One-operation executable source replacement under an authenticated journal.
 *
 * This intentionally supports replacements only. Atomic rename makes every
 * interrupted operation observable as either exact baseline or exact candidate
 * bytes; additions/removals need a separate durable directory/file protocol.
 */
final class ExecutableSourceRollback
{
    /** @return list<string> */
    public static function replacementPlan(array $oldFiles, array $newFiles): array
    {
        [, , $ordered] = self::validatedMaps($oldFiles, $newFiles);
        return $ordered;
    }

    /** @return array{0:array<string,string>,1:array<string,string>,2:list<string>} */
    private static function validatedMaps(array $oldFiles, array $newFiles): array
    {
        $map = static function (array $files): array {
            $out = [];
            foreach ($files as $file) {
                if (SourceUpdatePreflight::runtimePath($file['path'])) {
                    $out[$file['path']] = $file['sha256'];
                }
            }
            return $out;
        };
        $old = $map($oldFiles);
        $new = $map($newFiles);
        if (array_keys($old) !== array_keys($new)) {
            throw new RuntimeException('Executable transition supports signed source replacements only.');
        }
        $ordered = [];
        foreach ($new as $path => $digest) {
            if (!hash_equals($old[$path], $digest)) $ordered[] = $path;
        }
        sort($ordered, SORT_STRING);
        $ordered = array_values(array_filter(
            $ordered, static fn(string $path): bool => $path !== 'VERSION'
        ));
        if (!isset($old['VERSION']) || !isset($new['VERSION'])
            || hash_equals($old['VERSION'], $new['VERSION'])) {
            throw new RuntimeException('Executable transition requires a changed VERSION commit marker.');
        }
        $ordered[] = 'VERSION';
        return [$old, $new, $ordered];
    }

    /** Apply exactly the next signed replacement; never reopen the site. */
    public static function forwardOne(
        string $root, string $candidateStage, array $oldFiles, array $newFiles, array $observed
    ): string {
        [$old, $new, $ordered] = self::validatedMaps($oldFiles, $newFiles);
        $count = $observed['applied_operations_observed'] ?? null;
        if (!is_int($count) || $count < 0 || !isset($ordered[$count])
            || array_reverse(array_slice($ordered, 0, $count)) !== ($observed['inverse_review_order'] ?? null)) {
            throw new RuntimeException('No next exact signed executable replacement.');
        }
        $path = $ordered[$count];
        self::replace($root, $candidateStage, $path, $old[$path], $new[$path], 'forward');
        return $path;
    }

    /** Reverse exactly the newest observed signed replacement. */
    public static function reverseOne(
        string $root, string $previousStage, array $oldFiles, array $newFiles, array $observed
    ): string {
        [$old, $new] = self::validatedMaps($oldFiles, $newFiles);
        $path = $observed['inverse_review_order'][0] ?? null;
        if (!is_string($path) || !isset($old[$path], $new[$path])) {
            throw new RuntimeException('No applied executable replacement to reverse.');
        }
        self::replace($root, $previousStage, $path, $new[$path], $old[$path], 'rollback');
        return $path;
    }

    private static function replace(
        string $root, string $stage, string $path,
        string $expectedCurrent, string $expectedNext, string $direction
    ): void {
        $destination = $root.'/'.$path;
        $parent = dirname($destination);
        if (realpath($root) !== $root || realpath($parent) !== $parent || !is_dir($parent)) {
            throw new RuntimeException('Unsafe executable '.$direction.' destination.');
        }
        $source = $stage.'/'.$path;
        if (!hash_equals(
            $expectedNext,
            SourceStageVerifier::inspectPrivateFile($source, SourceArchive::MAX_ENTRY_BYTES)['sha256']
        )) {
            throw new RuntimeException('Signed executable source differs from its verified stage.');
        }

        clearstatcache(true, $destination);
        $metadata = @lstat($destination);
        if (!is_array($metadata) || ($metadata['mode'] & 0170000) !== 0100000
            || $metadata['nlink'] !== 1 || !in_array($metadata['mode'] & 07777, [0600, 0644], true)) {
            throw new RuntimeException('Executable replacement requires an unlinked ordinary source file.');
        }
        SourceUpdatePreflight::verifyInstalledFile($destination, $expectedCurrent);

        $storage = $root.'/storage';
        $storageStat = @stat($storage);
        $parentStat = @stat($parent);
        if (realpath($storage) !== $storage || !is_array($storageStat) || !is_array($parentStat)
            || (fileperms($storage) & 0777) !== 0700 || $storageStat['dev'] !== $parentStat['dev']) {
            throw new RuntimeException('Executable update requires private same-filesystem temporary storage.');
        }
        $temp = $storage.'/.source-'.$direction.'-'.bin2hex(random_bytes(16));
        $mask = umask(0077);
        try { $output = @fopen($temp, 'x+b'); } finally { umask($mask); }
        if (!is_resource($output)) throw new RuntimeException('Cannot reserve executable transition file.');
        try {
            try {
                $input = @fopen($source, 'rb');
                if (!is_resource($input)) throw new RuntimeException('Cannot open signed executable stage file.');
                try {
                    $bytes = stream_copy_to_stream($input, $output, SourceArchive::MAX_ENTRY_BYTES + 1);
                    if ($bytes === false || $bytes > SourceArchive::MAX_ENTRY_BYTES || !fflush($output)
                        || (function_exists('fsync') && !fsync($output))) {
                        throw new RuntimeException('Cannot persist executable transition file.');
                    }
                } finally { fclose($input); }
            } finally { fclose($output); }

            SourceUpdatePreflight::verifyInstalledFile($temp, $expectedNext);
            if (!hash_equals(
                $expectedNext,
                SourceStageVerifier::inspectPrivateFile($source, SourceArchive::MAX_ENTRY_BYTES)['sha256']
            ) || realpath($parent) !== $parent) {
                throw new RuntimeException('Executable stage or destination changed during copy.');
            }
            SourceUpdatePreflight::verifyInstalledFile($destination, $expectedCurrent);
            clearstatcache(true, $destination);
            $current = @lstat($destination);
            foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $field) {
                if (!is_array($current) || $metadata[$field] !== $current[$field]) {
                    throw new RuntimeException('Executable destination changed before atomic replacement.');
                }
            }
            if (!chmod($temp, $metadata['mode'] & 0777)) {
                throw new RuntimeException('Cannot preserve executable source permissions.');
            }
            clearstatcache(true, $temp);
            $prepared = @lstat($temp);
            if (!is_array($prepared) || ($prepared['mode'] & 0170000) !== 0100000
                || $prepared['nlink'] !== 1 || $prepared['uid'] !== $metadata['uid']
                || $prepared['gid'] !== $metadata['gid']
                || ($prepared['mode'] & 07777) !== ($metadata['mode'] & 07777)) {
                throw new RuntimeException('Executable replacement cannot preserve source ownership and mode.');
            }
            if (!rename($temp, $destination)) {
                throw new RuntimeException('Cannot atomically replace executable source.');
            }
            SourceUpdatePreflight::verifyInstalledFile($destination, $expectedNext);
            clearstatcache(true, $destination);
            $published = @lstat($destination);
            if (!is_array($published) || $published['nlink'] !== 1
                || $published['uid'] !== $metadata['uid'] || $published['gid'] !== $metadata['gid']
                || ($published['mode'] & 07777) !== ($metadata['mode'] & 07777)) {
                throw new RuntimeException('Published executable source metadata changed unexpectedly.');
            }
        } finally {
            if (is_file($temp) || is_link($temp)) unlink($temp);
        }
    }
}
