<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Package\PackageStore;
use AdultCore\Package\PackageVerifier;
use AdultCore\Theme\ProfessionalThemeCatalog;

if (!class_exists(ZipArchive::class) || !extension_loaded('openssl') || !extension_loaded('gd')) {
    throw new RuntimeException('Theme package delivery tests require ext-zip, OpenSSL and GD.');
}

$repository = dirname(__DIR__);
$builder = $repository . '/scripts/build-signed-package.php';
$temporary = sys_get_temp_dir() . '/adult-core-theme-delivery-' . bin2hex(random_bytes(8));
$checks = 0;

function deliveryCheck(bool $condition, string $name): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('Theme delivery test failed: ' . $name);
    }
    ++$checks;
}

/** @param list<string> $arguments @param list<string>|null $output */
function deliveryRun(array $arguments, ?array &$output = null): int
{
    $command = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
    $lines = [];
    $code = 0;
    exec($command, $lines, $code);
    $output = $lines;
    return $code;
}

function deliveryRemoveTree(string $directory): void
{
    if (!is_dir($directory) || is_link($directory)) {
        return;
    }
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            deliveryRemoveTree($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($directory);
}

function deliveryInstallRoot(string $root, string $publicKey): void
{
    mkdir($root, 0700, true);
    mkdir($root . '/storage', 0700);
    mkdir($root . '/config', 0700);
    mkdir($root . '/config/trusted-publishers', 0700);
    file_put_contents($root . '/config/trusted-publishers/adult-core-studio.pem', $publicKey);
}

mkdir($temporary, 0700);
try {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false || !openssl_pkey_export($key, $privateKey)) {
        throw new RuntimeException('Could not generate ephemeral theme delivery test key.');
    }
    $keyDetails = openssl_pkey_get_details($key);
    $publicKey = is_array($keyDetails) ? ($keyDetails['key'] ?? null) : null;
    if (!is_string($publicKey)) {
        throw new RuntimeException('Could not derive ephemeral theme delivery public key.');
    }
    $privateKeyPath = $temporary . '/ephemeral-private.pem';
    $trust = $temporary . '/trusted-publishers';
    $wrongTrust = $temporary . '/wrong-trust';
    mkdir($trust, 0700);
    mkdir($wrongTrust, 0700);
    file_put_contents($privateKeyPath, $privateKey);
    chmod($privateKeyPath, 0600);
    file_put_contents($trust . '/adult-core-studio.pem', $publicKey);
    $wrongKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $wrongDetails = $wrongKey === false ? false : openssl_pkey_get_details($wrongKey);
    if (!is_array($wrongDetails) || !is_string($wrongDetails['key'] ?? null)) {
        throw new RuntimeException('Could not create wrong-trust fixture.');
    }
    file_put_contents($wrongTrust . '/adult-core-studio.pem', $wrongDetails['key']);

    $expectedThemes = [
        'midnight-luxury', 'neon-nights', 'red-velvet',
        'pink-obsession', 'monochrome', 'cyber-afterdark',
    ];
    $storeSource = file_get_contents($repository . '/src/Package/PackageStore.php');
    deliveryCheck(is_string($storeSource) && !str_contains($storeSource, 'validateUnsignedCandidate'),
        'non-authoritative unsigned candidate API is unreachable from PackageStore');
    deliveryCheck(array_keys(ProfessionalThemeCatalog::THEMES) === $expectedThemes,
        'exact six Professional Theme IDs retained');

    foreach ($expectedThemes as $themeId) {
        $source = $repository . '/themes/' . $themeId;
        $sourceManifestRaw = file_get_contents($source . '/manifest.json');
        $sourceManifest = is_string($sourceManifestRaw)
            ? json_decode($sourceManifestRaw, true, 16, JSON_THROW_ON_ERROR) : null;
        if (!is_array($sourceManifest)) {
            throw new RuntimeException('Could not read exact source manifest ' . $themeId);
        }
        $candidateA = $temporary . '/' . $themeId . '-candidate-a';
        $candidateB = $temporary . '/' . $themeId . '-candidate-b';
        $signature = $temporary . '/' . $themeId . '.sig';
        $zipA = $temporary . '/' . $themeId . '-a.zip';
        $zipB = $temporary . '/' . $themeId . '-b.zip';
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'candidate', $source . '/manifest.json', $source . '/payload', $candidateA,
        ], $output) === 0, $themeId . ' candidate A builds: ' . implode("\n", $output));
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'candidate', $source . '/manifest.json', $source . '/payload', $candidateB,
        ], $output) === 0, $themeId . ' candidate B builds: ' . implode("\n", $output));
        deliveryCheck(
            file_get_contents($candidateA . '/package.json') === file_get_contents($candidateB . '/package.json')
            && file_get_contents($candidateA . '/candidate.json') === file_get_contents($candidateB . '/candidate.json'),
            $themeId . ' unsigned candidate metadata is deterministic',
        );
        $candidateManifestRaw = file_get_contents($candidateA . '/package.json');
        $candidateManifest = is_string($candidateManifestRaw)
            ? json_decode($candidateManifestRaw, true, 16, JSON_THROW_ON_ERROR) : null;
        deliveryCheck(is_array($candidateManifest)
            && $candidateManifest['id'] === $themeId
            && $candidateManifest['publisher'] === 'adult-core-studio'
            && $candidateManifest['version'] === '1.3.0'
            && $candidateManifest['minimum_core_version'] === '0.8.6'
            && $candidateManifest['editions'] === ['lite', 'pro']
            && ($candidateManifest['asset_provenance']['review_status'] ?? null) === 'publisher_review_required'
            && ($candidateManifest['asset_provenance']['commercial_approval'] ?? null) === false,
            $themeId . ' candidate preserves compatibility and provenance authority');
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'sign', $candidateA, $privateKeyPath, $signature,
        ], $output) === 0, $themeId . ' candidate is signed only with ephemeral key: ' . implode("\n", $output));
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'assemble', $candidateA, $signature, $trust, $zipA,
        ], $output) === 0, $themeId . ' package A assembles: ' . implode("\n", $output));
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'assemble', $candidateA, $signature, $trust, $zipB,
        ], $output) === 0, $themeId . ' package B assembles: ' . implode("\n", $output));
        deliveryCheck(hash_file('sha256', $zipA) === hash_file('sha256', $zipB),
            $themeId . ' ZIP bytes are deterministic for one detached signature');

        $verifier = new PackageVerifier($trust);
        $verified = $verifier->inspect($zipA);
        deliveryCheck($verified['manifest'] === $candidateManifest
            && $verified['raw_manifest'] === $candidateManifestRaw,
            $themeId . ' final ZIP passes authoritative PackageVerifier inspection');
        $sourceBytesMatch = true;
        foreach ($verified['files'] as $path => $bytes) {
            if (file_get_contents($source . '/payload/' . $path) !== $bytes) {
                $sourceBytesMatch = false;
                break;
            }
        }
        deliveryCheck($sourceBytesMatch,
            $themeId . ' final ZIP preserves every exact source-pack payload byte');

        $archive = new ZipArchive();
        deliveryCheck($archive->open($zipA, ZipArchive::RDONLY) === true,
            $themeId . ' deterministic ZIP reopens');
        $names = [];
        $metadataOk = true;
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $stat = $archive->statIndex($index);
            $name = is_array($stat) ? ($stat['name'] ?? null) : null;
            $opsys = 0;
            $attributes = 0;
            if (!is_string($name) || !is_array($stat)
                || ($stat['mtime'] ?? null) !== 315532800
                || ($stat['comp_method'] ?? null) !== ZipArchive::CM_STORE
                || !$archive->getExternalAttributesIndex($index, $opsys, $attributes)
                || $opsys !== ZipArchive::OPSYS_UNIX
                || (($attributes >> 16) & 0177777) !== 0100644) {
                $metadataOk = false;
                break;
            }
            $names[] = $name;
        }
        $archive->close();
        $sortedNames = $names;
        sort($sortedNames, SORT_STRING);
        deliveryCheck($metadataOk && $names === $sortedNames,
            $themeId . ' ZIP order, timestamp, storage method and file mode are fixed');

        foreach (['lite', 'pro'] as $edition) {
            $installRoot = $temporary . '/install-' . $themeId . '-' . $edition;
            deliveryInstallRoot($installRoot, $publicKey);
            $installed = (new PackageStore($installRoot))->install(
                $zipA, $edition, ['fileinfo', 'image_normalization'],
            );
            $registry = json_decode((string) file_get_contents(
                $installRoot . '/storage/packages/registry.json',
            ), true, 16, JSON_THROW_ON_ERROR);
            deliveryCheck($installed === $candidateManifest
                && ($registry['themes'][$themeId]['enabled'] ?? null) === false,
                $themeId . ' installs independently disabled on ' . $edition);
        }

        $wrongOutput = $temporary . '/' . $themeId . '-wrong-trust.zip';
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'assemble', $candidateA, $signature, $wrongTrust, $wrongOutput,
        ], $output) !== 0 && !file_exists($wrongOutput),
            $themeId . ' assembly refuses an untrusted publisher key');
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'assemble', $candidateA, $signature, $trust, $zipA,
        ], $output) !== 0, $themeId . ' assembly refuses output overwrite');

        $payloadPaths = array_keys($verified['files']);
        $tamperPath = $candidateA . '/payload/' . $payloadPaths[0];
        file_put_contents($tamperPath, (string) file_get_contents($tamperPath) . 'tamper');
        $tamperedOutput = $temporary . '/' . $themeId . '-tampered.zip';
        deliveryCheck(deliveryRun([
            PHP_BINARY, $builder, 'assemble', $candidateA, $signature, $trust, $tamperedOutput,
        ], $output) !== 0 && !file_exists($tamperedOutput),
            $themeId . ' assembly refuses candidate mutation after signing');
    }

    echo "Passed {$checks} deterministic all-six theme package delivery checks.\n";
} finally {
    deliveryRemoveTree($temporary);
}
