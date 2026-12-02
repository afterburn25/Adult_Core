<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Backup\BackupVerifier;
use AdultCore\Installer\InstallationGate;
use AdultCore\Installer\InstallationState;
use RuntimeException;

/**
 * Read-only backup identity gate for FUTURE signed-source updates.
 *
 * Proves a separately encrypted, private, fully authenticated .acfull archive
 * is from THIS installation, edition and current source version. No restore,
 * migration, backup freshness certification, or activation is permitted.
 */
final class SourceBackupEvidence
{
    /**
     * Compare authenticated recovery bytes and the installed ledger under
     * the same owned maintenance boundary. No locks survive the report.
     * Independent database clients and external workers remain unverified.
     */
    public static function inspectDuringMaintenance(
        string $installedRoot,string $coordinationRoot,
        #[\SensitiveParameter] string $leaseToken,
        string $encryptedArchive,#[\SensitiveParameter] string $offlineBackupKey,
        int $maxAgeSeconds,\PDO $pdo
    ):array {
        $root=realpath($installedRoot);
        if($root===false||$root==='/'||is_link($installedRoot)||$pdo->inTransaction()
            ||$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')
            throw new RuntimeException('Coordinated backup review requires an idle installed MySQL connection.');
        $local=SourceHttpRequestLock::exclusive($root);
        $db=null;
        try{
            SourceUpdateMaintenance::assertOwnedMarker($root,$coordinationRoot,$leaseToken);
            $db=\AdultCore\Database\ProvisioningLock::acquire($pdo);
            $db->assertHeld();
            $before=InstalledMigrationLedger::inspect($root,$pdo);
            $report=self::inspect($root,$encryptedArchive,$offlineBackupKey,$maxAgeSeconds,$pdo);
            $db->assertHeld();
            $after=InstalledMigrationLedger::inspect($root,$pdo);
            if($before!==$after)throw new RuntimeException('Installed ledger changed during coordinated backup review.');
            SourceUpdateMaintenance::assertOwnedMarker($root,$coordinationRoot,$leaseToken);
            $db->assertHeld();
            return $report+[
                'signed_source_maintenance_owner_verified'=>true,
                'local_http_guard_exclusive_at_scan'=>true,
                'cooperating_database_lock_held_at_scan'=>true,
                'installed_migration_ledger_sha256'=>$after['migration_ledger_sha256'],
                'installed_table_inventory_sha256'=>$after['innodb_table_inventory_sha256'],
                'independent_database_writers_stopped'=>false,
                'external_pro_workers_quiesced'=>false,
            ];
        }finally{
            try{if($db!==null)$db->release();}
            finally{fclose($local);}
        }
    }

    /** @return array<string,mixed> */
    public static function inspect(
        string $installedRoot, string $encryptedArchive, #[\SensitiveParameter] string $offlineBackupKey,
        ?int $maxAgeSeconds = null, ?\PDO $installedPdo = null
    ): array {
        if ($maxAgeSeconds !== null && ($maxAgeSeconds < 60 || $maxAgeSeconds > 604800)) {
            throw new RuntimeException('Backup age limit must be between 60 and 604800 seconds.');
        }
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || !is_dir($root) || is_link($installedRoot)) {
            throw new RuntimeException('Signed installed source root is unsafe.');
        }
        $gate = (new InstallationGate($root))->status();
        if (!in_array($gate, [
            InstallationGate::READY, InstallationGate::SOURCE_UPDATE_MAINTENANCE,
        ], true)) {
            throw new RuntimeException('Backup source identity cannot be checked during installation/recovery.');
        }

        $versionPath = $root . '/VERSION';
        if (is_link($versionPath) || !is_file($versionPath)
            || !is_readable($versionPath) || (filesize($versionPath) ?: 0) > 128) {
            throw new RuntimeException('Installed release VERSION is missing or unsafe.');
        }
        $version = file_get_contents($versionPath);
        if (!is_string($version) || preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,79}$/D', trim($version)) !== 1) {
            throw new RuntimeException('Installed version marker is invalid.');
        }
        $version = trim($version);

        $appKeyFile = $root . '/config/app-key.php';
        $stateFile = $root . '/storage/install-state.json';
        if (is_link($appKeyFile) || is_link($stateFile)
            || !is_file($appKeyFile) || !is_file($stateFile)
            || (filesize($appKeyFile) ?: 0) > 4096
            || (filesize($stateFile) ?: 0) > 4096) {
            throw new RuntimeException('Signed private site identity is unavailable.');
        }
        // InstallationGate has already verified this PHP config as a signed
        // installed site, and existing code loads the same trusted local file.
        $appKey = require $appKeyFile;
        $state = file_get_contents($stateFile);
        if (!is_string($appKey)
            || preg_match('/^[a-f0-9]{64}$/D', $appKey) !== 1
            || !is_string($state) || !InstallationState::valid($state, $appKey)) {
            throw new RuntimeException('Signed private installed-site identity is invalid.');
        }
        $metadata = json_decode($state, true, 8, JSON_THROW_ON_ERROR);
        $edition = $metadata['edition'];

        // A backup must be in a separate private owner-only vault, outside the
        // running app tree, not a file inside a public document root.
        $archive = realpath($encryptedArchive);
        $parent = realpath(dirname($encryptedArchive));
        if ($archive === false || $parent === false || $parent === '/'
            || is_link($encryptedArchive) || is_link(dirname($encryptedArchive))
            || !is_file($archive) || !is_readable($archive)
            || $archive === $root || str_starts_with($archive, $root . '/')
            || $parent === $root || str_starts_with($parent, $root . '/')
            || str_starts_with($root, $parent . '/')) {
            throw new RuntimeException('Encrypted recovery archive must reside in a separate private vault.');
        }
        $parentMode = fileperms($parent);
        clearstatcache(true, $archive);
        $archiveBefore = @lstat($archive);
        $safeArchive = static fn($info): bool => is_array($info)
            && ($info['mode'] & 0170000) === 0100000
            && ($info['mode'] & 0077) === 0
            && $info['nlink'] === 1 && $info['size'] > 0;
        if (!is_int($parentMode) || ($parentMode & 0077) !== 0
            || !$safeArchive($archiveBefore)) {
            throw new RuntimeException('Encrypted recovery archive and vault must be private, independently owned regular files.');
        }
        // A second hard-link to the same bytes inside the installed site or
        // an unrelated location defeats the evidence of an independent vault,
        // even when the ciphertext itself authenticates successfully.
        // Full semantic verification authenticates every database record and
        // each private file, plus checks exact random installed app-key match.
        $beforeLedger = $installedPdo === null ? null : InstalledMigrationLedger::inspect($root, $installedPdo);
        $verified = (new BackupVerifier())->verify($archive, $offlineBackupKey, $appKey);
        clearstatcache(true, $archive);
        $archiveAfter = @lstat($archive);
        if (!$safeArchive($archiveAfter)) {
            throw new RuntimeException('Encrypted recovery archive changed during verification.');
        }
        foreach (['mode', 'dev', 'ino', 'nlink', 'size', 'mtime', 'ctime'] as $attribute) {
            if ($archiveBefore[$attribute] !== $archiveAfter[$attribute]) {
                throw new RuntimeException('Encrypted recovery archive identity changed during verification.');
            }
        }
        if ($verified['source_version'] !== $version
            || $verified['edition'] !== $edition) {
            throw new RuntimeException('Recovery backup version or edition differs from installed source.');
        }
        if ($installedPdo !== null) {
            $afterLedger = InstalledMigrationLedger::inspect($root, $installedPdo);
            if ($beforeLedger !== $afterLedger
                || $verified['migration_ledger_sha256'] === null
                || !hash_equals($afterLedger['migration_ledger_sha256'], $verified['migration_ledger_sha256'])
                || !hash_equals($afterLedger['innodb_table_inventory_sha256'], $verified['table_inventory_sha256'])) {
                throw new RuntimeException('Archived table inventory or migration ledger differs from installed database.');
            }
        }
        $created = $verified['created_at'];
        $age = $created === null ? null : time() - (new \DateTimeImmutable($created))->getTimestamp();
        $ageStatus = $age === null ? 'unknown' : ($age < 0 ? 'future_timestamp'
            : ($maxAgeSeconds === null ? 'not_evaluated' : ($age <= $maxAgeSeconds ? 'within_limit' : 'too_old')));
        if ($maxAgeSeconds !== null && $ageStatus !== 'within_limit') {
            throw new RuntimeException('Authenticated backup timestamp is missing, in the future or exceeds the requested age limit.');
        }
        return [
            'schema' => 'adult-core-source-backup-evidence-v1',
            'read_only' => true,
            'encrypted_archive_verified' => true,
            'same_installed_site_verified' => true,
            'installed_version' => $version,
            'installed_edition' => $edition,
            'backup_sha256' => $verified['sha256'],
            'database_tables_verified' => $verified['tables'],
            'private_files_verified' => $verified['files'],
            'private_bytes_verified' => $verified['file_bytes'],
            'authenticated_backup_created_at' => $created,
            'backup_age_seconds' => $age,
            'requested_max_age_seconds' => $maxAgeSeconds,
            'backup_age_status' => $ageStatus,
            'installed_database_ledger_compared' => $installedPdo !== null,
            'archived_migration_ledger_matches_at_scan' => $installedPdo !== null,
            'archived_table_inventory_matches_at_scan' => $installedPdo !== null,
            'backup_age_certified' => false,
            'restore_drill_completed' => false,
            'database_writers_quiesced' => false,
            'source_activation_authorized' => false,
            'production_ready' => false,
        ];
    }
}
