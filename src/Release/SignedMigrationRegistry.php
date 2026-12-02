<?php

declare(strict_types=1);

namespace AdultCore\Release;

use ParseError;
use RuntimeException;
use ZipArchive;

/**
 * Read-only binding from signed migration IDs to immutable implementation
 * source and an explicit forward/verify/rollback protocol.
 *
 * This authenticates declarations only. It never loads candidate PHP, opens a
 * database, executes a migration, proves rollback semantics or authorizes an
 * update.
 */
final class SignedMigrationRegistry
{
    public const REGISTRY_PATH = 'src/Database/release-migration-registry.json';
    private const MAX_REGISTRY_BYTES = 32768;
    private const MAX_SOURCE_BYTES = 1048576;
    private const MAX_MIGRATIONS = 200;

    /**
     * @param list<array{path:string,sha256:string}> $baselineFiles
     * @param list<array{path:string,sha256:string}> $candidateFiles
     * @param list<string> $baselineIds
     * @param list<string> $candidateIds
     * @return array<string,mixed>
     */
    public static function compare(
        string $baselineZip, array $baselineFiles,
        string $candidateZip, array $candidateFiles,
        array $baselineIds, array $candidateIds
    ): array {
        $baseline = self::registry($baselineZip, $baselineFiles, $baselineIds, false);
        $candidateRequired = $baseline !== null || count($candidateIds) > count($baselineIds);
        $candidate = self::registry(
            $candidateZip, $candidateFiles, $candidateIds, $candidateRequired
        );
        if ($baseline !== null && $candidate === null) {
            throw new RuntimeException('Candidate removed the signed migration implementation registry.');
        }
        if ($baseline !== null && $candidate !== null) {
            foreach ($baseline as $index => $entry) {
                if (($candidate[$index] ?? null) !== $entry) {
                    throw new RuntimeException('Candidate rewrites a signed historical migration implementation.');
                }
            }
        }

        $new = $candidate === null ? [] : array_slice($candidate, count($baselineIds));
        foreach ($new as $entry) {
            foreach (['verify_forward', 'rollback', 'verify_rollback'] as $field) {
                if (!is_string($entry[$field])) {
                    throw new RuntimeException('Candidate migration lacks a complete rollback protocol.');
                }
            }
        }
        return [
            'migration_registry_authenticated' => $candidate !== null,
            'baseline_migration_registry_authenticated' => $baseline !== null,
            'migration_registry_bootstrapped' => $baseline === null && $candidate !== null,
            'candidate_migration_implementations' => $new,
            'candidate_migration_methods_verified' => $new !== [] || count($candidateIds) === count($baselineIds),
            'candidate_migration_rollback_declared' => count($new) === count($candidateIds) - count($baselineIds),
            'migrations_executed' => false,
            'migration_execution_ready' => false,
        ];
    }

    /**
     * @param list<array{path:string,sha256:string}> $files
     * @param list<string> $declaredIds
     * @return ?list<array<string,mixed>>
     */
    private static function registry(
        string $zipPath, array $files, array $declaredIds, bool $required
    ): ?array {
        $map = self::map($files);
        if (!isset($map[self::REGISTRY_PATH])) {
            if ($required) {
                throw new RuntimeException('Signed release lacks required migration implementation registry.');
            }
            return null;
        }
        $raw = self::entry($zipPath, self::REGISTRY_PATH, $map[self::REGISTRY_PATH], self::MAX_REGISTRY_BYTES);
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Signed migration registry JSON is invalid.');
        }
        if (!is_array($data) || array_is_list($data) || count($data) !== 2
            || ($data['format'] ?? null) !== 'adult-core-migration-registry-v1'
            || !is_array($data['migrations'] ?? null) || !array_is_list($data['migrations'])
            || count($data['migrations']) > self::MAX_MIGRATIONS
            || count($data['migrations']) !== count($declaredIds)) {
            throw new RuntimeException('Signed migration registry has invalid fields.');
        }
        $seenPaths = [];
        $entryKeys = array_fill_keys([
            'id', 'path', 'class', 'sha256', 'forward',
            'verify_forward', 'rollback', 'verify_rollback',
        ], true);
        foreach ($data['migrations'] as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry) || count($entry) !== 8
                || array_diff_key($entryKeys, $entry) !== []
                || ($entry['id'] ?? null) !== ($declaredIds[$index] ?? null)
                || !is_string($entry['path'] ?? null)
                || preg_match('#^src/[A-Za-z0-9]+(?:/[A-Za-z0-9]+)*\.php$#D', $entry['path']) !== 1
                || !is_string($entry['class'] ?? null)
                || preg_match('/^AdultCore\\\\[A-Za-z0-9]+(?:\\\\[A-Za-z0-9]+)*$/D', $entry['class']) !== 1
                || $entry['path'] !== 'src/'.str_replace('\\', '/', substr($entry['class'], 10)).'.php'
                || !is_string($entry['sha256'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_string($entry['forward'] ?? null)
                || !self::methodName($entry['forward'])
                || !self::nullableMethod($entry['verify_forward'])
                || !self::nullableMethod($entry['rollback'])
                || !self::nullableMethod($entry['verify_rollback'])
                || isset($seenPaths[$entry['path']])) {
                throw new RuntimeException('Signed migration registry entry is invalid.');
            }
            $seenPaths[$entry['path']] = true;
            if (!isset($map[$entry['path']])) {
                throw new RuntimeException('Signed migration implementation is absent from its archive.');
            }
            // The signed archive manifest authenticates the exact packaged
            // bytes. The registry uses canonical LF so a publisher checkout's
            // CRLF policy cannot silently change the implementation identity.
            $source = self::entry(
                $zipPath, $entry['path'], $map[$entry['path']], self::MAX_SOURCE_BYTES
            );
            if (!hash_equals($entry['sha256'], self::canonicalSourceHash($source))) {
                throw new RuntimeException('Signed migration implementation digest is not bound to its archive.');
            }
            $methods = self::publicStaticMethods($source, $entry['class']);
            foreach (['forward', 'verify_forward', 'rollback', 'verify_rollback'] as $field) {
                if (is_string($entry[$field]) && !isset($methods[$entry[$field]])) {
                    throw new RuntimeException('Signed migration implementation method is missing or not public static.');
                }
            }
        }
        return $data['migrations'];
    }

    private static function methodName(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,79}$/D', $value) === 1;
    }

    private static function nullableMethod(mixed $value): bool
    {
        return $value === null || self::methodName($value);
    }

    private static function canonicalSourceHash(string $source): string
    {
        $canonical = str_replace("\r\n", "\n", $source);
        if (str_contains($canonical, "\r")) {
            throw new RuntimeException('Signed migration source contains unsupported line endings.');
        }
        return hash('sha256', $canonical);
    }

    /** @return array<string,string> */
    private static function map(array $files): array
    {
        $map = [];
        foreach ($files as $file) $map[$file['path']] = $file['sha256'];
        return $map;
    }

    private static function entry(
        string $zipPath, string $path, string $expectedHash, int $maximum
    ): string {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Signed migration registry archive is unreadable.');
        }
        try {
            $stat = $zip->statName($path);
            if (!is_array($stat) || !is_int($stat['size'] ?? null)
                || $stat['size'] < 1 || $stat['size'] > $maximum) {
                throw new RuntimeException('Signed migration registry entry is missing or oversized.');
            }
            $raw = $zip->getFromName($path);
        } finally {
            $zip->close();
        }
        if (!is_string($raw) || strlen($raw) > $maximum
            || !hash_equals($expectedHash, hash('sha256', $raw))) {
            throw new RuntimeException('Signed migration registry entry differs from authenticated inventory.');
        }
        return $raw;
    }

    /** @return array<string,true> */
    private static function publicStaticMethods(string $source, string $expectedClass): array
    {
        try {
            $tokens = token_get_all($source, TOKEN_PARSE);
        } catch (ParseError) {
            throw new RuntimeException('Signed migration implementation PHP is invalid.');
        }
        $namespace = '';
        $pendingClass = null;
        $activeClass = null;
        $classDepth = null;
        $depth = 0;
        $methods = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            if (is_array($token) && $token[0] === T_NAMESPACE) {
                $namespace = '';
                for (++$index; $index < $count; ++$index) {
                    $part = $tokens[$index];
                    if ($part === ';' || $part === '{') { --$index; break; }
                    if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $namespace .= $part[1];
                    }
                }
                continue;
            }
            if (is_array($token) && $token[0] === T_CLASS) {
                for ($next = $index + 1; $next < $count; ++$next) {
                    if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                        $pendingClass = ($namespace === '' ? '' : $namespace.'\\').$tokens[$next][1];
                        break;
                    }
                }
                continue;
            }
            if ($token === '{') {
                ++$depth;
                if ($pendingClass !== null) {
                    $activeClass = $pendingClass;
                    $classDepth = $depth;
                    $pendingClass = null;
                }
                continue;
            }
            if ($token === '}') {
                if ($activeClass !== null && $classDepth === $depth) {
                    $activeClass = null;
                    $classDepth = null;
                }
                --$depth;
                continue;
            }
            if (!is_array($token) || $token[0] !== T_FUNCTION
                || $activeClass !== $expectedClass || $depth !== $classDepth) {
                continue;
            }
            $public = false;
            $static = false;
            for ($previous = $index - 1; $previous >= 0; --$previous) {
                $modifier = $tokens[$previous];
                if (in_array($modifier, [';', '{', '}'], true)) break;
                if (is_array($modifier) && $modifier[0] === T_PUBLIC) $public = true;
                if (is_array($modifier) && $modifier[0] === T_STATIC) $static = true;
                if (is_array($modifier) && in_array($modifier[0], [T_PRIVATE, T_PROTECTED], true)) break;
            }
            for ($next = $index + 1; $next < $count; ++$next) {
                if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                    if ($public && $static) $methods[$tokens[$next][1]] = true;
                    break;
                }
                if ($tokens[$next] === '(') break;
            }
        }
        if ($activeClass !== null || $depth !== 0) {
            throw new RuntimeException('Signed migration implementation structure is invalid.');
        }
        return $methods;
    }
}
