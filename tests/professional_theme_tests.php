<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Theme\ProfessionalThemeCatalog;
use AdultCore\Theme\ThemeAssetProvenance;
use AdultCore\Theme\ThemePackageMetadata;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ThemeBlueprintV2;
use AdultCore\Theme\ThemeImagePolicy;
use AdultCore\Theme\ThemeCssPolicy;
use AdultCore\Theme\ThemeCreatorOnboarding;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\Http\AdminController;
use AdultCore\Package\PackageVerifier;

$checks = 0;
$check = static function (bool $value, string $label) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException('Professional theme test failed: ' . $label);
    }
    ++$checks;
};
$refuse = static function (callable $action, string $label) use ($check): void {
    try {
        $action();
        $check(false, $label);
    } catch (RuntimeException) {
        $check(true, $label);
    }
};

$root = dirname(__DIR__);
$expected = ['midnight-luxury', 'neon-nights', 'red-velvet', 'pink-obsession', 'monochrome', 'cyber-afterdark'];
$check(array_keys(ProfessionalThemeCatalog::THEMES) === $expected, 'exact six named directions');
$expectedNames = [
    'midnight-luxury' => 'Midnight Temptation', 'neon-nights' => 'Neon After Hours',
    'red-velvet' => 'Red Room', 'pink-obsession' => 'Private Obsession',
    'monochrome' => 'Beautiful Chaos', 'cyber-afterdark' => 'Velvet Cinema',
];
$expectedArtwork = [
    'midnight-luxury' => ['fef57713b4fadfd071e10814fcdb1b6078c0ffa6feb2fb25ddce428195b4801b','53f6d26b0dcd7407220398163b9d0e197e80f8c0733e4d31313502f54c18ba56'],
    'red-velvet' => ['1efa45f7d7cae1f2bf67460b48f009932d7beb201e70d56e98bbba852270f2c1','241da28b433d00dc5f1f14717bd2533d652f90c0bbc9dd397b972bd9e9629802'],
    'neon-nights' => ['3cc04feccbd5b1da9681814e56e6091837d2ae4248c9405304abd6db297dcb32','7d1ffece3eac2d29d6503a0cf71e603152fbe84f27f858630a2bdabbf68812a5'],
    'pink-obsession' => ['1b8a01f397c84c80865610a65ecc750092abf18d792a7139d5b0f4d3fdc46a8d','18c1ed9680021f86fb54abd190cef858da3bdb4b21dcbd60e21c40e86401d96f'],
    'monochrome' => ['7218520b8f868cfb1c3be1fb36143f4cb0df2e5b0768ba8e736c2931779fac50','5d4cc228425b9df69e9ae4ae0b9db530eaab0f3eae9824e6150d294525c1b52a'],
    'cyber-afterdark' => ['caa678f86fe4c4450cd9c18a8045b04f414811066a04ca9692cdd22b50629c2e','3faec52655c0b85c22d833abce21c7045202dab81524d30f7f2bfae3f1da0ac6'],
];
$digests = [];
$compositionDigests = [];
$previewDigests = [];
$payloadFiles = static function (string $directory): array {
    $files = [];
    $prefix = str_replace('\\', '/', (string) realpath($directory)) . '/';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) throw new RuntimeException('Unsafe theme source fixture path.');
        $real = str_replace('\\', '/', (string) $file->getRealPath());
        $files[substr($real, strlen($prefix))] = (string) file_get_contents($file->getPathname());
    }
    ksort($files, SORT_STRING);
    return $files;
};
foreach (ProfessionalThemeCatalog::THEMES as $id => $catalog) {
    $manifest = json_decode((string)file_get_contents($root . '/themes/' . $id . '/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
    $metadata = ThemePackageMetadata::fromManifest($manifest);
    $blueprintBytes = file_get_contents($root . '/themes/' . $id . '/payload/theme.json');
    $files = $payloadFiles($root . '/themes/' . $id . '/payload');
    $background = $files['assets/hero-background.png'];
    $activeBackground = $files['assets/backgrounds/hero-environment-v2.webp'];
    $cutout = $files['assets/demo-creator-cutout.png'];
    $blueprint = is_string($blueprintBytes)
        ? ThemePackageBlueprint::decode($blueprintBytes, $manifest, $files) : null;
    $css = ProfessionalThemeCatalog::previewCss($root, $id);
    $sourcePackCss = file_get_contents($root . '/themes/' . $id . '/payload/assets/theme.css');
    $check(is_array($metadata)
        && $manifest['id'] === $id && $manifest['name'] === $catalog['name']
        && $manifest['publisher'] === $catalog['publisher']
        && ProfessionalThemeCatalog::publisherBlockReason(
            (string)$manifest['type'],(string)$manifest['id'],(string)$manifest['publisher'],
        ) === null
        && $manifest['name'] === $expectedNames[$id]
        && $manifest['version'] === $catalog['version']
        && $manifest['minimum_core_version'] === $catalog['minimum_core_version']
        && $manifest['editions'] === $catalog['editions']
        && array_diff_key($metadata,['previews'=>true]) == array_intersect_key($catalog, array_flip([
            'description', 'access', 'desktop_layout', 'mobile_layout', 'palette', 'features',
        ]))
        && $manifest['version'] === '1.5.0'
        && $manifest['required_capabilities'] === ['fileinfo', 'image_normalization']
        && ($manifest['theme_blueprint']['schema'] ?? null) === ThemeBlueprintV2::DECLARATION_SCHEMA
        && ($manifest['theme_blueprint']['asset_mode'] ?? null) === 'packaged'
        && is_array($blueprint)
        && ($blueprint['schema'] ?? null) === ThemeBlueprintV2::SCHEMA
        && array_column($blueprint['pages'], 'id') === array_keys(ThemePackageBlueprint::REQUIRED_PAGES)
        && array_column($blueprint['slots'], 'role') === [
            ...array_keys(ThemePackageBlueprint::REQUIRED_SLOTS), 'theme_decorations', 'lighting_overlays',
        ]
        && count(ThemeAssetProvenance::validatePackage($manifest, $files, $blueprint)) === 12,
        $id . ' source manifest and data-only blueprint match the strict catalog contract');
    $previewDimensions=[
        'desktop'=>[640,400], 'tablet'=>[420,524],
        'mobile'=>[300,650], 'backgrounds_only'=>[640,400],
    ];
    $previewReferences=$metadata['previews']??null;
    $previewSetValid=is_array($previewReferences)&&array_keys($previewReferences)===array_keys($previewDimensions);
    foreach($previewDimensions as $variant=>$dimensions){
        $reference=is_array($previewReferences)?($previewReferences[$variant]??null):null;
        $bytes=is_array($reference)?($files[$reference['path']??'']??null):null;
        if(!is_string($bytes)){$previewSetValid=false;continue;}
        $image=ThemeImagePolicy::inspect($bytes,'background',(string)$reference['path']);
        $previewSetValid=$previewSetValid&&$image['width']===$dimensions[0]
            &&$image['height']===$dimensions[1]
            &&hash_equals($image['sha256'],(string)$reference['sha256']);
        $previewDigests[]=$image['sha256'];
    }
    $check($previewSetValid,$id.' binds exact decoded desktop, tablet, mobile and backgrounds-only previews');
    $publicAssets = ThemePackageBlueprint::assetCatalog($blueprint);
    $previewAssets = ThemePackageBlueprint::assetCatalog($blueprint, true);
    $check(hash_equals($expectedArtwork[$id][0], hash('sha256', $background))
        && hash_equals($expectedArtwork[$id][1], hash('sha256', $cutout))
        && ThemeImagePolicy::inspect($background, 'background', 'assets/hero-background.png')['mime'] === 'image/png'
        && ThemeImagePolicy::inspect($activeBackground, 'background', 'assets/backgrounds/hero-environment-v2.webp')['mime'] === 'image/webp'
        && ThemeImagePolicy::inspect($cutout, 'creator_cutout', 'assets/demo-creator-cutout.png')['mime'] === 'image/png',
        $id . ' preserves exact staged artwork bytes and decoded image semantics');
    $check(count($publicAssets) === 9 && count($previewAssets) === 13
        && ($publicAssets['hero_background']['path'] ?? null) === 'assets/backgrounds/hero-environment-v2.webp'
        && !isset($publicAssets['hero_cutout_primary'], $publicAssets['demo-hero_cutout_primary'])
        && ($previewAssets['demo-hero_cutout_primary']['path'] ?? null) === 'assets/demo-creator-cutout.png'
        && ($previewAssets['demo-hero_cutout_primary']['demo'] ?? null) === true
        && ($previewAssets['demo-hero_cutout_primary']['public_default'] ?? null) === false,
        $id . ' exposes environment art publicly but keeps demo cutouts on fixed preview-only keys');
    $payloadBytes = array_sum(array_map('strlen', $files));
    $check($payloadBytes + 131_072 < PackageVerifier::MAX_ARCHIVE_BYTES
        && max(array_map('strlen', $files)) <= PackageVerifier::MAX_ENTRY_BYTES,
        $id . ' source payload retains archive overhead and remains inside package entry limits');
    $withoutCutouts = $blueprint;
    foreach ($withoutCutouts['slots'] as &$slot) {
        if (($slot['type'] ?? null) === 'creator_cutout') $slot['asset'] = null;
    }
    unset($slot);
    $withoutCutoutBytes = json_encode($withoutCutouts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $withoutCutoutFiles = ['theme.json' => $withoutCutoutBytes] + $files;
    $removed = ThemePackageBlueprint::decode($withoutCutoutBytes, $manifest, $withoutCutoutFiles);
    $check(ThemePackageBlueprint::assetCatalog($removed) === $publicAssets
        && count(ThemePackageBlueprint::assetCatalog($removed, true)) === 9,
        $id . ' demo cutout removal preserves every coherent background logical asset');
    $check(is_string($css) && is_string($sourcePackCss) && hash_equals($sourcePackCss, $css)
        && strlen($css) > 500
        && !preg_match('/(?:@import|url\s*\(|javascript:|expression\s*\()/i', $css),
        $id . ' runtime preview exactly matches local source-pack CSS without remote or executable references');
    $digests[] = hash('sha256', (string)$css);
    $publicPages = array_values(array_filter($blueprint['pages'], static fn(array $page): bool =>
        !in_array($page['id'] ?? null, ['signin', 'member_dashboard'], true)));
    $protectedPages = array_values(array_filter($blueprint['pages'], static fn(array $page): bool =>
        in_array($page['id'] ?? null, ['signin', 'member_dashboard'], true)));
    $check(count($publicPages) === 8
        && count(array_filter($publicPages, static fn(array $page): bool =>
            is_string($page['profile'] ?? null) && count($page['sections'] ?? []) >= 2)) === 8
        && count(array_filter($protectedPages, static fn(array $page): bool =>
            ($page['profile'] ?? null) === 'protected' && ($page['sections'] ?? null) === [])) === 2,
        $id . ' supplies complete public v2 compositions while protected pages stay sectionless');
    $compositionDigests[] = hash('sha256', json_encode(array_map(static fn(array $page): array => [
        'id' => $page['id'], 'profile' => $page['profile'], 'sections' => $page['sections'],
    ], $publicPages), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
$check(count(array_unique($digests)) === 6, 'all six CSS directions are genuinely distinct');
$check(count(array_unique($compositionDigests)) === 6,
    'all six signed v2 page-composition identities are genuinely distinct');
$check(count($previewDigests)===24&&count(array_unique($previewDigests))===24,
    'all six source packs carry four distinct exact preview bitmaps');
$check(count(ThemePackageBlueprint::REQUIRED_PAGES) === 10
    && count(ThemePackageBlueprint::REQUIRED_SLOTS) === 11,
    'blueprint contract pins the complete page and union image-slot vocabularies');
$check(ProfessionalThemeCatalog::previewCss($root, '../midnight-luxury') === null,
    'catalog preview refuses path traversal');

$onboardingBlueprint = json_decode((string)file_get_contents($root . '/themes/midnight-luxury/payload/theme.json'), true, 32, JSON_THROW_ON_ERROR);
$onboarding = ThemeCreatorOnboarding::progress($onboardingBlueprint);
$check(ThemePublicPresentation::creatorRoles() === ['hero_cutout_primary','hero_cutout_secondary','callout_cutout','about_cutout']
    && $onboarding['total'] === 4 && $onboarding['replaced'] === 0 && $onboarding['demo'] === 4
    && array_column($onboarding['slots'], 'role') === ['hero_cutout_primary','hero_cutout_secondary','about_cutout','callout_cutout'],
    'creator onboarding derives only verified creator roles and starts private');
$progress = ThemeCreatorOnboarding::progress($onboardingBlueprint, ['slots' => [
    'hero_cutout_primary' => [['source' => ['kind' => 'package', 'asset' => 'assets/demo-creator-cutout.png']]],
    'about_cutout' => [['source' => ['kind' => 'design', 'asset_id' => 9]]],
]]);
$check($progress['total'] === 4 && $progress['replaced'] === 1 && $progress['demo'] === 3
    && array_column($progress['slots'], 'status') === ['demo-preview','demo-preview','replaced','demo-preview'],
    'creator onboarding distinguishes preview-only demo art, empty slots and uploaded replacements');

$market = ProfessionalThemeCatalog::marketplace([
    ['id' => 'neon-nights', 'type' => 'theme', 'publisher'=>'adult-core-studio', 'version'=>'1.5.0', 'enabled' => true, 'blocked' => []],
    ['id' => 'red-velvet', 'type' => 'theme', 'publisher'=>'adult-core-studio', 'version'=>'1.0.0', 'enabled' => false, 'blocked' => ['Edition mismatch']],
    ['id' => 'unrelated', 'type' => 'module', 'enabled' => true, 'blocked' => []],
], 'lite');
$states = array_column($market, 'state', 'id');
$check($states['neon-nights'] === 'active' && $states['red-velvet'] === 'attention'
    && $states['monochrome'] === 'available', 'marketplace derives state from verified package inventory only');
$publisherMismatch=ProfessionalThemeCatalog::marketplace([[
    'id'=>'neon-nights','type'=>'theme','publisher'=>'other-trusted-studio',
    'version'=>'1.5.0','enabled'=>true,'blocked'=>[],
]],'lite');
$publisherMismatchStates=array_column($publisherMismatch,'state','id');
$check(($publisherMismatchStates['neon-nights']??null)==='attention'
    &&ProfessionalThemeCatalog::publisherBlockReason('theme','neon-nights','other-trusted-studio')
        ==='Professional Theme identifier neon-nights is reserved for publisher adult-core-studio.'
    &&ProfessionalThemeCatalog::publisherBlockReason('theme','independent-theme','other-trusted-studio')===null,
    'reserved Professional Theme IDs pin their catalog publisher without reserving third-party IDs');
$check(count(array_filter($market, static fn(array $theme): bool => $theme['access'] === 'free')) === 3
    && count(array_filter($market, static fn(array $theme): bool => $theme['access'] === 'premium')) === 3,
    'free and premium presentation states are explicit and balanced');
$render = new ReflectionMethod(AdminController::class, 'professionalThemesContent');
$html = $render->invoke(null, $market);
$check(substr_count($html, 'class="theme-market-card ') === 6
    && str_contains($html, 'theme-market-desktop') && str_contains($html, 'theme-market-mobile')
    && str_contains($html, '/admin/theme-catalog-preview?id=cyber-afterdark')
    && str_contains($html, 'Open signed activation &amp; rollback controls')
    && str_contains($html, 'Install a publisher-signed ZIP'),
    'marketplace renders six responsive cards and state-appropriate package actions');
$verifiedMarket = $market;
$verifiedMarket[0]['customizable'] = true;
$verifiedMarket[0]['creator_slot_count'] = 4;
$verifiedMarket[0]['edition'] = 'lite';
$verifiedMarket[0]['preview_images'] = true;
$verifiedHtml = $render->invoke(null, $verifiedMarket);
$check(str_contains($verifiedHtml, 'Verified installed generation')
    && str_contains($verifiedHtml, 'Preview with creator cutouts')
    && str_contains($verifiedHtml, 'Preview backgrounds only')
    && str_contains($verifiedHtml, 'Replace Creator Images')
    && str_contains($verifiedHtml, '/admin/design/theme-slots/creator-wizard?theme='),
    'verified marketplace state exposes bounded preview and five-step creator-image actions');
$check(str_contains($verifiedHtml, '/admin/theme-preview-image/desktop?id=midnight-luxury')
    && str_contains($verifiedHtml, '/admin/theme-preview-image/tablet?id=midnight-luxury')
    && str_contains($verifiedHtml, '/admin/theme-preview-image/mobile?id=midnight-luxury')
    && str_contains($verifiedHtml, '/admin/theme-preview-image/backgrounds-only?id=midnight-luxury')
    && substr_count($verifiedHtml, 'class="theme-market-preview-links"') === 1
    && str_contains($verifiedHtml, 'Responsive installed preview of Midnight Temptation'),
    'verified marketplace renders only fixed authenticated responsive preview routes');
$check(str_contains($html, 'Saved Design Studio text, layouts, navigation, palettes and private assets remain'),
    'marketplace explains saved customization preservation');

$valid = [
    'type' => 'theme',
    'theme_catalog' => [
        'description' => 'A sufficiently detailed signed catalog description.', 'access' => 'free',
        'desktop_layout' => 'gallery-grid', 'mobile_layout' => 'stacked-gallery',
        'palette' => ['#000000', '#111111', '#EEEEEE', '#FFFFFF'],
        'features' => ['First bounded feature', 'Second bounded feature'],
    ],
];
$check(ThemePackageMetadata::fromManifest($valid)['access'] === 'free', 'valid signed metadata accepted');
$previewManifest = $valid;
$previewManifest['theme_catalog']['previews'] = [];
foreach (['desktop','tablet','mobile','backgrounds_only'] as $variant) {
    $previewManifest['theme_catalog']['previews'][$variant] = [
        'path' => 'assets/previews/' . str_replace('_', '-', $variant) . '.png',
        'sha256' => hash('sha256', $variant),
    ];
}
$previewMetadata = ThemePackageMetadata::fromManifest($previewManifest);
$check(count($previewMetadata['previews'] ?? []) === 4
    && ThemePackageMetadata::previewReference($previewManifest, 'desktop')['path'] === 'assets/previews/desktop.png',
    'signed catalog metadata accepts four fixed local preview variants');
$invalidPreview = $previewManifest;
$invalidPreview['theme_catalog']['previews']['desktop']['path'] = 'https://example.test/preview.png';
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalidPreview), 'remote marketplace preview refused');
$invalidPreview = $previewManifest;
$invalidPreview['theme_catalog']['previews']['tablet'] = $invalidPreview['theme_catalog']['previews']['desktop'];
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalidPreview), 'duplicate marketplace preview path refused');
$invalidPreview = $previewManifest;
unset($invalidPreview['theme_catalog']['previews']['mobile']);
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalidPreview), 'incomplete marketplace preview set refused');
$reordered = $valid;
$reordered['theme_catalog'] = [
    'features' => ['First bounded feature', 'Second bounded feature'],
    'palette' => ['#000000', '#111111', '#EEEEEE', '#FFFFFF'],
    'mobile_layout' => 'stacked-gallery', 'desktop_layout' => 'gallery-grid',
    'access' => 'free', 'description' => 'A sufficiently detailed signed catalog description.',
];
$check(ThemePackageMetadata::fromManifest($reordered) === ThemePackageMetadata::fromManifest($valid),
    'signed JSON object field order is semantically irrelevant');
$invalid = $valid;
$invalid['theme_catalog']['desktop_layout'] = 'uploaded-template';
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalid), 'unknown executable-style layout rejected');
$invalid = $valid;
$invalid['theme_catalog']['remote_image'] = 'https://example.test/model.jpg';
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalid), 'unknown remote image field rejected');
$invalid = $valid;
$invalid['type'] = 'module';
$refuse(static fn() => ThemePackageMetadata::fromManifest($invalid), 'module cannot impersonate theme catalog entry');
$refuse(static fn() => ThemeCssPolicy::validate('.hero{background:url(https://tracker.test/pixel)}'),
    'theme CSS refuses external asset loading');
$refuse(static fn() => ThemeCssPolicy::validate('@import "https://tracker.test/style.css";'),
    'theme CSS refuses imports');
$refuse(static fn() => ThemeCssPolicy::validate('div{width:expression(alert(1))}'),
    'theme CSS refuses legacy executable expressions');
ThemeCssPolicy::validate('.site-frame{background:#050a0c;color:#f7f1e7}');
$check(true, 'bounded local CSS declarations accepted');

$sourceManifest = json_decode((string)file_get_contents($root . '/themes/midnight-luxury/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
$sourceBlueprint = json_decode((string)file_get_contents($root . '/themes/midnight-luxury/payload/theme.json'), true, 32, JSON_THROW_ON_ERROR);
$sourceFiles = $payloadFiles($root . '/themes/midnight-luxury/payload');
$decodeMutation = static function (array $value, array $manifest = []) use ($sourceManifest, $sourceFiles): void {
    $bytes = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    ThemePackageBlueprint::decode($bytes, $manifest === [] ? $sourceManifest : $manifest,
        ['theme.json' => $bytes] + $sourceFiles);
};
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['template_html'] = '<script>alert(1)</script>';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses executable or unknown top-level fields');
$invalidBlueprint = $sourceBlueprint;
array_pop($invalidBlueprint['pages']);
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses a missing required legal and safety page');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['pages'][0]['layout'] = 'uploaded-template';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses unknown layout enums');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][1]['type'] = 'background';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses role and slot-type confusion');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][0]['asset'] = 'https://tracker.test/hero.jpg';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses remote asset URLs');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][1]['responsive']['mobile']['scale'] = 301;
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint bounds per-breakpoint transforms');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][1]['role'] = 'hero_background';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'blueprint refuses duplicate or unstable slot roles');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][1]['asset']['public_default'] = true;
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'demo cutout cannot become a public package default');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][1]['asset']['remote_url'] = 'https://tracker.test/cutout.png';
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'demo asset metadata rejects unknown or remote fields');
$invalidBlueprint = $sourceBlueprint;
$invalidBlueprint['slots'][0]['asset']['demo'] = true;
$invalidBlueprint['slots'][0]['asset']['public_default'] = false;
$refuse(static fn() => $decodeMutation($invalidBlueprint), 'background artwork cannot impersonate a demo creator cutout');
$foreignManifest = $sourceManifest;
$foreignManifest['id'] = 'third-party-theme';
$foreignManifest['publisher'] = 'third-party';
$foreignManifest['theme_blueprint']['asset_mode'] = 'contract-only-empty';
$refuse(static fn() => ThemePackageBlueprint::declaration($foreignManifest),
    'asset-empty contract-only exception is restricted to the six release-bound source packs');
$nullDeclaration = $sourceManifest;
$nullDeclaration['theme_blueprint'] = null;
$refuse(static fn() => ThemePackageBlueprint::declaration($nullDeclaration),
    'explicit null cannot impersonate an absent legacy blueprint declaration');
$packagedManifest = $sourceManifest;
$packagedManifest['id'] = 'packaged-theme';
$packagedManifest['publisher'] = 'example-author';
$packagedManifest['theme_blueprint']['asset_mode'] = 'packaged';
$packagedManifest['required_capabilities'] = ['fileinfo', 'image_normalization'];
$missingImageCapability = $packagedManifest;
$missingImageCapability['required_capabilities'] = ['fileinfo'];
$refuse(static fn() => ThemePackageBlueprint::declaration($missingImageCapability),
    'artwork packages must declare complete decoded-image host requirements');
$packagedBlueprint = $sourceBlueprint;
$packagedFiles = $sourceFiles;
$opaquePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==', true);
$alphaPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DAAAAEAQEARwbK3gAAAABJRU5ErkJggg==', true);
if (!is_string($opaquePng) || !is_string($alphaPng)) throw new RuntimeException('Image fixture decode failed.');
foreach ($packagedBlueprint['slots'] as &$slot) {
    if (in_array($slot['role'], ['section_backgrounds', 'gallery_preview_backgrounds', 'membership_banner_backgrounds'], true)) {
        $slot['assets'] = ['assets/' . $slot['role'] . '.png'];
        $packagedFiles[$slot['assets'][0]] = $opaquePng;
    } elseif (in_array($slot['role'], ['hero_background', 'gallery_banner_background', 'membership_banner_background'], true)) {
        $slot['asset'] = 'assets/' . $slot['role'] . '.png';
        $packagedFiles[$slot['asset']] = $opaquePng;
    } elseif ($slot['role'] === 'hero_cutout_primary') {
        $slot['asset'] = 'assets/hero_cutout_primary.png';
        $packagedFiles[$slot['asset']] = $alphaPng;
    }
}
unset($slot);
$packagedBytes = json_encode($packagedBlueprint, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$packagedFiles['theme.json'] = $packagedBytes;
$check(ThemePackageBlueprint::decode($packagedBytes, $packagedManifest, $packagedFiles)['schema']
    === ThemeBlueprintV2::SCHEMA, 'packaged v2 mode accepts only complete signed local background references');
$catalog = ThemePackageBlueprint::assetCatalog(
    ThemePackageBlueprint::decode($packagedBytes, $packagedManifest, $packagedFiles)
);
$check(($catalog['hero_background']['path'] ?? null) === 'assets/hero_background.png'
    && ($catalog['section_backgrounds-1']['path'] ?? null) === 'assets/section_backgrounds.png'
    && ($catalog['hero_cutout_primary']['type'] ?? null) === 'creator_cutout',
    'validated blueprints resolve only stable fixed logical artwork keys');
$artworkBlueprint = $packagedBlueprint;
$artworkSlot = $artworkBlueprint['slots'][4];
$artworkSlot['id'] = $artworkSlot['role'] = 'decorative_overlays';
$artworkSlot['assets'] = ['assets/decorative-overlay.png'];
$artworkBlueprint['slots'][] = $artworkSlot;
$artworkBlueprint['pages'][0]['slots'][] = 'decorative_overlays';
$artworkFiles = $packagedFiles;
$artworkFiles['assets/decorative-overlay.png'] = $alphaPng;
$artworkBytes = json_encode($artworkBlueprint, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$artworkFiles['theme.json'] = $artworkBytes;
$artworkDecoded = ThemePackageBlueprint::decode($artworkBytes, $packagedManifest, $artworkFiles);
$artworkCatalog = ThemePackageBlueprint::assetCatalog($artworkDecoded);
$check(($artworkCatalog['decorative_overlays-1']['category'] ?? null) === 'decorative-overlay'
    && ($artworkCatalog['decorative_overlays-1']['path'] ?? null) === 'assets/decorative-overlay.png',
    'v2 admits a closed separated decorative-artwork layer backed by signed local bytes');
$badArtwork = $artworkBlueprint;
$badArtwork['slots'][count($badArtwork['slots']) - 1]['role'] = 'publisher_html_overlay';
$badArtwork['slots'][count($badArtwork['slots']) - 1]['id'] = 'publisher_html_overlay';
$badArtworkBytes = json_encode($badArtwork, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($badArtworkBytes, $packagedManifest,
    ['theme.json' => $badArtworkBytes] + $artworkFiles),
    'v2 rejects publisher-invented artwork categories');
$remoteArtwork = $artworkBlueprint;
$remoteArtwork['slots'][count($remoteArtwork['slots']) - 1]['assets'] = ['https://remote.invalid/overlay.png'];
$remoteArtworkBytes = json_encode($remoteArtwork, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($remoteArtworkBytes, $packagedManifest,
    ['theme.json' => $remoteArtworkBytes] + $artworkFiles),
    'separated artwork cannot reference a remote URL or unsigned bytes');
$v1Artwork = $artworkBlueprint;
$v1Artwork['schema'] = ThemePackageBlueprint::SCHEMA;
foreach ($v1Artwork['pages'] as &$v1ArtworkPage) {
    unset($v1ArtworkPage['profile'], $v1ArtworkPage['sections']);
}
unset($v1ArtworkPage);
$v1ArtworkManifest = $packagedManifest;
$v1ArtworkManifest['theme_blueprint']['schema'] = ThemePackageBlueprint::DECLARATION_SCHEMA;
$v1ArtworkBytes = json_encode($v1Artwork, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($v1ArtworkBytes, $v1ArtworkManifest,
    ['theme.json' => $v1ArtworkBytes] + $artworkFiles),
    'v1 retains its exact eleven-slot contract');
$unsignedFiles = $packagedFiles;
unset($unsignedFiles['assets/hero_background.png']);
$refuse(static fn() => ThemePackageBlueprint::decode($packagedBytes, $packagedManifest, $unsignedFiles),
    'packaged mode refuses an asset absent from the signed file inventory');
$badCutout = $packagedBlueprint;
$badCutout['slots'][1]['asset'] = 'assets/not-transparent.jpg';
$badCutoutBytes = json_encode($badCutout, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($badCutoutBytes, $packagedManifest,
    ['theme.json' => $badCutoutBytes, 'assets/not-transparent.jpg' => 'fixture'] + $packagedFiles),
    'creator cutout slots refuse non-PNG/WebP asset types');
$opaqueCutout = $packagedBlueprint;
$opaqueCutout['slots'][1]['asset'] = 'assets/opaque-cutout.png';
$opaqueCutoutBytes = json_encode($opaqueCutout, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($opaqueCutoutBytes, $packagedManifest,
    ['theme.json' => $opaqueCutoutBytes, 'assets/opaque-cutout.png' => $opaquePng] + $packagedFiles),
    'creator cutout slots require decoded pixels with actual transparency');
$mimeMismatch = $packagedBlueprint;
$mimeMismatch['slots'][0]['asset'] = 'assets/mismatched.jpg';
$mimeMismatchBytes = json_encode($mimeMismatch, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$refuse(static fn() => ThemePackageBlueprint::decode($mimeMismatchBytes, $packagedManifest,
    ['theme.json' => $mimeMismatchBytes, 'assets/mismatched.jpg' => $opaquePng] + $packagedFiles),
    'signed filename extensions cannot override decoded image MIME');
$oversizedPng = substr_replace($opaquePng, pack('N', 9000), 16, 4);
$oversizedPng = substr_replace($oversizedPng,
    hash('crc32b', substr($oversizedPng, 12, 17), true), 29, 4);
$refuse(static fn() => ThemeImagePolicy::inspect($oversizedPng, 'background', 'assets/oversized.png'),
    'decoded theme image dimensions are bounded before full pixel decode');
$alpha = ThemeImagePolicy::inspect($alphaPng, 'creator_cutout', 'assets/cutout.png');
$check($alpha['mime'] === 'image/png' && $alpha['width'] === 1 && $alpha['height'] === 1,
    'cutout inspection returns bounded decoded metadata');
$webpImage = imagecreatetruecolor(2, 1);
imagealphablending($webpImage, false);
imagesavealpha($webpImage, true);
$transparent = imagecolorallocatealpha($webpImage, 255, 0, 0, 127);
imagefilledrectangle($webpImage, 0, 0, 1, 0, $transparent);
ob_start();
$webpWritten = imagewebp($webpImage, null, 100);
$alphaWebp = ob_get_clean();
imagedestroy($webpImage);
if (!$webpWritten || !is_string($alphaWebp)) throw new RuntimeException('WebP fixture encode failed.');
$webp = ThemeImagePolicy::inspect($alphaWebp, 'creator_cutout', 'assets/cutout.webp');
$check($webp['mime'] === 'image/webp' && $webp['width'] === 2 && $webp['height'] === 1,
    'transparent WebP cutouts pass the same decoded alpha boundary');

echo "Passed {$checks} professional theme catalog checks.\n";
