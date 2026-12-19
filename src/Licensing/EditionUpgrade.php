<?php

declare(strict_types=1);

namespace AdultCore\Licensing;

use AdultCore\Capability\HostInspector;
use AdultCore\Database\Connection;
use AdultCore\Database\Schema;
use AdultCore\Database\ProvisioningLock;
use AdultCore\Edition\EditionSelector;
use AdultCore\Installer\AtomicFile;
use AdultCore\Installer\InstallationGate;
use AdultCore\Installer\InstallationState;
use AdultCore\Installer\InstallInput;
use AdultCore\Release\ConsoleRecoveryGuard;
use AdultCore\Release\SourceFilesystemDurability;
use AdultCore\Release\SourceHttpRequestLock;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * One-installation Lite -> Pro transition. No application tables, pages, users, media,
 * theme selections or package records are rebuilt, deleted or copied.
 *
 * Cross-filesystem/database atomicity is impossible; a private signed backup and
 * a maintenance sentinel make interrupted transitions fail closed until rollback.
 */
final class EditionUpgrade
{
    public const PENDING = '/storage/.edition-upgrade-pending';
    private const BACKUP = '/storage/.edition-upgrade-backup';
    private const LEGACY_PENDING = "Upgrade in progress; do not remove this file manually.\n";
    private const MAX_STATE_BYTES = 20000;
    private const MAX_PENDING_BYTES = 90000;
    private const FILES = ['license.php' => '/config/license.php', 'license-cache.json' => '/storage/license-cache.json',
        'install-state.json' => '/storage/install-state.json'];

    public function __construct(
        private readonly string $root,
        private readonly ?CajunWebClient $client = null,
        private readonly ?Closure $capabilities = null,
        private readonly ?Closure $afterDatabaseUpdate = null,
    ) {}

    /** For the admin read-only preflight; no vendor key needed. */
    public function prerequisites(): array
    {
        $docroot = PHP_SAPI === 'cli' ? $this->root . '/public'
            : (is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? $_SERVER['DOCUMENT_ROOT'] : null);
        $caps = $this->capabilities !== null ? ($this->capabilities)() : (new HostInspector($this->root))->inspect($docroot)['capabilities'];
        if (!is_array($caps) || !array_is_list($caps)) throw new RuntimeException('Host capability inspection unavailable.');
        $missing = (new EditionSelector($this->root . '/config/editions'))->missing('pro', $caps);
        if (!HostInspector::privateProStorageReady($this->root)) {
            $missing[] = 'pro_private_storage_permissions';
        }
        return $missing;
    }

    /**
     * Revalidates the vendor entitlement and current database before any mutation.
     * @return array{edition:string,term:string,sku:string,domain:string}
     */
    public function preflight(string $candidateKey, string $domain, ?PDO $pdo = null): array
    {
        if (is_file($this->root . self::PENDING) || is_link($this->root . self::PENDING)
            || file_exists($this->root . self::BACKUP) || is_link($this->root . self::BACKUP)) {
            throw new RuntimeException('An earlier edition upgrade needs operator review or rollback. No changes were made.');
        }
        if ((new InstallationGate($this->root))->status() !== InstallationGate::READY) {
            throw new RuntimeException('Installation must be complete and install/ removed before upgrading.');
        }
        $current = (new LicenseManager($this->root))->config();
        if ($current === null || $current['edition'] !== 'lite') {
            throw new RuntimeException('Only a verified installed Lite edition can be upgraded to Pro.');
        }
        $domain = CajunWebClient::domain($domain);
        if (!hash_equals($current['domain'], $domain)) {
            throw new RuntimeException('Upgrade license must be registered to this existing installation domain.');
        }
        if (PHP_SAPI !== 'cli') {
            InstallInput::assertRequestHost($domain, (string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
        $this->assertStateTargets(requireExisting: true);
        $missing = $this->prerequisites();
        if ($missing !== []) {
            throw new RuntimeException('Pro hosting is not ready: ' . implode(', ', $missing) . '. Nothing was changed.');
        }
        $this->syncStateDirectories();
        $pdo ??= Connection::open($this->root);
        $this->assertEdition($pdo, 'lite');
        Schema::verify($pdo);
        $record = (new LicenseManager($this->root, $this->client))->verifyForInstall($candidateKey, $domain);
        if ($record['edition'] !== 'pro') {
            throw new RuntimeException('Only a Cajun Web Pro Pro-edition license can upgrade this installation.');
        }
        if (!in_array($record['sku'], [
            CajunWebClient::SKU_PRO_ONCE,
            CajunWebClient::SKU_PRO_MONTH,
            CajunWebClient::SKU_PRO_YEAR,
        ], true)) {
            throw new RuntimeException('Unrecognized Pro product.');
        }
        return ['edition' => 'pro', 'term' => $record['term'], 'sku' => $record['sku'], 'domain' => $domain];
    }

    /**
     * @param resource|null $requestLock The authenticated HTTP request's lifetime lock.
     * @param \Closure():void|null $reauthenticate Verifies the acting administrator under the exclusive guard.
     * @return bool False when an HTTP caller must return a fixed busy response.
     */
    public function upgrade(string $candidateKey, string $domain, $requestLock = null, ?Closure $reauthenticate = null): bool
    {
        $consoleGuard = null;
        if (PHP_SAPI === 'cli') {
            $consoleGuard = SourceHttpRequestLock::exclusive($this->root);
        } elseif ($reauthenticate === null || !SourceHttpRequestLock::tryPromote($this->root, $requestLock)) {
            return false;
        }
        try {
            if ($reauthenticate !== null) $reauthenticate();
            $this->applyUpgrade($candidateKey, $domain);
            return true;
        } finally {
            if (is_resource($consoleGuard)) fclose($consoleGuard);
            // The front controller owns the browser handle until the response ends.
        }
    }

    private function applyUpgrade(string $candidateKey, string $domain): void
    {
        $this->locked(function () use ($candidateKey, $domain): void {
            $pdo = Connection::open($this->root);
            $databaseLock = ProvisioningLock::acquire($pdo);
            try {
                $plan = $this->preflight($candidateKey, $domain, $pdo);
                $key = CajunWebClient::key($candidateKey);
                $appKey = $this->appKey();
                $oldState = $this->existingState($appKey);
                $pending = false;
                try {
                    $this->writePendingSnapshot($appKey);
                    $pending = true;
                    $this->syncStateDirectories();
                    $this->readPendingSnapshot($appKey);
                    // No schema change: preserve all existing data and installed_at.
                    $pdo->beginTransaction();
                    try {
                        $q = $pdo->prepare("UPDATE ac_installations SET edition='pro' WHERE id=1 AND edition='lite'");
                        $q->execute();
                        if ($q->rowCount() !== 1) throw new RuntimeException('Database edition changed during upgrade.');
                        $pdo->commit();
                    } catch (Throwable $error) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $error;
                    }
                    if ($this->afterDatabaseUpdate !== null) ($this->afterDatabaseUpdate)();
                    $databaseLock->assertHeld();
                    $record = ['license_key' => $key, 'domain' => $plan['domain'], 'sku' => $plan['sku'],
                        'edition' => 'pro', 'term' => $plan['term']];
                    $issuedAt = time();
                    $this->publishState([
                        'license.php' => $this->configCode($record),
                        'license-cache.json' => LicenseState::encode(
                            $key, $plan['domain'], $appKey, 'valid', $issuedAt, $issuedAt, $plan['sku']),
                        'install-state.json' => InstallationState::encode('pro', $appKey, $oldState['installed_at']),
                    ], requireExisting: true);
                    $this->assertEdition($pdo, 'pro');
                    if ((new LicenseManager($this->root))->config()['sku'] !== $plan['sku']) {
                        throw new RuntimeException('Pro edition receipt did not verify.');
                    }
                    // Only remove maintenance mode after every persisted state agrees.
                    $this->syncStateDirectories();
                    if (!unlink($this->root . self::PENDING)) throw new RuntimeException('Could not clear maintenance lock.');
                    $pending = false;
                } catch (Throwable $error) {
                    if ($pending) {
                        try { $this->rollbackLocked($pdo, $appKey, $databaseLock); }
                        catch (Throwable $rollbackError) {
                            // Keep maintenance lock and backups. CLI repair is required.
                            throw new RuntimeException('Upgrade interrupted and automatic rollback failed. Site remains locked; use CLI recovery.', 0, $rollbackError);
                        }
                    }
                    throw new RuntimeException('Pro upgrade did not complete. Existing Lite installation was retained or restored.', 0, $error);
                }
            } finally {
                $databaseLock->release();
            }
        });
    }

    /** Recovery from a crashed process: run locally with `php scripts/recover-edition-upgrade.php --rollback`. */
    public function rollback(): void
    {
        $guard = ConsoleRecoveryGuard::enter($this->root, InstallationGate::EDITION_UPGRADE_PENDING);
        try {
            $this->locked(function (): void {
                if (!is_file($this->root . self::PENDING) || is_link($this->root . self::PENDING)) {
                    throw new RuntimeException('No pending edition transition is recorded. Nothing was changed.');
                }
                $pdo = Connection::open($this->root);
                $databaseLock = ProvisioningLock::acquire($pdo);
                try {
                    $this->rollbackLocked($pdo, $this->appKey(), $databaseLock);
                } finally {
                    $databaseLock->release();
                }
            });
        } finally {
            fclose($guard);
        }
    }

    private function rollbackLocked(PDO $pdo, string $appKey, ProvisioningLock $databaseLock): void
    {
        $databaseLock->assertHeld();
        [$originals, $legacy] = $this->readPendingSnapshot($appKey);
        $this->assertStateTargets(requireExisting: false);
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare("UPDATE ac_installations SET edition='lite' WHERE id=1 AND edition IN ('lite','pro')");
            $q->execute();
            if ($q->rowCount() > 1) throw new RuntimeException('Edition rollback affected more than one installation.');
            $this->assertEdition($pdo, 'lite');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $databaseLock->assertHeld();
        $this->publishState($originals, requireExisting: false);
        $current = (new LicenseManager($this->root))->config();
        if ($current === null || $current['edition'] !== 'lite') throw new RuntimeException('Restored Lite state is not verifiable.');
        if (!$legacy) $this->syncStateDirectories();
        if (!unlink($this->root . self::PENDING)) throw new RuntimeException('Could not clear pending upgrade lock.');
        if ($legacy) $this->cleanBackup();
    }

    private function appKey(): string
    {
        $path = $this->root . '/config/app-key.php';
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Installation secret is unavailable.');
        $secret = require $path;
        if (!is_string($secret) || preg_match('/^[a-f0-9]{64}$/D', $secret) !== 1) {
            throw new RuntimeException('Installation secret is invalid.');
        }
        return $secret;
    }

    private function existingState(string $appKey): array
    {
        $path = $this->root . self::FILES['install-state.json'];
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Signed installation record unavailable.');
        $raw = file_get_contents($path);
        if (!is_string($raw) || !InstallationState::valid($raw, $appKey)) {
            throw new RuntimeException('Signed installation record is invalid.');
        }
        $state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if ($state['edition'] !== 'lite') throw new RuntimeException('Only Lite installations may be upgraded.');
        return $state;
    }

    private function writePendingSnapshot(#[\SensitiveParameter] string $appKey): void
    {
        $files = [];
        foreach (self::FILES as $name => $relative) {
            $source = $this->root . $relative;
            if (!is_file($source) || is_link($source)) throw new RuntimeException('Private edition metadata is incomplete.');
            $data = @file_get_contents($source, false, null, 0, self::MAX_STATE_BYTES + 1);
            if (!is_string($data) || strlen($data) > self::MAX_STATE_BYTES) {
                throw new RuntimeException('Private edition metadata is invalid.');
            }
            $files[$name] = base64_encode($data);
        }
        $data = json_encode(['schema' => 1, 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        AtomicFile::write($this->root . self::PENDING, json_encode([
            'data' => $data, 'mac' => self::snapshotMac($data, $appKey),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @return array{0:array<string,string>,1:bool} */
    private function readPendingSnapshot(#[\SensitiveParameter] string $appKey): array
    {
        $raw = LicenseState::read($this->root . self::PENDING, self::MAX_PENDING_BYTES, ownerOnly: true);
        if ($raw === null) throw new RuntimeException('Private edition recovery snapshot is unavailable.');
        $legacy = $raw === self::LEGACY_PENDING;
        $originals = $legacy ? $this->readLegacyBackup($appKey) : $this->decodeSnapshot($raw, $appKey);
        if (!InstallationState::valid($originals['install-state.json'], $appKey)
            || (json_decode($originals['install-state.json'], true, 8, JSON_THROW_ON_ERROR)['edition'] ?? null) !== 'lite') {
            throw new RuntimeException('Original signed Lite state is invalid.');
        }
        return [$originals, $legacy];
    }

    /** @return array<string,string> */
    private function decodeSnapshot(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $appKey): array
    {
        try {
            $envelope = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($envelope) || count($envelope) !== 2 || !is_string($envelope['data'] ?? null)
                || !is_string($envelope['mac'] ?? null)
                || !hash_equals(self::snapshotMac($envelope['data'], $appKey), $envelope['mac'])) {
                throw new RuntimeException('Edition recovery snapshot failed authentication.');
            }
            $snapshot = json_decode($envelope['data'], true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($snapshot) || count($snapshot) !== 2 || ($snapshot['schema'] ?? null) !== 1
                || !is_array($snapshot['files'] ?? null) || array_keys($snapshot['files']) !== array_keys(self::FILES)) {
                throw new RuntimeException('Edition recovery snapshot has invalid metadata.');
            }
            $originals = [];
            foreach ($snapshot['files'] as $name => $encoded) {
                $data = is_string($encoded) ? base64_decode($encoded, true) : false;
                if ($data === false || strlen($data) > self::MAX_STATE_BYTES) {
                    throw new RuntimeException('Edition recovery snapshot has invalid private file bytes.');
                }
                $originals[$name] = $data;
            }
            return $originals;
        } catch (\JsonException) {
            throw new RuntimeException('Edition recovery snapshot is unreadable.');
        }
    }

    private static function snapshotMac(#[\SensitiveParameter] string $data, #[\SensitiveParameter] string $appKey): string
    {
        return hash_hmac('sha256', "adult-core-edition-upgrade-v1\0" . $data, hex2bin($appKey));
    }

    private function syncStateDirectories(): void
    {
        $directories = [];
        foreach (['config', 'storage'] as $directory) {
            $path = realpath($this->root . '/' . $directory);
            if ($path === false) throw new RuntimeException('Private edition state directory is unavailable.');
            $directories[] = $path;
        }
        SourceFilesystemDurability::syncDirectories($directories);
    }

    /** @return array<string,string> */
    private function readLegacyBackup(string $appKey): array
    {
        $dir = $this->root . self::BACKUP;
        $manifest = $dir . '/manifest.json';
        if (!is_dir($dir) || is_link($dir) || !is_file($manifest) || is_link($manifest)) throw new RuntimeException('Secure rollback files missing.');
        $raw = LicenseState::read($manifest, 4096, ownerOnly: true);
        $m = $raw === null ? null : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($m) || !is_string($m['data'] ?? null) || !is_string($m['mac'] ?? null)
            || !hash_equals(hash_hmac('sha256', $m['data'], hex2bin($appKey)), $m['mac'])) {
            throw new RuntimeException('Upgrade recovery manifest failed authentication.');
        }
        $meta = json_decode($m['data'], true, 8, JSON_THROW_ON_ERROR);
        if (($meta['edition'] ?? null) !== 'lite' || !is_array($meta['hashes'] ?? null)) throw new RuntimeException('Recovery manifest invalid.');
        $originals=[];
        foreach (self::FILES as $name => $_) {
            $path = $dir . '/' . $name;
            if (!is_file($path) || is_link($path)) throw new RuntimeException('Edition backup file missing.');
            $data = file_get_contents($path, false, null, 0, self::MAX_STATE_BYTES + 1);
            if (!is_string($data) || strlen($data) > self::MAX_STATE_BYTES
                || !hash_equals((string)($meta['hashes'][$name] ?? ''), hash('sha256', $data))) {
                throw new RuntimeException('Edition backup integrity verification failed.');
            }
            $originals[$name]=$data;
        }
        return $originals;
    }

    private function cleanBackup(): void
    {
        $dir = $this->root . self::BACKUP;
        foreach (array_merge(array_keys(self::FILES), ['manifest.json']) as $name) {
            $path = $dir . '/' . $name;
            if (is_link($path)) throw new RuntimeException('Unsafe recovery file encountered.');
            if (is_file($path) && !unlink($path)) throw new RuntimeException('Could not clean private rollback file.');
        }
        if (is_dir($dir) && !rmdir($dir)) throw new RuntimeException('Could not remove private recovery directory.');
    }

    private function assertStateTargets(bool $requireExisting): void
    {
        foreach (self::FILES as $relative) {
            $path = $this->root . $relative;
            AtomicFile::assertReplaceable($path);
            if ($requireExisting && !is_file($path)) {
                throw new RuntimeException('Private edition metadata is incomplete.');
            }
        }
    }

    /** @param array<string,string> $contents */
    private function publishState(#[\SensitiveParameter] array $contents, bool $requireExisting): void
    {
        $this->assertStateTargets($requireExisting);
        foreach (self::FILES as $name => $relative) {
            AtomicFile::replace($this->root . $relative, $contents[$name]);
        }
        foreach (self::FILES as $name => $relative) {
            $saved = @file_get_contents($this->root . $relative, false, null, 0, self::MAX_STATE_BYTES + 1);
            if ($saved !== $contents[$name]) {
                throw new RuntimeException('Persisted private edition state did not verify.');
            }
        }
    }

    private function configCode(array $record): string
    {
        return "<?php\n// Cajun Web Pro license (private; NEVER commit, display or log this key).\nreturn "
            . var_export($record, true) . ";\n";
    }

    private function assertEdition(PDO $pdo, string $expected): void
    {
        $q = $pdo->query('SELECT edition FROM ac_installations WHERE id=1');
        if ($q->fetchColumn() !== $expected) throw new RuntimeException('Database installed edition does not match verified state.');
    }

    private function locked(Closure $callback): void
    {
        $path = $this->root . '/storage/.edition-upgrade.lock';
        if (is_link($path)) throw new RuntimeException('Unsafe edition upgrade lock file.');
        $fp = @fopen($path, 'c+');
        if (!is_resource($fp)) throw new RuntimeException('Edition upgrade lock unavailable.');
        try {
            if (!flock($fp, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another edition operation is running.');
            // Edition upgrades and same-edition license replacements modify the
            // same private config/cache files. Serialize them with the shared
            // license update lock, then exclude in-flight license cache refresh
            // writers. Lock acquisition order: edition -> license -> refresh.
            $sharedPath = $this->root . '/storage/.license-update.lock';
            if (is_link($sharedPath)) throw new RuntimeException('Unsafe license update lock file.');
            $shared = @fopen($sharedPath, 'c+');
            if (!is_resource($shared)) throw new RuntimeException('License update lock unavailable.');
            try {
                if (!flock($shared, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('Another license update is running.');
                }
                $refreshPath = $this->root . '/storage/.license-refresh.lock';
                if (is_link($refreshPath)) throw new RuntimeException('Unsafe license refresh lock file.');
                $refresh = @fopen($refreshPath, 'c+');
                if (!is_resource($refresh)) throw new RuntimeException('License refresh lock unavailable.');
                try {
                    if (!flock($refresh, LOCK_EX | LOCK_NB)) {
                        throw new RuntimeException('Another license refresh is running.');
                    }
                    $callback();
                } finally {
                    flock($refresh, LOCK_UN);
                    fclose($refresh);
                }
            } finally {
                flock($shared, LOCK_UN);
                fclose($shared);
            }
        } finally { flock($fp, LOCK_UN); fclose($fp); }
    }
}
