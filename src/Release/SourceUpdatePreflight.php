<?php

declare(strict_types=1);

namespace AdultCore\Release;

use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Offline, read-only transition preflight for an independently signed previous
 * release and a separately authenticated candidate PRIVATE stage.
 *
 * No deployment, rollback, compatibility certification or write capability.
 */
final class SourceUpdatePreflight
{
    private const MAX_SCAN_ENTRIES = 5000;

    /**
     * Candidate installer, developer/test assets, licensed add-ons and local
     * configuration are NEVER part of this runtime transition inventory.
     */
    public static function runtimePath(string $path): bool
    {
        return $path === 'VERSION'
            || str_starts_with($path, 'src/')
            || str_starts_with($path, 'public/')
            || str_starts_with($path, 'config/editions/');
    }

    /**
     * @return array<string,mixed>
     */
    public static function inspect(
        string $installedRoot,
        string $stagedCandidate,
        string $baselineZip,
        string $baselineManifest,
        string $baselineSignature,
        string $candidateZip,
        string $candidateManifest,
        string $candidateSignature,
        string $trustedPublicKeyPem,
        ?PDO $installedPdo = null
    ): array {
        // Both releases MUST authenticate independently before reading an
        // installed source path or relying on staging receipt metadata.
        $baseline = SourceArchive::verifiedInventory(
            $baselineZip, $baselineManifest, $baselineSignature, $trustedPublicKeyPem
        );
        $candidate = SourceArchive::verifiedInventory(
            $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKeyPem
        );
        $stage = SourceStageVerifier::verify(
            $stagedCandidate, $candidateZip, $candidateManifest,
            $candidateSignature, $trustedPublicKeyPem
        );
        if (!$stage['stage_verified'] || $stage['version'] !== $candidate['version']) {
            throw new RuntimeException('Candidate stage verification failed.');
        }
        if (!version_compare($candidate['version'], $baseline['version'], '>')) {
            throw new RuntimeException('Candidate release must be newer than the signed installed baseline.');
        }

        // Review both publisher-signed database declarations within the
        // SAME offline transition. A missing/reordered/forged DB contract
        // cannot be silently skipped by an operator using this preflight.
        // This flags migration risk; it is NEVER a SQL compatibility proof.
        $databaseReview = SignedCandidateDbContract::compare(
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature,
            $trustedPublicKeyPem
        );

        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || !is_dir($root) || is_link($installedRoot)) {
            throw new RuntimeException('Installed application source root is unsafe.');
        }
        if ($root === realpath($stagedCandidate)) {
            throw new RuntimeException('A staged source cannot be the installed application root.');
        }
        $localVersion = self::regularFile($root, 'VERSION');
        if ($localVersion === null) {
            throw new RuntimeException('Installed application has no VERSION source marker.');
        }
        $bytes = file_get_contents($localVersion);
        if (!is_string($bytes) || trim($bytes) !== $baseline['version']) {
            throw new RuntimeException('Installed version does not match signed baseline.');
        }

        $previous = self::runtimeMap($baseline['files']);
        $next = self::runtimeMap($candidate['files']);
        if (!isset($previous['VERSION'], $previous['public/index.php'],
                   $previous['src/Support/Autoload.php'])
            || !isset($next['VERSION'], $next['public/index.php'],
                       $next['src/Support/Autoload.php'])) {
            throw new RuntimeException('Signed runtime inventory is incomplete.');
        }

        // ALL previous runtime files must be byte-identical to the baseline.
        // This prevents overwriting private local patches or changed code.
        $installedBytes = 0;
        foreach ($previous as $relative => $digest) {
            $path = self::regularFile($root, $relative);
            if ($path === null) {
                throw new RuntimeException('Installed signed runtime source is missing.');
            }
            $size = self::verifyInstalledFile($path, $digest);
            if ($installedBytes > SourceArchive::MAX_UNPACKED_BYTES - $size) {
                throw new RuntimeException('Installed signed runtime exceeds source byte limit.');
            }
            $installedBytes += $size;
        }
        self::rejectUnmanagedRuntime($root, $previous);

        $added = [];
        $changed = [];
        $unchanged = 0;
        foreach ($next as $relative => $digest) {
            if (!isset($previous[$relative])) {
                // An update must never take over an unowned local path.
                if (self::regularFile($root, $relative) !== null) {
                    throw new RuntimeException('New signed runtime path conflicts with local data.');
                }
                $added[] = $relative;
            } elseif (!hash_equals($previous[$relative], $digest)) {
                $changed[] = $relative;
            } else {
                ++$unchanged;
            }
        }
        // File removals require separate, audited migration and rollback
        // handling. Never silently ignore an old executable.
        foreach ($previous as $relative => $_) {
            if (!isset($next[$relative])) {
                throw new RuntimeException('Candidate would remove an installed source file.');
            }
        }

        // Explicit opt-in: compare the already authenticated source baseline
        // against the signed LIVE installed edition and SELECT-only SQL ledger.
        // Never treat declaration presence as migration compatibility proof.
        if ($installedPdo !== null) {
            $databaseReview = SignedCandidateDbContract::inspectInstalled(
                $installedRoot, $installedPdo,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            if ($databaseReview['baseline_version'] !== $baseline['version']
                || $databaseReview['candidate_version'] !== $candidate['version']) {
                throw new RuntimeException('Installed database audit source identity mismatch.');
            }
        }

        $plan = self::transitionPlan($baseline['version'], $candidate['version'],
            hash('sha256', $baselineManifest), hash('sha256', $candidateManifest),
            $previous, $next, $added, $changed);
        return [
            'schema' => 'adult-core-signed-runtime-preflight-v1',
            'read_only' => true,
            'source_integrity_verified' => true,
            'candidate_stage_verified' => true,
            'ready_for_activation' => false,
            'rollback_implemented' => false,
            'licensing_checked' => false,
            'migration_compatibility_checked' => false,
            'signed_database_contract_checked' => $databaseReview['both_source_archives_authenticated'],
            'declared_database_contract_changed' => $databaseReview['declared_database_contract_changed'],
            'new_declared_migration_ids' => $databaseReview['new_declared_migrations'],
            'database_sensitive_source_changes' => $databaseReview['db_sensitive_source_changes'],
            'manual_database_review_required' =>
                $databaseReview['manual_database_compatibility_review_required'],
            'installed_database_migrations_checked' => $installedPdo !== null,
            'installed_database_edition' => $databaseReview['installed_database_edition'] ?? null,
            'installed_migration_ledger_sha256' => $databaseReview['installed_migration_ledger_sha256'] ?? null,
            'signed_baseline_migrations_present' => $databaseReview['signed_baseline_migrations_present'] ?? false,
            'database_writers_quiesced' => false,
            'installed_version' => $baseline['version'],
            'candidate_version' => $candidate['version'],
            'installed_runtime_files_checked' => count($previous),
            'candidate_runtime_files' => count($next),
            'archive_entries_excluded' => count($candidate['files']) - count($next),
            'installer_excluded' => true,
            'would_add' => $added,
            'would_replace' => $changed,
            'unchanged_count' => $unchanged,
            'transition_plan' => $plan,
            'transition_plan_sha256' => hash('sha256', json_encode(
                $plan, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )),
        ];
    }

    /**
     * Construct a deterministic reversible source-only plan exclusively from
     * the two authenticated inventories and the already checked local diff.
     * This is descriptive data, not permission to execute an operation.
     */
    private static function transitionPlan(
        string $oldVersion, string $newVersion, string $oldManifestHash,
        string $newManifestHash, array $old, array $new, array $added, array $changed
    ): array {
        $paths = array_merge($added, $changed);
        sort($paths, SORT_STRING);
        // VERSION is a final source commit marker, not a transaction lock.
        $paths = array_values(array_filter($paths, static fn(string $path): bool => $path !== 'VERSION'));
        if (!in_array('VERSION', $changed, true)) {
            throw new RuntimeException('Signed transition must replace its version marker.');
        }
        $paths[] = 'VERSION';
        $operations = [];
        foreach ($paths as $path) {
            $before = $old[$path] ?? null;
            $operations[] = [
                'path' => $path,
                'operation' => $before === null ? 'add' : 'replace',
                'before_sha256' => $before,
                'after_sha256' => $new[$path],
                'inverse' => $before === null ? 'remove_added_file' : 'restore_baseline_file',
            ];
        }
        return [
            'schema' => 'adult-core-source-transition-plan-v1',
            'baseline_version' => $oldVersion,
            'candidate_version' => $newVersion,
            'baseline_manifest_sha256' => $oldManifestHash,
            'candidate_manifest_sha256' => $newManifestHash,
            'operations' => $operations,
            'rollback_order' => array_reverse($paths),
            'source_only' => true,
            'execution_authorized' => false,
        ];
    }

    /**
     * Verify a LIVE installed runtime file through the same opened stream,
     * rather than hashing its mutable pathname after a separate stat call.
     * Installed web assets may be world-readable, unlike private stage files.
     * This is read-only integrity evidence, not a live update or writer lock.
     */
    private static function verifyInstalledFile(string $path, string $expectedSha256): int
    {
        $safe = static fn($info): bool => is_array($info)
            && ($info['mode'] & 0170000) === 0100000
            && $info['nlink'] === 1
            && $info['size'] >= 0
            && $info['size'] <= SourceArchive::MAX_ENTRY_BYTES;
        clearstatcache(true, $path);
        $namedBefore = @lstat($path);
        if (!$safe($namedBefore)) {
            throw new RuntimeException('Installed source file is linked, nonregular or oversized.');
        }
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('Installed source file cannot be opened.');
        }
        try {
            $opened = fstat($stream);
            if (!$safe($opened)
                || $opened['ino'] !== $namedBefore['ino']
                || $opened['dev'] !== $namedBefore['dev']) {
                throw new RuntimeException('Installed source file changed before read.');
            }
            $digest = hash_init('sha256');
            $read = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, min(65536, $opened['size'] - $read + 1));
                if (!is_string($chunk) || ($chunk === '' && !feof($stream))) {
                    throw new RuntimeException('Installed source file could not be read.');
                }
                $read += strlen($chunk);
                if ($read > $opened['size'] || $read > SourceArchive::MAX_ENTRY_BYTES) {
                    throw new RuntimeException('Installed source size changed during read.');
                }
                hash_update($digest, $chunk);
            }
            $openedAfter = fstat($stream);
            clearstatcache(true, $path);
            $namedAfter = @lstat($path);
            if (!$safe($openedAfter) || !$safe($namedAfter) || $read !== $opened['size']) {
                throw new RuntimeException('Installed source file changed during read.');
            }
            foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $attribute) {
                if ($opened[$attribute] !== $namedBefore[$attribute]
                    || $opened[$attribute] !== $openedAfter[$attribute]
                    || $opened[$attribute] !== $namedAfter[$attribute]) {
                    throw new RuntimeException('Installed source file identity changed during read.');
                }
            }
            if (!hash_equals($expectedSha256, hash_final($digest))) {
                throw new RuntimeException('Installed runtime differs from signed baseline.');
            }
            return $read;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param list<array{path:string,sha256:string}> $records
     * @return array<string,string>
     */
    private static function runtimeMap(array $records): array
    {
        $map = [];
        foreach ($records as $entry) {
            if (self::runtimePath($entry['path'])) {
                $map[$entry['path']] = $entry['sha256'];
            }
        }
        return $map;
    }

    /**
     * Does not follow symlinks in any component of the signed relative path.
     * Missing filenames may be treated as candidate additions by the caller.
     */
    private static function regularFile(string $root, string $relative): ?string
    {
        $parts = explode('/', $relative);
        $dir = $root;
        foreach (array_slice($parts, 0, -1) as $part) {
            $dir .= '/' . $part;
            if (is_link($dir)) {
                throw new RuntimeException('Installed source contains a symlink directory.');
            }
            if (!file_exists($dir)) return null;
            if (!is_dir($dir)) {
                throw new RuntimeException('Installed source directory collides with a file.');
            }
        }
        $path = $dir . '/' . end($parts);
        if (is_link($path)) {
            throw new RuntimeException('Installed source contains a symlink file.');
        }
        if (!file_exists($path)) return null;
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Installed source path is not a readable regular file.');
        }
        return $path;
    }

    /**
     * Every file in the immutable runtime trees must belong to the signed
     * baseline, including JavaScript, server policy and edition declarations.
     * This intentionally does not walk customer storage or private media.
     *
     * @param array<string,string> $baseline
     */
    private static function rejectUnmanagedRuntime(string $root, array $baseline): void
    {
        // An empty, unsigned folder is still an unexpected source path:
        // a later file placed there could bypass the operator's reviewed
        // signed tree layout. Derive every allowed ancestor only from the
        // independently verified baseline file inventory.
        $expectedDirectories = [];
        foreach (array_keys($baseline) as $relative) {
            $parts = explode('/', $relative);
            array_pop($parts);
            $prefix = [];
            foreach ($parts as $part) {
                $prefix[] = $part;
                $expectedDirectories[implode('/', $prefix)] = true;
            }
        }
        $inspected = 0;
        foreach (['src', 'public', 'config/editions'] as $folder) {
            $base = $root . '/' . $folder;
            if (($folder === 'config/editions' && is_link($root . '/config'))
                || is_link($base) || !is_dir($base)) {
                throw new RuntimeException('Required installed executable tree is missing or unsafe.');
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $entry) {
                if (++$inspected > self::MAX_SCAN_ENTRIES) {
                    throw new RuntimeException('Installed executable scan exceeds safety limit.');
                }
                if ($entry->isLink()) {
                    throw new RuntimeException('Installed executable tree contains a symlink.');
                }
                $relative = substr($entry->getPathname(), strlen($root) + 1);
                if ($entry->isDir()) {
                    if (!isset($expectedDirectories[$relative])) {
                        throw new RuntimeException('Installed runtime contains an unsigned directory.');
                    }
                    continue;
                }
                if (!$entry->isFile()) {
                    throw new RuntimeException('Installed source includes an unsupported file type.');
                }
                if (!isset($baseline[$relative])) {
                    throw new RuntimeException('Installed runtime file is absent from signed baseline.');
                }
            }
        }
    }
}
