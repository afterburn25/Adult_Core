<?php

declare(strict_types=1);

/** Developer source ZIP acceptance, using only a disposable /tmp destination. */
if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('Distribution test requires PHP ext-zip.');
}
$root=dirname(__DIR__);
$dir=sys_get_temp_dir().'/adultcore-release-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Could not create disposable release directory.');
$dest=$dir.'/adult-core-test.zip';
$checks=0;
$check=static function(bool $value,string $name)use(&$checks):void {
    if (!$value) throw new RuntimeException('Distribution test: '.$name);
    ++$checks;
};
try {
    $command=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/build-release.php').' '.escapeshellarg($dest).' 2>&1';
    $lines=[];$code=0;
    exec($command,$lines,$code);
    if($code!==0||!is_file($dest)||!is_file($dest.'.sha256')){
        throw new RuntimeException('Distribution build failed: '.implode("\n",$lines));
    }
    $check($code===0 && is_file($dest) && is_file($dest.'.sha256'),
        'Safe external source ZIP and digest generated');
    $hash=hash_file('sha256',$dest);
    $check(file_get_contents($dest.'.sha256')===$hash.'  '.basename($dest)."\n",
        'Digest matches completed release ZIP');
    $repeat=$dir.'/adult-core-repeat.zip';
    $repeatCommand=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/build-release.php').' '.escapeshellarg($repeat).' 2>&1';
    $mtime=filemtime($root.'/README.md');
    if (!is_int($mtime)) throw new RuntimeException('Cannot inspect reproducibility fixture timestamp.');
    try {
        if (!touch($root.'/README.md',$mtime+120)) {
            throw new RuntimeException('Cannot vary reproducibility fixture timestamp.');
        }
        $lines=[];$code=0;
        exec($repeatCommand,$lines,$code);
    } finally {
        if (!touch($root.'/README.md',$mtime)) {
            throw new RuntimeException('Cannot restore reproducibility fixture timestamp.');
        }
        clearstatcache(true,$root.'/README.md');
    }
    $check($code===0 && hash_file('sha256',$repeat)===$hash,
        'Independent builds ignore source mtimes and produce byte-identical ZIPs');
    $zip=new ZipArchive();
    $check($zip->open($dest)===true,'Complete source ZIP can be reopened');
    $headLines=[];$headCode=0;
    exec('git -C '.escapeshellarg($root).' rev-parse --verify HEAD 2>&1',$headLines,$headCode);
    $head=$headCode===0&&count($headLines)===1?trim($headLines[0]):'';
    $check(preg_match('/^[a-f0-9]{40}$/D',$head)===1
        && trim((string)$zip->getFromName('SOURCE_COMMIT'))===$head,
        'Source ZIP binds the exact clean Git commit');
    foreach ([
        'public/index.php','src/Membership/MemberLibrary.php','src/Membership/MemberSavedContent.php',
        'src/Membership/TierCatalog.php','src/Http/TierController.php',
        'src/Membership/PublicMembership.php','src/Membership/PublicMembershipSchema.php','docs/PUBLIC_MEMBERSHIP_SNAPSHOT.md',
        'src/Website/PublicTeasers.php','src/Website/PublicTeaserSchema.php','src/Http/PublicTeaserController.php','src/Http/PublicTeaserAssetController.php','docs/PUBLIC_TEASER_SNAPSHOTS.md',
        'src/Website/PublicCatalogs.php','src/Website/PublicCatalogSchema.php','src/Http/PublicCatalogController.php','src/Http/PublicCatalogAssetController.php','docs/PUBLIC_CATALOG_SNAPSHOTS.md',
        'src/Website/PageSeo.php','src/Website/PageSeoSchema.php','src/Http/PageSeoController.php','src/Http/PublicDiscoveryController.php','docs/MARKETING_SEO.md',
        'src/Auth/StaffRepository.php','src/Auth/StaffSchema.php','src/Auth/StaffPasswordRecovery.php','src/Auth/StaffPasswordRecoverySchema.php','src/Http/StaffController.php','src/Http/AdminPasswordRecoveryController.php',
        'public/assets/page-editor.js','public/assets/visual-layout-editor.js','public/assets/visual-navigation.js','docs/VISUAL_LAYOUT_BUILDER.md',
        'src/Design/VisualNavigation.php','src/Design/GlobalNavigationSchema.php','docs/GLOBAL_NAVIGATION_BUILDER.md',
        'public/assets/membership-wizard.js','src/Membership/TierPlanDrafts.php','src/Membership/PromotionDrafts.php','docs/MEMBERSHIP_PROMOTION_DRAFTS.md',
        'src/Member/MemberDirectory.php',
        'src/Member/MemberSafetySchema.php','src/Member/LocalMemberSafety.php',
        'src/Member/MemberPasswordChange.php','src/Member/MemberSessionRevocation.php',
        'src/Member/MemberProfileSchema.php','src/Member/MemberProfiles.php','src/Member/MemberCollectionsSchema.php',
        'docs/MEMBER_FAVORITES_COLLECTIONS.md',
        'src/Member/ViewingHistorySchema.php','src/Member/ViewingHistory.php',
        'src/Member/MemberNotificationSchema.php','src/Member/MemberNotifications.php',
        'src/Theme/ThemeCustomization.php','src/Theme/ThemeCustomizationSchema.php','src/Theme/ThemeCustomizations.php','src/Theme/ThemeCustomizationCompatibility.php','src/Theme/ThemeCustomizationMutex.php','src/Theme/ThemePresentationAuthorization.php','src/Theme/ThemeVerifiedGeneration.php','src/Theme/ThemePublicComposition.php','src/Theme/ThemePublicPresentation.php',
        'src/Media/ContentScheduleSchema.php','src/Media/ContentSchedules.php','src/Media/ScheduledPublicationRunner.php','scripts/publish-scheduled-content.php',
        'src/Http/ThemeSlotStudioController.php','src/Http/ThemePublicAssetController.php','src/Http/ThemePublicStyleController.php','public/assets/theme-slot-editor.js','public/assets/theme-slot-canvas.js','public/assets/theme-shell-preview.js','public/assets/theme-creator-wizard.js','public/assets/theme-public-components.css',
        'docs/MEMBER_NOTIFICATIONS.md',
        'src/Http/MemberSafetyController.php',
        'src/Support/SiteHealth.php','src/Http/HealthController.php',
        'src/Member/EmailDelivery.php','src/Member/SmtpTransport.php','src/Http/EmailDeliveryController.php',
        'src/Support/OwnerWorkSummary.php',
        'src/Website/PageRepository.php','src/Website/PageRevisionSchema.php',
        'src/Website/PageNavigationSchema.php','src/Website/PageHistorySchema.php',
        'src/Website/SiteIdentity.php','src/Website/SiteIdentitySchema.php',
        'src/Design/HighlightSchema.php',
        'src/Creator/CreatorSchema.php','src/Creator/LocalCreators.php',
        'src/Creator/CreatorReviewSchema.php','src/Creator/CreatorDraftReview.php',
        'src/Creator/CreatorFeedbackSchema.php','src/Creator/CreatorFeedbackHistory.php',
        'src/Http/CreatorReviewController.php',
        'src/Http/CreatorAdminController.php','src/Http/ThemePreviewController.php','src/Http/AdminController.php','src/Package/PackageVerifier.php','public/assets/style.css',
          'src/Theme/ProfessionalThemeCatalog.php','src/Theme/ThemeCreatorOnboarding.php','src/Theme/ThemeCreatorBatch.php','src/Theme/ThemePackageMetadata.php','src/Theme/ThemeAssetProvenance.php','src/Theme/ThemeAssets.php','src/Theme/ThemeCssPolicy.php','src/Theme/ThemePackageBlueprint.php','src/Theme/ThemeBlueprintV2.php','docs/THEME_BLUEPRINT_V2.md','docs/THEME_ARTWORK_TOPOLOGY.md','docs/PROFESSIONAL_THEMES.md',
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
        'docs/PROFESSIONAL_THEMES.md','docs/THEME_CUSTOMIZATION_PERSISTENCE.md','docs/THEME_ASSET_PROVENANCE.md','docs/SCHEDULED_PUBLICATION.md',
        'src/Membership/MemberSubscriptionSummary.php',
        'src/Moderation/ModerationRepository.php',
        'src/Support/ReleaseMilestones.php','src/Support/ReleaseReadiness.php','src/Support/CommercialAcceptance.php',
        'src/Release/SourceArchive.php','src/Release/UpgradeArchive.php','src/Release/ReleaseSetManifest.php','src/Release/CommercialCandidateIdentity.php','src/Release/CommercialReleaseCandidate.php','src/Release/SourceDelta.php','src/Release/SourceStage.php','src/Release/SourceStageVerifier.php','src/Release/SourceUpdatePreflight.php','src/Release/SourceRollbackReadiness.php','src/Release/SourceTransitionJournal.php','src/Release/MigrationActivationJournal.php','src/Release/SourceCandidateFinalizationReceipt.php','src/Release/StaticSourceRollback.php','src/Release/ExecutableSourceRollback.php','src/Release/SourceFilesystemDurability.php','src/Release/RuntimeSourceStage.php','src/Release/RuntimeSourceStageVerifier.php','src/Release/SourceOperationLease.php','src/Release/SourceUpdateMaintenance.php','src/Release/SourceHttpRequestLock.php','src/Release/BackupMaintenanceAdmission.php','src/Release/SourceBackupEvidence.php','src/Release/InstalledMigrationLedger.php','src/Release/SignedCandidateDbContract.php','src/Release/SignedMigrationRegistry.php','src/Release/DisposableMigrationRehearsal.php','src/Database/release-schema-contract.json','src/Database/release-migration-registry.json','src/Release/SignedManifest.php',
        'scripts/preview-source-update.php','scripts/stage-source-release.php','scripts/verify-source-stage.php','scripts/preflight-source-transition.php','scripts/check-source-rollback-material.php','scripts/source-transition-journal.php','scripts/source-migration-journal.php','scripts/stage-runtime-source.php','scripts/verify-runtime-stage.php','scripts/source-operation-lease.php','scripts/source-http-maintenance.php','scripts/check-update-backup.php','scripts/check-installed-migrations.php','scripts/review-candidate-schema.php','scripts/audit-pro-job-inbox.php','docs/MIGRATION_ACTIVATION_JOURNAL.md',
        'src/Billing/BillingSchema.php','src/Billing/WebhookInbox.php','src/Billing/SignedBillingEvent.php','src/Billing/BillingAdapterIngress.php','src/Http/BillingWebhookController.php','config/payment-adapter.example.php','docs/PAYMENT_ADAPTER.md','src/Billing/PurchaseDeliveryPolicy.php','docs/BILLING_FOUNDATIONS.md','src/Pro/JobInbox.php','src/Pro/ProJobAdmission.php','src/Pro/ProJobReceiptAudit.php',
        'src/Backup/RemoteBackupConfig.php','src/Backup/RemoteBackupMonitorReceipt.php','src/Backup/S3RequestSigner.php','src/Backup/S3BackupTransport.php','src/Backup/PinnedHttpsS3Transport.php','src/Backup/S3BackupClient.php','src/Backup/S3BackupVault.php','scripts/ship-backup-s3.php','scripts/fetch-backup-s3.php','scripts/check-backup-s3.php','config/backup-remote.example.php','docs/REMOTE_BACKUP_VAULT.md',
        'src/Pro/DownloadRangeRequest.php','src/Http/PrivateDownloadController.php',
        'src/Membership/PurchasedDownloadControls.php','public/assets/private-mp4-download.js',
        'public/assets/private-mp4-controls.js','config/purchase-delivery.example.json',
        'src/Media/PrivateMediaAudit.php','src/Media/ImageMetadataPolicy.php',
        'src/Media/ImageNormalizer.php','src/Media/AdminContentCatalog.php','src/Http/AdminContentLibraryController.php',
        'src/Creator/CreatorMediaSchema.php','src/Creator/CreatorMediaIntake.php',
        'src/Creator/CreatorTakedownSchema.php','src/Creator/CreatorTakedownCases.php',
        'src/Creator/CreatorVideoSchema.php','src/Creator/CreatorVideoIntake.php','src/Creator/PrivateVideoIntakeStorage.php',
        'src/Creator/CreatorVideoJobSchema.php','src/Creator/CreatorVideoJobQueue.php',
        'src/Creator/CreatorVideoWorkerLifecycle.php','src/Creator/CreatorVideoWorkerTelemetry.php',
        'src/Creator/CreatorVideoWorkerMonitor.php','src/Creator/CreatorVideoWorkerAlert.php','src/Http/ProVideoWorkerController.php',
        'src/Creator/CreatorVideoProcessingSchema.php','src/Creator/CreatorVideoProcessor.php',
        'src/Creator/CreatorVideoReviewSchema.php','src/Creator/SignedCreatorVideoScan.php',
        'src/Creator/CreatorVideoRegistrationSchema.php','src/Creator/CreatorVideoRegistration.php','src/Creator/CreatorVideoModeration.php',
        'src/Creator/CreatorEvidenceRetentionSchema.php','src/Creator/CreatorEvidenceRetention.php','docs/CREATOR_EVIDENCE_RETENTION.md',
        'src/Creator/CreatorGalleryPresentationSchema.php','src/Creator/CreatorGalleryPresentation.php','docs/CREATOR_GALLERY_PRESENTATION.md',
        'src/Creator/CreatorTakedownAppealSchema.php','src/Creator/CreatorTakedownAppeals.php','docs/CREATOR_TAKEDOWN_APPEALS.md',
        'src/Creator/CreatorVideoManifestVerifier.php','src/Creator/CreatorVideoReview.php',
        'src/Http/CreatorVideoScanWebhookController.php',
        'src/Moderation/MediaScanSchema.php','src/Moderation/SignedMediaScan.php',
        'src/Moderation/MediaScanRegistry.php','src/Http/MediaScanWebhookController.php',
        'config/verification.example.php','config/media-scan.example.php','config/creator-video-scan.example.php','docs/VERIFICATION.md','docs/MEDIA_SCAN_AND_PUBLICATION.md','docs/EXTERNAL_INTEGRATION_READINESS.md',
        'docs/CREATOR_VIDEO_INTAKE.md','docs/CREATOR_VIDEO_JOBS.md','docs/CREATOR_VIDEO_PROCESSING.md','docs/ADVANCED_CONTENT_MANAGEMENT.md',
        'scripts/audit-private-media.php',
        'scripts/process-creator-video.php','scripts/creator-video-worker-lifecycle.php','scripts/check-creator-video-worker-alert.php',
        'scripts/deploy-creator-video-systemd.sh','examples/pro-worker/adult-core-creator-video.service',
        'examples/pro-worker/adult-core-creator-video.timer','docs/CREATOR_VIDEO_WORKER.md',
        'scripts/register-creator-video.php',
        'src/Verification/VerificationRegistry.php','src/Support/ExternalIntegrationHealth.php','src/Verification/PerformerConsentScopeSchema.php',
        'src/Verification/PerformerConsentScope.php','docs/PERFORMER_CONSENT_SCOPE.md','src/Installer/InstallService.php',
        'scripts/internal/run-disposable-migration-protocol.php',
        'src/Capability/PublicRootSafety.php','src/Design/ThemeStarterLayouts.php','public/assets/install-wizard.js',
        'src/Installer/InstallInput.php','public/.htaccess',
        'docs/WORKSTREAM_ACCEPTANCE.md','docs/COMMERCIAL_ACCEPTANCE_SET.md','docs/INCIDENT_RESPONSE.md','config/editions/lite.json',
        'config/editions/pro.json','docs/RELEASE_DISTRIBUTION.md','docs/SYSTEM_REQUIREMENTS.md',
        'docs/LITE_PRO_COMPARISON.md','docs/CONFIGURATION_REFERENCE.md',
        'docs/ADMIN_GUIDE.md','docs/MEMBER_GUIDE.md','docs/MEMBER_FAVORITES_COLLECTIONS.md','docs/MEMBER_VIEWING_HISTORY.md','docs/PRIVILEGED_PASSWORD_RECOVERY.md','docs/RELEASE_NOTES_1.0_RC.md',
        'docs/RELEASE_NOTES_1.0.0-BETA.13.md','docs/STAGING_INSTALL_1.0.0-BETA.13.md',
        'docs/STAGING_UPGRADE_1.0.0-BETA.13.md',
        'SOURCE_COMMIT','VERSION',
    ] as $required) {
        $check($zip->locateName($required)!==false,'Essential source included '.$required);
    }
    foreach ([
        'storage/license-cache.json','storage/.license-update-pending',
        'storage/packages/module-licenses/.lock','config/app-key.php',
        'config/license.php','config/database.php','config/verification.php','config/media-scan.php','config/creator-video-scan.php','config/payment-adapter.php','config/pro-media-storage.json','config/purchase-delivery.json',
    ] as $secret) {
        $check($zip->locateName($secret)===false,'No private customer file '.$secret);
    }
    foreach (['tests/run.php','.github/workflows/php-tests.yml','AGENTS.md','composer.json','.gitignore',
        'scripts/build-release.php','scripts/build-upgrade-release.php','scripts/build-signed-package.php','scripts/export-theme-signing-candidates.php','scripts/sign-source-release.php',
        'scripts/sign-release-set.php','scripts/verify-signed-release-set.php'] as $developerFile) {
        $check($zip->locateName($developerFile)===false,'No developer-only repository file '.$developerFile);
    }
    $check($zip->numFiles>50,'Source ZIP is not an empty/degenerated archive');
    $zip->close();

    // Refuse overwriting either artifact, including a linked checksum.
    $beforeHash=file_get_contents($dest.'.sha256');
    $lines=[];$code=0;exec($command,$lines,$code);
    $check($code!==0 && hash_file('sha256',$dest)===$hash
        && file_get_contents($dest.'.sha256')===$beforeHash,'Existing release pair preserved');
    $other=$dir.'/other.zip';
    $target=$dir.'/protected.txt';
    file_put_contents($target,'preserve');
    try {
        $otherCommand=escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/build-release.php').' '.escapeshellarg($other).' 2>&1';
        file_put_contents($other.'.sha256','existing checksum');
        $lines=[];$code=0;exec($otherCommand,$lines,$code);
        $check($code!==0 && !file_exists($other) && file_get_contents($other.'.sha256')==='existing checksum',
            'Existing checksum alone blocks publication');
        unlink($other.'.sha256');
        if(symlink($target,$other.'.sha256')){
            $lines=[];$code=0;exec($otherCommand,$lines,$code);
            $check($code!==0 && !file_exists($other) && is_link($other.'.sha256') && file_get_contents($target)==='preserve',
                'Linked checksum cannot overwrite target');
            unlink($other.'.sha256');
        }
        file_put_contents($other,'existing ZIP');
        $lines=[];$code=0;exec($otherCommand,$lines,$code);
        $check($code!==0 && file_get_contents($other)==='existing ZIP' && !file_exists($other.'.sha256'),
            'Existing ZIP alone blocks publication');
        $check((glob($dir.'/.ac-release-build-*')?:[])===[],'No private build directories left after completed and refused builds');
    } finally {
        @unlink($other.'.sha256');@unlink($other);@unlink($target);
    }

    // Refuse a contaminated public source tree BEFORE publishing any ZIP
    // or sidecar checksum, even though individual ZIP entries are readable.
    $unsafeSource = $root.'/public/assets/unsafe-release.php83';
    $badDest = $dir.'/unsafe-public.zip';
    if (file_exists($unsafeSource)) throw new RuntimeException('Unsafe source fixture already exists.');
    file_put_contents($unsafeSource, '<?php echo "unsafe";');
    try {
        $cmdBad = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/build-release.php')
            .' '.escapeshellarg($badDest).' 2>&1';
        $lines=[];$code=0;exec($cmdBad,$lines,$code);
        $check($code!==0 && !file_exists($badDest) && !file_exists($badDest.'.sha256'),
            'Release publisher fails closed for a dirty untracked public tree');
    } finally {
        unlink($unsafeSource);
        @unlink($badDest);
        @unlink($badDest.'.sha256');
    }

    // The builder must never write a downloadable release under public/.
    $unsafe=$root.'/public/should-not-exist-release-test.zip';
    $lines=[];$code=0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/build-release.php')
        .' '.escapeshellarg($unsafe).' 2>&1',$lines,$code);
    $check($code===2 && !is_file($unsafe),'Refuse archive destination inside public root');

    $stagingWorkflow=file_get_contents($root.'/.github/workflows/private-staging-release.yml');
    if (!is_string($stagingWorkflow)) {
        throw new RuntimeException('Could not read the private staging workflow contract.');
    }
    $check(str_contains($stagingWorkflow,'if gh release view "$tag" --json tagName')
        && !str_contains($stagingWorkflow,'select(.tag_name == "$tag") | .id'),
        'Draft collision guard uses the draft-aware release command');
    $check(str_contains($stagingWorkflow,'release_prefix="v1.0.0-beta.13-private-staging-"')
        && str_contains($stagingWorkflow,'gh api --paginate "repos/$GITHUB_REPOSITORY/releases?per_page=100"')
        && str_contains($stagingWorkflow,'grep -F -- "$release_prefix" "$releases"'),
        'Version reservation refuses a second beta.13 draft even from another commit');
    $check(str_contains($stagingWorkflow,'group: adult-core-private-staging-1.0.0-beta.13')
        && !str_contains($stagingWorkflow,'group: adult-core-private-staging-1.0.0-beta.13-${{')
        && substr_count($stagingWorkflow,'A beta.13 release reservation already exists; refusing')===2,
        'One fixed beta.13 concurrency namespace closes the pre-creation race and both checks refuse reuse');
    $earlyGuard=strpos($stagingWorkflow,'name: Refuse reused beta.13 release identity before signing');
    $keyStep=strpos($stagingWorkflow,'name: Require exact clean main and staging key');
    $buildStep=strpos($stagingWorkflow,'name: Build and sign universal installation and exact runtime upgrade');
    $check(is_int($earlyGuard)&&is_int($keyStep)&&is_int($buildStep)
        &&$earlyGuard<$keyStep&&$keyStep<$buildStep,
        'Version reuse is refused before the signing key or archive build is reached');
    $check(str_contains($stagingWorkflow,"release_id=\"\$(jq -r '.id // empty' \"\$release_json\")\"")
        && str_contains($stagingWorkflow,"printf 'release_id=%s\\n' \"\$release_id\" >> \"\$GITHUB_OUTPUT\""),
        'Creation response preserves the exact numeric draft release ID');
    $check(str_contains($stagingWorkflow,"release_id='\${{ steps.draft.outputs.release_id }}'")
        && str_contains($stagingWorkflow,'gh api "repos/$GITHUB_REPOSITORY/releases/$release_id" > "$release_json"')
        && !str_contains($stagingWorkflow,'release_id="$(gh api "repos/$GITHUB_REPOSITORY/releases" --paginate'),
        'Fetch-back verifies the exact created draft instead of rediscovering it from a list');
    $check(str_contains($stagingWorkflow,"test \"\$(jq -r '.assets | length' \"\$release_json\")\" -eq 16")
        && str_contains($stagingWorkflow,"test \"\$(jq -r '[.assets[].state == \"uploaded\"] | all' \"\$release_json\")\" = true"),
        'Fetch-back proves the exact draft contains all sixteen uploaded assets');

    $upgradeWorkflow=file_get_contents($root.'/.github/workflows/beta12-installed-upgrade-acceptance.yml');
    $upgradeFetcher=file_get_contents($root.'/.github/scripts/fetch-beta11-beta12-assets.sh');
    $upgradeFixture=file_get_contents($root.'/tests/beta12_upgrade_acceptance_fixture.php');
    $upgradeHttp=file_get_contents($root.'/tests/beta12_installed_upgrade_acceptance.py');
    if (!is_string($upgradeWorkflow) || !is_string($upgradeFetcher)
        || !is_string($upgradeFixture) || !is_string($upgradeHttp)) {
        throw new RuntimeException('Could not read the beta.12 installed-upgrade contract.');
    }
    $check(str_contains($upgradeWorkflow,"github.ref == 'refs/heads/main'")
        && str_contains($upgradeWorkflow,'github.actor == github.repository_owner')
        && str_contains($upgradeWorkflow,'github.triggering_actor == github.repository_owner')
        && str_contains($upgradeWorkflow,'group: adult-core-beta11-beta12-installed-upgrade'),
        'Beta.12 installed-upgrade workflow is main-only, owner-gated and serialized');
    $check(str_contains($upgradeWorkflow,'ref: 8a8d4b3e0a231824c90fcc787c160a8a78a65fc2')
        && str_contains($upgradeWorkflow,'ref: 53bd8e247f6dbb6efc241de3f95fd4a580b1fe0b')
        && str_contains($upgradeWorkflow,'for version in beta.11 beta.12')
        && str_contains($upgradeWorkflow,'extensions: pdo_mysql, openssl, fileinfo, zip, gd'),
        'Installed-upgrade verification is pinned to both exact release-owned verifier commits');
    $check(str_contains($upgradeFetcher,'fetch_release beta.11 469747742')
        && str_contains($upgradeFetcher,'fetch_release beta.12 470975868')
        && str_contains($upgradeFetcher,"adult-core-1.0.0-beta.12-upgrade.zip\t3787430\tc78d081ca1e4858cde842442852927a8fa8129579e574b42bea311e11ca17b70")
        && substr_count($upgradeFetcher,"839885")===16,
        'Fetcher pins both draft identities and every beta.12 asset ID, size and digest');
    $check(!preg_match('/gh api\s+--method\s+(POST|PATCH|PUT|DELETE)\b/', $upgradeFetcher)
        && substr_count($upgradeFetcher,'gh api --method GET')===2,
        'Pinned draft helper performs GET-only GitHub API operations');
    $check(str_contains($upgradeFixture,"'baseline_release_id' => 469747742")
        && str_contains($upgradeFixture,"'candidate_release_id' => 470975868")
        && str_contains($upgradeFixture,"trim((string)file_get_contents(\$root . '/VERSION')) !== '1.0.0-beta.12'")
        && str_contains($upgradeFixture,"'production_ready' => false"),
        'Transition fixture binds beta.11 to beta.12 without elevating readiness');
    $check(str_contains($upgradeFixture,"if (\$action === 'install-theme')")
        && str_contains($upgradeFixture,'openssl_pkey_new([')
        && str_contains($upgradeFixture,"new PackageStore(\$root, null, \$pdo)")
        && str_contains($upgradeFixture,"'publisher_key' => 'ephemeral_ci_only'")
        && str_contains($upgradeFixture,"(\$manifest['version'] ?? null) !== '1.3.0'")
        && !str_contains($upgradeFixture,'openssl_pkey_export')
        && str_contains($upgradeHttp,'THEME_SOURCE_SHA256 = "fd8634862dd42aae67743d6a1d075980f5e1f9c0f765bed9220fe113aef54888"')
        && str_contains($upgradeHttp,'def extract_signed_theme_source(archive, destination):')
        && str_contains($upgradeHttp,'beta12 / "adult-core-1.0.0-beta.12.zip", theme_source')
        && str_contains($upgradeHttp,'theme = php("install-theme", site, theme_private, theme_source)')
        && str_contains($upgradeFixture,"'source_tree_sha256' => \$sourceDigest")
        && str_contains($upgradeHttp,'"ephemeral_theme_publisher": True'),
        'Theme Studio proof signs exact verified beta.12 full-package bytes in memory and never serializes its CI-only private key');
    $check(str_contains($upgradeHttp,'def fixture_failure(action, returncode, stderr):')
        && str_contains($upgradeHttp,'"Fatal error:" in line or "Parse error:" in line')
        && str_contains($upgradeHttp,'r"\\1\\2[redacted]"')
        && str_contains($upgradeHttp,'check=False, capture_output=True')
        && str_contains($upgradeHttp,'raise RuntimeError(fixture_failure(action, result.returncode, result.stderr))'),
        'Installed-upgrade fixture emits only one bounded, assignment-redacted PHP failure headline');
    $check(str_contains($upgradeHttp,'before["persistence_sha256"] == after_source["persistence_sha256"]')
        && str_contains($upgradeHttp,'request(owner, origin, "/admin/setup", {"csrf": csrf(setup)})')
        && str_contains($upgradeHttp,'/admin/design/theme-slots?theme=midnight-luxury')
        && str_contains($upgradeHttp,'migrated["persistence_sha256"] == final_snapshot["persistence_sha256"]'),
        'Installed HTTP acceptance separates exact source persistence from additive schema and theme Studio proof');
    echo "Passed {$checks} source ZIP packaging and secret exclusion checks.\n";
} finally {
    @unlink($dest);
    @unlink($dest.'.sha256');
    @unlink($dir.'/adult-core-repeat.zip');
    @unlink($dir.'/adult-core-repeat.zip.sha256');
    @unlink($root.'/public/should-not-exist-release-test.zip');
    @unlink($root.'/public/should-not-exist-release-test.zip.sha256');
    @rmdir($dir);
}
