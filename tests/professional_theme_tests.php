<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Theme\ProfessionalThemeCatalog;
use AdultCore\Theme\ThemePackageMetadata;
use AdultCore\Theme\ThemeCssPolicy;
use AdultCore\Http\AdminController;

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
$digests = [];
foreach (ProfessionalThemeCatalog::THEMES as $id => $catalog) {
    $manifest = json_decode((string)file_get_contents($root . '/themes/' . $id . '/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
    $metadata = ThemePackageMetadata::fromManifest($manifest);
    $css = ProfessionalThemeCatalog::previewCss($root, $id);
    $sourcePackCss = file_get_contents($root . '/themes/' . $id . '/payload/assets/theme.css');
    $check(is_array($metadata)
        && $manifest['id'] === $id && $manifest['name'] === $catalog['name']
        && $manifest['version'] === $catalog['version']
        && $manifest['minimum_core_version'] === $catalog['minimum_core_version']
        && $manifest['editions'] === $catalog['editions']
        && $metadata == array_intersect_key($catalog, array_flip([
            'description', 'access', 'desktop_layout', 'mobile_layout', 'palette', 'features',
        ])), $id . ' source manifest matches catalog');
    $check(is_string($css) && is_string($sourcePackCss) && hash_equals($sourcePackCss, $css)
        && strlen($css) > 500
        && !preg_match('/(?:@import|url\s*\(|javascript:|expression\s*\()/i', $css),
        $id . ' runtime preview exactly matches local source-pack CSS without remote or executable references');
    $digests[] = hash('sha256', (string)$css);
}
$check(count(array_unique($digests)) === 6, 'all six CSS directions are genuinely distinct');
$check(ProfessionalThemeCatalog::previewCss($root, '../midnight-luxury') === null,
    'catalog preview refuses path traversal');

$market = ProfessionalThemeCatalog::marketplace([
    ['id' => 'neon-nights', 'type' => 'theme', 'publisher'=>'adult-core-studio', 'version'=>'1.0.0', 'enabled' => true, 'blocked' => []],
    ['id' => 'red-velvet', 'type' => 'theme', 'publisher'=>'adult-core-studio', 'version'=>'1.0.0', 'enabled' => false, 'blocked' => ['Edition mismatch']],
    ['id' => 'unrelated', 'type' => 'module', 'enabled' => true, 'blocked' => []],
], 'lite');
$states = array_column($market, 'state', 'id');
$check($states['neon-nights'] === 'active' && $states['red-velvet'] === 'attention'
    && $states['monochrome'] === 'available', 'marketplace derives state from verified package inventory only');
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

echo "Passed {$checks} professional theme catalog checks.\n";
