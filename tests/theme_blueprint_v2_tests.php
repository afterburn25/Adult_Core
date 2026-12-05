<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';
require __DIR__ . '/theme_generation_fixture.php';

use AdultCore\Theme\ThemeBlueprintV2;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ThemePublicComposition;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;

$root = dirname(__DIR__);
$checks = 0;
$check = static function (bool $value, string $name) use (&$checks): void {
    if (!$value) throw new RuntimeException('Theme Blueprint v2 test: ' . $name);
    ++$checks;
};
$refuse = static function (callable $action, string $name) use ($check): void {
    try {$action();} catch (RuntimeException) {$check(true, $name); return;}
    $check(false, $name);
};

/** @return array<string,mixed> */
$fixture = static function (int $version = 2) use ($root): array {
    $blueprint = json_decode((string)file_get_contents(
        $root . '/themes/midnight-luxury/payload/theme.json'
    ), true, 32, JSON_THROW_ON_ERROR);
    foreach ($blueprint['slots'] as &$slot) {
        if (isset($slot['assets'])) $slot['assets'] = [];
        else $slot['asset'] = null;
    }
    unset($slot);
    if ($version === 2) {
        $blueprint['schema'] = ThemeBlueprintV2::SCHEMA;
        $profiles = [
            'home'=>'showcase','galleries'=>'catalog','videos'=>'streaming','about'=>'profile',
            'updates'=>'journal','membership'=>'access','contact'=>'support',
            'legal_safety'=>'policy','signin'=>'protected','member_dashboard'=>'protected',
        ];
        $assets = [
            'home'=>'hero_background','galleries'=>'gallery_banner_background',
            'videos'=>'section_backgrounds','about'=>'section_backgrounds',
            'updates'=>'section_backgrounds','membership'=>'membership_banner_background',
            'contact'=>'section_backgrounds','legal_safety'=>'footer_background_optional',
        ];
        foreach ($blueprint['pages'] as &$page) {
            $id = $page['id'];
            $page['profile'] = $profiles[$id];
            if (in_array($id, ['signin','member_dashboard'], true)) {
                $page['sections'] = [];
                continue;
            }
            $page['sections'] = [
                ['id'=>'lead','component'=>'hero','variant'=>$id==='home'?'split':'centered',
                    'asset_key'=>$assets[$id],'text_tokens'=>['page_eyebrow','page_title','theme_name'],
                    'actions'=>['signin']],
                ['id'=>'published','component'=>'owner-content','variant'=>'panel','asset_key'=>null,
                    'text_tokens'=>['content_heading','page_body'],'actions'=>[]],
            ];
            if ($id === 'home') {
                $page['sections'][] = ['id'=>'highlights','component'=>'highlights','variant'=>'grid',
                    'asset_key'=>'gallery_preview_backgrounds',
                    'text_tokens'=>['content_heading','published_highlights'],'actions'=>[]];
            }
            if ($id === 'membership') {
                $page['sections'][] = ['id'=>'access','component'=>'callout','variant'=>'ticket',
                    'asset_key'=>'membership_banner_background','text_tokens'=>['content_heading','site_name'],
                    'actions'=>['join','signin']];
            }
            if ($id === 'legal_safety') {
                $page['sections'][] = ['id'=>'safety','component'=>'safety-links','variant'=>'stacked',
                    'asset_key'=>'footer_background_optional','text_tokens'=>['safety_summary'],
                    'actions'=>['privacy','terms','support']];
            }
        }
        unset($page);
    } else {
        $blueprint['schema'] = ThemePackageBlueprint::SCHEMA;
        $blueprint['slots']=array_values(array_filter(
            $blueprint['slots'],
            static fn(array $slot):bool=>!isset(ThemePackageBlueprint::OPTIONAL_V2_SLOTS[$slot['role']??'']),
        ));
        foreach ($blueprint['pages'] as &$page) {
            unset($page['profile'], $page['sections']);
            $page['slots']=array_values(array_filter(
                $page['slots'],
                static fn(string $role):bool=>!isset(ThemePackageBlueprint::OPTIONAL_V2_SLOTS[$role]),
            ));
        }
        unset($page);
    }
    return $blueprint;
};

$manifest = json_decode((string)file_get_contents(
    $root . '/themes/midnight-luxury/manifest.json'
), true, 16, JSON_THROW_ON_ERROR);
$manifest['minimum_core_version'] = '0.1.0';
$manifest['theme_blueprint'] = [
    'schema'=>ThemeBlueprintV2::DECLARATION_SCHEMA,
    'path'=>ThemePackageBlueprint::PATH,
    'asset_mode'=>'contract-only-empty',
];
$blueprint = $fixture();
$bytes = json_encode($blueprint, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$decoded = ThemePackageBlueprint::decode($bytes, $manifest, ['theme.json'=>$bytes]);
$check($decoded['schema'] === ThemeBlueprintV2::SCHEMA
    && count($decoded['pages']) === count(ThemePackageBlueprint::REQUIRED_PAGES),
    'complete signed v2 document decodes without changing slot verification');
$responsive=[];
foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
    $responsive[$breakpoint]=[
        'x'=>0,'y'=>0,'scale'=>100,'alignment'=>'center','visible'=>true,'layer'=>0,
    ];
}
$customization = ['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'midnight-luxury','slots'=>[
    'hero_background'=>[['source'=>['kind'=>'design','asset_id'=>7],
        'responsive'=>$responsive,'effects'=>['opacity'=>100,'brightness'=>100,'contrast'=>100,
            'shadow'=>'none','glow'=>'none','outline'=>'none','soft_fade'=>'none']]],
]];
$check(ThemeCustomization::decode(
        $customization,'midnight-luxury',$decoded
    ) === $customization,
    'private customization accepts the already validated closed v2 schema');
$layeredBlueprint=$blueprint;
$layeredRoles=array_column($layeredBlueprint['slots'],'role');
if(!in_array('lighting_overlays',$layeredRoles,true)){
    $layeredSlot=$layeredBlueprint['slots'][4];
    $layeredSlot['id']=$layeredSlot['role']='lighting_overlays';
    $layeredSlot['assets']=[];
    $layeredBlueprint['slots'][]=$layeredSlot;
}
if(!in_array('lighting_overlays',$layeredBlueprint['pages'][0]['slots'],true)){
    $layeredBlueprint['pages'][0]['slots'][]='lighting_overlays';
}
$layeredBytes=json_encode($layeredBlueprint,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
$layeredDecoded=ThemePackageBlueprint::decode($layeredBytes,$manifest,['theme.json'=>$layeredBytes]);
$layeredCustomization=$customization;
$layeredCustomization['slots']=['lighting_overlays'=>[array_replace_recursive(
    $customization['slots']['hero_background'][0],['source'=>['kind'=>'design','asset_id'=>8]]
)]];
$check(ThemeCustomization::decode($layeredCustomization,'midnight-luxury',$layeredDecoded)===$layeredCustomization,
    'customization accepts only a blueprint-declared closed v2 artwork layer');
$layeredPresentation=ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$layeredDecoded),'home',$layeredCustomization,static fn(int $id):bool=>$id===8
);
if ($layeredPresentation===null) throw new RuntimeException('Missing layered v2 presentation fixture.');
$layeredHtml=Layout::site('Layered title','Layered body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$layeredPresentation]);
$check(str_contains($layeredHtml,'data-theme-role="lighting_overlays"')
    &&str_contains($layeredHtml,'src="/theme-public-asset/lighting_overlays/8"')
    &&str_contains($layeredHtml,'<div class="theme-public-scene"'),
    'closed decorative artwork renders as an independent page layer, not flattened into a background');
$unsupportedBlueprint = $decoded;
$unsupportedBlueprint['schema'] = 'adult-core-theme-blueprint-v3';
$refuse(static fn()=>ThemeCustomization::decode(
        $customization,'midnight-luxury',$unsupportedBlueprint
    ),'private customization rejects unsupported blueprint schemas');
$home = ThemePackageBlueprint::pagePresentation($decoded, 'home');
$check($home !== null && $home['profile'] === 'showcase'
    && in_array('hero_background',$home['slots'],true)
    && array_column($home['sections'], 'component') === ['hero','owner-content','highlights'],
    'v2 exposes only canonical core page profile and component enums');
$check(ThemePackageBlueprint::pagePresentation($fixture(1), 'home') === null,
    'v1 remains valid without acquiring package-selected component data');
$composition = ThemePublicComposition::resolve('midnight-luxury', 'home', 'editorial-split', $home);
$check($composition !== null && $composition['schema'] === 'v2'
    && $composition['blueprint_id'] === 'midnight-luxury-home-v2',
    'core composition consumes canonical v2 page data');
$presented = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$decoded), 'privacy', null, static fn(int $id): bool => false
);
$check($presented !== null && $presented['page_id'] === 'legal_safety'
    && $presented['route_id'] === 'privacy'
    && ($presented['composition']['profile'] ?? null) === 'policy',
    'legal alias resolves the signed v2 legal-safety profile');
$homePresentation = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$decoded), 'home', null, static fn(int $id): bool => false
);
if ($homePresentation === null) throw new RuntimeException('Missing v2 home presentation fixture.');
try {
    \AdultCore\Theme\ThemePresentationAuthorization::issue($decoded,'home');
    $check(false,'ordinary unverified blueprint arrays cannot issue renderer authorization');
} catch (TypeError) {
    $check(true,'ordinary unverified blueprint arrays cannot issue renderer authorization');
}
$otherGeneration=themeGenerationFixture('midnight-luxury',$decoded,str_repeat('b',64));
$otherPresentation=ThemePublicPresentation::compose(
    $otherGeneration,'home',null,static fn(int $id):bool=>false
);
if($otherPresentation===null)throw new RuntimeException('Missing alternate generation fixture.');
$crossGeneration=$homePresentation;
$crossGeneration['authorization']=$otherPresentation['authorization'];
$crossGenerationHtml=Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$crossGeneration]);
$check(!str_contains($crossGenerationHtml,'data-theme-schema="v2"'),
    'renderer authorization cannot be replayed across signed installed generations');
$forgedOptional=$homePresentation;
$forgedOptional['blueprint_page']['slots'][]='lighting_overlays';
$forgedOptional['blueprint_page']['declared_slots'][]='lighting_overlays';
$forgedOptional['assignments'][]=[
    'id'=>'lighting_overlays-0','role'=>'lighting_overlays','type'=>'background','slot_index'=>0,
    'source'=>['kind'=>'design','asset_id'=>8],'effects'=>[],
];
$forgedOptionalHtml=Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$forgedOptional]);
$check(!str_contains($forgedOptionalHtml,'data-theme-schema="v2"')
    &&!str_contains($forgedOptionalHtml,'/theme-public-asset/lighting_overlays/8'),
    'layout rejects a forged optional role absent from the complete verified blueprint declaration');
$homePresentation['assignments'][] = [
    'id'=>'hero_background-0','role'=>'hero_background','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'hero_background'],'effects'=>[],
];
$html = Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$homePresentation]);
$check(str_contains($html,'data-theme-schema="v2"')
    && str_contains($html,'data-theme-profile="showcase"')
    && str_contains($html,'data-theme-component="hero"')
    && str_contains($html,'data-theme-component="owner-content"')
    && str_contains($html,'data-theme-component="highlights"')
    && str_contains($html,'data-theme-section-art="lead"')
    && preg_match('/data-theme-section-art="lead"[^>]*>.*?data-theme-role="hero_background"[^>]*loading="eager"[^>]*fetchpriority="high"[^>]*decoding="async"/s',$html)===1
    && str_contains($html,'href="/assets/theme-public-components.css"')
    && str_contains($html,'href="/members/login"')
    && !str_contains($html,'$9.99') && !str_contains($html,'/members/library/'),
    'core renderer emits the signed v2 order using only safe owner content and core actions');
$sectionScoped = $homePresentation;
$sectionScoped['assignments'][] = [
    'id'=>'gallery_preview_backgrounds-1','role'=>'gallery_preview_backgrounds','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'gallery_preview_backgrounds'],'effects'=>[],
];
$sectionHtml = Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$sectionScoped]);
$leadArt=[];$highlightArt=[];
preg_match('/<div class="theme-v2-section-art" data-theme-section-art="lead"[^>]*>(.*?)<\/div>/s',$sectionHtml,$leadArt);
preg_match('/<div class="theme-v2-section-art" data-theme-section-art="highlights"[^>]*>(.*?)<\/div>/s',$sectionHtml,$highlightArt);
$check(str_contains($sectionHtml,'data-theme-section-art="highlights"')
    &&isset($leadArt[1],$highlightArt[1])
    &&str_contains($leadArt[1],'data-theme-role="hero_background"')
    &&!str_contains($leadArt[1],'data-theme-role="gallery_preview_backgrounds"')
    &&preg_match('/data-theme-role="gallery_preview_backgrounds"[^>]*loading="lazy"[^>]*decoding="async"/s',$highlightArt[1])===1,
    'v2 artwork is emitted inside the exact section that selected its signed role');
$forgedAsset=$homePresentation;
$forgedAsset['assignments'][]=[
    'id'=>'gallery_preview_backgrounds-2','role'=>'gallery_preview_backgrounds','type'=>'creator_cutout',
    'source'=>['kind'=>'package','logical_key'=>'demo-hero_cutout_primary'],'effects'=>[],
];
$forgedAssetHtml=Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$forgedAsset]);
$check(!str_contains($forgedAssetHtml,'demo-hero_cutout_primary'),
    'layout rejects forged role types and cross-role logical keys before section placement');
$v1Presentation = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$fixture(1)),'home',null,static fn(int $id):bool=>false
);
if ($v1Presentation === null) throw new RuntimeException('Missing v1 presentation fixture.');
$v1Presentation['assignments'][] = [
    'id'=>'hero_background-0','role'=>'hero_background','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'hero_background'],'effects'=>[],
];
$v1Html=Layout::site('Legacy title','Legacy body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$v1Presentation]);
$check(str_contains($v1Html,'data-theme-schema="v1"')
    &&str_contains($v1Html,'<div class="theme-public-scene"')
    &&!str_contains($v1Html,'data-theme-section-art='),
    'v1 keeps its existing global scene DOM and never acquires v2 section wrappers');
$forgedV1Artwork=$v1Presentation;
$forgedV1Artwork['assignments'][]=[
    'id'=>'lighting_overlays-1','role'=>'lighting_overlays','type'=>'background','slot_index'=>0,
    'source'=>['kind'=>'design','asset_id'=>8],'effects'=>[],
];
$check(!str_contains(Layout::site('Legacy title','Legacy body',[],'Fixture Site',true,
        ['theme_public_presentation'=>$forgedV1Artwork]),'/theme-public-asset/lighting_overlays/8'),
    'v1 layout-side validation rejects forged v2-only artwork roles');
$forgedRender = $homePresentation;
$forgedRender['composition']['sections'] = [['html'=>'<script>unsafe</script>']];
$forgedHtml = Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$forgedRender]);
$check(!str_contains($forgedHtml,'unsafe') && str_contains($forgedHtml,'data-theme-component="hero"'),
    'layout recomputes v2 sections and ignores caller-supplied composition markup');
$borrowedRole = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$decoded),'galleries',null,static fn(int $id):bool=>false
);
if ($borrowedRole === null) throw new RuntimeException('Missing v2 galleries fixture.');
$borrowedRole['assignments'][] = [
    'id'=>'gallery_banner_background-0','role'=>'gallery_banner_background','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'gallery_banner_background'],'effects'=>[],
];
$check(str_contains(Layout::site('Galleries','Published galleries',[],'Fixture Site',false,
        ['theme_public_presentation'=>$borrowedRole]),'data-theme-schema="v2"'),
    'layout accepts the unchanged signed galleries page-slot projection');
$borrowedRole['blueprint_page']['sections'][0]['asset_key'] = 'hero_background';
$check(!str_contains(Layout::site('Owner title','Owner body',[],'Fixture Site',true,
        ['theme_public_presentation'=>$borrowedRole]),'data-theme-schema="v2"'),
    'layout-side validation refuses a globally valid role outside the signed page slot membership');
$tokenBlueprint=$decoded;
$tokenBlueprint['pages'][0]['sections'][0]['text_tokens']=['page_eyebrow','page_title'];
$tokenLimited=ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$tokenBlueprint),'home',null,static fn(int $id):bool=>false
);
if($tokenLimited===null)throw new RuntimeException('Missing token-limited presentation fixture.');
$limitedHtml = Layout::site('Owner title','Owner body',[],'Fixture Site',true,
    ['theme_public_presentation'=>$tokenLimited]);
$check(str_contains($limitedHtml,'data-theme-schema="v2"')
    && !str_contains($limitedHtml,'Midnight Temptation')
    && !str_contains($limitedHtml,(string)$homePresentation['composition']['page']['rail_text']),
    'renderer omits core theme and rail values when their signed tokens are absent');

$membershipPresentation = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$decoded),'membership',null,static fn(int $id):bool=>false
);
if ($membershipPresentation === null) throw new RuntimeException('Missing v2 membership fixture.');
$membershipPresentation['assignments'][] = [
    'id'=>'membership_banner_background-0','role'=>'membership_banner_background','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'membership_banner_background'],'effects'=>[],
];
$membershipHtml = Layout::site('Membership title','Membership body',[],'Distinct Site',false,
    ['theme_public_presentation'=>$membershipPresentation]);
$check(str_contains($membershipHtml,'data-theme-component="callout"'),
    'membership page renders its signed callout component');
$check(str_contains($membershipHtml,'Distinct Site'),
    'callout renders its selected site-name token');
$check(!str_contains($membershipHtml,(string)$membershipPresentation['composition']['page']['rail_text']),
    'callout omits the unselected safety-summary value');
$legalPresentation = ThemePublicPresentation::compose(
    themeGenerationFixture('midnight-luxury',$decoded),'privacy',null,static fn(int $id):bool=>false
);
if ($legalPresentation === null) throw new RuntimeException('Missing v2 legal fixture.');
$legalPresentation['assignments'][] = [
    'id'=>'footer_background_optional-0','role'=>'footer_background_optional','type'=>'background',
    'source'=>['kind'=>'package','logical_key'=>'footer_background_optional'],'effects'=>[],
];
$legalHtml = Layout::site('Privacy title','Privacy body',[],'Fixture Site',false,
    ['theme_public_presentation'=>$legalPresentation]);
$check(str_contains($legalHtml,'data-theme-component="safety-links"')
    && str_contains($legalHtml,(string)$legalPresentation['composition']['page']['rail_text'])
    && str_contains($legalHtml,'href="/p/privacy"'),
    'safety component renders its selected core summary and fixed actions');

$mismatch = $manifest;
$mismatch['theme_blueprint']['schema'] = ThemePackageBlueprint::DECLARATION_SCHEMA;
$refuse(static fn()=>ThemePackageBlueprint::decode($bytes,$mismatch,['theme.json'=>$bytes]),
    'v1 declaration cannot authenticate a v2 document');
$bad = $blueprint;$bad['template'] = '<script>alert(1)</script>';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'unknown executable top-level data is rejected');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['html'] = '<h1>publisher markup</h1>';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'publisher HTML section field is rejected');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['asset_key'] = 'https://remote.invalid/image.png';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'remote URL cannot impersonate a signed asset key');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['actions'] = ['javascript:alert(1)'];
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'arbitrary action or URL is rejected');
$bad = $blueprint;$bad['pages'][7]['sections'][2]['actions'] = ['join'];
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'core action IDs remain component-specific');
$bad = $blueprint;$bad['pages'][1]['sections'][0]['asset_key'] = 'hero_background';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'a section cannot borrow an asset role not assigned to its signed page');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['text_tokens'] = ['page_eyebrow','page_title','Buy for $9.99'];
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'publisher copy and fabricated price cannot enter server text tokens');
$bad = $blueprint;$bad['pages'][0]['sections'] = array_fill(0, ThemeBlueprintV2::MAX_SECTIONS + 1,
    $bad['pages'][0]['sections'][0]);
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'page section count is bounded');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['component'] = 'iframe';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'unknown renderer component is rejected');
$bad = $blueprint;$bad['pages'][8]['sections'] = [$blueprint['pages'][0]['sections'][0]];
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'credential shell page cannot receive publisher components');
$bad = $blueprint;$bad['pages'][0]['sections'][0]['variant'] = 'url(https://remote.invalid)';
$badBytes = json_encode($bad, JSON_THROW_ON_ERROR);
$refuse(static fn()=>ThemePackageBlueprint::decode($badBytes,$manifest,['theme.json'=>$badBytes]),
    'arbitrary CSS-like variant is rejected');
$forged = ['profile'=>'showcase','sections'=>$home['sections'],'slots'=>$home['slots']];
$forged['sections'][0]['actions'] = ['https://remote.invalid'];
$check(ThemeBlueprintV2::presentation('home',$forged) === null
    && ThemePublicComposition::resolve('midnight-luxury','home','editorial-split',$forged) === null,
    'layout-side revalidation refuses forged v2 presentation data');

$v1 = $fixture(1);
$v1Manifest = $manifest;
$v1Manifest['theme_blueprint']['schema'] = ThemePackageBlueprint::DECLARATION_SCHEMA;
$v1Bytes = json_encode($v1, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$v1Decoded = ThemePackageBlueprint::decode($v1Bytes,$v1Manifest,['theme.json'=>$v1Bytes]);
$check($v1Decoded['schema'] === ThemePackageBlueprint::SCHEMA
    && ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$v1Decoded),'home',null,
        static fn(int $id):bool=>false)['composition']['schema'] === 'v1',
    'v1 decode and public composition remain backward compatible');

echo "Theme Blueprint v2 tests passed: {$checks}.\n";
