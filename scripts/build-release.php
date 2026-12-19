<?php

declare(strict_types=1);

/**
 * Developer-only source distribution builder. One package contains both Lite
 * and Pro; a real Cajun Web Pro license key chooses the installed edition.
 * The checksum is an integrity aid, NOT an authenticity signature.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Support/Autoload.php';
$dest = $argv[1] ?? null;
if (PHP_SAPI !== 'cli' || count($argv) !== 2 || !is_string($dest)
    || !str_ends_with($dest, '.zip') || !class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Usage: php scripts/build-release.php /absolute/path/release.zip (requires ext-zip)\n");
    exit(2);
}
$parent = realpath(dirname($dest));
$source = realpath($root);
if ($parent === false || $source === false || $dest[0] !== '/'
    || $parent === $source || str_starts_with($parent, $source.'/')
    || $dest !== $parent.'/'.basename($dest)
    || file_exists($dest) || is_link($dest)
    || file_exists($dest.'.sha256') || is_link($dest.'.sha256')) {
    fwrite(STDERR, "Choose new ZIP and checksum destinations outside the Adult_Core source and web root.\n");
    exit(2);
}
// Bind the real distribution to one clean Git commit. Never label modified or
// untracked publisher bytes as if they came from HEAD.
$gitBase = 'git -C ' . escapeshellarg($source);
$gitLines = [];
$gitCode = 0;
exec($gitBase . ' rev-parse --verify HEAD 2>&1', $gitLines, $gitCode);
$sourceCommit = $gitCode === 0 && count($gitLines) === 1 ? trim($gitLines[0]) : '';
if (!preg_match('/^[a-f0-9]{40}$/D', $sourceCommit)) {
    fwrite(STDERR, "Release builds require an exact Git commit checkout.\n");
    exit(2);
}
$gitLines = [];
$gitCode = 0;
exec($gitBase . ' status --porcelain=v1 --untracked-files=all 2>&1', $gitLines, $gitCode);
if ($gitCode !== 0 || $gitLines !== []) {
    fwrite(STDERR, "Release builds require a clean tracked and untracked source tree.\n");
    exit(2);
}
// Construct the pair in a fresh private sibling directory. Publish via
// exclusive hard links on the same filesystem; never truncate a prior build.
$work = $parent.'/.ac-release-build-'.bin2hex(random_bytes(16));
if (!@mkdir($work,0700)) {
    fwrite(STDERR, "Could not create private release build directory.\n");
    exit(1);
}
$tempZip = $work.'/package.zip';
$tempHash = $work.'/package.sha256';
$commitFile = $work.'/source-commit';
$zip = new ZipArchive();
$zipOpen = false;
$published = [];
$files = [];
try {
    if (!chmod($work,0700)
        || $zip->open($tempZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Could not open private release archive.');
    }
    $zipOpen = true;
    // ZIP bytes must be a pure function of the selected source bytes. A fixed
    // DOS-compatible timestamp, stored entries and lexical order remove host
    // traversal order, wall-clock time and compressor variation.
    $zipEpoch = 315532800; // 1980-01-01T00:00:00Z (the ZIP timestamp floor).
    $inventory = [];
    // Customer installation archives contain runtime/operator material only.
    // Repository workflows and development tests are intentionally absent.
    $directories = ['src', 'public', 'install', 'config/editions', 'modules', 'themes', 'docs', 'scripts', 'examples'];
    $developerOnlyFiles = [
        'scripts/build-release.php', 'scripts/build-upgrade-release.php', 'scripts/build-signed-package.php',
        'scripts/export-theme-signing-candidates.php',
        'scripts/sign-source-release.php', 'scripts/sign-upgrade-release.php', 'scripts/sign-release-set.php',
        'scripts/verify-source-release.php', 'scripts/verify-upgrade-release.php', 'scripts/verify-release-set.php',
        'scripts/verify-signed-release-set.php', 'scripts/derive-commercial-candidate.php',
        'scripts/verify-commercial-acceptance.php', 'scripts/verify-commercial-release-candidate.php',
    ];
    foreach ($directories as $directory) {
        if (!is_dir($root.'/'.$directory) || is_link($root.'/'.$directory)) continue;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isFile()) continue;
            $name = substr($entry->getPathname(), strlen($root)+1);
            $name = str_replace('\\', '/', $name);
            if (in_array($name, $developerOnlyFiles, true)) continue;
            // Do not mistake safe source filenames (e.g. audit-private-media.php)
            // for a secrets directory. Source files cannot embed customer data;
            // whole private/ paths and secret key formats remain excluded.
            if (str_contains('/'.$name.'/', '/private/') || str_contains('/'.$name.'/', '/__pycache__/')
                || preg_match('/\.(?:pem|key|log|pyc|pyo)$/D', $name)) continue;
            $inventory[$name] = $entry->getPathname();
        }
    }
    foreach (['README.md', 'VERSION',
        'config/verification.example.php','config/media-scan.example.php','config/creator-video-scan.example.php',
        'config/payment-adapter.example.php','config/backup-remote.example.php',
        'config/purchase-delivery.example.json'] as $name) {
        if (is_file($root.'/'.$name) && !is_link($root.'/'.$name)) {
            $inventory[$name] = $root.'/'.$name;
        }
    }
    $commitBytes = $sourceCommit . "\n";
    if (file_put_contents($commitFile, $commitBytes, LOCK_EX) !== strlen($commitBytes)
        || !chmod($commitFile, 0600)) {
        throw new RuntimeException('Could not create private source-commit binding.');
    }
    $inventory['SOURCE_COMMIT'] = $commitFile;
    ksort($inventory, SORT_STRING);
    foreach ($inventory as $name => $path) {
        if (!$zip->addFile($path, $name)) {
            throw new RuntimeException('Could not add source release file.');
        }
        $index = $zip->locateName($name);
        if ($index === false
            || !$zip->setCompressionIndex($index, ZipArchive::CM_STORE)
            || !$zip->setMtimeIndex($index, $zipEpoch)
            || !$zip->setExternalAttributesIndex(
                $index, ZipArchive::OPSYS_UNIX, 0100644 << 16
            )) {
            throw new RuntimeException('Could not normalize reproducible source archive metadata.');
        }
        $files[$name] = true;
    }
    foreach ([
        'public/index.php', 'install/index.php',
        'src/Capability/PublicRootSafety.php', 'src/Membership/MemberLibrary.php','src/Membership/MemberSavedContent.php',
        'public/assets/install-wizard.js', 'src/Installer/InstallInput.php',
        'src/Membership/TierCatalog.php', 'src/Membership/TierPlanDrafts.php', 'src/Membership/PromotionDrafts.php', 'src/Http/TierController.php',
        'src/Membership/PublicMembership.php','src/Membership/PublicMembershipSchema.php',
        'src/Website/PublicTeasers.php','src/Website/PublicTeaserSchema.php',
        'src/Http/PublicTeaserController.php','src/Http/PublicTeaserAssetController.php',
        'src/Website/PublicCatalogs.php','src/Website/PublicCatalogSchema.php',
        'src/Http/PublicCatalogController.php','src/Http/PublicCatalogAssetController.php',
        'src/Website/PageSeo.php','src/Website/PageSeoSchema.php','src/Http/PageSeoController.php','src/Http/PublicDiscoveryController.php',
        'src/Design/DesignImageRetirementJournalSchema.php','docs/DESIGN_IMAGE_RETIREMENT_JOURNAL.md',
        'docs/MEMBERSHIP_PROMOTION_DRAFTS.md','docs/PUBLIC_MEMBERSHIP_SNAPSHOT.md','docs/PUBLIC_TEASER_SNAPSHOTS.md','docs/PUBLIC_CATALOG_SNAPSHOTS.md','docs/MARKETING_SEO.md',
        'src/Auth/StaffRepository.php','src/Auth/StaffSchema.php','src/Auth/StaffPasswordRecovery.php','src/Auth/StaffPasswordRecoverySchema.php','src/Http/StaffController.php','src/Http/AdminPasswordRecoveryController.php',
        'public/assets/page-editor.js', 'public/assets/visual-layout-editor.js', 'public/assets/visual-navigation.js', 'public/assets/membership-wizard.js', 'docs/VISUAL_LAYOUT_BUILDER.md',
        'src/Design/VisualNavigation.php','src/Design/GlobalNavigationSchema.php','docs/GLOBAL_NAVIGATION_BUILDER.md',
        'public/assets/private-hls-loader.js', 'public/assets/private-hls-player.js', 'public/assets/private-hls-member.js', 'src/Pro/HlsBrowserRuntime.php',
        'src/Member/MemberDirectory.php',
        'src/Member/MemberSafetySchema.php','src/Member/LocalMemberSafety.php',
        'src/Member/MemberPasswordChange.php','src/Member/MemberSessionRevocation.php',
        'src/Member/MemberProfileSchema.php','src/Member/MemberProfiles.php','src/Member/MemberCollectionsSchema.php',
        'src/Member/ViewingHistorySchema.php','src/Member/ViewingHistory.php',
        'src/Member/MemberNotificationSchema.php','src/Member/MemberNotifications.php',
        'src/Theme/ThemeCustomization.php','src/Theme/ThemeCustomizationSchema.php','src/Theme/ThemeCustomizations.php','src/Theme/ThemeCustomizationCompatibility.php','src/Theme/ThemeCustomizationMutex.php','src/Theme/ThemePresentationAuthorization.php','src/Theme/ThemeVerifiedGeneration.php','src/Theme/ThemePublicComposition.php','src/Theme/ThemePublicPresentation.php',
        'src/Media/ContentScheduleSchema.php','src/Media/ContentSchedules.php','src/Media/ScheduledPublicationRunner.php','scripts/publish-scheduled-content.php',
        'src/Http/ThemeSlotStudioController.php','src/Http/ThemePublicAssetController.php','src/Http/ThemePublicStyleController.php','public/assets/theme-slot-editor.js','public/assets/theme-slot-canvas.js','public/assets/theme-shell-preview.js','public/assets/theme-creator-wizard.js',
        'src/Http/MemberSafetyController.php',
        'src/Support/SiteHealth.php','src/Http/HealthController.php',
        'src/Member/EmailDelivery.php','src/Member/SmtpTransport.php','src/Http/EmailDeliveryController.php',
        'src/Support/OwnerWorkSummary.php',
        'src/Website/PageRepository.php','src/Website/PageRevisionSchema.php',
        'src/Website/PageNavigationSchema.php','src/Website/PageHistorySchema.php',
        'src/Website/SiteIdentity.php','src/Website/SiteIdentitySchema.php',
        'src/Design/HighlightSchema.php','src/Design/ThemeStarterLayouts.php',
        'src/Creator/CreatorSchema.php','src/Creator/LocalCreators.php',
        'src/Creator/CreatorReviewSchema.php','src/Creator/CreatorDraftReview.php',
        'src/Creator/CreatorFeedbackSchema.php','src/Creator/CreatorFeedbackHistory.php',
        'src/Creator/CreatorMediaSchema.php','src/Creator/CreatorMediaIntake.php',
        'src/Creator/CreatorTakedownSchema.php','src/Creator/CreatorTakedownCases.php',
        'src/Creator/CreatorVideoSchema.php','src/Creator/CreatorVideoIntake.php','src/Creator/PrivateVideoIntakeStorage.php',
        'src/Creator/CreatorVideoJobSchema.php','src/Creator/CreatorVideoJobQueue.php',
        'src/Creator/CreatorVideoWorkerLifecycle.php','src/Creator/CreatorVideoWorkerTelemetry.php',
        'src/Creator/CreatorVideoWorkerMonitor.php','src/Creator/CreatorVideoWorkerAlert.php','src/Http/ProVideoWorkerController.php',
        'src/Creator/CreatorVideoProcessingSchema.php','src/Creator/CreatorVideoProcessor.php',
        'src/Creator/CreatorVideoReviewSchema.php','src/Creator/SignedCreatorVideoScan.php',
        'src/Creator/CreatorVideoRegistrationSchema.php','src/Creator/CreatorVideoRegistration.php','src/Creator/CreatorVideoModeration.php',
        'src/Creator/CreatorEvidenceRetentionSchema.php','src/Creator/CreatorEvidenceRetention.php',
        'src/Creator/CreatorVideoManifestVerifier.php','src/Creator/CreatorVideoReview.php',
        'src/Http/CreatorVideoScanWebhookController.php',
        'src/Moderation/MediaScanSchema.php','src/Moderation/SignedMediaScan.php',
        'src/Moderation/MediaScanRegistry.php','src/Http/MediaScanWebhookController.php',
        'config/verification.example.php','config/media-scan.example.php','config/creator-video-scan.example.php','config/payment-adapter.example.php','docs/VERIFICATION.md','docs/MEDIA_SCAN_AND_PUBLICATION.md','docs/EXTERNAL_INTEGRATION_READINESS.md','docs/PAYMENT_ADAPTER.md','docs/CREATOR_EVIDENCE_RETENTION.md',
        'docs/CREATOR_VIDEO_INTAKE.md','docs/CREATOR_VIDEO_JOBS.md','docs/CREATOR_VIDEO_PROCESSING.md','docs/ADVANCED_CONTENT_MANAGEMENT.md','docs/SCHEDULED_PUBLICATION.md',
        'src/Http/CreatorReviewController.php',
        'src/Http/CreatorAdminController.php','src/Http/ThemePreviewController.php',
        'src/Theme/ProfessionalThemeCatalog.php','src/Theme/ThemeCreatorOnboarding.php','src/Theme/ThemeCreatorBatch.php','src/Theme/ThemePackageMetadata.php','src/Theme/ThemeAssetProvenance.php','src/Theme/ThemeCssPolicy.php','src/Theme/ThemeAssets.php','src/Theme/ThemePackageBlueprint.php','src/Theme/ThemeBlueprintV2.php','src/Theme/ThemeImagePolicy.php','docs/THEME_BLUEPRINT_V2.md',
        'src/Http/ThemeAssetController.php',
        'src/Theme/catalog/midnight-luxury.css','src/Theme/catalog/neon-nights.css','src/Theme/catalog/red-velvet.css',
        'src/Theme/catalog/pink-obsession.css','src/Theme/catalog/monochrome.css','src/Theme/catalog/cyber-afterdark.css',
        'themes/midnight-luxury/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/red-velvet/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/neon-nights/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/pink-obsession/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/monochrome/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/cyber-afterdark/payload/assets/backgrounds/hero-environment-v2.webp',
        'themes/midnight-luxury/manifest.json','themes/midnight-luxury/payload/assets/theme.css','themes/midnight-luxury/payload/assets/hero-background.png','themes/midnight-luxury/payload/assets/demo-creator-cutout.png','themes/midnight-luxury/payload/assets/previews/desktop.webp','themes/midnight-luxury/payload/assets/previews/tablet.webp','themes/midnight-luxury/payload/assets/previews/mobile.webp','themes/midnight-luxury/payload/assets/previews/backgrounds-only.webp','themes/midnight-luxury/payload/assets/provenance.json','themes/midnight-luxury/payload/assets/backgrounds/section-v1.webp','themes/midnight-luxury/payload/assets/backgrounds/gallery-preview-v1.webp','themes/midnight-luxury/payload/assets/backgrounds/membership-v1.webp','themes/midnight-luxury/payload/assets/overlays/luxury-frame-v1.webp','themes/midnight-luxury/payload/assets/overlays/lighting-v1.webp','themes/midnight-luxury/payload/theme.json',
        'themes/neon-nights/manifest.json','themes/neon-nights/payload/assets/theme.css','themes/neon-nights/payload/assets/hero-background.png','themes/neon-nights/payload/assets/demo-creator-cutout.png','themes/neon-nights/payload/assets/previews/desktop.webp','themes/neon-nights/payload/assets/previews/tablet.webp','themes/neon-nights/payload/assets/previews/mobile.webp','themes/neon-nights/payload/assets/previews/backgrounds-only.webp','themes/neon-nights/payload/assets/provenance.json','themes/neon-nights/payload/assets/backgrounds/section-v1.webp','themes/neon-nights/payload/assets/backgrounds/gallery-preview-v1.webp','themes/neon-nights/payload/assets/backgrounds/membership-v1.webp','themes/neon-nights/payload/assets/overlays/neon-edge-glow-v1.webp','themes/neon-nights/payload/assets/overlays/lighting-v1.webp','themes/neon-nights/payload/theme.json',
        'themes/red-velvet/manifest.json','themes/red-velvet/payload/assets/theme.css','themes/red-velvet/payload/assets/hero-background.png','themes/red-velvet/payload/assets/demo-creator-cutout.png','themes/red-velvet/payload/assets/previews/desktop.webp','themes/red-velvet/payload/assets/previews/tablet.webp','themes/red-velvet/payload/assets/previews/mobile.webp','themes/red-velvet/payload/assets/previews/backgrounds-only.webp','themes/red-velvet/payload/assets/provenance.json','themes/red-velvet/payload/assets/backgrounds/section-v1.webp','themes/red-velvet/payload/assets/backgrounds/gallery-preview-v1.webp','themes/red-velvet/payload/assets/backgrounds/membership-v1.webp','themes/red-velvet/payload/assets/overlays/velvet-curtain-frame-v1.webp','themes/red-velvet/payload/assets/overlays/lighting-v1.webp','themes/red-velvet/payload/theme.json',
        'themes/pink-obsession/manifest.json','themes/pink-obsession/payload/assets/theme.css','themes/pink-obsession/payload/assets/hero-background.png','themes/pink-obsession/payload/assets/demo-creator-cutout.png','themes/pink-obsession/payload/assets/previews/desktop.webp','themes/pink-obsession/payload/assets/previews/tablet.webp','themes/pink-obsession/payload/assets/previews/mobile.webp','themes/pink-obsession/payload/assets/previews/backgrounds-only.webp','themes/pink-obsession/payload/assets/provenance.json','themes/pink-obsession/payload/assets/backgrounds/section-v1.webp','themes/pink-obsession/payload/assets/backgrounds/gallery-preview-v1.webp','themes/pink-obsession/payload/assets/backgrounds/membership-v1.webp','themes/pink-obsession/payload/assets/overlays/romance-collage-frame-v1.webp','themes/pink-obsession/payload/assets/overlays/lighting-v1.webp','themes/pink-obsession/payload/theme.json',
        'themes/monochrome/manifest.json','themes/monochrome/payload/assets/theme.css','themes/monochrome/payload/assets/hero-background.png','themes/monochrome/payload/assets/demo-creator-cutout.png','themes/monochrome/payload/assets/previews/desktop.webp','themes/monochrome/payload/assets/previews/tablet.webp','themes/monochrome/payload/assets/previews/mobile.webp','themes/monochrome/payload/assets/previews/backgrounds-only.webp','themes/monochrome/payload/assets/provenance.json','themes/monochrome/payload/assets/backgrounds/section-v1.webp','themes/monochrome/payload/assets/backgrounds/gallery-preview-v1.webp','themes/monochrome/payload/assets/backgrounds/membership-v1.webp','themes/monochrome/payload/assets/overlays/grunge-collage-frame-v1.webp','themes/monochrome/payload/assets/overlays/lighting-v1.webp','themes/monochrome/payload/theme.json',
        'themes/cyber-afterdark/manifest.json','themes/cyber-afterdark/payload/assets/theme.css','themes/cyber-afterdark/payload/assets/hero-background.png','themes/cyber-afterdark/payload/assets/demo-creator-cutout.png','themes/cyber-afterdark/payload/assets/previews/desktop.webp','themes/cyber-afterdark/payload/assets/previews/tablet.webp','themes/cyber-afterdark/payload/assets/previews/mobile.webp','themes/cyber-afterdark/payload/assets/previews/backgrounds-only.webp','themes/cyber-afterdark/payload/assets/provenance.json','themes/cyber-afterdark/payload/assets/backgrounds/section-v1.webp','themes/cyber-afterdark/payload/assets/backgrounds/gallery-preview-v1.webp','themes/cyber-afterdark/payload/assets/backgrounds/membership-v1.webp','themes/cyber-afterdark/payload/assets/overlays/cinema-frame-v1.webp','themes/cyber-afterdark/payload/assets/overlays/lighting-v1.webp','themes/cyber-afterdark/payload/theme.json',
        'docs/PROFESSIONAL_THEMES.md','docs/THEME_CUSTOMIZATION_PERSISTENCE.md','docs/THEME_ASSET_PROVENANCE.md',
        'src/Membership/MemberSubscriptionSummary.php',
        'src/Moderation/ModerationRepository.php','src/Licensing/LicenseManager.php',
        'src/Support/ReleaseReadiness.php', 'src/Support/ReleaseMilestones.php', 'src/Support/CommercialAcceptance.php', 'src/Support/ExternalIntegrationHealth.php', 'src/Package/AdminInfoExtension.php', 'src/Package/ExtensionPredicate.php', 'src/Package/ProGuestPackage.php', 'src/Package/ProGuestProtocol.php', 'src/Package/ProGuestSocketTransport.php', 'src/Package/ProGuestCapabilityProbe.php', 'scripts/probe-pro-guest.php', 'examples/pro-guest/adult-core-guest.socket', 'examples/pro-guest/adult-core-guest-instance.service.template', 'scripts/pro-extension-wasm-worker.py', 'src/Package/DependencyVersions.php',
        'src/Release/SourceArchive.php', 'src/Release/UpgradeArchive.php', 'src/Release/ReleaseSetManifest.php', 'src/Release/CommercialCandidateIdentity.php', 'src/Release/CommercialReleaseCandidate.php', 'src/Release/SourceDelta.php', 'src/Release/SourceStage.php', 'src/Release/SourceStageVerifier.php', 'src/Release/SourceUpdatePreflight.php', 'src/Release/SourceRollbackReadiness.php', 'src/Release/SourceTransitionJournal.php', 'src/Release/MigrationActivationJournal.php', 'src/Release/SourceCandidateFinalizationReceipt.php', 'src/Release/SourceTransitionRehearsal.php', 'src/Release/RehearsalSourceMutation.php', 'src/Release/StaticSourceRollback.php', 'src/Release/ExecutableSourceRollback.php', 'src/Release/SourceFilesystemDurability.php', 'src/Release/RuntimeSourceStage.php', 'src/Release/RuntimeSourceStageVerifier.php', 'src/Release/SourceOperationLease.php', 'src/Release/SourceUpdateMaintenance.php', 'src/Release/SourceHttpRequestLock.php', 'src/Release/BackupMaintenanceAdmission.php', 'src/Release/SourceBackupEvidence.php', 'src/Release/InstalledMigrationLedger.php', 'src/Release/SignedCandidateDbContract.php', 'src/Release/SignedMigrationRegistry.php', 'src/Release/DisposableMigrationRehearsal.php', 'src/Release/SourceMaintenanceDatabaseEvidence.php', 'src/Release/ConsoleRecoveryGuard.php', 'src/Database/ProvisioningLock.php', 'src/Database/release-schema-contract.json', 'src/Database/release-migration-registry.json', 'src/Release/SignedManifest.php',
        'scripts/preview-source-update.php', 'scripts/stage-source-release.php', 'scripts/verify-source-stage.php', 'scripts/preflight-source-transition.php', 'scripts/check-source-rollback-material.php', 'scripts/source-transition-journal.php', 'scripts/source-migration-journal.php', 'scripts/rehearse-source-transition.php', 'scripts/stage-runtime-source.php', 'scripts/verify-runtime-stage.php', 'scripts/source-operation-lease.php', 'scripts/source-http-maintenance.php', 'scripts/check-update-backup.php', 'scripts/check-maintenance-backup.php', 'scripts/check-installed-migrations.php', 'scripts/check-source-maintenance-db.php', 'scripts/review-candidate-schema.php', 'scripts/internal/run-disposable-migration-protocol.php', 'scripts/audit-pro-job-inbox.php', 'scripts/check-pro-source-receipts.php', 'scripts/resolve-pro-interrupted-job.php', 'scripts/process-creator-video.php', 'scripts/creator-video-worker-lifecycle.php', 'scripts/check-creator-video-worker-alert.php', 'scripts/deploy-creator-video-systemd.sh', 'scripts/register-creator-video.php',
        'examples/pro-worker/adult-core-creator-video.service','examples/pro-worker/adult-core-creator-video.timer','docs/CREATOR_VIDEO_WORKER.md','docs/INCIDENT_RESPONSE.md','docs/MIGRATION_ACTIVATION_JOURNAL.md',
        'scripts/recover-package-update.php', 'scripts/package-archives.php',
        'scripts/audit-cwp-staging.php', 'scripts/review-cwp-staging-reports.php', 'src/Licensing/CwpStagingAudit.php',
        'scripts/staging-host-audit.py', 'scripts/verify-hls-runtime.py', 'scripts/deployment-preflight.php', 'src/Capability/DeploymentPreflight.php',
        'src/Billing/WebhookInbox.php', 'src/Billing/SignedBillingEvent.php', 'src/Billing/BillingAdapterIngress.php', 'src/Http/BillingWebhookController.php', 'src/Billing/PurchaseDeliveryPolicy.php', 'src/Pro/JobInbox.php', 'src/Pro/ProReceiptFile.php', 'src/Pro/ProJobAdmission.php', 'src/Pro/ProJobReceiptAudit.php', 'src/Pro/ProWorkerExecutionGuard.php', 'src/Pro/ProJobLifecycle.php', 'src/Pro/ProQueueRunner.php', 'src/Pro/VideoAssetBinding.php', 'src/Pro/PrivateVideoDelivery.php', 'src/Pro/DownloadRangeRequest.php', 'src/Pro/PrivateVideoThumbnail.php', 'src/Pro/PrivateVideoTranscode.php', 'src/Pro/PrivateVideoHls.php', 'src/Pro/PrivateHlsIntegrity.php', 'src/Pro/PrivateVideoAccess.php', 'src/Http/PrivateVideoController.php', 'src/Http/PrivateDownloadController.php', 'src/Membership/PurchasedDownloadControls.php', 'public/assets/private-mp4-download.js', 'public/assets/private-mp4-controls.js', 'config/purchase-delivery.example.json', 'src/Pro/MediaStore/MediaObjectStore.php', 'src/Pro/MediaStore/MediaObjectKey.php', 'src/Pro/MediaStore/LocalMediaObjectStore.php', 'src/Pro/MediaStore/S3MediaObjectStore.php', 'src/Pro/MediaStore/ProMediaProfileLock.php', 'src/Pro/MediaStore/ProMediaStorage.php', 'src/Http/ProMediaStorageController.php', 'src/Pro/ProSourceMaintenanceReceiptSnapshot.php',
        'src/Media/PrivateMediaAudit.php', 'src/Media/ImageMetadataPolicy.php',
        'src/Media/ImageNormalizer.php','src/Media/AdminContentCatalog.php','src/Http/AdminContentLibraryController.php',
        'src/Backup/RemoteBackupConfig.php','src/Backup/RemoteBackupMonitorReceipt.php','src/Backup/S3RequestSigner.php','src/Backup/S3BackupTransport.php','src/Backup/PinnedHttpsS3Transport.php','src/Backup/S3BackupClient.php','src/Backup/S3BackupVault.php','scripts/ship-backup-s3.php','scripts/fetch-backup-s3.php','scripts/check-backup-s3.php','config/backup-remote.example.php','docs/REMOTE_BACKUP_VAULT.md',
        'scripts/audit-private-media.php',
        'src/Verification/VerificationRegistry.php',
        'config/editions/lite.json', 'config/editions/pro.json',
        'docs/RELEASE_DISTRIBUTION.md', 'docs/COMMERCIAL_ACCEPTANCE_SET.md', 'docs/SYSTEM_REQUIREMENTS.md',
        'docs/LITE_PRO_COMPARISON.md', 'docs/CONFIGURATION_REFERENCE.md',
        'docs/ADMIN_GUIDE.md', 'docs/MEMBER_GUIDE.md','docs/MEMBER_FAVORITES_COLLECTIONS.md','docs/MEMBER_VIEWING_HISTORY.md','docs/PRIVILEGED_PASSWORD_RECOVERY.md',
        'docs/RELEASE_NOTES_1.0_RC.md',
        'docs/RELEASE_NOTES_1.0.0-BETA.13.md',
        'docs/STAGING_INSTALL_1.0.0-BETA.13.md',
        'docs/STAGING_UPGRADE_1.0.0-BETA.13.md',
        'SOURCE_COMMIT',
        'VERSION',
    ] as $required) {
        if (!isset($files[$required])) {
            throw new RuntimeException('Required source file absent from release inventory: '.$required);
        }
    }
    $closed = $zip->close();
    $zipOpen = false;
    if (!$closed) throw new RuntimeException('Could not finish the release archive.');
    // Reopen the actual completed ZIP with the independent verifier BEFORE
    // publishing either artifact. A signed manifest cannot make unsafe
    // public files or hidden source directories safe to extract.
    $verified = \AdultCore\Release\SourceArchive::inventory($tempZip);
    if ($verified['version'] !== trim((string)file_get_contents($root.'/VERSION'))) {
        throw new RuntimeException('Built source archive version does not match source tree.');
    }
    if (($verified['source_commit'] ?? null) !== $sourceCommit) {
        throw new RuntimeException('Built source archive commit does not match clean source tree.');
    }
    $hash = hash_file('sha256', $tempZip);
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
        throw new RuntimeException('Could not hash the completed release.');
    }
    $checksum = $hash.'  '.basename($dest)."\n";
    if (file_put_contents($tempHash, $checksum, LOCK_EX) !== strlen($checksum)) {
        throw new RuntimeException('Could not write release checksum.');
    }
    // Keep the complete pair private until both artifacts exist. A checksum
    // may briefly be visible before the ZIP; neither replaces an old file.
    foreach ([$dest.'.sha256'=>$tempHash,$dest=>$tempZip] as $output=>$input) {
        if (!@link($input,$output)) throw new RuntimeException('Release destination already exists or cannot be published exclusively.');
        $published[$output]=$input;
    }
    echo "Source release built: {$dest}\nSHA-256: {$hash}\n";
} catch (Throwable $error) {
    if ($zipOpen) $zip->close();
    // Remove only links created by this invocation, never a replaced path.
    foreach ($published as $output=>$input) {
        clearstatcache(true,$output);
        $named=@lstat($output);$ours=@lstat($input);
        if (is_array($named)&&is_array($ours)
            &&$named['dev']===$ours['dev']&&$named['ino']===$ours['ino']) @unlink($output);
    }
    fwrite(STDERR, "Source release failed: ".$error->getMessage()."\n");
    $failed=true;
} finally {
    @unlink($tempZip);
    @unlink($tempHash);
    @unlink($commitFile);
    @rmdir($work);
}
if (!empty($failed)) exit(1);
