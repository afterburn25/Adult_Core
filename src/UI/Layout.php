<?php

declare(strict_types=1);

namespace AdultCore\UI;

/**
 * Server-rendered, no-script UI shells. All caller-owned text must be escaped.
 * UI helpers do not perform routing, authentication, permission checks or migrations.
 */
final class Layout
{
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function head(string $title, string $class, string $brand = 'Adult Core', ?int $layoutPageId=null, ?string $themeStylesheet=null, ?string $themePublicStylesheet=null, mixed $seoMetadata=null, ?string $editorStylesheet=null): string
    {
        $seo=self::seoHead($seoMetadata,$title,$brand);
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="theme-color" content="#0b1020">'
            . '<title>' . self::escape($seo['title']) . '</title>'.$seo['markup']
            . '<link rel="stylesheet" href="/assets/style.css">'
            . ($themeStylesheet === null ? '' : '<link rel="stylesheet" href="' . self::escape($themeStylesheet) . '">')
            . ($themePublicStylesheet === null ? '' : '<link rel="stylesheet" href="/assets/theme-public-components.css">')
            . ($themePublicStylesheet === null ? '' : '<link rel="stylesheet" href="' . self::escape($themePublicStylesheet) . '">')
            . ($class === 'public-site' || str_starts_with($class, 'public-site ') ? '<link rel="stylesheet" href="/design.css'.($layoutPageId===null?'':'?layout_page='.$layoutPageId).'"><script defer src="/assets/visual-widgets.js"></script>' : '')
            . ($editorStylesheet===null?'':'<link rel="stylesheet" href="'.self::escape($editorStylesheet).'">')
            . '</head><body class="' . $class . '">'
            . '<a class="skip-link" href="#main-content">Skip to content</a>';
    }

    /** @return array{title:string,markup:string} */
    private static function seoHead(mixed $value,string $title,string $brand):array
    {
        $fallback=['title'=>$title.' · '.$brand,'markup'=>''];
        if($value===null)return $fallback;
        if(!is_array($value)||array_is_list($value)){
            return ['title'=>$fallback['title'],'markup'=>'<meta name="robots" content="noindex,nofollow">'];
        }
        $keys=array_keys($value);sort($keys,SORT_STRING);
        if($keys!==['canonical','description','og_description','og_title','og_url','robots','title']){
            return ['title'=>$fallback['title'],'markup'=>'<meta name="robots" content="noindex,nofollow">'];
        }
        foreach(['title','description','robots','canonical','og_title','og_description','og_url'] as $key){
            if(!is_string($value[$key])||preg_match('//u',$value[$key])!==1||preg_match('/[\x00-\x1f\x7f]/',$value[$key])===1){
                return ['title'=>$fallback['title'],'markup'=>'<meta name="robots" content="noindex,nofollow">'];
            }
        }
        if(!in_array($value['robots'],['index,follow','noindex,nofollow'],true)
            ||preg_match('#^https://[a-z0-9.-]+(?:/|/p/[a-z0-9][a-z0-9-]{0,79})$#D',$value['canonical'])!==1
            ||!hash_equals($value['canonical'],$value['og_url'])||$value['title']===''||strlen($value['title'])>190
            ||strlen($value['description'])>300||$value['og_title']===''||strlen($value['og_title'])>190
            ||strlen($value['og_description'])>300){
            return ['title'=>$fallback['title'],'markup'=>'<meta name="robots" content="noindex,nofollow">'];
        }
        $markup='<meta name="robots" content="'.self::escape($value['robots']).'">'
            .($value['description']===''?'':'<meta name="description" content="'.self::escape($value['description']).'">')
            .'<link rel="canonical" href="'.self::escape($value['canonical']).'">'
            .'<meta property="og:type" content="website"><meta property="og:title" content="'.self::escape($value['og_title']).'">'
            .($value['og_description']===''?'':'<meta property="og:description" content="'.self::escape($value['og_description']).'">')
            .'<meta property="og:url" content="'.self::escape($value['og_url']).'">'
            .'<meta name="twitter:card" content="summary"><meta name="twitter:title" content="'.self::escape($value['og_title']).'">'
            .($value['og_description']===''?'':'<meta name="twitter:description" content="'.self::escape($value['og_description']).'">');
        return ['title'=>$value['title'],'markup'=>$markup];
    }

    /**
     * Count UTF-8 code points rather than bytes so accented and non-Latin
     * site names do not render split characters or replacement glyphs.
     * ASCII initials retain the same behavior on Lite and Pro.
     */
    private static function firstCharacter(string $word,string $fallback): string
    {
        if (preg_match('/^./us',$word,$match)!==1) return $fallback;
        return strtoupper($match[0]);
    }

    private static function brand(bool $admin = false, string $siteName = 'Adult Core'): string
    {
        $destination = $admin ? '/admin' : '/';
        $name = $admin ? 'Adult Core' : (trim($siteName) ?: 'Adult Core');
        $words = preg_split('/\s+/u', $name) ?: ['Adult', 'Core'];
        $first = array_shift($words) ?: 'Adult';
        $rest = implode(' ', $words);
        $initials = self::firstCharacter($first,'A')
            . ($rest !== '' ? self::firstCharacter($rest,'') : '');
        return '<a class="brand" href="' . $destination . '" aria-label="' . self::escape($admin ? 'Adult Core administration' : $name . ' home') . '">'
            . '<span class="brand-emblem" aria-hidden="true"><span>' . self::escape($initials) . '</span></span>'
            . '<span class="brand-type"><strong>' . self::escape($first) . ($rest === '' ? '' : '<span>' . self::escape($rest) . '</span>') . '</strong><small>'
            . ($admin ? 'CONTROL CENTER' : 'THE MEMBERSHIP EXPERIENCE')
            . '</small></span></a>';
    }

    /** @param mixed $value @return array{classes:string,stylesheet:?string,scene:string,section_art:array<string,string>,composition:?array<string,mixed>,admin_canvas:bool} */
    private static function themePublicPresentation(mixed $value): array
    {
        $empty=['classes'=>'','stylesheet'=>null,'scene'=>'','section_art'=>[],'composition'=>null,'admin_canvas'=>false];
        if (!is_array($value)) return $empty;
        $adminCanvas=($value['admin_canvas']??false)===true;
        $theme=(string)($value['theme_id']??'');$route=(string)($value['route_id']??'');
        $page=(string)($value['page_id']??'');$layout=(string)($value['layout']??'');
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$theme)!==1
            ||preg_match('/^[a-z][a-z0-9_-]{1,31}$/D',$route)!==1
            ||preg_match('/^[a-z][a-z_]{1,31}$/D',$page)!==1
            ||preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$layout)!==1
            ||\AdultCore\Theme\ThemePublicPresentation::normalizePageId($route)!==$page
            ||!is_array($value['assignments']??null)) return $empty;
        $blueprintPage=$value['blueprint_page']??null;
        if ($blueprintPage!==null&&!is_array($blueprintPage)) return $empty;
        if($blueprintPage!==null){
            $authorization=$value['authorization']??null;
            if(!$authorization instanceof \AdultCore\Theme\ThemePresentationAuthorization)return $empty;
            $generationId=$value['generation_id']??null;
            if(!is_string($generationId)||preg_match('/^[a-f0-9]{64}$/D',$generationId)!==1)return $empty;
            $authorizedPage=$authorization->page($theme,$generationId,$page);
            if($authorizedPage===null||$authorizedPage!==$blueprintPage)return $empty;
            $blueprintPage=$authorizedPage;
        }
        $composition=\AdultCore\Theme\ThemePublicComposition::resolve($theme,$page,$layout,$blueprintPage);
        if ($composition===null) return $empty;
        $sectionRoles=[];$heroSectionId=null;
        $isV2=($composition['schema']??null)==='v2';
        $v2GlobalRoles=[];
        if ($isV2) {
            $canonicalPage=\AdultCore\Theme\ThemeBlueprintV2::presentation($page,$blueprintPage);
            if ($canonicalPage===null) return $empty;
            $signedPageSlots=array_fill_keys($canonicalPage['slots'],true);
            foreach (($composition['sections']??[]) as $index=>$section) {
                $role=is_array($section)?($section['asset_key']??null):null;
                $id=is_array($section)?($section['id']??null):null;
                $component=is_array($section)?($section['component']??null):null;
                if ($component==='hero'&&is_string($id)) $heroSectionId=$id;
                if (is_string($role)&&is_string($id)) {
                    $sectionRoles[$role][]=['id'=>$id,'eager'=>$index===0&&$component==='hero'];
                }
            }
            foreach (\AdultCore\Theme\ThemePublicPresentation::v2GlobalCreatorRoles($page) as $role) {
                if (isset($signedPageSlots[$role])) $v2GlobalRoles[$role]=true;
            }
            foreach (\AdultCore\Theme\ThemePublicPresentation::v2GlobalArtworkRoles() as $role) {
                if (isset($signedPageSlots[$role])) $v2GlobalRoles[$role]=true;
            }
        }
        $layers='';$sectionArt=[];
        foreach ($value['assignments'] as $assignment) {
            if (!is_array($assignment)) continue;
            $id=(string)($assignment['id']??'');$role=(string)($assignment['role']??'');$type=(string)($assignment['type']??'');
            $slotIndex=is_int($assignment['slot_index']??null)?$assignment['slot_index']:0;
            if (preg_match('/^[a-z][a-z0-9_-]{1,95}$/D',$id)!==1
                ||preg_match('/^[a-z][a-z0-9_]{1,63}$/D',$role)!==1
                ||!in_array($type,['background','creator_cutout'],true)||$slotIndex<0||$slotIndex>7) continue;
            $slotSpec=$isV2?\AdultCore\Theme\ThemePackageBlueprint::slotDefinition($role)
                :(\AdultCore\Theme\ThemePackageBlueprint::REQUIRED_SLOTS[$role]??null);
            if (!is_array($slotSpec)||($slotSpec['type']??null)!==$type) continue;
            $source=$assignment['source']??null;
            if (!is_array($source)) continue;
            $src='';
            if (($source['kind']??null)==='package'&&is_string($source['logical_key']??null)
                &&preg_match('/^'.($adminCanvas?'(?:demo-)?':'').preg_quote($role,'/').'(?:-[1-8])?$/D',$source['logical_key'])===1) {
                $src=$adminCanvas
                    ?'/admin/design/theme-slots/package-asset/'.rawurlencode($source['logical_key']).'?theme='.rawurlencode($theme)
                    :'/theme-asset/'.$source['logical_key'];
            } elseif (($source['kind']??null)==='design'&&is_int($source['asset_id']??null)&&$source['asset_id']>0) {
                $src=$adminCanvas?'/admin/design/asset/'.$source['asset_id']
                    :'/theme-public-asset/'.$role.'/'.$source['asset_id'];
            }
            if ($src==='') continue;
            if ($isV2&&!isset($sectionRoles[$role])&&!isset($v2GlobalRoles[$role])) continue;
            $effects=$assignment['effects']??[];
            $classes=['theme-public-layer','theme-public-'.$type];
            $effectEnums=['shadow'=>['none','soft','strong'],'glow'=>['none','soft','strong'],
                'outline'=>['none','light','dark','accent'],'soft_fade'=>['none','soft','strong']];
            foreach ($effectEnums as $effect=>$allowed) {
                $name=is_array($effects)?(string)($effects[$effect]??'none'):'none';
                if (!in_array($name,$allowed,true)) $name='none';
                $classes[]='theme-effect-'.str_replace('_','-',$effect).'-'.$name;
            }
            $image='<img class="'.implode(' ',$classes).'" data-theme-layer="'.self::escape($id).'"'
                .' data-theme-role="'.self::escape($role).'"'.($adminCanvas?' data-canvas-slot-index="'.$slotIndex.'"':'')
                .' src="'.self::escape($src).'"';
            if ($isV2&&$type==='creator_cutout'&&isset($v2GlobalRoles[$role])&&$heroSectionId!==null) {
                $sectionArt[$heroSectionId]=($sectionArt[$heroSectionId]??'').$image
                    .' loading="eager" fetchpriority="high" decoding="async" alt="" aria-hidden="true">';
            } elseif (isset($sectionRoles[$role])) {
                foreach ($sectionRoles[$role] as $placement) {
                    $sectionId=$placement['id'];
                    $loading=$placement['eager']?' loading="eager" fetchpriority="high"':' loading="lazy"';
                    $sectionArt[$sectionId]=($sectionArt[$sectionId]??'').$image.$loading
                        .' decoding="async" alt="" aria-hidden="true">';
                }
            } else {
                $layers.=$image.' alt="" aria-hidden="true">';
            }
        }
        if ($layers===''&&$sectionArt===[]&&!$isV2) return $empty;
        return [
            'classes'=>' professional-theme theme-package-'.$theme.' theme-page-'.$page
                .' theme-entry-'.str_replace('_','-',$route).' theme-layout-'.$layout
                .' theme-family-'.$composition['theme']['family'].' theme-nav-'.$composition['theme']['navigation']
                .' theme-cards-'.$composition['theme']['cards'].' theme-footer-'.$composition['theme']['footer']
                .' theme-responsive-'.$composition['theme']['responsive']
                .($composition['profile']===null?'':' theme-profile-'.$composition['profile']),
            'stylesheet'=>$adminCanvas
                ?'/admin/design/theme-slots/canvas.css?theme='.rawurlencode($theme).'&page='.rawurlencode($page)
                :'/theme-public.css?page='.$page,
            'scene'=>$layers===''?'':'<div class="theme-public-scene" aria-hidden="true">'.$layers.'</div>',
            'section_art'=>$sectionArt,
            'composition'=>$composition,
            'admin_canvas'=>$adminCanvas,
        ];
    }

    /** @param mixed $value @return null|array{theme_id:string,theme:array<string,string>} */
    private static function memberThemeIdentity(mixed $value): ?array
    {
        if (!is_array($value) || !is_string($value['theme_id'] ?? null)) return null;
        return \AdultCore\Theme\ThemePublicComposition::credentialIdentity($value['theme_id']);
    }

    /** @param list<string> $actions */
    private static function themePublicActions(array $actions): string
    {
        $catalog=[
            'join'=>['url'=>'/join','label'=>'Explore membership'],
            'signin'=>['url'=>'/members/login','label'=>'Member sign in'],
            'report'=>['url'=>'/members/report','label'=>'Report content'],
            'privacy'=>['url'=>'/p/privacy','label'=>'Privacy'],
            'terms'=>['url'=>'/p/terms','label'=>'Terms'],
            'support'=>['url'=>'/p/support','label'=>'Support'],
            'galleries'=>['url'=>'/p/galleries','label'=>'Galleries'],
            'videos'=>['url'=>'/p/videos','label'=>'Videos'],
            'about'=>['url'=>'/p/about','label'=>'About'],
            'updates'=>['url'=>'/p/updates','label'=>'Updates'],
            'contact'=>['url'=>'/p/contact','label'=>'Contact'],
        ];
        $html='';
        foreach ($actions as $index=>$action) {
            if (!isset($catalog[$action])) continue;
            $item=$catalog[$action];
            $html.='<a class="theme-action '.($index===0?'theme-action-primary':'theme-action-secondary')
                .'" href="'.$item['url'].'">'.self::escape($item['label'])
                .'<span aria-hidden="true">↗</span></a>';
        }
        return $html;
    }

    /** @return list<string> */
    private static function publicMembershipNames(mixed $value):array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>12)return [];
        $names=[];
        foreach($value as $name){
            if(!is_string($name)||strlen($name)<2||strlen($name)>120||trim($name)!==$name
                ||preg_match('/[\x00-\x1f\x7f]/',$name)===1||preg_match('//u',$name)!==1){
                return [];
            }
            $names[]=$name;
        }
        return $names;
    }

    private static function publicMembershipComponent(mixed $value):string
    {
        $names=self::publicMembershipNames($value);
        $items='';
        foreach($names as $name){
            $items.='<article class="public-membership-option"><span aria-hidden="true">◇</span><h3>'
                .self::escape($name).'</h3><p>Access is confirmed separately after sign-in.</p></article>';
        }
        $body=$items===''?'<p class="public-membership-empty" data-public-membership-empty>'
            .'No membership options are currently published.</p>'
            :'<div class="public-membership-grid">'.$items.'</div>';
        return '<section class="public-membership-options" data-public-membership-options aria-labelledby="public-membership-heading">'
            .'<header><p>PUBLIC TIER NAMES</p><h2 id="public-membership-heading">Membership options</h2>'
            .'<span>Names and order published by this site owner</span></header>'.$body
            .'<p class="public-membership-note">Registration does not confirm payment, age verification, membership or private-content access.</p>'
            .'</section>';
    }

    private static function publicTeaserComponent(string $section,mixed $value):string
    {
        if(!in_array($section,\AdultCore\Website\PublicTeasers::SECTIONS,true))return '';
        $items=\AdultCore\Website\PublicTeasers::presentationItems($value);
        $labels=[
            'galleries'=>['eyebrow'=>'PUBLIC GALLERY TEASERS','heading'=>'Gallery previews','empty'=>'No gallery previews are currently published.'],
            'videos'=>['eyebrow'=>'PUBLIC VIDEO TEASERS','heading'=>'Video previews','empty'=>'No video previews are currently published.'],
            'updates'=>['eyebrow'=>'PUBLIC UPDATE TEASERS','heading'=>'Latest public updates','empty'=>'No updates are currently published.'],
        ][$section];
        $cards='';
        foreach($items as $item){
            $asset=$item['preview_asset_id'];
            $image=is_int($asset)?'<img loading="lazy" decoding="async" src="/public-teaser-asset/'
                .$section.'/'.$asset.'" alt="">':'';
            $cards.='<article class="public-teaser-card">'.$image.'<div><h3>'.self::escape($item['title'])
                .'</h3><p>'.self::escape($item['summary']).'</p></div></article>';
        }
        $body=$cards===''?'<p class="public-teaser-empty" data-public-teaser-empty>'.$labels['empty'].'</p>'
            :'<div class="public-teaser-grid">'.$cards.'</div>';
        return '<section class="public-teaser-snapshot public-teaser-'.$section.'" data-public-teaser-snapshot="'
            .$section.'" aria-labelledby="public-teaser-heading-'.$section.'"><header><p>'.$labels['eyebrow'].'</p><h2 id="public-teaser-heading-'
            .$section.'">'.$labels['heading'].'</h2><span>Copy and previews explicitly published by this site owner</span></header>'
            .$body.'<p class="public-teaser-note">These public teasers do not confirm membership, payment or private-content access.</p></section>';
    }

    private static function publicCatalogComponent(string $section,mixed $value,string $mode='full'):string
    {
        if(!in_array($section,\AdultCore\Website\PublicCatalogs::SECTIONS,true)
            ||!in_array($mode,['full','featured','collections'],true))return '';
        $catalog=\AdultCore\Website\PublicCatalogs::presentation($value);
        $items=$catalog['items'];
        if($mode==='featured')$items=array_slice($items,0,1);
        $label=$section==='galleries'?'Gallery collections':match($mode){
            'featured'=>'Featured video','collections'=>'Video collections',default=>'Video catalog'};
        $cards='';
        foreach($items as $item){
            $asset=$item['preview_asset_id'];$image=is_int($asset)
                ?'<img loading="lazy" decoding="async" src="/public-catalog-asset/'.$section.'/'.self::escape($item['key']).'/'.$asset.'" alt="">':'';
            $indicator=$item['locked']?'<span class="public-catalog-status is-locked">Locked</span>'
                :'<span class="public-catalog-status is-public">Public preview</span>';
            $action=match($item['entry_action']){
                'sign_in'=>'<a class="btn btn-outline" href="/members/login">Member sign in</a>',
                'member_library'=>'<a class="btn btn-outline" href="/members/library">Open protected library</a>',default=>'',
            };
            $cards.='<article class="public-catalog-card" data-public-catalog-entry="'.self::escape($item['key']).'">'.$image
                .'<div class="public-catalog-card-body"><div class="public-catalog-meta">'.$indicator.'<span>'.self::escape($item['category']).'</span></div>'
                .'<h3>'.self::escape($item['title']).'</h3><p>'.self::escape($item['description']).'</p>'.$action.'</div></article>';
        }
        $options='<option value="">All public categories</option>';
        foreach($catalog['categories'] as $category)$options.='<option value="'.self::escape($category).'"'
            .($catalog['category']===$category?' selected':'').'>'.self::escape($category).'</option>';
        $query=function(int $page)use($catalog):string{
            $values=[];if($catalog['category']!=='')$values['category']=$catalog['category'];
            if($catalog['search']!=='')$values['q']=$catalog['search'];if($page>1)$values['page']=$page;
            return $values===[]?'':'?'.http_build_query($values,'','&',PHP_QUERY_RFC3986);
        };
        $pagination='<nav class="public-catalog-pagination" aria-label="'.$label.' pages">'
            .($catalog['has_previous']?'<a class="btn btn-outline" rel="prev" href="/p/'.$section.$query($catalog['page']-1).'">Previous page</a>':'')
            .'<span>Page '.$catalog['page'].'</span>'
            .($catalog['has_next']?'<a class="btn btn-outline" rel="next" href="/p/'.$section.$query($catalog['page']+1).'">Next page</a>':'').'</nav>';
        $suffix=$mode==='full'?'':('-'.$mode);
        $data=$mode==='featured'?' data-public-video-feature'
            :' data-public-catalog="'.$section.'"'.($mode==='collections'?' data-public-collection-shell':'');
        $body=$cards===''?'<p class="public-catalog-empty" data-public-catalog-empty>No matching public entries are currently published.</p>'
            :'<div class="public-catalog-grid">'.$cards.'</div>'.($mode==='featured'?'':$pagination);
        return '<section class="public-catalog public-catalog-'.$section.' public-catalog-mode-'.$mode.'"'.$data.' aria-labelledby="public-catalog-heading-'.$section.$suffix.'">'
            .'<header><p>EXPLICIT OWNER-PUBLISHED SNAPSHOT</p><h2 id="public-catalog-heading-'.$section.$suffix.'">'.$label.'</h2>'
            .'<span>Only deliberately public copy and approved preview artwork appears here.</span></header>'
            .($mode==='featured'?'':'<form class="public-catalog-filters" method="get" action="/p/'.$section.'" role="search">'
            .'<label for="public-catalog-category-'.$section.'">Category</label><select id="public-catalog-category-'.$section.'" name="category">'.$options.'</select>'
            .'<label for="public-catalog-search-'.$section.'">Search this public catalog</label><input id="public-catalog-search-'.$section.'" name="q" value="'
            .self::escape($catalog['search']).'" maxlength="80"><button class="btn btn-primary" type="submit">Filter public entries</button></form>')
            .$body.'<p class="public-catalog-note">Catalog indicators and links do not confirm payment, age, membership, entitlement or private-content access.</p></section>';
    }

    private static function publicHomeSection(mixed $value,string $section):mixed
    {
        if(!is_array($value)||array_is_list($value)||!isset($value[$section])
            ||!is_array($value[$section])||array_is_list($value[$section]))return null;
        $entry=$value[$section];$keys=array_keys($entry);sort($keys,SORT_STRING);
        if($keys!==['active','data']||$entry['active']!==true)return null;
        return $entry['data'];
    }

    private static function publicHomeBiography(mixed $value):string
    {
        if(!is_array($value)||array_is_list($value))return '';
        $keys=array_keys($value);sort($keys,SORT_STRING);
        if($keys!==['body','title']||!is_string($value['title'])||!is_string($value['body'])
            ||strlen($value['title'])<1||strlen($value['title'])>190||strlen($value['body'])>50000
            ||preg_match('//u',$value['title'])!==1||preg_match('//u',$value['body'])!==1
            ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value['title'].$value['body'])===1)return '';
        return '<div class="theme-home-biography" data-theme-home-biography><p>'
            .nl2br(self::escape($value['body']),false).'</p></div>';
    }

    /** @param list<array<string,mixed>> $menu */
    private static function publishedSocialLinks(array $menu):string
    {
        $links='';$count=0;
        foreach($menu as $item){
            if($count>=8||!is_array($item)||!is_string($item['external_url']??null))continue;
            try{$url=\AdultCore\Design\VisualNavigation::externalUrl($item['external_url']);}
            catch(\RuntimeException){continue;}
            $label=is_string($item['title']??null)?trim($item['title']):'';
            if($label==='')$label='External profile';
            $links.='<a href="'.self::escape($url).'" rel="external nofollow noopener noreferrer">'
                .self::escape($label).'<span aria-hidden="true">↗</span></a>';++$count;
        }
        return $links===''?'<p class="theme-social-empty">No external profile links are currently published.</p>'
            :'<nav class="theme-social-links" aria-label="Published external profiles">'.$links.'</nav>';
    }

    /** @param array<string,mixed> $composition */
    private static function professionalThemePage(
        string $title,
        string $body,
        string $siteName,
        array $composition,
        ?string $structured,
        string $homepageHighlights,
        array $sectionArt,
        string $membershipOptions,
        string $teaserOptions,
        array $specialized,
    ): string {
        if (($composition['schema']??null)==='v2'&&is_array($composition['sections']??null)) {
            return self::professionalThemeV2(
                $title,$body,$siteName,$composition,$structured,$homepageHighlights,$sectionArt,$membershipOptions,$teaserOptions,$specialized
            );
        }
        $theme=$composition['theme'];$page=$composition['page'];
        $family=(string)$theme['family'];$hero=(string)$theme['hero'];
        $kind=(string)$page['kind'];$membership=(string)$theme['membership'];
        $bodyMarkup=nl2br(self::escape($body),false);
        $bodyInHero=($page['body_in_hero']??false)===true;
        $actions=self::themePublicActions(is_array($page['actions']??null)?$page['actions']:[]);
        $heroCopy=$bodyInHero?'<div class="theme-composition-copy">'.$bodyMarkup.'</div>':'';
        $content='';
        if ($structured!==null) {
            $content='<section class="theme-owner-layout" aria-label="Published page layout">'.$structured.'</section>';
        } elseif (!$bodyInHero) {
            $content='<section class="theme-content-stage theme-content-'.$kind.'" aria-labelledby="theme-content-heading">'
                .'<header><span>'.self::escape((string)$page['eyebrow']).'</span><h2 id="theme-content-heading">'
                .self::escape((string)$page['content_heading']).'</h2></header>'
                .'<div class="theme-owner-copy">'.$bodyMarkup.'</div></section>';
        }
        $highlights=$kind==='home'&&$homepageHighlights!==''
            ?'<section class="theme-highlight-stage" aria-label="Published highlights">'.$homepageHighlights.'</section>':'';
        return '<div class="theme-composition theme-composition-'.$family.' theme-component-'.$kind
            .' theme-hero-'.$hero.' theme-membership-'.$membership.'" data-theme-blueprint="'
            .self::escape((string)$composition['blueprint_id']).'" data-theme-schema="v1">'
            .'<section class="theme-composition-hero site-container" aria-labelledby="theme-page-title">'
            .'<div class="theme-composition-heading"><p class="theme-composition-eyebrow">'
            .self::escape((string)$page['eyebrow']).'</p><h1 id="theme-page-title">'.self::escape($title).'</h1>'
            .$heroCopy.'<div class="theme-composition-actions">'.$actions.'</div></div>'
            .'<aside class="theme-composition-rail"><span>'.self::escape((string)$theme['name']).'</span><strong>'
            .self::escape((string)$page['rail_label']).'</strong><p>'.self::escape((string)$page['rail_text']).'</p>'
            .'<small>'.self::escape($siteName).'</small></aside></section>'
            .'<div class="theme-composition-body site-container">'.$content
            .($kind==='membership'?$membershipOptions:'').$teaserOptions.$highlights.'</div></div>';
    }

    /** @param array<string,mixed> $composition */
    private static function professionalThemeV2(
        string $title,
        string $body,
        string $siteName,
        array $composition,
        ?string $structured,
        string $homepageHighlights,
        array $sectionArt,
        string $membershipOptions,
        string $teaserOptions,
        array $specialized,
    ): string {
        $theme=$composition['theme'];$page=$composition['page'];$sections='';
        $bodyMarkup=nl2br(self::escape($body),false);
        foreach ($composition['sections'] as $section) {
            if (!is_array($section)) continue;
            $id=(string)$section['id'];$component=(string)$section['component'];
            $variant=(string)$section['variant'];$asset=$section['asset_key'];
            $tokens=$section['text_tokens'];$actions=$section['actions'];$content='';
            if ($component==='hero') {
                $rail=(in_array('theme_name',$tokens,true)||in_array('site_name',$tokens,true))
                    ?'<aside class="theme-composition-rail">'
                        .(in_array('theme_name',$tokens,true)?'<strong>'.self::escape((string)$theme['name']).'</strong>':'')
                        .(in_array('site_name',$tokens,true)?'<small>'.self::escape($siteName).'</small>':'').'</aside>'
                    :'';
                $content='<div class="theme-v2-heading">'
                    .(in_array('page_eyebrow',$tokens,true)?'<p class="theme-composition-eyebrow">'.self::escape((string)$page['eyebrow']).'</p>':'')
                    .(in_array('page_title',$tokens,true)?'<h1 id="theme-page-title">'.self::escape($title).'</h1>':'')
                    .(in_array('page_body',$tokens,true)?'<div class="theme-composition-copy">'.$bodyMarkup.'</div>':'')
                    .'<div class="theme-composition-actions">'.self::themePublicActions($actions).'</div></div>'
                    .$rail;
            } elseif ($component==='owner-content') {
                $published=in_array('page_body',$tokens,true)
                    ?($structured!==null
                        ?'<div class="theme-owner-layout" aria-label="Published page layout">'.$structured.'</div>'
                        :'<div class="theme-owner-copy">'.$bodyMarkup.'</div>'):'';
                $content=(in_array('content_heading',$tokens,true)?'<header><h2>'
                    .self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2></header>':'')
                    .'<div class="theme-v2-owner-content-body">'.$published
                    .(((string)$page['kind']==='membership')?$membershipOptions:'').$teaserOptions.'</div>';
            } elseif ($component==='highlights') {
                $content=(in_array('content_heading',$tokens,true)?'<header><h2>'
                    .self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2></header>':'')
                    .(in_array('published_highlights',$tokens,true)
                        ?'<div class="theme-v2-highlights">'.$homepageHighlights.'</div>':'');
            } elseif ($component==='callout') {
                $content='<div>'
                    .(in_array('content_heading',$tokens,true)?'<h2>'.self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2>':'')
                    .(in_array('safety_summary',$tokens,true)?'<p>'.self::escape((string)$page['rail_text']).'</p>':'')
                    .(in_array('site_name',$tokens,true)?'<small>'.self::escape($siteName).'</small>':'')
                    .'</div><div class="theme-composition-actions">'.self::themePublicActions($actions).'</div>';
            } elseif ($component==='safety-links') {
                $content=(in_array('safety_summary',$tokens,true)?'<p>'.self::escape((string)$page['rail_text']).'</p>':'')
                    .'<nav aria-label="Safety and legal entries">'
                    .self::themePublicActions($actions).'</nav>';
            } elseif (in_array($component,['gallery-collections','video-feature','video-collections','update-journal','membership-comparison'],true)) {
                $content=(in_array('content_heading',$tokens,true)?'<header><h2>'
                    .self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2></header>':'')
                    .($specialized[$component]??'')
                    .'<div class="theme-composition-actions">'.self::themePublicActions($actions).'</div>';
            } elseif ($component==='biography') {
                $homeBiography=(string)$page['kind']==='home'?($specialized['biography']??''):'';
                $published=$homeBiography!==''?$homeBiography:($structured!==null
                    ?'<div class="theme-owner-layout" aria-label="Published biography layout">'.$structured.'</div>'
                    :'<div class="theme-owner-copy">'.$bodyMarkup.'</div>');
                $content=(in_array('content_heading',$tokens,true)?'<header><h2>'
                    .self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2></header>':'')
                    .'<div class="theme-biography-body">'.$published
                    .(in_array('site_name',$tokens,true)?'<small>'.self::escape($siteName).'</small>':'').'</div>'
                    .'<div class="theme-composition-actions">'.self::themePublicActions($actions).'</div>';
            } elseif ($component==='social-links') {
                $content=(in_array('content_heading',$tokens,true)?'<header><h2>'
                    .self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2></header>':'')
                    .($specialized['social-links']??'')
                    .'<div class="theme-composition-actions">'.self::themePublicActions($actions).'</div>';
            } elseif ($component==='support-contact') {
                $content='<div class="theme-support-copy">'
                    .(in_array('content_heading',$tokens,true)?'<h2>'.self::escape(self::themeSectionHeading((string)$page['kind'],$component,(string)$page['content_heading'])).'</h2>':'')
                    .(in_array('page_body',$tokens,true)?'<div class="theme-owner-copy">'.$bodyMarkup.'</div>':'')
                    .(in_array('safety_summary',$tokens,true)?'<p>'.self::escape((string)$page['rail_text']).'</p>':'')
                    .(in_array('site_name',$tokens,true)?'<small>'.self::escape($siteName).'</small>':'').'</div>'
                    .'<div class="theme-composition-actions">'.self::themePublicActions($actions).'</div>';
            }
            $art=is_string($sectionArt[$id]??null)&&$sectionArt[$id]!==''
                ?'<div class="theme-v2-section-art" data-theme-section-art="'.self::escape($id).'" aria-hidden="true">'
                    .$sectionArt[$id].'</div>':'';
            $sections.='<section id="theme-section-'.self::escape($id).'" class="theme-v2-section theme-v2-component-'
                .self::escape($component).' theme-v2-variant-'.self::escape($variant).'" data-theme-section="'
                .self::escape($id).'" data-theme-component="'.self::escape($component).'" data-theme-variant="'
                .self::escape($variant).'"'.($asset===null?'':' data-theme-asset-key="'.self::escape((string)$asset).'"')
                .($component==='hero'?' aria-labelledby="theme-page-title"':'').'>'.$art
                .'<div class="theme-v2-section-content">'.$content.'</div></section>';
        }
        return '<div class="theme-composition theme-blueprint-v2 theme-composition-'.self::escape((string)$theme['family'])
            .' theme-component-'.self::escape((string)$page['kind'])
            .' theme-hero-'.self::escape((string)$theme['hero'])
            .' theme-membership-'.self::escape((string)$theme['membership']).' theme-profile-'
            .self::escape((string)$composition['profile']).'" data-theme-blueprint="'
            .self::escape((string)$composition['blueprint_id']).'" data-theme-schema="v2" data-theme-profile="'
            .self::escape((string)$composition['profile']).'"><div class="theme-v2-flow site-container">'
            .$sections.'</div></div>';
    }

    private static function themeSectionHeading(string $pageKind,string $component,string $fallback):string
    {
        if($pageKind!=='home')return $fallback;
        return match($component){
            'gallery-collections'=>'Unlock more content',
            'video-feature','video-collections'=>'Latest videos',
            'biography'=>'About me',
            'update-journal'=>'Latest updates',
            'membership-comparison'=>'VIP membership',
            'callout'=>'Enter the private experience',
            default=>$fallback,
        };
    }

    /**
     * @param list<array<string,mixed>> $menu Published, DB-backed navigation only.
     */
    public static function site(string $title, string $body, array $menu, string $siteName = 'Adult Core', bool $homepage = false, array $design = [], bool $adminPreview = false, ?string $currentSlug = null, ?string $editorMarkup=null, ?string $themeStylesheet='/theme.css', string $adminPreviewReturn='/admin/pages', string $adminPreviewLabel='ADMIN PREVIEW — SAVED PAGE', bool $themeStudioCanvas=false): string
    {
        $siteName = trim($siteName) ?: 'Adult Core';
        $navigationPreview=$editorMarkup!==null&&($design['live_navigation_preview']??false)===true;
        $nav = '<a class="' . ($homepage ? 'is-active' : '') . '" href="/"' . ($homepage ? ' aria-current="page"' : '') . '>Home</a>';
        foreach ($menu as $page) {
            if (isset($page['external_url'])) {
                try {$external=\AdultCore\Design\VisualNavigation::externalUrl($page['external_url']);}
                catch (\RuntimeException) {continue;}
                $nav.='<a href="'.self::escape($external).'" rel="external nofollow noopener noreferrer">'
                    .self::escape((string)($page['title']??'External link')).'<span class="external-link-mark" aria-hidden="true">↗</span></a>';
                continue;
            }
            $slug = (string) ($page['slug'] ?? '');
            if ($slug === 'home' || preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug) !== 1) {
                continue;
            }
            // Titles are not unique. Only the actual route slug may mark an active link.
            $link = '<a href="/p/' . self::escape($slug) . '"' . (!$homepage && $currentSlug!==null && $currentSlug===$slug ? ' aria-current="page"' : '') . '>'
                . self::escape((string) ($page['title'] ?? 'Page')) . '</a>';
            $children='';
            $childActive=false;
            foreach (is_array($page['children']??null)?$page['children']:[] as $child) {
                $childSlug=(string)($child['slug']??'');
                if ($childSlug==='home'||preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$childSlug)!==1) continue;
                $active=!$homepage&&$currentSlug===$childSlug;
                $childActive=$childActive||$active;
                $children.='<a href="/p/'.self::escape($childSlug).'"'.($active?' aria-current="page"':'').'>'
                    .self::escape((string)($child['title']??'Page')).'</a>';
            }
            $nav.=$children===''?$link:'<div class="site-nav-group">'.$link
                .'<details class="site-nav-dropdown"'.($childActive?' open':'').'><summary aria-label="More pages under '
                .self::escape((string)($page['title']??'Page')).'"><span aria-hidden="true">▾</span></summary>'
                .'<div class="site-nav-children">'.$children.'</div></details></div>';
        }
        $intro = $homepage ? 'A space that feels entirely yours' : 'Discover more';
        $siteWords = preg_split('/\s+/u', $siteName) ?: ['Adult','Core'];
        $siteFirst = self::firstCharacter((string)($siteWords[0]??'A'),'A');
        $siteLast = self::firstCharacter((string)($siteWords[count($siteWords)-1]??'C'),'C');
        $theme = (string)($design['theme_key'] ?? 'noir-gold');
        if (!array_key_exists($theme, \AdultCore\Design\ThemeCatalog::THEMES)) $theme = 'noir-gold';
        $side = ($design['image_side'] ?? 'right') === 'left' ? 'left' : 'right';
        $size = in_array(($design['image_size'] ?? 'large'), ['small','medium','large'], true) ? (string)($design['image_size'] ?? 'large') : 'large';
        $assetId = (int)($design['public_asset_id'] ?? 0);
        $professional=self::themePublicPresentation($design['theme_public_presentation']??null);
        $membershipOptions=$currentSlug==='membership'
            ?self::publicMembershipComponent($design['public_membership_names']??[]):'';
        $catalogActive=($design['public_catalog_active']??false)===true&&$currentSlug!==null
            &&in_array($currentSlug,\AdultCore\Website\PublicCatalogs::SECTIONS,true);
        $teaserOptions=$catalogActive
            ?self::publicCatalogComponent($currentSlug,$design['public_catalog']??null)
            :($currentSlug!==null&&in_array($currentSlug,\AdultCore\Website\PublicTeasers::SECTIONS,true)
                ?self::publicTeaserComponent($currentSlug,$design['public_teasers']??[]):'');
        $homeSections=$homepage&&$currentSlug==='home'?$design['public_home_sections']??null:null;
        $homeGalleries=self::publicHomeSection($homeSections,'galleries');
        $homeVideos=self::publicHomeSection($homeSections,'videos');
        $homeUpdates=self::publicHomeSection($homeSections,'updates');
        $homeMembership=self::publicHomeSection($homeSections,'membership');
        $homeAbout=self::publicHomeSection($homeSections,'about');
        $specialized=[
            'gallery-collections'=>$currentSlug==='galleries'
                ?self::publicCatalogComponent('galleries',$design['public_catalog']??null,'collections')
                :($homeGalleries!==null?self::publicCatalogComponent('galleries',$homeGalleries,'collections'):''),
            'video-feature'=>$currentSlug==='videos'
                ?self::publicCatalogComponent('videos',$design['public_catalog']??null,'featured')
                :($homeVideos!==null?self::publicCatalogComponent('videos',$homeVideos,'featured'):''),
            'video-collections'=>$currentSlug==='videos'
                ?self::publicCatalogComponent('videos',$design['public_catalog']??null,'collections')
                :($homeVideos!==null?self::publicCatalogComponent('videos',$homeVideos,'collections'):''),
            'update-journal'=>$currentSlug==='updates'
                ?self::publicTeaserComponent('updates',$design['public_teasers']??[])
                :($homeUpdates!==null?self::publicTeaserComponent('updates',$homeUpdates):''),
            'membership-comparison'=>$currentSlug==='membership'?$membershipOptions
                :($homeMembership!==null?self::publicMembershipComponent($homeMembership):''),
            'biography'=>$homeAbout!==null?self::publicHomeBiography($homeAbout):'',
            'social-links'=>self::publishedSocialLinks($menu),
        ];
        $art = $professional['scene']!=='' ? '' : ($homepage && $assetId > 0
            ? '<div class="hero-image-frame"><div class="cutout-positioner"><img class="design-portrait" loading="eager" src="/design/asset/' . $assetId . '" alt="Decorative homepage image"></div></div>'
            : '<div class="art-orbit art-orbit-one"></div><div class="art-orbit art-orbit-two"></div>'
                . '<div class="art-glass"><div class="art-symbol">' . self::escape($siteFirst) . '<span>✧</span>' . self::escape($siteLast) . '</div><div class="art-caption">CURATED BY YOU <span>YOUR SPACE</span></div></div>'
                . '<div class="art-spark art-spark-one">✦</div><div class="art-spark art-spark-two">✧</div>');
        $content = '<div class="site-hero-grid"><div class="site-hero-content">'
            . '<div class="hero-kicker"><span class="kicker-line"></span> ' . self::escape($siteName) . ' <span class="kicker-diamond">✦</span> YOUR PRIVATE SPACE</div>'
            . '<h1>' . self::escape($title) . '</h1>'
            . '<div class="site-copy">' . nl2br(self::escape($body), false) . '</div>'
            . '<div class="hero-actions"><a class="btn btn-primary" href="/join">Explore membership <span aria-hidden="true">↗</span></a>'
            . '<a class="btn btn-outline" href="/members/login">Member sign in</a></div>'
            . '<p class="hero-footnote"><span class="status-light" aria-hidden="true"></span> ' . self::escape($intro) . ' · Private by design</p>'
            . '</div><div class="hero-art" aria-hidden="true">'
            . $art . '</div></div>';
        $cards=\AdultCore\Design\HighlightSchema::defaults();
        if (isset($design['highlights'])) {
            try {
                $cards=\AdultCore\Design\HighlightSchema::validate($design['highlights']);
            } catch (\RuntimeException) {
                // Invalid persisted data can never interpolate HTML or scripts.
            }
        }
        $secondary='<section class="site-highlights" aria-label="Site information">';
        foreach ($cards as $index=>$card) {
            $secondary.='<div><span class="highlight-number">'
                .str_pad((string)($index+1),2,'0',STR_PAD_LEFT).'</span><strong>'
                .self::escape($card['title']).'</strong><p>'
                .self::escape($card['body']).'</p></div>';
        }
        $secondary.='</section>';
        $globalMarkup=['header'=>'','footer'=>''];
        $liveRegion=$editorMarkup!==null&&in_array($design['live_editor_region']??null,['header','footer'],true)
            ?$design['live_editor_region']:null;
        if (!$adminPreview) {
            foreach (['header','footer'] as $region) {
                $globalLayout=$design['global_'.$region.'_layout']??null;
                $globalAssets=$design['global_'.$region.'_assets']??[];
                if (is_array($globalLayout)&&is_array($globalAssets)) {
                    $globalMarkup[$region]='<div class="global-visual-'.$region.'">'
                        .($liveRegion===$region
                            ?\AdultCore\Design\VisualLayoutRenderer::renderAdminEditor($globalLayout,$globalAssets)
                            :\AdultCore\Design\VisualLayoutRenderer::render($globalLayout,$globalAssets,null,$region)).'</div>';
                }
            }
        }
        try {
            $navigationSettings=\AdultCore\Design\VisualNavigation::settings(
                is_array($design['navigation_settings']??null)?$design['navigation_settings']:\AdultCore\Design\VisualNavigation::defaultSettings()
            );
        } catch (\RuntimeException) {
            $navigationSettings=\AdultCore\Design\VisualNavigation::defaultSettings();
        }
        $navigationClasses=' nav-desktop-'.$navigationSettings['desktop']['layout']
            .' nav-density-'.$navigationSettings['desktop']['density']
            .' nav-mobile-'.$navigationSettings['mobile']['layout']
            .' nav-mobile-actions-'.$navigationSettings['mobile']['actions']
            .' nav-position-'.$navigationSettings['position']
            .($navigationSettings['sticky']?' nav-sticky':'')
            .($navigationSettings['transparent']?' nav-transparent':'');
        $headerActions='';
        $memberAuthenticated=($design['member_authenticated']??false)===true;
        if ($memberAuthenticated) {
            if ($navigationSettings['member']['visible']) {
                $headerActions.='<a class="header-login" href="/members">'.self::escape($navigationSettings['member']['label']).'</a>';
            }
        } else {
            if ($navigationSettings['signin']['visible']) {
                $headerActions.='<a class="header-login" href="/members/login">'.self::escape($navigationSettings['signin']['label']).'</a>';
            }
            if ($navigationSettings['membership']['visible']) {
                $headerActions.='<a class="site-join" href="/join">'.self::escape($navigationSettings['membership']['label']).' <span aria-hidden="true">↗</span></a>';
            }
        }
        $structured=null;
        $layoutPageId=null;
        $liveEditorPrivate=($design['live_editor_private']??false)===true&&$editorMarkup!==null;
        if ($homepage && !$adminPreview && isset($design['visual_layout']) && is_array($design['visual_layout'])
            && ($design['visual_layout']['rows']??[])!==[]) {
            $ids=$liveEditorPrivate?($design['visual_private_assets']??[]):($design['visual_public_assets']??[]);
            if (!is_array($ids)) $ids=[];
            $structured=$liveEditorPrivate
                ?\AdultCore\Design\VisualLayoutRenderer::renderAdminEditor($design['visual_layout'],$ids)
                :\AdultCore\Design\VisualLayoutRenderer::render($design['visual_layout'],$ids);
        } elseif (!$homepage && !$adminPreview && isset($design['page_visual_layout'],$design['page_visual_id'])
            && is_array($design['page_visual_layout']) && is_int($design['page_visual_id']) && $design['page_visual_id']>0) {
            // The page identity still scopes private editor CSS and mutations
            // when its draft is empty. An empty draft must not replace the
            // actual installed page body with a blank structured canvas.
            $layoutPageId=$design['page_visual_id'];
            if (($design['page_visual_layout']['rows']??[])===[]) {
                $structured=null;
            } else {
                $ids=$liveEditorPrivate?($design['page_visual_private_assets']??[]):($design['page_visual_assets']??[]);
                if (!is_array($ids)) $ids=[];
                $structured=$liveEditorPrivate
                    ?\AdultCore\Design\VisualLayoutRenderer::renderAdminEditor($design['page_visual_layout'],$ids)
                    :\AdultCore\Design\VisualLayoutRenderer::render($design['page_visual_layout'],$ids,$layoutPageId);
            }
        }
        $editorStylesheet=$liveRegion!==null?'/admin/design/live.css?layout_region='.$liveRegion
            :($liveEditorPrivate?'/admin/design/live.css'.($layoutPageId===null?'':'?layout_page='.$layoutPageId):null);
        return self::head($title, 'public-site theme-' . $theme . ' image-' . $side . ' image-size-' . $size.$professional['classes'].$navigationClasses
            .($themeStudioCanvas?' theme-studio-canvas-page':'').($editorMarkup!==null?' live-page-editor-active':''), $siteName, $layoutPageId, $themeStylesheet,$professional['stylesheet'],$design['seo_metadata']??null,$editorStylesheet)
            . '<div class="site-frame"><header class="site-header'.($professional['composition']===null?'':' theme-public-header').'"><div class="site-container site-header-inner">'
            . self::brand(false, $siteName) . '<nav class="site-nav" aria-label="'.($navigationPreview?'Saved private navigation preview':'Main navigation').'"'.($navigationPreview?' inert data-live-navigation-preview':'').'>' . $nav . '</nav>'
            . '<div class="header-actions"'.($navigationPreview?' inert':'').'>'.$headerActions.'</div></div>'.$globalMarkup['header'].'</header>'
            . '<main id="main-content" tabindex="-1" class="site-main'.($editorMarkup!==null?' frontend-edit-main':'').'">'
            . $professional['scene']
            . ($adminPreview ? '<div class="site-container"><div class="panel" role="status">'
                . '<strong>' . self::escape($adminPreviewLabel) . '</strong> · This is not the live website.'
                . ' Preview changes remain unpublished. <a href="' . self::escape($adminPreviewReturn) . '">Return to administration</a></div></div>' : '')
            . ($professional['composition']!==null
                ? self::professionalThemePage($title,$body,$siteName,$professional['composition'],$structured,$secondary,$professional['section_art'],$membershipOptions,$teaserOptions,$specialized)
                : ($structured!==null
                ? '<h1 class="structured-page-title site-container">'.self::escape($title).'</h1>'.$structured.$membershipOptions.$teaserOptions
                : '<section class="site-hero site-container" aria-label="Welcome">' . $content . '</section>'
                    . ($homepage ? '<div class="site-container">' . $secondary . '</div>' : $membershipOptions.$teaserOptions)))
            . '</main><footer class="site-footer'.($professional['composition']===null?'':' theme-public-footer').'">'.$globalMarkup['footer'].'<div class="site-container footer-inner"><span>© ' . date('Y')
            . ' ' . self::escape($siteName) . '</span><nav class="site-safety-links" aria-label="Safety and legal">'
            . '<span>18+</span><a href="/p/privacy">Privacy</a><a href="/p/terms">Terms</a>'
            . '<a href="/p/support">Support</a><a href="/members/report">Report content</a></nav>'
            . '<span>Powered by Adult Core · Self-hosted Lite / Pro</span></div></footer></div>'
            .($editorMarkup??'')
            .($editorMarkup!==null?'<script defer src="/assets/live-page-editor.js"></script><script defer src="/assets/live-theme-editor.js"></script>':'')
            .($themeStudioCanvas?'<script defer src="/assets/theme-slot-canvas.js"></script>':'').'</body></html>';
    }

    public static function member(string $title,string $content,bool $localPlayer=false,bool $privateDownloads=false,bool $spacious=false,mixed $themeIdentity=null,bool $studioPreview=false):string
    {
        $theme=self::memberThemeIdentity($themeIdentity);
        $themeClasses=$theme===null?'':' member-theme theme-package-'.$theme['theme_id']
            .' theme-family-'.$theme['theme']['family'].' theme-responsive-'.$theme['theme']['responsive'];
        $themeMark=$theme===null?'':'<p class="member-theme-mark"><span>'.self::escape($theme['theme']['name'])
            .'</span> · Protected core access</p>';
        return self::head($title, 'member-site'.($spacious?' member-dashboard-page':'').$themeClasses.($studioPreview?' theme-studio-shell-preview':''))
            . '<div class="auth-frame"'.($studioPreview?' inert data-theme-studio-shell-preview':'').'><header class="auth-header">' . self::brand() . '<a href="/" class="auth-back">← Back to website</a></header>'
            . '<main id="main-content" tabindex="-1" class="auth-main'.($spacious?' member-dashboard-main':'').'"><div class="auth-panel'.($spacious?' member-dashboard-panel':'').'">'
            . ($studioPreview?'<p class="theme-studio-shell-banner" role="status">Private inert preview · no credentials or submissions</p>':'')
            . $themeMark.'<div class="auth-ornament" aria-hidden="true">✦</div><p class="eyebrow">MEMBER EXPERIENCE</p>'
            . '<h1>' . self::escape($title) . '</h1>' . $content
            . '</div><p class="auth-aside">A private space, handled with care.</p></main>'
            . '<footer class="auth-footer">Adult Core · Self-hosted membership</footer></div>'
            . ($localPlayer?'<script defer src="/members/hls-runtime.js" integrity="'.\AdultCore\Pro\HlsBrowserRuntime::integrity().'"></script>'
                .'<script defer src="/assets/private-hls-loader.js"></script>'
                .'<script defer src="/assets/private-hls-player.js"></script>'
                .'<script defer src="/assets/private-hls-member.js"></script>':'')
            . ($privateDownloads?'<script defer src="/assets/private-mp4-download.js"></script>'
                .'<script defer src="/assets/private-mp4-controls.js"></script>':'')
            . '</body></html>';
    }

    /**
     * Authenticated Design Studio projection of the existing shared-footer
     * draft. The renderer accepts structured layout data and a fixed private
     * asset route only; no caller markup, package CSS or package artwork is
     * accepted. The entire document is inert inside the sandboxed canvas.
     *
     * @param list<int> $assetIds
     */
    public static function themeStudioFooterPreview(
        string $siteName,
        string $themeId,
        array $footerLayout,
        array $assetIds,
        int $revision
    ):string {
        $identity=\AdultCore\Theme\ThemePublicComposition::credentialIdentity($themeId);
        $themeClasses='';
        if ($identity!==null) {
            $theme=$identity['theme'];
            $themeClasses=' professional-theme theme-package-'.$identity['theme_id']
                .' theme-family-'.$theme['family'].' theme-footer-'.$theme['footer']
                .' theme-responsive-'.$theme['responsive'];
        }
        $footer=\AdultCore\Design\VisualLayoutRenderer::renderAdminPreview($footerLayout,$assetIds);
        return self::head('Global footer preview','theme-studio-footer-preview theme-studio-shell-preview'.$themeClasses,$siteName)
            .'<div class="site-frame" inert data-theme-studio-shell-preview>'
            .'<main id="main-content" tabindex="-1" class="site-main"><section class="site-container panel theme-studio-footer-stage">'
            .'<p class="theme-studio-shell-banner" role="status">Private inert shared-footer draft preview · revision '.max(0,$revision).'</p>'
            .'<h1>Global footer</h1><p>The fixed safety links remain below every optional shared decorative layout.</p></section></main>'
            .'<footer class="site-footer theme-public-footer"><div class="global-visual-footer" data-global-footer-draft-preview>'.$footer.'</div>'
            .'<div class="site-container footer-inner"><span>© '.date('Y').' '.self::escape($siteName).'</span>'
            .'<nav class="site-safety-links" aria-label="Safety and legal"><span>18+</span><a href="/p/privacy">Privacy</a>'
            .'<a href="/p/terms">Terms</a><a href="/p/support">Support</a><a href="/members/report">Report content</a></nav>'
            .'<span>Powered by Adult Core · Self-hosted Lite / Pro</span></div></footer></div></body></html>';
    }

    /**
     * Task-oriented content for the authenticated member home. Entitlement,
     * billing and creator decisions remain the controller's responsibility;
     * this renderer only presents the already-authorized result. The two
     * history fragments must come from the server-owned summary renderers.
     */
    public static function memberAccountDashboard(
        string $email,
        string $status,
        bool $confirmed,
        bool $profileInstalled,
        ?string $displayName,
        string $membershipHistory,
        string $verifiedBillingHistory,
        bool $creatorAccess,
        string $csrf
    ): string {
        $profileSummary=$profileInstalled
            ? '<p>Private display name: <strong>'.self::escape(($displayName??'')!==''?$displayName:'Not set').'</strong>.</p>'
                .'<small>Visible only inside this installed website unless a separate feature explicitly says otherwise.</small>'
            : '<p>Private member profiles require local site setup.</p>'
                .'<small>Your account and content permissions are unchanged.</small>';
        $profileAction=$profileInstalled
            ? self::memberAction('/members/profile','Private profile','Choose the name shown in your private member area.','profile')
            : '';
        $creatorAction=$creatorAccess
            ? self::memberAction('/members/creator','Creator workspace','Manage your own private creator drafts.','creator')
            : '';

        return '<div class="member-account-dashboard" data-member-account-dashboard>'
            .'<header class="member-account-welcome"><p class="member-account-kicker">YOUR PRIVATE MEMBER HOME</p>'
            .'<p>Signed in as <strong>'.self::escape($email).'</strong>.</p></header>'
            .'<section class="member-account-overview" aria-labelledby="member-account-overview-heading">'
            .'<h2 id="member-account-overview-heading">Account at a glance</h2>'
            .'<div class="member-status-grid">'
            .'<article><span class="member-card-icon" aria-hidden="true">A</span><h3>Local account</h3>'
            .'<p>Account status: <strong>'.self::escape($status).'</strong>.</p>'
            .'<small>This is the local sign-in state, not age, payment or content approval.</small></article>'
            .'<article><span class="member-card-icon" aria-hidden="true">@</span><h3>Email</h3>'
            .'<p>Email address: <strong>'.($confirmed?'confirmed':'unconfirmed').'</strong>.</p>'
            .'<small>Email confirmation does not verify age or grant membership access.</small></article>'
            .'<article><span class="member-card-icon" aria-hidden="true">P</span><h3>Profile</h3>'
            .$profileSummary.'</article></div>'
            .'<aside class="member-access-note" aria-label="Important access information"><strong>Access checks stay separate</strong>'
            .'<p>Private content and paid access remain unavailable until independent age verification, content approval, and payment integrations have been completed.</p></aside>'
            .'</section>'
            .'<section class="member-account-actions" aria-labelledby="member-account-actions-heading">'
            .'<div class="member-section-heading"><h2 id="member-account-actions-heading">What would you like to do?</h2>'
            .'<p>Go straight to the private account area you need.</p></div>'
            .'<nav aria-label="Member account actions"><ul class="member-action-grid">'
            .self::memberAction('/members/library','Private library','Browse only content currently authorized for this account.','library')
            .self::memberAction('/members/saved','Favorites and collections','Organize content this account is still authorized to open.','saved')
            .self::memberAction('/members/history','Viewing history','Choose whether this account keeps recently viewed authorized content.','history')
            .self::memberAction('/members/notifications','Notifications','Choose private on-site new-content notices.','notifications')
            .$profileAction
            .self::memberAction('/members/email','Email settings','Confirm or replace the address used by this local account.','email')
            .self::memberAction('/members/password','Change password','Rotate your password and revoke older sessions.','password')
            .self::memberAction('/members/sessions','Sign out all devices','End every signed-in member session, including this one.','sessions')
            .$creatorAction
            .self::memberAction('/members/report','Report a safety concern','Send this website owner a content safety report.','report')
            .'</ul></nav></section>'
            .'<section class="member-account-history" aria-labelledby="member-account-history-heading">'
            .'<div class="member-section-heading"><h2 id="member-account-history-heading">Membership and billing</h2>'
            .'<p>Review read-only records linked to your account. A recorded state never replaces age, consent, moderation or entitlement checks.</p></div>'
            .'<div class="member-history-content">'.$membershipHistory.$verifiedBillingHistory.'</div></section>'
            .'<footer class="member-account-signout"><div><strong>Finished for now?</strong><p>Sign out only this browser, or use “Sign out all devices” above for account recovery.</p></div>'
            .'<form method="post" action="/members/logout"><input type="hidden" name="csrf" value="'.self::escape($csrf).'">'
            .'<button class="button-secondary">Sign out</button></form></footer></div>';
    }

    private static function memberAction(string $url,string $label,string $description,string $icon): string
    {
        return '<li><a class="member-action-card" data-member-action="'.self::escape($icon).'" href="'.self::escape($url).'">'
            .'<span class="member-action-icon" aria-hidden="true"></span><span><strong>'.self::escape($label).'</strong>'
            .'<small>'.self::escape($description).'</small></span><span class="member-action-arrow" aria-hidden="true">→</span></a></li>';
    }

    public static function guest(string $title, string $content): string
    {
        return self::head($title, 'admin-guest')
            . '<div class="auth-frame"><header class="auth-header">' . self::brand(true)
            . '<a href="/" class="auth-back">← View website</a></header>'
            . '<main id="main-content" tabindex="-1" class="auth-main admin-auth"><div class="auth-panel">'
            . '<div class="auth-ornament" aria-hidden="true">✦</div>' . $content
            . '</div><p class="auth-aside">Authorized administrators only · Protected access</p></main>'
            . '<footer class="auth-footer">Adult Core · Secure administration</footer></div></body></html>';
    }

    /**
     * This method is called only by authenticated admin routes. The caller remains
     * responsible for validating the session, role and CSRF before dispatch.
     */
    public static function admin(string $title, string $content, string $currentPath = '/admin', ?string $csrf = null, string $edition = 'unknown', string $role = 'admin'): string
    {
        $links = [
            ['group'=>'START HERE','url'=>'/admin','label'=>'Overview','icon'=>'overview','description'=>'Dashboard, local work counters, and guided setup.'],
            ['group'=>'START HERE','url'=>'/admin/setup','label'=>'Database setup','icon'=>'settings','description'=>'Review and apply additive local schemas after backup.'],
            ['group'=>'WEBSITE','url'=>'/admin/pages','label'=>'Pages','icon'=>'pages','description'=>'Draft, preview, and explicitly publish website pages.'],
            ['group'=>'WEBSITE','url'=>'/admin/public-teasers','label'=>'Public teasers','icon'=>'pages','description'=>'Draft and explicitly publish safe gallery, video, and update teaser snapshots.'],
            ['group'=>'WEBSITE','url'=>'/admin/public-catalogs','label'=>'Public catalogs','icon'=>'pages','description'=>'Draft and explicitly publish safe gallery and video catalog snapshots.'],
            ['group'=>'WEBSITE','url'=>'/admin/site','label'=>'Site identity','icon'=>'settings','description'=>'Change the installed website name.'],
            ['group'=>'WEBSITE','url'=>'/admin/design','label'=>'Design studio','icon'=>'puzzle','description'=>'Edit private visual drafts before publication.'],
            ['group'=>'MARKETING','url'=>'/admin/marketing/seo','label'=>'Search & social','icon'=>'pages','description'=>'Draft and explicitly publish per-page search and social metadata.'],
            ['group'=>'PEOPLE & ACCESS','url'=>'/admin/members','label'=>'Members','icon'=>'members','description'=>'Review local accounts without implying age or access approval.'],
            ['group'=>'PEOPLE & ACCESS','url'=>'/admin/creators','label'=>'Local creators','icon'=>'members','description'=>'Manage local creator access and private drafts.'],
            ['group'=>'PEOPLE & ACCESS','url'=>'/admin/tiers','label'=>'Membership tiers','icon'=>'members','description'=>'Stage tier labels without enabling sales or entitlement.'],
            ['group'=>'SAFETY','url'=>'/admin/moderation','label'=>'Moderation','icon'=>'shield','description'=>'Review local reports and retained safety decisions.'],
            ['group'=>'SAFETY','url'=>'/admin/content','label'=>'Content library','icon'=>'pages','description'=>'Search retained content and inspect media, safety, presentation, and processing state.'],
            ['group'=>'SAFETY','url'=>'/admin/creator-review','label'=>'Creator text review','icon'=>'shield','description'=>'Review submitted private creator text plans.'],
            ['group'=>'SAFETY','url'=>'/admin/staff','label'=>'Moderation team','icon'=>'members','description'=>'Manage restricted staff roles and audit history.'],
            ['group'=>'SAFETY','url'=>'/admin/security','label'=>'Account security','icon'=>'shield','description'=>'Manage your password, MFA, and recovery codes.'],
            ['group'=>'OPERATIONS','url'=>'/admin/health','label'=>'Site health','icon'=>'shield','description'=>'Read local capability and integration diagnostics.'],
            ['group'=>'OPERATIONS','url'=>'/admin/email','label'=>'Email delivery','icon'=>'settings','description'=>'Inspect private transport readiness and send a neutral test.'],
            ['group'=>'OPERATIONS','url'=>'/admin/license','label'=>'License','icon'=>'shield','description'=>'Inspect or revalidate the installed license.'],
            ['group'=>'OPERATIONS','url'=>'/admin/upgrade','label'=>'Edition upgrade','icon'=>'settings','description'=>'Review the guarded same-site Lite to Pro workflow.'],
            ['group'=>'OPERATIONS','url'=>'/admin/packages','label'=>'Add-ons & themes','icon'=>'puzzle','description'=>'Manage compatible publisher-signed packages.'],
        ];
        // Keep moderator navigation least-privilege; server-side route checks
        // remain authoritative for any manually entered admin URL.
        if ($role==='moderator') {
            $links=[
                ['group'=>'REVIEW','url'=>'/admin/moderation','label'=>'Moderation','icon'=>'shield','description'=>'Review only the safety work assigned to this role.'],
                ['group'=>'REVIEW','url'=>'/admin/content','label'=>'Content library','icon'=>'pages','description'=>'Search retained content through a read-only private operations view.'],
                ['group'=>'REVIEW','url'=>'/admin/creator-review','label'=>'Creator text review','icon'=>'shield','description'=>'Review submitted creator text within moderator authority.'],
                ['group'=>'ACCOUNT','url'=>'/admin/security','label'=>'Account security','icon'=>'shield','description'=>'Change your password and manage your own MFA.'],
            ];
        }
        $nav = '';
        $currentGroup=null;
        foreach ($links as $link) {
            if ($link['group']!==$currentGroup) {
                $currentGroup=$link['group'];
                $nav.='<div class="sidebar-group-label admin-nav-group">'.self::escape($currentGroup).'</div>';
            }
            $active = $currentPath === $link['url'] || (str_starts_with($currentPath, '/admin/page') && $link['url'] === '/admin/pages');
            $descriptionId='admin-nav-description-'.trim(str_replace('/','-',$link['url']),'-');
            $nav .= '<a class="admin-nav-link' . ($active ? ' is-current' : '') . '" href="' . $link['url'] . '"'
                . ($active ? ' aria-current="page"' : '') . ' aria-describedby="'.self::escape($descriptionId).'" title="'.self::escape($link['description']).'">'
                . self::icon($link['icon']) . '<span>' . self::escape($link['label']) . '</span>'
                . '<span class="admin-nav-help" aria-hidden="true">i</span>'
                . ($active ? '<span class="current-dot" aria-hidden="true"></span>' : '') . '</a>'
                .'<span class="sr-only" id="'.self::escape($descriptionId).'">'.self::escape($link['description']).'</span>';
        }
        // Present Pro-only modules on Lite without supplying live routes or unauthorized controls.
        $upgradeUrl = 'https://cajunwebpro.com'; // Placeholder until the verified upgrade URL exists.
        if ($role!=='moderator') {
        $nav .= '<div class="sidebar-group-label pro-feature-label">PRO FEATURES</div>';
        foreach (['Video streaming', 'Live broadcasts', 'Real-time chat', 'Video processing', 'External media storage', 'Purchased video downloads'] as $proFeature) {
            if ($proFeature==='Video processing' && $edition==='pro') {
                $active=$currentPath==='/admin/pro-video-worker';
                $nav .= '<a class="admin-nav-link'.($active?' is-current':'').'" href="/admin/pro-video-worker"'
                    .($active?' aria-current="page"':'').'>'.self::icon('settings').'<span>Video processing</span></a>';
                continue;
            }
            if ($proFeature==='External media storage' && $edition==='pro') {
                $active=$currentPath==='/admin/pro-media-storage';
                $nav .= '<a class="admin-nav-link'.($active?' is-current':'').'" href="/admin/pro-media-storage"'
                    .($active?' aria-current="page"':'').'>'.self::icon('puzzle').'<span>External media storage</span></a>';
                continue;
            }
            $nav .= '<div class="admin-nav-link pro-feature-locked" aria-disabled="true">'
                . self::icon('puzzle') . '<span>' . self::escape($proFeature) . '</span>'
                . '<small>' . ($edition === 'lite' ? 'Pro Version Only' : 'In development') . '</small></div>';
        }
        if ($edition === 'lite') {
            $nav .= '<a class="pro-upgrade-link" href="' . $upgradeUrl . '" target="_blank" rel="noopener noreferrer">'
                . 'Buy Pro license <span aria-hidden="true">↗</span></a>'
                . '<a class="pro-upgrade-link" href="/admin/upgrade">Activate Pro on this site <span aria-hidden="true">↗</span></a>';
        }
        }
        $logout = is_string($csrf) && preg_match('/^[a-f0-9]{64}$/D', $csrf) === 1
            ? '<form method="post" action="/admin/logout" class="logout-form"><input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
                . '<button type="submit" class="admin-logout">' . self::icon('logout') . '<span>Sign out</span></button></form>'
            : '';
        return self::head($title, 'admin-site')
            . '<div class="admin-app"><aside class="admin-sidebar" aria-label="Administrator navigation">'
            . '<div class="sidebar-brand">' . self::brand(true) . '</div>'
            . '<nav class="admin-nav" aria-label="Administrator sections">' . $nav . '</nav>'
            . '<div class="sidebar-bottom"><div class="sidebar-edition"><span class="status-light"></span><div><strong>Development preview</strong>'
            . '<small>' . self::escape($edition === 'pro' ? 'Pro edition' : ($edition === 'lite' ? 'Lite edition' : 'License recovery')) . '</small></div></div>' . $logout . '</div></aside>'
            . '<div class="admin-workspace"><header class="admin-topbar"><div class="admin-breadcrumb">Workspace <span>/</span> <strong>' . self::escape($title) . '</strong></div>'
            . '<div class="admin-toolbar"><span class="toolbar-status"><span class="status-light"></span> Secure workspace</span>'
            . '<a class="btn btn-topbar" href="/" target="_blank" rel="noopener noreferrer">View site ' . self::icon('external') . '</a></div></header>'
            . '<main id="main-content" tabindex="-1" class="admin-main">' . $content . '</main>'
            . '<footer class="admin-footer"><span>Adult Core <span class="footer-divider">/</span> Creator control center</span><span>Self-hosted · Development build</span></footer>'
            . '</div></div></body></html>';
    }

    private static function icon(string $key): string
    {
        $paths = [
            'overview' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'pages' => '<path d="M8 3h7l5 5v12a1 1 0 0 1-1 1H8a3 3 0 0 1-3-3V6a3 3 0 0 1 3-3Z"/><path d="M14 3v6h6M9 13h6M9 17h7"/>',
            'members' => '<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M17 5a3 3 0 0 1 0 6M17 14a5 5 0 0 1 4 5v1"/>',
            'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/>',
            'puzzle' => '<path d="M8 3h3a2 2 0 0 0 4 0h3v5a2 2 0 0 1 0 4v7h-5a2 2 0 0 1-4 0H5v-5a2 2 0 0 0 0-4V5a2 2 0 0 1 3-2Z"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2.1 2.1m9.8 9.8L19 19M5 19l2.1-2.1m9.8-9.8L19 5"/>',
            'logout' => '<path d="M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h5M14 7l5 5-5 5M19 12H9"/>',
            'external' => '<path d="M13 4h7v7M20 4l-9 9M20 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h5"/>',
        ];
        return '<svg class="ui-icon" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">'
            . ($paths[$key] ?? '') . '</svg>';
    }
}
