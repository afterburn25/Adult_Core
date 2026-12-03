<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use RuntimeException;

/**
 * Cooperative local lifecycle for the shipped creator-video processor.
 *
 * A drain marker prevents a new cooperating execution from starting. An
 * exclusive lifetime flock proves that the local processor has stopped only
 * after the handle can be acquired. This does not stop independent commands,
 * remote workers, database writers, HTTP traffic, or other Pro job families.
 */
final class CreatorVideoWorkerLifecycle
{
    private const LOCK = '.creator-video-worker.lock';
    private const DRAIN = '.creator-video-worker-drain.json';
    private const MAX_MARKER = 2048;

    /** @return resource Retain until the complete processing attempt settles. */
    public static function begin(string $installedRoot)
    {
        [, $storage] = self::paths($installedRoot);
        self::assertNoDrain($storage);
        $handle = self::lock($storage, LOCK_EX);
        try {
            // Close the marker/lock race before any queue claim occurs.
            self::assertNoDrain($storage);
            return $handle;
        } catch (\Throwable $error) {
            fclose($handle);
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    public static function requestDrain(string $installedRoot): array
    {
        [, $storage] = self::paths($installedRoot);
        $path = $storage . '/' . self::DRAIN;
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            if (!self::validMarker($path)) {
                throw new RuntimeException('Creator video worker drain marker is unsafe or incomplete.');
            }
            return self::status($installedRoot);
        }
        $payload = json_encode([
            'schema' => 'adult-core-creator-video-worker-drain-v1',
            'requested_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'site_sha256' => hash('sha256', self::canonicalRoot($installedRoot)),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $old = umask(0077);
        try {
            $handle = @fopen($path, 'x+b');
        } finally {
            umask($old);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot create creator video worker drain marker.');
        }
        try {
            $opened = fstat($handle);
            if (!is_array($opened) || ($opened['mode'] & 0170000) !== 0100000
                || !self::privateMode($opened['mode']) || $opened['nlink'] !== 1
                || fwrite($handle, $payload) !== strlen($payload) || !fflush($handle)
                || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Cannot durably write creator video worker drain marker.');
            }
        } catch (\Throwable $error) {
            fclose($handle);
            throw $error;
        }
        fclose($handle);
        if (!self::validMarker($path)) {
            throw new RuntimeException('Creator video worker drain marker did not verify after creation.');
        }
        return self::status($installedRoot);
    }

    /** @return array<string,mixed> */
    public static function resume(string $installedRoot): array
    {
        [, $storage] = self::paths($installedRoot);
        $probe = self::lock($storage, LOCK_EX);
        try {
            $path = $storage . '/' . self::DRAIN;
            if (!file_exists($path) && !is_link($path)) {
                throw new RuntimeException('Creator video worker drain is not requested.');
            }
            if (!self::validMarker($path)) {
                throw new RuntimeException('Creator video worker drain marker requires manual review.');
            }
            if (!unlink($path)) {
                throw new RuntimeException('Cannot remove creator video worker drain marker.');
            }
        } finally {
            fclose($probe);
        }
        return self::status($installedRoot);
    }

    /** @return array{schema:string,drain_requested:bool,drain_marker_valid:bool,local_worker_running:bool,local_worker_quiesced:bool,queued_jobs_drained:bool,database_writes_quiesced:bool,external_workers_quiesced:bool,production_ready:bool} */
    public static function status(string $installedRoot): array
    {
        [, $storage] = self::paths($installedRoot);
        $path = $storage . '/' . self::DRAIN;
        $present = file_exists($path) || is_link($path);
        $valid = $present && self::validMarker($path);
        $running = self::running($storage);
        return [
            'schema' => 'adult-core-creator-video-worker-lifecycle-v1',
            'drain_requested' => $present,
            'drain_marker_valid' => $valid,
            'local_worker_running' => $running,
            'local_worker_quiesced' => $present && $valid && !$running,
            'queued_jobs_drained' => false,
            'database_writes_quiesced' => false,
            'external_workers_quiesced' => false,
            'production_ready' => false,
        ];
    }

    private static function assertNoDrain(string $storage): void
    {
        $path = $storage . '/' . self::DRAIN;
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Creator video worker is locally drained.');
        }
    }

    /** Observe an existing lifetime lock without creating a file. */
    private static function running(string $storage): bool
    {
        $path=$storage.'/'.self::LOCK;
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return false;
        if(is_link($path)||!is_file($path))
            throw new RuntimeException('Creator video worker lock is unsafe.');
        $before=@lstat($path);$handle=@fopen($path,'r+b');
        if(!is_array($before)||!is_resource($handle))
            throw new RuntimeException('Cannot inspect creator video worker lock.');
        try{
            $opened=fstat($handle);
            if(!is_array($opened)||($opened['mode']&0170000)!==0100000
                ||($before['mode']&0170000)!==0100000||$opened['dev']!==$before['dev']
                ||$opened['ino']!==$before['ino']||$opened['nlink']!==1||$before['nlink']!==1
                ||!self::privateMode($opened['mode'])||!self::privateMode($before['mode'])
                ||$opened['size']!==0||$before['size']!==0)
                throw new RuntimeException('Creator video worker lock is unsafe.');
            if(!flock($handle,LOCK_EX|LOCK_NB))return true;
            flock($handle,LOCK_UN);
            clearstatcache(true,$path);$after=@lstat($path);
            if(!is_array($after)||is_link($path)||$after['dev']!==$opened['dev']
                ||$after['ino']!==$opened['ino']||$after['nlink']!==1
                ||!self::privateMode($after['mode'])||$after['size']!==0)
                throw new RuntimeException('Creator video worker lock changed during inspection.');
            return false;
        }finally{fclose($handle);}
    }

    /** @return resource */
    private static function lock(string $storage, int $kind)
    {
        $path = $storage . '/' . self::LOCK;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Creator video worker lock is unsafe.');
        }
        $old = umask(0077);
        try {
            $handle = @fopen($path, 'c+b');
        } finally {
            umask($old);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open creator video worker lock.');
        }
        try {
            clearstatcache(true, $path);
            $opened = fstat($handle);
            $named = @lstat($path);
            if (!is_array($opened) || !is_array($named) || is_link($path)
                || ($opened['mode'] & 0170000) !== 0100000
                || ($named['mode'] & 0170000) !== 0100000
                || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']
                || $opened['nlink'] !== 1 || $named['nlink'] !== 1
                || !self::privateMode($opened['mode']) || !self::privateMode($named['mode'])
                || $opened['size'] !== 0 || $named['size'] !== 0) {
                throw new RuntimeException('Creator video worker lock changed or is not private.');
            }
            if (!flock($handle, $kind | LOCK_NB)) {
                throw new RuntimeException('Creator video worker is already active.');
            }
            clearstatcache(true, $path);
            $current = @lstat($path);
            if (!is_array($current) || is_link($path)
                || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
                || $current['nlink'] !== 1 || !self::privateMode($current['mode'])
                || $current['size'] !== 0) {
                throw new RuntimeException('Creator video worker lock was replaced during acquisition.');
            }
            return $handle;
        } catch (\Throwable $error) {
            fclose($handle);
            throw $error;
        }
    }

    /** @return array{string,string} */
    private static function paths(string $installedRoot): array
    {
        $root = self::canonicalRoot($installedRoot);
        $storage = $root . '/storage';
        $mode = @fileperms($storage);
        if (is_link($storage) || !is_dir($storage) || !is_writable($storage)
            || !is_int($mode) || (DIRECTORY_SEPARATOR === '/' && ($mode & 0022) !== 0)) {
            throw new RuntimeException('Creator video worker requires private writable site storage.');
        }
        return [$root, $storage];
    }

    private static function canonicalRoot(string $installedRoot): string
    {
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || !is_dir($root) || is_link($installedRoot)) {
            throw new RuntimeException('Creator video worker has an unsafe application root.');
        }
        return str_replace('\\', '/', $root);
    }

    private static function validMarker(string $path): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || !is_readable($path)) return false;
        $before = @lstat($path);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || !self::privateMode($before['mode']) || $before['nlink'] !== 1
            || $before['size'] < 1 || $before['size'] > self::MAX_MARKER) return false;
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) return false;
        try {
            $opened = fstat($handle);
            $raw = stream_get_contents($handle, self::MAX_MARKER + 1);
            $after = fstat($handle);
        } finally {
            fclose($handle);
        }
        clearstatcache(true, $path);
        $named = @lstat($path);
        if (!is_array($opened) || !is_array($after) || !is_array($named) || !is_string($raw)) return false;
        foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
            if ($before[$field] !== $opened[$field] || $opened[$field] !== $after[$field]
                || $after[$field] !== $named[$field]) return false;
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        $root = str_replace('\\', '/', dirname(dirname($path)));
        return is_array($data) && !array_is_list($data) && count($data) === 3
            && array_keys($data) === ['schema', 'requested_at', 'site_sha256']
            && $data['schema'] === 'adult-core-creator-video-worker-drain-v1'
            && is_string($data['requested_at'])
            && preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9]Z$/D', $data['requested_at']) === 1
            && is_string($data['site_sha256'])
            && preg_match('/^[a-f0-9]{64}$/D', $data['site_sha256']) === 1
            && hash_equals($data['site_sha256'], hash('sha256', $root));
    }

    private static function privateMode(int $mode): bool
    {
        // Windows PHP exposes synthesized POSIX permission bits; production
        // VPS acceptance is Linux and enforces the owner-only checks below.
        return DIRECTORY_SEPARATOR !== '/' || ($mode & 0077) === 0;
    }
}
