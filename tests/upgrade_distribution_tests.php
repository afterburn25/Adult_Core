<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\UpgradeArchive;
use AdultCore\Support\ReleaseMilestones;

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
$matrixPath = $dir . '/release-matrix.json';
$setManifest = $dir . '/adult-core-release-set.json';
$setSignature = $dir . '/adult-core-release-set.sig';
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
        'public/assets/visual-layout-editor.js',
        'public/assets/visual-navigation.js',
        'src/Design/VisualNavigation.php',
        'src/Design/GlobalNavigationSchema.php',
        'src/Membership/PublicMembership.php',
        'src/Membership/PublicMembershipSchema.php',
        'src/Website/PublicTeasers.php',
        'src/Website/PublicTeaserSchema.php',
        'src/Http/PublicTeaserController.php',
        'src/Http/PublicTeaserAssetController.php',
        'src/Website/PublicCatalogs.php',
        'src/Website/PublicCatalogSchema.php',
        'src/Http/PublicCatalogController.php',
        'src/Http/PublicCatalogAssetController.php',
        'src/Website/PageSeo.php',
        'src/Website/PageSeoSchema.php',
        'src/Http/PageSeoController.php',
        'src/Http/PublicDiscoveryController.php',
        'src/Media/AdminContentCatalog.php',
        'src/Http/AdminContentLibraryController.php',
        'src/Membership/TierPlanDrafts.php',
        'src/Membership/PromotionDrafts.php',
        'public/assets/membership-wizard.js',
        'src/Membership/MemberSavedContent.php',
        'src/Member/MemberCollectionsSchema.php',
        'src/Member/ViewingHistorySchema.php',
        'src/Member/ViewingHistory.php',
        'src/Member/MemberNotificationSchema.php',
        'src/Theme/ThemeCustomization.php','src/Theme/ThemeCustomizationSchema.php','src/Theme/ThemeCustomizations.php','src/Theme/ThemeCustomizationCompatibility.php','src/Theme/ThemeCustomizationMutex.php','src/Theme/ThemePresentationAuthorization.php','src/Theme/ThemeVerifiedGeneration.php','src/Theme/ThemePublicComposition.php','src/Theme/ThemePublicPresentation.php',
        'src/Media/ContentScheduleSchema.php','src/Media/ContentSchedules.php','src/Media/ScheduledPublicationRunner.php',
        'src/Http/ThemeSlotStudioController.php','src/Http/ThemePublicAssetController.php','src/Http/ThemePublicStyleController.php','public/assets/theme-slot-editor.js','public/assets/theme-slot-canvas.js','public/assets/theme-shell-preview.js','public/assets/theme-creator-wizard.js','public/assets/theme-public-components.css',
        'src/Member/MemberNotifications.php',
          'src/Theme/ProfessionalThemeCatalog.php','src/Theme/ThemeCreatorOnboarding.php','src/Theme/ThemeCreatorBatch.php',
        'src/Theme/ThemePackageMetadata.php',
        'src/Theme/ThemeAssets.php',
        'src/Http/ThemePreviewController.php',
        'src/Http/AdminController.php',
        'src/Package/PackageVerifier.php',
        'public/assets/style.css',
        'src/Theme/ThemeAssetProvenance.php',
        'src/Theme/ThemeCssPolicy.php',
        'src/Theme/ThemePackageBlueprint.php',
        'src/Theme/ThemeBlueprintV2.php',
        'src/Theme/catalog/midnight-luxury.css',
        'src/Theme/catalog/neon-nights.css',
        'src/Theme/catalog/red-velvet.css',
        'src/Theme/catalog/pink-obsession.css',
        'src/Theme/catalog/monochrome.css',
        'src/Theme/catalog/cyber-afterdark.css',
    ] as $themeRuntime) {
        $check(in_array($themeRuntime, $upgradePaths, true),
            'Upgrade carries Professional Theme runtime ' . $themeRuntime);
    }
    $topologyZip = new ZipArchive();
    if ($topologyZip->open($upgrade, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Could not inspect separated artwork upgrade fixture.');
    }
    $topologyRuntime = $topologyZip->getFromName('src/Theme/ThemePackageBlueprint.php');
    $topologyZip->close();
    $check(is_string($topologyRuntime)
        && str_contains($topologyRuntime, "'decorative_overlays'")
        && str_contains($topologyRuntime, "'section_transitions'"),
        'Upgrade carries the closed separated-artwork topology runtime');
    foreach ([
        'scripts/process-creator-video.php',
        'scripts/creator-video-worker-lifecycle.php',
        'scripts/check-creator-video-worker-alert.php',
        'scripts/deploy-creator-video-systemd.sh',
        'scripts/ship-backup-s3.php',
        'scripts/fetch-backup-s3.php',
        'scripts/check-backup-s3.php',
        'scripts/publish-scheduled-content.php',
        'examples/pro-worker/adult-core-creator-video.service',
        'examples/pro-worker/adult-core-creator-video.timer',
    ] as $operatorRuntime) {
        $check(in_array($operatorRuntime, $upgradePaths, true),
            'Upgrade carries signed installed operator runtime ' . $operatorRuntime);
    }
    foreach (SourceUpdatePreflight::operatorRuntimePaths() as $operatorRuntime) {
        $check(!SourceUpdatePreflight::upgradePath($operatorRuntime, '1.0.0-beta.1')
            && SourceUpdatePreflight::upgradePath($operatorRuntime, '1.0.0-beta.2'),
            'Versioned upgrade contract preserves beta.1 and requires beta.2 operator path');
    }
    foreach ([
        'install/index.php', 'scripts/build-release.php', 'scripts/build-signed-package.php', 'tests/run.php',
        'scripts/sign-source-release.php', 'examples/nginx/adult-core.conf',
        'docs/SIGNED_SOURCE_RELEASES.md', 'themes/default/theme.json',
    ] as $excluded) {
        $check(!in_array($excluded, $upgradePaths, true),
            'Upgrade excludes non-runtime path ' . $excluded);
    }

    $legacyUpgrade = $dir . '/adult-core-beta1-compatible-upgrade.zip';
    if (!copy($upgrade, $legacyUpgrade)) {
        throw new RuntimeException('Could not create historical upgrade compatibility fixture.');
    }
    $zip = new ZipArchive();
    if ($zip->open($legacyUpgrade) !== true) {
        throw new RuntimeException('Could not open historical upgrade compatibility fixture.');
    }
    foreach (SourceUpdatePreflight::operatorRuntimePaths() as $operatorRuntime) {
        if (!$zip->deleteName($operatorRuntime)) {
            throw new RuntimeException('Could not remove post-beta.1 operator runtime fixture.');
        }
    }
    if (!$zip->addFromString('VERSION', "1.0.0-beta.1\n")) {
        throw new RuntimeException('Could not set historical upgrade version fixture.');
    }
    $index = $zip->locateName('VERSION');
    if ($index === false || !$zip->setExternalAttributesIndex(
        $index, ZipArchive::OPSYS_UNIX, 0100644 << 16
    ) || !$zip->close()) {
        throw new RuntimeException('Could not close historical upgrade compatibility fixture.');
    }
    $legacyInventory = UpgradeArchive::inventory($legacyUpgrade);
    $legacySource = $sourceInventory;
    $legacySource['version'] = '1.0.0-beta.1';
    $legacyVersionDigest = array_column($legacyInventory['files'], 'sha256', 'path')['VERSION'];
    foreach ($legacySource['files'] as &$record) {
        if ($record['path'] === 'VERSION') $record['sha256'] = $legacyVersionDigest;
    }
    unset($record);
    UpgradeArchive::assertExactSourceSubset($legacySource, $legacyInventory);
    $check(true, 'Current verifier preserves the historical beta.1 four-tree upgrade contract');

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

    $matrixJson = json_encode(
        ReleaseMilestones::report(),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . "\n";
    file_put_contents($matrixPath, $matrixJson, LOCK_EX);
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $matrixPath, $publicPath, $privatePath, $setManifest, $setSignature,
    ]) === 0, 'Top-level manifest signs the complete artifact and evidence set');
    $signedSetLines = [];
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-signed-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $matrixPath, $publicPath, $setManifest, $setSignature,
    ], $signedSetLines) === 0, 'Signed top-level release set verifies independently');
    $signedSet = json_decode(implode("\n", $signedSetLines), true, 12, JSON_THROW_ON_ERROR);
    $check(($signedSet['artifacts_authenticated'] ?? false) === true
        && ($signedSet['documentation_authenticated'] ?? false) === true
        && ($signedSet['gate_evidence_authenticated'] ?? false) === true,
        'Signed set receipt authenticates artifacts, documentation, and gate evidence');
    $check(($signedSet['source_commit'] ?? null) === ($sourceInventory['source_commit'] ?? null),
        'Signed set receipt exposes the authenticated source commit');
    $check(($signedSet['open_gate_count'] ?? null) === 10
        && ($signedSet['candidate_ready_for_owner_authorization'] ?? null) === false
        && ($signedSet['owner_authorized'] ?? null) === false
        && ($signedSet['publication_authorized'] ?? null) === false,
        'Signed development evidence cannot imply candidate, owner, or publication authorization');

    $repeatSetManifest = $dir . '/adult-core-release-set-repeat.json';
    $repeatSetSignature = $dir . '/adult-core-release-set-repeat.sig';
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $matrixPath, $publicPath, $privatePath, $repeatSetManifest, $repeatSetSignature,
    ]) === 0
        && file_get_contents($repeatSetManifest) === file_get_contents($setManifest)
        && file_get_contents($repeatSetSignature) === file_get_contents($setSignature),
        'Repeated complete-set signing is byte-identical');

    $tamperedMatrixPath = $dir . '/tampered-release-matrix.json';
    file_put_contents($tamperedMatrixPath, $matrixJson . " ", LOCK_EX);
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-signed-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $tamperedMatrixPath, $publicPath, $setManifest, $setSignature,
    ]) !== 0, 'Signed release set rejects any raw gate-evidence byte change');

    $falseReady = ReleaseMilestones::report();
    $falseReady['production_ready'] = true;
    $falseReadyPath = $dir . '/false-ready-release-matrix.json';
    file_put_contents($falseReadyPath, json_encode(
        $falseReady,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . "\n", LOCK_EX);
    $falseReadyManifest = $dir . '/false-ready-release-set.json';
    $falseReadySignature = $dir . '/false-ready-release-set.sig';
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $falseReadyPath, $publicPath, $privatePath, $falseReadyManifest, $falseReadySignature,
    ]) !== 0 && !file_exists($falseReadyManifest) && !file_exists($falseReadySignature),
        'Signer rejects false production readiness and leaves no outputs');

    $ready = ReleaseMilestones::report();
    $ready['production_ready'] = true;
    $ready['open_count'] = 0;
    foreach ($ready['workstreams'] as &$workstream) {
        $workstream['status'] = 'accepted';
        $workstream['remaining'] = 'No remaining acceptance work in this synthetic test fixture.';
        $workstream['needs_external'] = false;
    }
    unset($workstream);
    $readyPath = $dir . '/synthetic-ready-release-matrix.json';
    file_put_contents($readyPath, json_encode(
        $ready,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . "\n", LOCK_EX);
    $readySetManifest = $dir . '/synthetic-ready-release-set.json';
    $readySetSignature = $dir . '/synthetic-ready-release-set.sig';
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $readyPath, $publicPath, $privatePath, $readySetManifest, $readySetSignature,
    ]) === 0, 'Signer records a structurally complete synthetic zero-open matrix');
    $readyLines = [];
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-signed-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $readyPath, $publicPath, $readySetManifest, $readySetSignature,
    ], $readyLines) === 0, 'Synthetic zero-open signed evidence verifies');
    $readyReceipt = json_decode(implode("\n", $readyLines), true, 12, JSON_THROW_ON_ERROR);
    $check(($readyReceipt['open_gate_count'] ?? null) === 0
        && ($readyReceipt['candidate_ready_for_owner_authorization'] ?? null) === true
        && ($readyReceipt['owner_authorized'] ?? null) === false
        && ($readyReceipt['publication_authorized'] ?? null) === false,
        'Even accepted synthetic evidence cannot grant owner or publication authorization');

    $acceptedExternal = $ready;
    $acceptedExternal['workstreams'][0]['needs_external'] = true;
    $acceptedExternalPath = $dir . '/accepted-but-external-release-matrix.json';
    file_put_contents($acceptedExternalPath, json_encode(
        $acceptedExternal,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . "\n", LOCK_EX);
    $acceptedExternalManifest = $dir . '/accepted-but-external-release-set.json';
    $acceptedExternalSignature = $dir . '/accepted-but-external-release-set.sig';
    $check($run([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $acceptedExternalPath, $publicPath, $privatePath,
        $acceptedExternalManifest, $acceptedExternalSignature,
    ]) !== 0 && !file_exists($acceptedExternalManifest)
        && !file_exists($acceptedExternalSignature),
        'Signer rejects an accepted gate that still needs external evidence');

    $tamperedSetManifest = $dir . '/tampered-release-set.json';
    file_put_contents($tamperedSetManifest, file_get_contents($setManifest) . " ", LOCK_EX);
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-signed-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $matrixPath, $publicPath, $tamperedSetManifest, $setSignature,
    ]) !== 0, 'Signed release set rejects a tampered top-level manifest');

    $forgedSetSignature = $dir . '/forged-release-set.sig';
    file_put_contents($forgedSetSignature, base64_encode(random_bytes(256)) . "\n", LOCK_EX);
    $check($run([
        PHP_BINARY, $root . '/scripts/verify-signed-release-set.php',
        $source, $source . '.sha256', $sourceManifest, $sourceSignature,
        $upgrade, $upgrade . '.sha256', $upgradeManifest, $upgradeSignature,
        $matrixPath, $publicPath, $setManifest, $forgedSetSignature,
    ]) !== 0, 'Signed release set rejects a forged top-level signature');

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

    $badToolZip = $dir . '/bad-tool-upgrade.zip';
    if (!copy($upgrade, $badToolZip)) throw new RuntimeException('Could not copy bad tool fixture.');
    $zip = new ZipArchive();
    if ($zip->open($badToolZip) !== true
        || !$zip->addFromString('scripts/sign-source-release.php', '<?php')) {
        throw new RuntimeException('Could not add general maintainer tool fixture.');
    }
    $index = $zip->locateName('scripts/sign-source-release.php');
    if ($index === false || !$zip->setExternalAttributesIndex(
        $index, ZipArchive::OPSYS_UNIX, 0100644 << 16
    ) || !$zip->close()) {
        throw new RuntimeException('Could not close general maintainer tool fixture.');
    }
    $reject(static fn() => UpgradeArchive::inventory($badToolZip),
        'Upgrade rejects non-allowlisted scripts even beside approved operator commands');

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
