<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Theme\ThemeAssetProvenance;

$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
};
$throws = static function (callable $callback, string $message) use (&$passed): void {
    try {
        $callback();
    } catch (RuntimeException) {
        $passed++;
        return;
    }
    throw new RuntimeException($message);
};

$manifest = [
    'id' => 'example-theme',
    'type' => 'theme',
    'asset_provenance' => [
        'schema' => ThemeAssetProvenance::SCHEMA,
        'path' => ThemeAssetProvenance::PATH,
        'review_status' => 'publisher_review_required',
        'commercial_approval' => false,
    ],
];
$hero = 'verified-environment-bytes';
$cutout = 'verified-transparent-demo-bytes';
$overlay = 'verified-generated-overlay-bytes';
$document = [
    'schema' => ThemeAssetProvenance::SCHEMA,
    'theme_id' => 'example-theme',
    'review_status' => 'publisher_review_required',
    'commercial_approval' => false,
    'assets' => [
        [
            'path' => 'assets/hero.webp', 'sha256' => hash('sha256', $hero),
            'source_type' => 'repository_baseline', 'source_sha256' => hash('sha256', $hero),
            'source_artifact_id' => 'baseline:hero', 'generated_at' => null,
            'generator' => null, 'mode' => null, 'prompt' => null, 'transformation' => 'none',
            'people_free' => true, 'creator_cutout' => false, 'demo' => false,
            'rights_status' => 'publisher_review_required',
        ],
        [
            'path' => 'assets/demo.png', 'sha256' => hash('sha256', $cutout),
            'source_type' => 'repository_baseline', 'source_sha256' => hash('sha256', $cutout),
            'source_artifact_id' => 'baseline:demo', 'generated_at' => null,
            'generator' => null, 'mode' => null, 'prompt' => null, 'transformation' => 'none',
            'people_free' => false, 'creator_cutout' => true, 'demo' => true,
            'rights_status' => 'publisher_review_required',
        ],
        [
            'path' => 'assets/overlay.webp', 'sha256' => hash('sha256', $overlay),
            'source_type' => 'openai_image_generation', 'source_sha256' => str_repeat('a', 64),
            'source_artifact_id' => 'exec-asset.png', 'generated_at' => '2026-12-05',
            'generator' => 'openai-imagegen', 'mode' => 'built-in',
            'prompt' => 'Create a people-free transparent decorative overlay with generous clear space.',
            'transformation' => 'ffmpeg-libwebp-q82-alpha', 'people_free' => true,
            'creator_cutout' => false, 'demo' => false,
            'rights_status' => 'publisher_review_required',
        ],
    ],
];
$files = [
    'assets/hero.webp' => $hero,
    'assets/demo.png' => $cutout,
    'assets/overlay.webp' => $overlay,
    ThemeAssetProvenance::PATH => json_encode($document, JSON_THROW_ON_ERROR),
];

$validated = ThemeAssetProvenance::validatePackage($manifest, $files);
$assert(count($validated) === 3, 'Complete exact-byte provenance should validate.');
$assert(ThemeAssetProvenance::declaration(['type' => 'theme']) === null, 'Legacy packages remain compatible.');

$badManifest = $manifest;
$badManifest['asset_provenance']['commercial_approval'] = true;
$throws(fn () => ThemeAssetProvenance::declaration($badManifest), 'Review-required provenance cannot claim approval.');

$tampered = $files;
$tampered['assets/hero.webp'] .= '-tampered';
$throws(fn () => ThemeAssetProvenance::validatePackage($manifest, $tampered), 'Tampered image bytes must fail.');

$missing = $document;
array_pop($missing['assets']);
$missingFiles = $files;
$missingFiles[ThemeAssetProvenance::PATH] = json_encode($missing, JSON_THROW_ON_ERROR);
$throws(fn () => ThemeAssetProvenance::validatePackage($manifest, $missingFiles), 'Every packaged image needs provenance.');

$badPrompt = $document;
$badPrompt['assets'][2]['prompt'] = 'short';
$badPromptFiles = $files;
$badPromptFiles[ThemeAssetProvenance::PATH] = json_encode($badPrompt, JSON_THROW_ON_ERROR);
$throws(fn () => ThemeAssetProvenance::validatePackage($manifest, $badPromptFiles), 'Generated assets need a bounded prompt.');

$traversal = $document;
$traversal['assets'][0]['path'] = 'assets/../hero.webp';
$traversalFiles = $files;
$traversalFiles['assets/../hero.webp'] = $hero;
$traversalFiles[ThemeAssetProvenance::PATH] = json_encode($traversal, JSON_THROW_ON_ERROR);
$throws(
    fn () => ThemeAssetProvenance::validatePackage($manifest, $traversalFiles),
    'Provenance paths cannot contain dot traversal segments.',
);

$badCutout = $document;
$badCutout['assets'][1]['people_free'] = true;
$badCutoutFiles = $files;
$badCutoutFiles[ThemeAssetProvenance::PATH] = json_encode($badCutout, JSON_THROW_ON_ERROR);
$throws(fn () => ThemeAssetProvenance::validatePackage($manifest, $badCutoutFiles), 'Creator cutout flags must remain distinct.');

$root = dirname(__DIR__);
foreach (['midnight-luxury', 'red-velvet', 'neon-nights', 'pink-obsession', 'monochrome', 'cyber-afterdark'] as $themeId) {
    $sourceManifest = json_decode(
        (string) file_get_contents($root . '/themes/' . $themeId . '/manifest.json'),
        true,
        16,
        JSON_THROW_ON_ERROR,
    );
    $payloadRoot = $root . '/themes/' . $themeId . '/payload';
    $sourceFiles = [];
    $prefix = str_replace('\\', '/', (string) realpath($payloadRoot)) . '/';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($payloadRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) {
            throw new RuntimeException('Theme source provenance fixture contains an unsafe path.');
        }
        $real = str_replace('\\', '/', (string) $file->getRealPath());
        $sourceFiles[substr($real, strlen($prefix))] = (string) file_get_contents($file->getPathname());
    }
    $sourceBlueprint = json_decode($sourceFiles['theme.json'], true, 32, JSON_THROW_ON_ERROR);
    $sourceValidated = ThemeAssetProvenance::validatePackage($sourceManifest, $sourceFiles, $sourceBlueprint);
    $assert(count($sourceValidated) === 12, $themeId . ' must bind all eight artwork assets and four preview bitmaps.');
    $sourceByPath=array_column($sourceValidated,null,'path');
    $assert(($sourceByPath['assets/previews/desktop.webp']['source_type']??null)==='repository_composite'
        &&($sourceByPath['assets/previews/desktop.webp']['demo']??null)===true
        &&($sourceByPath['assets/previews/desktop.webp']['people_free']??null)===false
        &&($sourceByPath['assets/previews/backgrounds-only.webp']['demo']??null)===false
        &&($sourceByPath['assets/previews/backgrounds-only.webp']['people_free']??null)===true,
        $themeId.' distinguishes private creator-bearing previews from people-free background evidence.');
}
$throws(
    fn () => ThemeAssetProvenance::validatePackage($sourceManifest, $sourceFiles),
    'Declared provenance cannot bypass blueprint cross-classification by omitting the validated blueprint.',
);

$badPreviewDocument=json_decode($sourceFiles[ThemeAssetProvenance::PATH],true,16,JSON_THROW_ON_ERROR);
foreach($badPreviewDocument['assets'] as &$asset){
    if(($asset['path']??null)==='assets/previews/desktop.webp'){$asset['demo']=false;break;}
}
unset($asset);
$badPreviewFiles=$sourceFiles;
$badPreviewFiles[ThemeAssetProvenance::PATH]=json_encode($badPreviewDocument,JSON_THROW_ON_ERROR);
$throws(
    fn()=>ThemeAssetProvenance::validatePackage($sourceManifest,$badPreviewFiles,$sourceBlueprint),
    'Creator-bearing preview composites cannot lose their private demo classification.',
);

$aliasBlueprint = json_decode($sourceFiles['theme.json'], true, 32, JSON_THROW_ON_ERROR);
$demoCutout = null;
foreach ($aliasBlueprint['slots'] as $slot) {
    if (($slot['role'] ?? null) === 'hero_cutout_primary') {
        $demoCutout = $slot['asset']['path'] ?? null;
        break;
    }
}
foreach ($aliasBlueprint['slots'] as &$slot) {
    if (($slot['role'] ?? null) === 'section_backgrounds') {
        $slot['assets'][0] = ['path' => $demoCutout, 'demo' => false, 'public_default' => true];
        break;
    }
}
unset($slot);
$aliasFiles = $sourceFiles;
$aliasFiles['theme.json'] = json_encode($aliasBlueprint, JSON_THROW_ON_ERROR);
$throws(
    fn () => ThemeAssetProvenance::validatePackage($sourceManifest, $aliasFiles, $aliasBlueprint),
    'A preview-only demo cutout cannot be aliased into a public background slot.',
);

$mismatchBlueprint = json_decode($sourceFiles['theme.json'], true, 32, JSON_THROW_ON_ERROR);
foreach ($mismatchBlueprint['slots'] as &$slot) {
    if (($slot['role'] ?? null) === 'hero_cutout_primary') {
        $slot['asset']['demo'] = false;
        break;
    }
}
unset($slot);
$mismatchFiles = $sourceFiles;
$mismatchFiles['theme.json'] = json_encode($mismatchBlueprint, JSON_THROW_ON_ERROR);
$throws(
    fn () => ThemeAssetProvenance::validatePackage($sourceManifest, $mismatchFiles, $mismatchBlueprint),
    'Blueprint demo classification must match signed provenance.',
);

echo "theme asset provenance tests passed: {$passed}\n";
