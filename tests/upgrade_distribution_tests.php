<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\UpgradeArchive;

if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('Upgrade distribution tests require ext-zip.');
}
$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/adultcore-upgrade-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Could not create upgrade test directory.');
$checks = 0;
$check = static function (bool $value, string $name) use (&$checks): void {
    if (!$value) throw new RuntimeException('Upgrade distribution test: ' . $name);
    ++$checks;
};
$reject = static function (callable $action, string $name) use ($check): void {
    try {
        $action();
    } catch (RuntimeException) {
        $check(true, $name);
        return;
    }
    $check(false, $name);
};
$run = static function (array $arguments, ?array &$lines = null): int {
    $command = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($command, $output, $code);
    $lines = $output;
    return $code;
};
$source = $dir . '/adult-core-source.zip';
$sourceManifest = $dir . '/adult-core-source.manifest.json';
$sourceSignature = $dir . '/adult-core-source.manifest.sig';
$upgrade = $dir . '/adult-core-upgrade.zip';
$upgradeManifest = $dir . '/adult-core-upgrade.manifest.json';
$upgradeSignature = $dir . '/adult-core-upgrade.manifest.sig';
$privatePath = $dir . '/release-private.pem';
$publicPath = $dir . '/release-public.pem';

try {
    $keys = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'private_key_bits' => 2048,
    ]);
    if ($keys === false || !openssl_pkey_export($keys, $privatePem)) {
        throw new RuntimeException('Could not create upgrade test signing key.');
    }
    $details = openssl_pkey_get_details($keys);
    if (!is_array($details) || !is_string($details['key'] ?? null)) {
        throw new RuntimeException('Could not export upgrade test public key.');
    }
    file_put_contents($privatePath, $privatePem, LOCK_EX);
    chmod($privatePath, 0600);
    file_put_contents($publicPath, $details['key'], LOCK_EX);
    chmod($publicPath, 0600);

    $check($run([PHP_BINARY, $root . '/scripts/build-release.php', $source]) === 0,
        'Universal source/install ZIP built');
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-source-release.php',
        $source, $privatePath, $sourceManifest, $sourceSignature,
    ]) === 0, 'Universal source ZIP signed offline');
    $check($run([
        PHP_BINARY, $root . '/scripts/build-upgrade-release.php',
        $source, $sourceManifest, $sourceSignature, $publicPath, $upgrade,
    ]) === 0, 'Upgrade ZIP derived from authenticated universal source');
    $check(is_file($upgrade) && is_file($upgrade . '.sha256'),
        'Upgrade ZIP and checksum published together');
    $upgradeHash = hash_file('sha256', $upgrade);
    $check(is_string($upgradeHash)
        && file_get_contents($upgrade . '.sha256') === $upgradeHash . '  ' . basename($upgrade) . "\n",
        'Upgrade checksum matches the completed ZIP');
    $repeatUpgrade = $dir . '/adult-core-upgrade-repeat.zip';
    $check($run([
        PHP_BINARY, $root . '/scripts/build-upgrade-release.php',
        $source, $sourceManifest, $sourceSignature, $publicPath, $repeatUpgrade,
    ]) === 0 && hash_file('sha256', $repeatUpgrade) === $upgradeHash,
        'Independent upgrades from the same signed source are byte-identical');

    $sourceJson = file_get_contents($sourceManifest);
    $sourceSig = file_get_contents($sourceSignature);
    $public = file_get_contents($publicPath);
    if (!is_string($sourceJson) || !is_string($sourceSig) || !is_string($public)) {
        throw new RuntimeException('Could not read signed source test artifacts.');
    }
    $sourceInventory = SourceArchive::verifiedInventory($source, $sourceJson, $sourceSig, $public);
    $upgradeInventory = UpgradeArchive::inventory($upgrade);
    UpgradeArchive::assertExactSourceSubset($sourceInventory, $upgradeInventory);
    $check(true, 'Upgrade is exact runtime subset of signed source ZIP');
    foreach ($upgradeInventory['files'] as $record) {
        $check(SourceUpdatePreflight::runtimePath($record['path']),
            'Every upgrade entry is in the runtime allowlist');
    }
    $upgradePaths = array_column($upgradeInventory['files'], 'path');
    foreach ([
        'install/index.php', 'scripts/build-release.php', 'tests/run.php',
        'docs/SIGNED_SOURCE_RELEASES.md', 'themes/default/theme.json',
    ] as $excluded) {
        $check(!in_array($excluded, $upgradePaths, true),
            'Upgrade excludes non-runtime path ' . $excluded);
    }

    $check($run([
        PHP_BINARY, $root . '/scripts/sign-upgrade-release.php',
        $upgrade, $privatePath, $upgradeManifest, $upgradeSignature,
    ]) === 0, 'Runtime upgrade signed with its distinct manifest type');
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-upgrade-release.php',
        $upgrade, $upgradeManifest, $upgradeSignature, $publicPath,
    ]) === 0, 'Detached upgrade signature verifies every runtime file');
    $setLines = [];
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $publicPath,
    ], $setLines) === 0, 'Complete signed source and upgrade set verifies together');
    $set = json_decode(implode("\n", $setLines), true, 12, JSON_THROW_ON_ERROR);
    $check(($set['source_signature_verified'] ?? false) === true
        && ($set['upgrade_signature_verified'] ?? false) === true
        && ($set['upgrade_exact_runtime_subset'] ?? false) === true,
        'Release-set receipt records both signatures and exact subset');
    $check(is_string($set['source_commit'] ?? null)
        && preg_match('/^[a-f0-9]{40}$/D', $set['source_commit']) === 1
        && $set['source_commit'] === ($sourceInventory['source_commit'] ?? null),
        'Release-set receipt exposes the authenticated clean source commit');
    $check(($set['production_ready'] ?? null) === false
        && ($set['owner_authorized'] ?? null) === false,
        'Development release-set verification cannot authorize production');

    $upgradeJson = file_get_contents($upgradeManifest);
    $upgradeSig = file_get_contents($upgradeSignature);
    if (!is_string($upgradeJson) || !is_string($upgradeSig)) {
        throw new RuntimeException('Could not read signed upgrade test artifacts.');
    }
    $reject(static fn() => UpgradeArchive::verify(
        $upgrade, $sourceJson, $sourceSig, $public
    ), 'Signed source manifest cannot be confused with upgrade manifest');
    $reject(static fn() => SourceArchive::verify(
        $source, $upgradeJson, $upgradeSig, $public
    ), 'Signed upgrade manifest cannot be confused with source manifest');

    $originalHash = hash_file('sha256', $upgrade);
    $check($run([
        PHP_BINARY, $root . '/scripts/build-upgrade-release.php',
        $source, $sourceManifest, $sourceSignature, $publicPath, $upgrade,
    ]) !== 0 && hash_file('sha256', $upgrade) === $originalHash,
        'Builder refuses to overwrite an existing upgrade or checksum');

    $badZip = $dir . '/bad-upgrade.zip';
    if (!copy($upgrade, $badZip)) throw new RuntimeException('Could not copy bad upgrade fixture.');
    $zip = new ZipArchive();
    if ($zip->open($badZip) !== true || !$zip->addFromString('install/index.php', '<?php')) {
        throw new RuntimeException('Could not add non-runtime upgrade fixture.');
    }
    $index = $zip->locateName('install/index.php');
    if ($index === false || !$zip->setExternalAttributesIndex(
        $index, ZipArchive::OPSYS_UNIX, 0100644 << 16
    ) || !$zip->close()) {
        throw new RuntimeException('Could not close non-runtime upgrade fixture.');
    }
    $reject(static fn() => UpgradeArchive::inventory($badZip),
        'Upgrade rejects installer and all other non-runtime entries');

    $tamperedChecksum = $dir . '/tampered.sha256';
    file_put_contents($tamperedChecksum, str_repeat('0', 64) . '  ' . basename($upgrade) . "\n");
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $tamperedChecksum, $upgradeManifest, $upgradeSignature,
        $publicPath,
    ]) !== 0, 'Release set rejects a forged upgrade checksum');

    $forgedSignature = $dir . '/forged.sig';
    file_put_contents($forgedSignature, base64_encode(random_bytes(256)) . "\n");
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $forgedSignature,
        $publicPath,
    ]) !== 0, 'Release set rejects a forged upgrade signature');

    echo "Passed {$checks} authenticated upgrade distribution checks.\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($dir);
}
