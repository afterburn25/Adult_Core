<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use AdultCore\Capability\HostInspector;
use PDO;
use RuntimeException;

/**
 * Composes a bounded public presentation from a freshly verified signed theme
 * blueprint and an immutable published customization snapshot. It never
 * accepts markup, CSS, URLs or filesystem paths from an HTTP caller.
 */
final class ThemePublicPresentation
{
    /** @var array<string,list<string>> */
    private const PAGE_ROLES = [
        'home' => ['hero_background', 'hero_cutout_primary', 'hero_cutout_secondary'],
        'galleries' => ['gallery_banner_background'],
        'videos' => ['section_backgrounds', 'callout_cutout'],
        'about' => ['section_backgrounds', 'about_cutout'],
        'updates' => ['section_backgrounds', 'callout_cutout'],
        'membership' => ['membership_banner_background'],
        'contact' => ['section_backgrounds'],
        'legal_safety' => ['footer_background_optional'],
    ];

    /**
     * V2 section artwork is authorized only by the section's signed asset_key.
     * These creator-only roles are the deliberate exception: the core layout
     * owns them as page-level overlays so a cutout can remain independent from
     * the environment selected by a section. Package demo assets still fail
     * the public-default filter, and a publisher cannot add roles to this map.
     *
     * @var array<string,list<string>>
     */
    private const V2_GLOBAL_CREATOR_ROLES = [
        'home' => ['hero_cutout_primary', 'hero_cutout_secondary'],
        'videos' => ['callout_cutout'],
        'updates' => ['callout_cutout'],
    ];

    /** @var array<string,string> */
    private const LEGAL_ENTRY_PAGES = [
        'privacy' => 'legal_safety',
        'terms' => 'legal_safety',
        'support' => 'legal_safety',
        'legal-safety' => 'legal_safety',
        'report-content' => 'legal_safety',
    ];

    /** @return list<string> Closed public-page vocabulary used by the private studio canvas. */
    public static function studioPageIds(): array
    {
        return array_keys(self::PAGE_ROLES);
    }

    /** @return list<string> Fixed v1/fallback roles for one closed studio page. */
    public static function studioPageRoles(string $pageId): array
    {
        return self::PAGE_ROLES[$pageId]??[];
    }

    public function __construct(private readonly string $root, private readonly PDO $pdo) {}

    /** @return list<string> Fixed creator roles consumed by the bounded public presentation. */
    public static function creatorRoles(): array
    {
        $roles = [];
        foreach (self::PAGE_ROLES as $pageRoles) {
            foreach ($pageRoles as $role) {
                if ((ThemePackageBlueprint::slotDefinition($role)['type'] ?? null) === 'creator_cutout') {
                    $roles[$role] = true;
                }
            }
        }
        return array_keys($roles);
    }

    /** @return list<string> Fixed page-level v2 creator overlays; never package-selected vocabulary. */
    public static function v2GlobalCreatorRoles(string $pageId): array
    {
        return self::V2_GLOBAL_CREATOR_ROLES[$pageId] ?? [];
    }

    /** @return list<string> Closed v2 artwork roles rendered as page-level inert layers. */
    public static function v2GlobalArtworkRoles(): array
    {
        return array_keys(ThemePackageBlueprint::OPTIONAL_V2_SLOTS);
    }

    /** @return null|array<string,mixed> Canonical core-renderer presentation; never package markup or CSS. */
    public function resolve(string $pageId): ?array
    {
        if (self::normalizePageId($pageId) === null) return null;
        [$edition, $capabilities] = $this->runtime();
        $generation = ThemeVerifiedGeneration::active($this->root, $edition, $capabilities);
        if ($generation === null) return null;
        $blueprint = $generation->blueprint();
        $published = null;
        if (ThemeCustomizationSchema::installed($this->pdo)) {
            $published = (new ThemeCustomizations($this->pdo))->snapshot($generation->themeId(), $blueprint);
        }
        return self::compose(
            $generation,
            $pageId,
            $published['customization'] ?? null,
            fn(int $id): bool => $this->isPublicDesignAsset($id),
        );
    }

    /**
     * Resolve the active theme's private customization draft for an
     * authenticated, no-store page editor. Unlike resolve(), this may include
     * preview-only package cutouts and private design assets, but all URLs are
     * forced through authenticated administration routes by the core renderer.
     *
     * @return null|array<string,mixed>
     */
    public function resolveStudio(string $pageId): ?array
    {
        if (self::normalizePageId($pageId)===null) return null;
        [$edition,$capabilities]=$this->runtime();
        $generation=ThemeVerifiedGeneration::active($this->root,$edition,$capabilities);
        if ($generation===null) return null;
        $blueprint=$generation->blueprint();
        $editorReady=ThemeCustomizationSchema::installed($this->pdo);
        $state=['revision'=>0,'customization'=>ThemeCustomization::empty($generation->themeId()),'published'=>null];
        if ($editorReady) {
            $state=(new ThemeCustomizations($this->pdo))->load($generation->themeId(),$blueprint);
        }
        $presentation=self::composeStudio(
            $generation,$pageId,$state['customization'],
            fn(int $id):bool=>$this->privateDesignAsset($id),
        );
        if ($presentation===null) return null;
        $packageAssets=[];
        foreach (ThemePackageBlueprint::assetCatalog($blueprint,true) as $key=>$asset) {
            if (!is_string($key)||!is_array($asset)||!is_string($asset['path']??null)
                ||!in_array($asset['type']??null,['background','creator_cutout'],true)) continue;
            $packageAssets[]=['key'=>$key,'path'=>$asset['path'],'type'=>$asset['type'],
                'demo'=>($asset['demo']??false)===true,'category'=>(string)($asset['category']??'')];
        }
        if ($editorReady) {
            $defaults=self::composeStudio(
                $generation,$pageId,ThemeCustomization::empty($generation->themeId()),
                static fn(int $id):bool=>false,
            );
            $presentation['editor_state']=[
                'theme_id'=>$generation->themeId(),'page_id'=>self::normalizePageId($pageId),
                'revision'=>$state['revision'],'published_revision'=>$state['published']['revision']??null,
                'customization'=>$state['customization'],'assignments'=>$presentation['assignments'],
                'defaults'=>$defaults['assignments']??[],
                'package_assets'=>$packageAssets,
            ];
        }
        return $presentation;
    }

    /**
     * Return only a fixed core identity for credential/member chrome.
     *
     * The active generation is reverified, but no package artwork, CSS,
     * customization, label or template crosses into the protected shell.
     *
     * @return null|array{theme_id:string,theme:array<string,string>}
     */
    public function credentialIdentity(): ?array
    {
        [$edition, $capabilities] = $this->runtime();
        $package = (new ThemeAssets($this->root))->activeGeneration($edition, $capabilities);
        if ($package === null) return null;
        return ThemePublicComposition::credentialIdentity($package['id']);
    }

    /**
     * Re-authorize a public design image against the active signed role and
     * current immutable publication snapshot on every request.
     *
     * @return null|array{id:int,filename:string,mime:string,byte_size:int}
     */
    public function authorizedDesignAsset(string $role, int $id): ?array
    {
        if (ThemePackageBlueprint::slotDefinition($role) === null || $id < 1) return null;
        [$edition, $capabilities] = $this->runtime();
        $package = (new ThemeAssets($this->root))->activeGeneration($edition, $capabilities);
        if ($package === null || !ThemeCustomizationSchema::installed($this->pdo)) return null;
        $published = (new ThemeCustomizations($this->pdo))->snapshot($package['id'], $package['blueprint']);
        if ($published === null) return null;
        $authorized = false;
        foreach (($published['customization']['slots'][$role] ?? []) as $assignment) {
            if (($assignment['source']['kind'] ?? null) === 'design'
                && ($assignment['source']['asset_id'] ?? null) === $id) {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) return null;
        $q = $this->pdo->prepare('SELECT id,filename,mime,byte_size FROM ac_design_assets WHERE id=? AND public_ok=1 LIMIT 1');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        return ['id' => (int)$row['id'], 'filename' => (string)$row['filename'],
            'mime' => (string)$row['mime'], 'byte_size' => (int)$row['byte_size']];
    }

    /**
     * Bounded composition authorized by a freshly verified installed generation.
     *
     * @param null|array<string,mixed> $customization
     * @param callable(int):bool $publicDesignAsset
     * @return null|array{theme_id:string,route_id:string,page_id:string,layout:string,blueprint_page:?array<string,mixed>,composition:array<string,mixed>,assignments:list<array<string,mixed>>}
     */
    public static function compose(
        ThemeVerifiedGeneration $generation,
        string $pageId,
        ?array $customization,
        callable $publicDesignAsset,
    ): ?array {
        return self::composeWithPolicy(
            $generation,
            $pageId,
            $customization,
            $publicDesignAsset,
            false,
            false,
        );
    }

    /**
     * Compose an authenticated, no-store Design Studio preview.
     *
     * This deliberately shares the public renderer's canonical signed page and
     * component projection while allowing private design-image URLs and
     * preview-only demo cutouts. The returned marker is consumed only by the
     * core Layout renderer; public routes continue to call compose().
     *
     * @param null|array<string,mixed> $customization
     * @param callable(int):bool $privateDesignAsset
     * @return null|array<string,mixed>
     */
    public static function composeStudio(
        ThemeVerifiedGeneration $generation,
        string $pageId,
        ?array $customization,
        callable $privateDesignAsset,
    ): ?array {
        $presentation = self::composeWithPolicy(
            $generation,
            $pageId,
            $customization,
            $privateDesignAsset,
            true,
            true,
        );
        if ($presentation !== null) $presentation['admin_canvas'] = true;
        return $presentation;
    }

    /**
     * @param null|array<string,mixed> $customization
     * @param callable(int):bool $designAsset
     * @return null|array<string,mixed>
     */
    private static function composeWithPolicy(
        ThemeVerifiedGeneration $generation,
        string $pageId,
        ?array $customization,
        callable $designAsset,
        bool $privatePreview,
        bool $includeDemoCutouts,
    ): ?array {
        $themeId = $generation->themeId();
        $generationId = $generation->generationId();
        $blueprint = $generation->blueprint();
        $routeId = $pageId;
        $pageId = self::normalizePageId($pageId);
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $themeId) !== 1 || $pageId === null) return null;
        $page = null;
        foreach (($blueprint['pages'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $pageId) {
                $page = $candidate;
                break;
            }
        }
        if (!is_array($page) || !is_string($page['layout'] ?? null)
            || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $page['layout']) !== 1) return null;

        $blueprintPage = ThemePackageBlueprint::pagePresentation($blueprint, $pageId);
        $isV2 = ($blueprint['schema'] ?? null) === ThemeBlueprintV2::SCHEMA;
        if ($isV2 && $blueprintPage === null) return null;
        $authorization=$isV2?ThemePresentationAuthorization::issue($generation,$pageId):null;
        if($isV2&&$authorization===null)return null;

        $catalog = ThemePackageBlueprint::assetCatalog($blueprint, $privatePreview);
        $slots = [];
        foreach (($blueprint['slots'] ?? []) as $slot) {
            if (is_array($slot) && is_string($slot['role'] ?? null)) $slots[$slot['role']] = $slot;
        }
        $pageRoles = $isV2 ? [] : self::PAGE_ROLES[$pageId];
        $v2GlobalRoles = [];
        if ($isV2) {
            foreach (($blueprintPage['sections'] ?? []) as $section) {
                $role = is_array($section) ? ($section['asset_key'] ?? null) : null;
                if (is_string($role) && in_array($role, $page['slots'] ?? [], true)
                    && !in_array($role, $pageRoles, true)) {
                    $pageRoles[] = $role;
                }
            }
            foreach (self::v2GlobalCreatorRoles($pageId) as $role) {
                if (in_array($role, $page['slots'] ?? [], true)
                    && !in_array($role, $pageRoles, true)) {
                    $pageRoles[] = $role;
                    $v2GlobalRoles[] = $role;
                }
            }
            foreach (self::v2GlobalArtworkRoles() as $role) {
                if (in_array($role, $page['slots'] ?? [], true)
                    && !in_array($role, $pageRoles, true)) {
                    $pageRoles[] = $role;
                }
            }
        }
        $assignments = [];
        foreach ($pageRoles as $role) {
            $slot = $slots[$role] ?? null;
            if (!is_array($slot) || !in_array($role, $page['slots'] ?? [], true)) continue;
            $publishedAssignments = is_array($customization['slots'][$role] ?? null)
                ? $customization['slots'][$role] : [];
            $resolved = [];
            $defaultKeys=(!$isV2||!in_array($role,$v2GlobalRoles,true)||$privatePreview)
                ?self::defaultPackageKeys($role,$catalog,$privatePreview,$includeDemoCutouts):[];
            $positions=max(count($defaultKeys),count($publishedAssignments));
            for ($slotIndex=0;$slotIndex<$positions;++$slotIndex) {
                $assignment=is_array($publishedAssignments[$slotIndex]??null)?$publishedAssignments[$slotIndex]:null;
                $source=is_array($assignment['source']??null)?$assignment['source']:[];$item=null;
                if (($source['kind']??null)==='design'&&is_int($source['asset_id']??null)
                    &&$designAsset($source['asset_id'])) {
                    $item=self::assignment($role,$slot,$assignment,
                        ['kind'=>'design','asset_id'=>$source['asset_id']],$slotIndex);
                } elseif (($source['kind']??null)==='package'&&is_string($source['asset']??null)) {
                    $key=self::packageKey($role,$source['asset'],$catalog,$privatePreview,$includeDemoCutouts,
                        $defaultKeys[$slotIndex]??null);
                    if ($key!==null) $item=self::assignment($role,$slot,$assignment,
                        ['kind'=>'package','logical_key'=>$key],$slotIndex);
                }
                if ($item===null&&isset($defaultKeys[$slotIndex])) $item=self::assignment(
                    $role,$slot,null,['kind'=>'package','logical_key'=>$defaultKeys[$slotIndex]],$slotIndex
                );
                if ($item!==null) $resolved[]=$item;
            }
            foreach ($resolved as $assignment) {
                $assignment['id'] = $role . '-' . count($assignments);
                $assignments[] = $assignment;
            }
        }
        $composition = ThemePublicComposition::resolve($themeId, $pageId, $page['layout'], $blueprintPage);
        if ($composition === null) return null;
        return ['theme_id' => $themeId, 'generation_id'=>$generationId,
            'route_id' => $routeId, 'page_id' => $pageId,
            'layout' => $page['layout'], 'blueprint_page' => $blueprintPage,
            'authorization'=>$authorization,'composition' => $composition, 'assignments' => $assignments];
    }

    public static function normalizePageId(string $routeId): ?string
    {
        if (isset(self::PAGE_ROLES[$routeId])) return $routeId;
        return self::LEGAL_ENTRY_PAGES[$routeId] ?? null;
    }

    /** @param array<string,mixed> $presentation */
    public static function css(array $presentation): string
    {
        $css = '';
        foreach (($presentation['assignments'] ?? []) as $assignment) {
            if (!is_array($assignment) || preg_match('/^[a-z][a-z0-9_-]{1,95}$/D', (string)($assignment['id'] ?? '')) !== 1) continue;
            $selector = '.theme-public-layer[data-theme-layer="' . $assignment['id'] . '"]';
            $effects = $assignment['effects'];
            $css .= $selector . '{opacity:' . ($effects['opacity'] / 100)
                . ';filter:brightness(' . $effects['brightness'] . '%) contrast(' . $effects['contrast'] . '%);}' . "\n";
            foreach (['desktop' => null, 'tablet' => 900, 'mobile' => 600] as $breakpoint => $maximum) {
                $transform = $assignment['responsive'][$breakpoint];
                $rule = $selector . '{left:' . $transform['x'] . '%;top:' . $transform['y'] . '%;'
                    . 'transform:translate(-50%,-50%) scale(' . ($transform['scale'] / 100) . ');'
                    . 'z-index:' . $transform['layer'] . ';display:' . ($transform['visible'] ? 'block' : 'none') . ';'
                    . 'object-position:' . self::objectPosition($transform['alignment']) . ' center;}';
                $css .= $maximum === null ? $rule . "\n" : '@media(max-width:' . $maximum . 'px){' . $rule . '}' . "\n";
            }
        }
        return $css;
    }

    /** @param array<string,mixed> $slot @param null|array<string,mixed> $saved @param array<string,mixed> $source */
    private static function assignment(string $role, array $slot, ?array $saved, array $source, int $slotIndex=0): array
    {
        $responsive = [];
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
            $base = $slot['responsive'][$breakpoint];
            $override = $saved['responsive'][$breakpoint] ?? null;
            $responsive[$breakpoint] = is_array($override) ? $override : [
                'x' => $base['x'], 'y' => $base['y'], 'scale' => $base['scale'],
                'alignment' => $base['alignment'], 'visible' => $base['visible'],
                'layer' => (int)($slot['layer']['z_index'] ?? 0),
            ];
        }
        $baseEffects = $slot['effects'];
        $effects = is_array($saved['effects'] ?? null) ? $saved['effects'] : [
            'opacity' => $baseEffects['opacity'], 'brightness' => 100, 'contrast' => 100,
            'shadow' => $baseEffects['shadow'], 'glow' => $baseEffects['glow'],
            'outline' => $baseEffects['outline'], 'soft_fade' => 'none',
        ];
        return ['role' => $role, 'slot_index' => $slotIndex, 'type' => (string)$slot['type'], 'source' => $source,
            'responsive' => $responsive, 'effects' => $effects];
    }

    /** @param array<string,array<string,mixed>> $catalog */
    private static function packageKey(
        string $role,
        string $path,
        array $catalog,
        bool $privatePreview=false,
        bool $includeDemoCutouts=false,
        ?string $preferredKey=null,
    ): ?string
    {
        if ($preferredKey!==null&&isset($catalog[$preferredKey])
            &&($catalog[$preferredKey]['path']??null)===$path
            &&in_array($preferredKey,self::defaultPackageKeys($role,$catalog,$privatePreview,$includeDemoCutouts),true)) {
            return $preferredKey;
        }
        foreach (self::defaultPackageKeys($role, $catalog, $privatePreview, $includeDemoCutouts) as $key) {
            if (($catalog[$key]['path'] ?? null) === $path) return $key;
        }
        return null;
    }

    /** @param array<string,array<string,mixed>> $catalog @return list<string> */
    private static function defaultPackageKeys(
        string $role,
        array $catalog,
        bool $privatePreview=false,
        bool $includeDemoCutouts=false,
    ): array
    {
        $keys = [];
        foreach ($catalog as $key => $entry) {
            $demo=($entry['demo']??false)===true;
            $matches=$key===$role||preg_match('/^'.preg_quote($role,'/').'-[1-8]$/D',$key)===1
                ||($privatePreview&&($key==='demo-'.$role
                    ||preg_match('/^demo-'.preg_quote($role,'/').'-[1-8]$/D',$key)===1));
            if ($matches
                && ((!$demo&&($entry['public_default']??false)===true)
                    ||($privatePreview&&$includeDemoCutouts&&$demo))) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    private function isPublicDesignAsset(int $id): bool
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM ac_design_assets WHERE id=? AND public_ok=1');
        $q->execute([$id]);
        return (int)$q->fetchColumn() === 1;
    }

    private function privateDesignAsset(int $id): bool
    {
        if ($id<1) return false;
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_design_assets WHERE id=?');
        $q->execute([$id]);
        return (int)$q->fetchColumn()===1;
    }

    /** @return array{0:string,1:list<string>} */
    private function runtime(): array
    {
        $state = json_decode((string)file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
        $edition = $state['edition'] ?? null;
        if (!in_array($edition, ['lite', 'pro'], true)) throw new RuntimeException('Unknown installed edition.');
        $capabilities = (new HostInspector($this->root))->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
        return [$edition, $capabilities];
    }

    private static function objectPosition(string $alignment): string
    {
        return match ($alignment) {'start' => 'left', 'end' => 'right', default => 'center'};
    }
}
