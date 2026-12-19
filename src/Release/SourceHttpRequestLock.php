<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Advisory, LOCAL-host front-controller request lifetime lock.
 *
 * Every READY dynamic HTTP request and every signed Pro JOB RECEIPT writer
 * holds a shared flock for its lifetime. Source maintenance obtains an
 * exclusive, NONBLOCKING flock before publishing its HTTP marker. It cannot
 * cut across an active local request or a cooperating receipt writer.
 *
 * This does NOT quiesce existing Pro jobs, running FFmpeg workers, independent
 * PHP/CLI scripts, databases, static assets, remote nodes, or filesystems
 * with unreliable flock semantics.
 */
final class SourceHttpRequestLock
{
    private const FILE = '.source-http-requests.lock';

    /**
     * @return resource|null A request must retain this handle until shutdown.
     * Returning null is restricted to preinstall roots with no storage yet;
     * InstallationGate remains responsible for denying invalid installations.
     */
    public static function enter(string $installedRoot)
    {
        $storage = $installedRoot . '/storage';
        if (!is_link($storage) && !file_exists($storage)) {
            return null;
        }
        return self::acquire($installedRoot, LOCK_SH);
    }

    /**
     * @return resource Exclusive operator guard. Caller must close it after
     * completing marker creation/removal. Never wait for active site requests.
     */
    public static function exclusive(string $installedRoot)
    {
        return self::acquire($installedRoot, LOCK_EX);
    }

    /**
     * Promote the current HTTP request only after authorizing its maintenance action.
     * A failed conversion may release the shared lock. The caller must then
     * return a fixed response without continuing to read or modify site state.
     *
     * @param resource $request
     */
    public static function tryPromote(string $installedRoot, $request): bool
    {
        $root = realpath($installedRoot);
        if (!is_resource($request) || get_resource_type($request) !== 'stream' || $root === false || $root === '/'
            || is_link($installedRoot) || is_link($root.'/storage')) {
            return false;
        }
        $lockFile = $root.'/storage/'.self::FILE;
        $metadata = fstat($request);
        return self::matchesNamedLock($lockFile, $metadata)
            && flock($request, LOCK_EX | LOCK_NB)
            && self::matchesNamedLock($lockFile, $metadata);
    }

    private static function matchesNamedLock(string $lockFile, array|false $metadata): bool
    {
        clearstatcache(true, $lockFile);
        $named = @lstat($lockFile);
        return is_array($metadata) && is_array($named)
            && ($metadata['mode'] & 0170000) === 0100000
            && ($named['mode'] & 0170000) === 0100000
            && $metadata['ino'] === $named['ino'] && $metadata['dev'] === $named['dev']
            && ($metadata['mode'] & 0077) === 0 && ($named['mode'] & 0077) === 0
            && $metadata['nlink'] === 1 && $named['nlink'] === 1
            && $metadata['size'] === 0 && $named['size'] === 0;
    }

    /** @return resource */
    private static function acquire(string $installedRoot, int $kind)
    {
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || !is_dir($root) || is_link($installedRoot)) {
            throw new RuntimeException('Source HTTP request lock has an unsafe application root.');
        }
        $storage = $root . '/storage';
        if (is_link($storage) || !is_dir($storage) || !is_writable($storage)) {
            throw new RuntimeException('Source HTTP request lock requires real writable site storage.');
        }
        $directoryMode = fileperms($storage);
        if (!is_int($directoryMode) || ($directoryMode & 0022) !== 0) {
            throw new RuntimeException('Site storage is writable by an untrusted user.');
        }
        $lockFile = $storage . '/' . self::FILE;
        if (is_link($lockFile) || (file_exists($lockFile) && !is_file($lockFile))) {
            throw new RuntimeException('Source HTTP request lock file is unsafe.');
        }
        // A lock contains no secret or payload, but must not be world-writable.
        // Secure creation applies to the existing installed runtime as well.
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($lockFile, 'c+b');
        } finally {
            umask($previousUmask);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open the source HTTP request lock.');
        }
        try {
            $metadata = fstat($handle);
            if (!self::matchesNamedLock($lockFile, $metadata)) {
                throw new RuntimeException('The source HTTP request lock changed or is not private.');
            }
            if (!flock($handle, $kind | LOCK_NB)) {
                throw new RuntimeException(
                    'Active application requests or source maintenance prevent obtaining the requested lock.'
                );
            }
            // Ensure no one swapped the named lock after acquiring it. The
            // private owner-only site storage is still a trust requirement.
            if (!self::matchesNamedLock($lockFile, $metadata)) {
                throw new RuntimeException('Source HTTP request lock was replaced during acquisition.');
            }
            return $handle;
        } catch (\Throwable $error) {
            fclose($handle);
            throw $error;
        }
    }
}
