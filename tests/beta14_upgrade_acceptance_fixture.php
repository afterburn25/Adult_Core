<?php

declare(strict_types=1);

use AdultCore\Installer\InstallService;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Package\PackageStore;
use AdultCore\Release\ExecutableSourceRollback;
use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceRollbackReadiness;
use AdultCore\Release\SourceStage;
use AdultCore\Release\SourceTransitionRehearsal;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\UpgradeArchive;

if (PHP_SAPI !== 'cli'
    || getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE'
    || getenv('AC_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('AC_TEST_DB_NAME') !== 'adultcore_ci') {
    throw new RuntimeException('The beta.14 upgrade fixture requires the explicit disposable CI database.');
}

$action = $argv[1] ?? '';
$root = $argv[2] ?? '';
if (!in_array($action, ['database', 'install', 'seed', 'install-theme', 'snapshot', 'transition', 'cleanup'], true)
    || !is_dir($root) || is_link($root)) {
    throw new RuntimeException('Invalid beta.14 upgrade acceptance action or root.');
}

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=' . (int)(getenv('AC_TEST_DB_PORT') ?: 3306)
        . ';dbname=adultcore_ci;charset=utf8mb4',
    (string)getenv('AC_TEST_DB_USER'),
    (string)getenv('AC_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$read = static function (string $path, int $limit): string {
    if (is_link($path) || !is_file($path)) throw new RuntimeException('Acceptance evidence file is missing.');
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $limit) throw new RuntimeException('Acceptance evidence file has an unsafe size.');
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) throw new RuntimeException('Acceptance evidence file changed while reading.');
    return $bytes;
};
$json = static function (array $value): void {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
};

if ($action === 'database') {
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
    if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+/', $version, $match)) {
        throw new RuntimeException('Disposable database version is unavailable.');
    }
    $json([
        'engine' => stripos($version, 'MariaDB') !== false ? 'mariadb' : 'mysql',
        'version' => $match[0],
    ]);
    exit;
}

if ($action === 'cleanup') {
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if (!is_string($table) || !preg_match('/^ac_[a-z0-9_]+$/D', $table)) {
            throw new RuntimeException('Refusing cleanup because the disposable database contains an unknown table.');
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($tables as $table) $pdo->exec('DROP TABLE `' . $table . '`');
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    $json(['cleaned' => true, 'tables' => count($tables)]);
    exit;
}

if ($action === 'install') {
    require $root . '/src/Support/Autoload.php';
    $edition = getenv('AC_UPGRADE_LICENSE_EDITION') ?: 'lite';
    if (!in_array($edition, ['lite', 'pro'], true)) {
        throw new RuntimeException('Unknown disposable upgrade license edition.');
    }
    $sku = $edition === 'pro' ? 'SOFTWARE-ADULT-CORE-PRO' : 'SOFTWARE-ADULT-CORE-LITE';
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
        ->fetchAll(PDO::FETCH_COLUMN);
    if ($tables !== []) throw new RuntimeException('Disposable database must be empty before beta.13 installation.');
    $calls = [];
    $issuer = new CajunWebClient(static function (string $body) use ($sku, &$calls): array {
        $request = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $calls[] = $request['product_id'] ?? null;
        $authorized = ($request['product_id'] ?? null) === $sku
            && ($request['domain'] ?? null) === '127.0.0.1'
            && ($request['license_key'] ?? null) === 'ABCD-EF12-3456-7890';
        return ['status' => 200, 'body' => json_encode(['authorized' => $authorized], JSON_THROW_ON_ERROR)];
    });
    (new InstallService($root, $issuer))->install([
        'license_key' => 'ABCD-EF12-3456-7890',
        'license_domain' => '127.0.0.1',
        'db_host' => '127.0.0.1',
        'db_port' => (int)(getenv('AC_TEST_DB_PORT') ?: 3306),
        'db_name' => 'adultcore_ci',
        'db_user' => (string)getenv('AC_TEST_DB_USER'),
        'db_password' => (string)getenv('AC_TEST_DB_PASSWORD'),
        'site_name' => 'Signed beta.13 upgrade fixture',
        'admin_email' => 'owner@example.test',
        'admin_password' => 'strong-example-admin-password',
    ]);
    if ($calls !== array_keys(CajunWebClient::products())) {
        throw new RuntimeException('Synthetic issuer was not exhaustively product-bound.');
    }
    $license = (new LicenseManager($root, $issuer))->config();
    if (($license['sku'] ?? null) !== $sku || ($license['edition'] ?? null) !== $edition
        || $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn() !== $edition) {
        throw new RuntimeException('The disposable installation does not match its synthetic license grant.');
    }
    $json(['installed' => true, 'version' => trim((string)file_get_contents($root . '/VERSION')),
        'edition' => $edition, 'issuer' => 'synthetic', 'production_ready' => false]);
    exit;
}

if ($action === 'seed') {
    $status = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_users' AND COLUMN_NAME='status'")->fetchColumn();
    if ($status !== 1) throw new RuntimeException('Beta.13 additive browser setup was not completed.');
    $insert = $pdo->prepare("INSERT INTO ac_users (email,password_hash,role,status,created_at)
        VALUES ('moderator@example.test',?,'moderator','active',UTC_TIMESTAMP())");
    $insert->execute([password_hash('strong-example-moderator-password', PASSWORD_DEFAULT)]);
    $setting = $pdo->prepare('INSERT INTO ac_settings(setting_key,setting_value) VALUES (?,?)');
    $setting->execute(['acceptance_beta13_persistence', 'preserve-this-value']);
    $member = $pdo->prepare("INSERT INTO ac_users (email,password_hash,role,status,created_at)
        VALUES ('member@example.test',?,'member','active',UTC_TIMESTAMP())");
    $member->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
    $userId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO ac_membership_tiers(name,is_active) VALUES ('Preserved private collection',1)");
    $tier = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_memberships(user_id,tier_id,status,starts_at,expires_at)
        VALUES (?,?,'active',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))")
        ->execute([$userId, $tier]);
    $pdo->prepare("INSERT INTO ac_content(title,status,visibility,tier_id,review_status,created_at)
        VALUES ('Private pending draft','draft','paid',?,'pending',UTC_TIMESTAMP())")->execute([$tier]);
    $content = (int)$pdo->lastInsertId();
    $directory = $root . '/storage/private-media';
    if (is_link($root . '/storage') || is_link($directory)
        || (!is_dir($directory) && !mkdir($directory, 0700))) {
        throw new RuntimeException('Unsafe private media fixture directory.');
    }
    $key = bin2hex(random_bytes(20));
    $path = $directory . '/' . $key . '.bin';
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    $handle = fopen($path, 'xb');
    if (!$handle || !chmod($path, 0600) || fwrite($handle, $png) !== strlen($png) || !fclose($handle)) {
        throw new RuntimeException('Private fixture write failed.');
    }
    $pdo->prepare("INSERT INTO ac_media(content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','pending')")->execute([$content, $key]);
    $json(['seeded' => true]);
    exit;
}

if ($action === 'install-theme') {
    if (count($argv) !== 5) throw new RuntimeException('Synthetic theme installation requires private work and source paths.');
    $private = $argv[3];
    $privateReal = realpath($private);
    $sourceReal = realpath($argv[4]);
    if (!is_string($privateReal) || !is_string($sourceReal)
        || !is_dir($privateReal) || !is_dir($sourceReal)
        || is_link($private) || is_link($argv[4]) || $privateReal === '/' || $sourceReal === $privateReal
        || !str_starts_with(str_replace('\\', '/', $sourceReal) . '/',
            rtrim(str_replace('\\', '/', $privateReal), '/') . '/')
        || (fileperms($private) & 0077) !== 0) {
        throw new RuntimeException('Synthetic theme installation work or source path is unsafe.');
    }
    require $root . '/src/Support/Autoload.php';
    $source = $sourceReal;
    $payloadRoot = realpath($source . '/payload');
    if (!is_string($payloadRoot) || is_link($source) || is_link($source . '/payload')) {
        throw new RuntimeException('Exact installed Midnight Temptation source pack is unavailable.');
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $payloadRoot,
        FilesystemIterator::SKIP_DOTS,
    ));
    foreach ($iterator as $entry) {
        if (!$entry instanceof SplFileInfo || !$entry->isFile() || $entry->isLink()) {
            throw new RuntimeException('Theme source pack contains an unsupported entry.');
        }
        $path = $entry->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($payloadRoot) + 1));
        if (!preg_match('#^[a-zA-Z0-9][a-zA-Z0-9._/-]{0,239}$#D', $relative)
            || str_contains('/' . $relative . '/', '/../')) {
            throw new RuntimeException('Theme source pack contains an unsafe path.');
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes)) throw new RuntimeException('Theme source pack entry is unreadable.');
        $files[$relative] = $bytes;
    }
    ksort($files, SORT_STRING);
    $manifestRaw = file_get_contents($source . '/manifest.json');
    $manifest = is_string($manifestRaw)
        ? json_decode($manifestRaw, true, 16, JSON_THROW_ON_ERROR) : null;
    $sourceFiles = ['manifest.json' => $manifestRaw];
    foreach ($files as $path => $bytes) $sourceFiles['payload/' . $path] = $bytes;
    ksort($sourceFiles, SORT_STRING);
    $sourceHash = hash_init('sha256');
    foreach ($sourceFiles as $path => $bytes) {
        hash_update($sourceHash, $path . "\0" . hash('sha256', (string)$bytes) . "\n");
    }
    $sourceDigest = hash_final($sourceHash);
    if (!hash_equals('e40014fd8ef48bd5f3b4d88ee3aac73c15eebcccbc3bf5a7a72f29f56b8df2d6', $sourceDigest)
        || count($sourceFiles) !== 16
        || !is_array($manifest) || ($manifest['id'] ?? null) !== 'midnight-luxury'
        || ($manifest['publisher'] ?? null) !== 'adult-core-studio'
        || ($manifest['version'] ?? null) !== '1.7.0'
        || ($manifest['asset_provenance']['commercial_approval'] ?? null) !== false) {
        throw new RuntimeException('Exact signed beta.14 theme source authority is unexpected.');
    }
    $manifest['files'] = [];
    foreach ($files as $path => $bytes) {
        $manifest['files'][] = ['path' => $path, 'sha256' => hash('sha256', $bytes)];
    }
    $raw = json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ) . "\n";
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($key === false || !openssl_sign($raw, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not create the in-memory CI-only theme signature.');
    }
    $details = openssl_pkey_get_details($key);
    $public = is_array($details) ? ($details['key'] ?? null) : null;
    if (!is_string($public)
        || openssl_verify($raw, $signature, $public, OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('CI-only theme signature did not verify.');
    }
    $trust = $root . '/config/trusted-publishers';
    if ((file_exists($trust) && (!is_dir($trust) || is_link($trust)))
        || (!is_dir($trust) && !mkdir($trust, 0700, true))) {
        throw new RuntimeException('Could not create the disposable publisher trust directory.');
    }
    chmod($trust, 0700);
    $publicPath = $trust . '/adult-core-studio.pem';
    if (file_exists($publicPath) || is_link($publicPath)
        || file_put_contents($publicPath, $public, LOCK_EX) !== strlen($public)
        || !chmod($publicPath, 0600)) {
        throw new RuntimeException('Could not provision the disposable publisher public key.');
    }
    $package = $private . '/midnight-luxury-ephemeral.zip';
    $zip = new ZipArchive();
    if ($zip->open($package, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Could not create the disposable theme package.');
    }
    $entries = [
        'package.json' => $raw,
        'package.sig' => base64_encode($signature) . "\n",
    ];
    foreach ($files as $path => $bytes) $entries['payload/' . $path] = $bytes;
    ksort($entries, SORT_STRING);
    $closed = false;
    try {
        foreach ($entries as $path => $bytes) {
            if (!$zip->addFromString($path, $bytes)) {
                throw new RuntimeException('Could not add a disposable theme package entry.');
            }
        }
    } finally {
        $closed = $zip->close();
    }
    if (!$closed) throw new RuntimeException('Could not close the disposable theme package.');
    $installed = (new PackageStore($root, null, $pdo))->install(
        $package,
        (string)$pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn(),
        ['fileinfo', 'image_normalization', 'storage_writable'],
    );
    if (($installed['id'] ?? null) !== 'midnight-luxury'
        || ($installed['publisher'] ?? null) !== 'adult-core-studio'
        || ($installed['asset_provenance']['commercial_approval'] ?? null) !== false) {
        throw new RuntimeException('Disposable installed theme identity is unexpected.');
    }
    $json([
        'theme_installed' => true,
        'theme_id' => 'midnight-luxury',
        'source_tree_sha256' => $sourceDigest,
        'publisher_key' => 'ephemeral_ci_only',
        'commercial_approval' => false,
        'production_ready' => false,
    ]);
    exit;
}

$snapshot = static function () use ($pdo, $root): array {
    $users = $pdo->query('SELECT id,email,role,status,password_hash FROM ac_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($users as &$user) {
        $user['id'] = (int)$user['id'];
        $user['password_hash_sha256'] = hash('sha256', (string)$user['password_hash']);
        unset($user['password_hash']);
    }
    unset($user);
    $settings = $pdo->query('SELECT setting_key,setting_value FROM ac_settings ORDER BY setting_key')->fetchAll(PDO::FETCH_ASSOC);
    $migrations = $pdo->query('SELECT version FROM ac_schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    $files = [];
    foreach (['config/app-key.php','config/database.php','config/license.php','storage/install-state.json','storage/license-cache.json'] as $relative) {
        $path = $root . '/' . $relative;
        if (is_file($path) && !is_link($path)) $files[$relative] = hash_file('sha256', $path);
    }
    // Include all persisted columns, even fields unrelated to the entitlement join.
    $retained = [];
    foreach (['ac_membership_tiers', 'ac_memberships', 'ac_content', 'ac_media'] as $table) {
        $retained[$table] = $pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    $keys = $pdo->query("SELECT media.private_storage_key FROM ac_users u
        JOIN ac_memberships m ON m.user_id=u.id
        JOIN ac_membership_tiers t ON t.id=m.tier_id
        JOIN ac_content c ON c.tier_id=t.id
        JOIN ac_media media ON media.content_id=c.id
        WHERE u.email='member@example.test' AND u.role='member' AND u.status='active'
        AND m.status='active' AND m.starts_at<=UTC_TIMESTAMP() AND m.expires_at>UTC_TIMESTAMP()
        AND t.is_active=1 AND c.status='draft' AND c.visibility='paid' AND c.review_status='pending'
        AND media.review_status='pending' AND media.mime_type='image/png'")->fetchAll(PDO::FETCH_COLUMN);
    if (count($keys) !== 1 || !preg_match('/^[a-f0-9]{40}$/D', $keys[0])) {
        throw new RuntimeException('Member entitlement or pending content relationship changed.');
    }
    $media = $root . '/storage/private-media/' . $keys[0] . '.bin';
    if (is_link($root . '/storage') || is_link(dirname($media)) || is_link($media)
        || !is_file($media) || (fileperms($media) & 0777) !== 0600 || !filesize($media)
        || !is_string($digest = hash_file('sha256', $media))) {
        throw new RuntimeException('Private media is unavailable or its permissions changed.');
    }
    $retained['media_sha256'] = $digest;
    $record = [
        'edition' => (string)$pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn(),
        'membership_content_sha256' => hash('sha256', json_encode($retained, JSON_THROW_ON_ERROR)),
        'users' => $users,
        'settings' => $settings,
        'migrations' => $migrations,
        'private_file_sha256' => $files,
    ];
    $record['persistence_sha256'] = hash('sha256', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    return $record;
};

if ($action === 'snapshot') {
    $json($snapshot());
    exit;
}

if (count($argv) !== 6) throw new RuntimeException('Transition requires beta.13, beta.14 and private work paths.');
$beta13 = $argv[3];
$beta14 = $argv[4];
$private = $argv[5];
if (!is_dir($beta13) || !is_dir($beta14) || !is_dir($private) || is_link($private)
    || realpath($private) === '/' || (fileperms($private) & 0077) !== 0) {
    throw new RuntimeException('Transition fixture paths are unsafe.');
}
require dirname(__DIR__) . '/src/Support/Autoload.php';

$paths = static function (string $dir, string $version): array {
    $base = $dir . '/adult-core-1.0.0-' . $version;
    return [
        'zip' => $base . '.zip', 'checksum' => $base . '.zip.sha256',
        'manifest' => $base . '.manifest.json', 'signature' => $base . '.manifest.sig',
        'upgrade' => $base . '-upgrade.zip', 'upgrade_checksum' => $base . '-upgrade.zip.sha256',
        'upgrade_manifest' => $base . '-upgrade.manifest.json', 'upgrade_signature' => $base . '-upgrade.manifest.sig',
        'matrix' => $base . '.release-matrix.json', 'set' => $base . '.release-set.json',
        'set_signature' => $base . '.release-set.sig', 'key' => $base . '-STAGING-PUBLIC-KEY.pem',
    ];
};
$old = $paths($beta13, 'beta.13');
$new = $paths($beta14, 'beta.14');
$oldKey = $read($old['key'], 8192);
$newKey = $read($new['key'], 8192);
if (!hash_equals($oldKey, $newKey)) throw new RuntimeException('Publisher verification key changed between releases.');

$oldSet = json_decode($read($old['set'], 262144), true, 16, JSON_THROW_ON_ERROR);
$newSet = json_decode($read($new['set'], 262144), true, 16, JSON_THROW_ON_ERROR);
if (($oldSet['version'] ?? null) !== '1.0.0-beta.13'
    || ($newSet['version'] ?? null) !== '1.0.0-beta.14'
    || ($oldSet['source_commit'] ?? null) !== '5dafcd18338834df111402b6d7475c6cb287b8f3'
    || ($newSet['source_commit'] ?? null) !== '068ea077af6559dd100a77b2caab25c1582fc1c8'
    || ($oldSet['gate_evidence']['open_gate_count'] ?? null) !== 10
    || ($newSet['gate_evidence']['open_gate_count'] ?? null) !== 10
    || ($oldSet['authorization']['owner_authorized'] ?? null) !== false
    || ($newSet['authorization']['owner_authorized'] ?? null) !== false
    || ($oldSet['authorization']['publication_authorized'] ?? null) !== false
    || ($newSet['authorization']['publication_authorized'] ?? null) !== false) {
    throw new RuntimeException('Signed release identities or gate status are unexpected.');
}

$oldManifest = $read($old['manifest'], 262144);
$oldSignature = $read($old['signature'], 8192);
$newManifest = $read($new['manifest'], 262144);
$newSignature = $read($new['signature'], 8192);
$oldStage = $private . '/beta13-source';
$newStage = $private . '/beta14-source';
SourceStage::prepare($root, $old['zip'], $oldManifest, $oldSignature, $oldKey, $oldStage);
SourceStage::prepare($root, $new['zip'], $newManifest, $newSignature, $newKey, $newStage);

$oldInventory = SourceArchive::verifiedInventory($old['zip'], $oldManifest, $oldSignature, $oldKey);
$sourceInventory = SourceArchive::verifiedInventory($new['zip'], $newManifest, $newSignature, $newKey);
$upgradeManifest = $read($new['upgrade_manifest'], 262144);
$upgradeSignature = $read($new['upgrade_signature'], 8192);
$upgradeInventory = UpgradeArchive::verifiedInventory($new['upgrade'], $upgradeManifest, $upgradeSignature, $newKey);
UpgradeArchive::assertExactSourceSubset($sourceInventory, $upgradeInventory);
if (($oldInventory['source_commit'] ?? null) !== ($oldSet['source_commit'] ?? null)
    || ($sourceInventory['source_commit'] ?? null) !== ($newSet['source_commit'] ?? null)
    || !hash_equals((string)$oldSet['artifacts']['source_install']['sha256'], (string)hash_file('sha256', $old['zip']))
    || !hash_equals((string)$newSet['artifacts']['runtime_upgrade']['sha256'], (string)hash_file('sha256', $new['upgrade']))) {
    throw new RuntimeException('Verified source/upgrade bytes differ from the preverified release-set identities.');
}

$upgradeStage = $private . '/beta14-upgrade-bytes';
if (!mkdir($upgradeStage, 0700) || !chmod($upgradeStage, 0700)) throw new RuntimeException('Cannot create private upgrade stage.');
$zip = new ZipArchive();
if ($zip->open($new['upgrade'], ZipArchive::RDONLY) !== true) throw new RuntimeException('Cannot reopen signed upgrade.');
try {
    foreach ($upgradeInventory['files'] as $record) {
        $target = $upgradeStage . '/' . $record['path'];
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) throw new RuntimeException('Cannot create upgrade stage path.');
        chmod(dirname($target), 0700);
        $input = $zip->getStream($record['path']);
        $output = fopen($target, 'x+b');
        if (!is_resource($input) || !is_resource($output)) throw new RuntimeException('Cannot stage signed upgrade entry.');
        try {
            chmod($target, 0600);
            $hash = hash_init('sha256');
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if (!is_string($chunk)) throw new RuntimeException('Signed upgrade entry became unreadable.');
                if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) throw new RuntimeException('Upgrade stage write failed.');
                hash_update($hash, $chunk);
            }
            if (!hash_equals($record['sha256'], hash_final($hash))) throw new RuntimeException('Staged upgrade digest mismatch.');
        } finally { fclose($input); fclose($output); }
    }
} finally { $zip->close(); }

$preflight = SourceUpdatePreflight::inspect(
    $root, $newStage, $old['zip'], $oldManifest, $oldSignature,
    $new['zip'], $newManifest, $newSignature, $newKey, $pdo
);
$rollback = SourceRollbackReadiness::inspect(
    $root, $oldStage, $newStage, $old['zip'], $oldManifest, $oldSignature,
    $new['zip'], $newManifest, $newSignature, $newKey
);
$rehearsal = SourceTransitionRehearsal::inspect(
    $root, $oldStage, $newStage, $old['zip'], $oldManifest, $oldSignature,
    $new['zip'], $newManifest, $newSignature, $newKey
);
if ($preflight['ready_for_activation'] !== false || $rollback['rollback_implemented'] !== false
    || $rehearsal['ready_for_activation'] !== false || $preflight['installed_database_migrations_checked'] !== true) {
    throw new RuntimeException('Acceptance evidence attempted to elevate a production readiness flag.');
}

$observe = static function () use ($root, $newStage, $old, $new, $oldManifest, $oldSignature, $newManifest, $newSignature, $newKey): array {
    return SourceUpdatePreflight::inspectInterrupted(
        $root, $newStage, $old['zip'], $oldManifest, $oldSignature,
        $new['zip'], $newManifest, $newSignature, $newKey
    );
};
$advance = static function () use ($root, $upgradeStage, $oldInventory, $sourceInventory, $observe): array {
    $state = $observe();
    while ($state['applied_operations_observed'] < $state['planned_operations']) {
        ExecutableSourceRollback::forwardOne(
            $root, $upgradeStage, $oldInventory['files'], $sourceInventory['files'], $state
        );
        $state = $observe();
    }
    if ($state['observed_source_state'] !== 'candidate'
        || trim((string)file_get_contents($root . '/VERSION')) !== '1.0.0-beta.14') {
        throw new RuntimeException('Disposable installed runtime did not reach the exact signed candidate.');
    }
    return $state;
};
$beforeTransition = $snapshot();
$observed = $advance();
while ($observed['applied_operations_observed'] > 0) {
    ExecutableSourceRollback::reverseOne(
        $root, $oldStage, $oldInventory['files'], $sourceInventory['files'], $observed
    );
    $observed = $observe();
}
if ($observed['observed_source_state'] !== 'baseline'
    || trim((string)file_get_contents($root . '/VERSION')) !== '1.0.0-beta.13'
    || $snapshot() !== $beforeTransition) {
    throw new RuntimeException('The pre-migration inverse did not restore the installed baseline and preserve its state.');
}
$observed = $advance();
if ($snapshot() !== $beforeTransition) {
    throw new RuntimeException('The repeated signed cutover changed the persisted installation.');
}

$json([
    'schema' => 'adult-core-beta13-beta14-installed-upgrade-acceptance-v1',
    'baseline_release_id' => 471334417,
    'candidate_release_id' => 489793948,
    'baseline_source_commit' => $oldSet['source_commit'],
    'candidate_source_commit' => $newSet['source_commit'],
    'baseline_zip_sha256' => $oldSet['artifacts']['source_install']['sha256'],
    'candidate_upgrade_zip_sha256' => $newSet['artifacts']['runtime_upgrade']['sha256'],
    'publisher_public_key_sha256' => $newSet['publisher_public_key_sha256'],
    'transition_plan_sha256' => $preflight['transition_plan_sha256'],
    'planned_operations' => $observed['planned_operations'],
    'candidate_runtime_files' => $preflight['candidate_runtime_files'],
    'installed_database_migrations_checked' => true,
    'signed_database_contract_changed' => $preflight['declared_database_contract_changed'],
    'rollback_material_verified' => $rollback['previous_source_stage_verified'],
    'disposable_inverse_rehearsal_verified' => $rehearsal['baseline_source_restored'],
    'installed_source_inverse_verified' => true,
    'exact_candidate_runtime_observed' => true,
    'database_writers_quiesced' => false,
    'external_workers_quiesced' => false,
    'production_host_verified' => false,
    'rollback_implemented' => false,
    'ready_for_activation' => false,
    'production_ready' => false,
]);
