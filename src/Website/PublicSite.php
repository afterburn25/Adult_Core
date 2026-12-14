<?php

declare(strict_types=1);

namespace AdultCore\Website;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\UI\Layout;
use AdultCore\Design\DesignRepository;
use AdultCore\Design\DesignSchema;
use AdultCore\Design\VisualLayoutPublication;
use AdultCore\Design\VisualLayoutDrafts;
use AdultCore\Design\LivePageEditor;
use AdultCore\Design\PageVisualLayouts;
use AdultCore\Design\GlobalVisualLayouts;
use AdultCore\Design\VisualNavigation;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\Membership\PublicMembership;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Member\MemberAccounts;
use AdultCore\Member\MemberSession;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Licensing\LicenseManager;
use PDO;
use Throwable;

/** Public pages only. This controller deliberately NEVER exposes private media. */
final class PublicSite
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path, string $method): void
    {
        $this->handleRequest($path,$method,false);
    }

    /** @param array{id:int,email:string,role:string} $admin */
    public function handleEditor(string $path,string $method,array $admin):void
    {
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {
            http_response_code(403);echo 'Access denied.';return;
        }
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $this->handleRequest($path,$method,true,null,(int)$admin['id']);
    }

    /** Authorized non-home saved draft canvas; ordinary public routes remain published-only. */
    public function handleDraftEditor(int $id,string $method,array $admin):void
    {
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {http_response_code(403);return;}
        if ($method!=='GET') {header('Allow: GET');http_response_code(405);return;}
        if ($id<1||array_key_exists('layout_region',$_GET)||array_key_exists('navigation',$_GET)||array_key_exists('layout_page',$_GET)) {
            http_response_code(400);echo 'Invalid private page scope.';return;
        }
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $this->handleRequest('/',$method,true,$id,(int)$admin['id']);
    }

    private function handleRequest(string $path,string $method,bool $liveEditor,?int $privatePageId=null,?int $actorId=null):void
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD'); http_response_code(405); return;
        }
        if ($path !== '/' && preg_match('#^/p/([a-z0-9][a-z0-9-]{0,79})$#D', $path, $m) !== 1) {
            http_response_code(404); $this->show('Page not found', 'There is no published page at this address.', []); return;
        }
        $slug = $path === '/' ? 'home' : $m[1];
        $liveNavigation=$liveEditor&&array_key_exists('navigation',$_GET);
        if ($liveNavigation&&($_GET['navigation']!=='1'||$slug!=='home'||array_key_exists('layout_region',$_GET)||array_key_exists('layout_page',$_GET))) {
            http_response_code(400);echo 'Invalid live navigation scope.';return;
        }
        $liveSeo=$liveEditor&&array_key_exists('seo',$_GET);
        if ($liveSeo&&($_GET['seo']!=='1'||$liveNavigation||array_key_exists('layout_region',$_GET)||array_key_exists('layout_page',$_GET))) {
            http_response_code(400);echo 'Invalid live SEO scope.';return;
        }
        $liveRegion=null;
        if ($liveEditor&&array_key_exists('layout_region',$_GET)) {
            try {
                $liveRegion=GlobalVisualLayouts::region($_GET['layout_region']);
                if ($slug!=='home'||array_key_exists('layout_page',$_GET)) throw new \RuntimeException('Invalid live region scope.');
            } catch (Throwable) {http_response_code(400);echo 'Invalid live region scope.';return;}
        }
        try {
            $pdo = Connection::open($this->root);
            // A safe public holding page is shown until the additive site migration is applied.
            $migration = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $migration->execute([SiteSchema::VERSION]);
            if ((int) $migration->fetchColumn() === 0) {
                http_response_code(503);
                $this->show('Opening soon', 'The website is being configured. Please check back later.', []);
                return;
            }
            $repo = new PageRepository($pdo);
            if ($liveEditor&&$privatePageId!==null) {
                $page=$repo->byId($privatePageId);
                if ($page===null||$page['slug']==='home'||$page['status']!=='draft') {
                    http_response_code(404);echo 'Private non-home draft not found.';return;
                }
                $slug=(string)$page['slug'];
            } else {
                $page = $repo->published($slug);
            }
            $navigation=new VisualNavigation($pdo);
            $publishedNavigation=$navigation->published();
            if ($liveNavigation) {
                if (!VisualNavigation::installed($pdo)||!\AdultCore\Design\GlobalNavigationSchema::installed($pdo)) throw new \RuntimeException('Live navigation editing is not configured.');
                $publishedNavigation=$navigation->preview();
            }
            $menu = $publishedNavigation['items'] ?? $repo->publishedMenu();
            $navigationSettings=$publishedNavigation['settings']??VisualNavigation::defaultSettings();
            if ($page === null) {
                http_response_code($slug === 'home' ? 503 : 404);
                $this->show($slug === 'home' ? 'Opening soon' : 'Page not found',
                    $slug === 'home' ? 'The website is being prepared.' : 'This page has not been published.', $menu);
                return;
            }
            $siteName = (string) ($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key = 'site_name'")->fetchColumn() ?: 'Adult Core');
            // An administrator session is already active in editor mode. Never
            // attempt to initialize the independent member session namespace.
            $memberAuthenticated=$liveEditor?false:$this->memberAuthenticated($pdo);
            $design = ['navigation_settings'=>$navigationSettings,'member_authenticated'=>$memberAuthenticated];
            $liveLayoutState=null;$liveLayoutPublished=false;$liveEditorAssets=[];$liveEditorNextBefore=null;
            // Design schema is optional until /admin/setup has been applied. Never expose private images.
            $d = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $d->execute([DesignSchema::VERSION]);
            if ((int)$d->fetchColumn() > 0) {
                $designRepo = new DesignRepository($pdo);
                $design = $designRepo->current();
                if ($liveEditor) {
                    $assetPage=$designRepo->assetsPage();
                    $liveEditorAssets=$assetPage['assets'];$liveEditorNextBefore=$assetPage['next_before'];
                }
                $design['navigation_settings']=$navigationSettings;
                $design['member_authenticated']=$memberAuthenticated;
                if ($slug==='home') {
                    $publication=new VisualLayoutPublication($pdo);
                    $snapshot=$publication->snapshot();
                    if ($liveEditor&&$liveRegion===null&&VisualLayoutDrafts::installed($pdo)) {
                        $liveLayoutState=(new VisualLayoutDrafts($pdo))->load();
                        $liveLayoutPublished=$snapshot!==null;
                        $design['visual_layout']=$liveLayoutState['layout'];
                        $design['visual_private_assets']=[];
                        foreach (VisualLayoutPublication::imageIds($liveLayoutState['layout']) as $id) {
                            if ($designRepo->asset($id)!==null) $design['visual_private_assets'][]=$id;
                        }
                        $design['live_editor_private']=true;
                    } elseif ($snapshot!==null) {
                        $design['visual_layout']=$snapshot['layout'];
                        $design['visual_public_assets']=[];
                        foreach (VisualLayoutPublication::imageIds($snapshot['layout']) as $id) {
                            $record=$designRepo->asset($id);
                            if ($record!==null&&(int)$record['public_ok']===1) $design['visual_public_assets'][]=$id;
                        }
                    }
                }
                if ($slug!=='home') {
                    $pageId=(int)$page['id'];
                    $layouts=new PageVisualLayouts($pdo);
                    $snapshot=$layouts->snapshot($pageId);
                    if ($liveEditor&&$liveRegion===null&&PageVisualLayouts::installed($pdo)) {
                        $liveLayoutState=$layouts->load($pageId);
                        $liveLayoutPublished=$snapshot!==null;
                        $design['page_visual_layout']=$liveLayoutState['layout'];
                        $design['page_visual_id']=$pageId;
                        $design['page_visual_private_assets']=[];
                        foreach (VisualLayoutPublication::imageIds($liveLayoutState['layout']) as $id) {
                            if ($designRepo->asset($id)!==null) $design['page_visual_private_assets'][]=$id;
                        }
                        $design['live_editor_private']=true;
                    } elseif ($snapshot!==null) {
                        $design['page_visual_layout']=$snapshot['layout'];
                        $design['page_visual_id']=$pageId;
                        $design['page_visual_assets']=[];
                        foreach (VisualLayoutPublication::imageIds($snapshot['layout']) as $id) {
                            $record=$designRepo->asset($id);
                            if ($record!==null&&(int)$record['public_ok']===1) $design['page_visual_assets'][]=$id;
                        }
                    }
                }
                $global=new GlobalVisualLayouts($pdo);
                foreach (GlobalVisualLayouts::REGIONS as $region) {
                    $snapshot=$global->snapshot($region);
                    if ($liveRegion===$region) {
                        $liveLayoutState=$global->load($region);
                        $liveLayoutPublished=$snapshot!==null;
                        $design['live_editor_region']=$region;
                        $design['global_'.$region.'_layout']=$liveLayoutState['layout'];
                        $design['global_'.$region.'_assets']=[];
                        foreach (VisualLayoutPublication::imageIds($liveLayoutState['layout']) as $id) {
                            if ($designRepo->asset($id)!==null) $design['global_'.$region.'_assets'][]=$id;
                        }
                        continue;
                    }
                    if ($snapshot===null) continue;
                    $design['global_'.$region.'_layout']=$snapshot['layout'];
                    $design['global_'.$region.'_assets']=[];
                    foreach (VisualLayoutPublication::imageIds($snapshot['layout']) as $id) {
                        $record=$designRepo->asset($id);
                        if ($record!==null&&(int)$record['public_ok']===1) $design['global_'.$region.'_assets'][]=$id;
                    }
                }
                $assetId = (int)($design['hero_asset_id'] ?? 0);
                if ($slug === 'home' && $assetId > 0 && $designRepo->publicAsset($assetId) !== null) {
                    $design['public_asset_id'] = $assetId;
                }
            }
            // Professional themes are optional decoration. A missing, stale or
            // invalid package never turns a published plain-text page into an
            // outage; only freshly verified signed presentation data is used.
            $liveEditorThemeId=null;$liveEditorThemePage='home';$liveEditorThemeState=null;
            try {
                $presenter=new ThemePublicPresentation($this->root,$pdo);
                $presentation=$privatePageId!==null?null:($liveEditor&&$liveRegion===null&&!$liveNavigation?$presenter->resolveStudio($slug):$presenter->resolve($slug));
                if ($presentation !== null) {
                    if($liveEditor&&is_array($presentation['editor_state']??null)){
                        $liveEditorThemeState=$presentation['editor_state'];unset($presentation['editor_state']);
                    }
                    $design['theme_public_presentation'] = $presentation;
                    if($liveEditor&&$liveRegion===null&&is_string($presentation['theme_id']??null)){
                        $liveEditorThemeId=$presentation['theme_id'];
                        if(is_string($presentation['page_id']??null))$liveEditorThemePage=$presentation['page_id'];
                    }
                }
            } catch (Throwable) {
                // Preserve the generic public page when optional theme state is unavailable.
            }
            if ($slug==='membership') {
                // Page publication and tier-name publication are independent.
                // Missing, stale or malformed optional state stays a truthful
                // empty public component rather than exposing entitlement data.
                $design['public_membership_names']=[];
                try {
                    if (PublicMembershipSchema::installed($pdo)) {
                        $design['public_membership_names']=(new PublicMembership($pdo))->publishedNames();
                    }
                } catch (Throwable) {
                    $design['public_membership_names']=[];
                }
            }
            if(in_array($slug,PublicTeasers::SECTIONS,true)){
                // Teaser copy is a separate explicit snapshot. Never derive a
                // public title or preview from private moderation/media rows.
                $design['public_teasers']=[];
                try{
                    if(PublicTeaserSchema::installed($pdo)){
                        $design['public_teasers']=(new PublicTeasers($this->root,$pdo))->published($slug);
                    }
                }catch(Throwable){$design['public_teasers']=[];}
            }
            if(in_array($slug,PublicCatalogs::SECTIONS,true)){
                // m45 is a separate explicit publication authority. Query
                // parameters filter only the immutable public snapshot; they
                // never select or count private/member content.
                $design['public_catalog_active']=false;
                $design['public_catalog']=PublicCatalogs::presentation(null);
                try{
                    if(PublicCatalogSchema::installed($pdo)){
                        $design['public_catalog_active']=true;
                        $category='';if(array_key_exists('category',$_GET)){
                            if(!is_string($_GET['category']))throw new \RuntimeException('Invalid public catalog category.');
                            $category=$_GET['category'];
                        }
                        $search='';if(array_key_exists('q',$_GET)){
                            if(!is_string($_GET['q']))throw new \RuntimeException('Invalid public catalog search.');
                            $search=$_GET['q'];
                        }
                        $pageRaw=array_key_exists('page',$_GET)?$_GET['page']:'1';
                        if(!is_string($pageRaw)||preg_match('/^[1-9][0-9]{0,1}$/D',$pageRaw)!==1){
                            throw new \RuntimeException('Invalid public catalog page.');
                        }
                        $page=(int)$pageRaw;
                        $design['public_catalog']=(new PublicCatalogs($this->root,$pdo))->published($slug,$category,$search,$page);
                    }
                }catch(Throwable){$design['public_catalog']=PublicCatalogs::presentation(null);}
            }
            if($slug==='home'){
                // Home may summarize only the same immutable snapshots already
                // authorized for independently published owning pages. It never
                // reads private media, moderation, commerce or entitlement state.
                $design['public_home_sections']=[
                    'galleries'=>['active'=>false,'data'=>null],
                    'videos'=>['active'=>false,'data'=>null],
                    'about'=>['active'=>false,'data'=>null],
                    'updates'=>['active'=>false,'data'=>null],
                    'membership'=>['active'=>false,'data'=>null],
                ];
                foreach(PublicCatalogs::SECTIONS as $section){
                    if($repo->published($section)===null)continue;
                    try{
                        if(PublicCatalogSchema::installed($pdo)){
                            $design['public_home_sections'][$section]=['active'=>true,'data'=>(new PublicCatalogs($this->root,$pdo))
                                ->published($section,'','',1)];
                        }
                    }catch(Throwable){}
                }
                $aboutPage=$repo->published('about');
                if(is_array($aboutPage)){
                    $design['public_home_sections']['about']=['active'=>true,'data'=>[
                        'title'=>(string)($aboutPage['title']??''),
                        'body'=>(string)($aboutPage['body']??''),
                    ]];
                }
                if($repo->published('updates')!==null){
                    try{
                        if(PublicTeaserSchema::installed($pdo)){
                            $design['public_home_sections']['updates']=['active'=>true,
                                'data'=>(new PublicTeasers($this->root,$pdo))->published('updates')];
                        }
                    }catch(Throwable){}
                }
                if($repo->published('membership')!==null){
                    try{
                        if(PublicMembershipSchema::installed($pdo)){
                            $design['public_home_sections']['membership']=['active'=>true,
                                'data'=>(new PublicMembership($pdo))->publishedNames()];
                        }
                    }catch(Throwable){}
                }
            }
            // Search/social data is a separate explicitly published snapshot.
            // Canonical URLs derive only from the locally validated license
            // hostname and never from Host or forwarded request headers.
            try{
                $license=(new LicenseManager($this->root))->config();
                $domain=is_array($license)?($license['domain']??null):null;
                if(!is_string($domain))throw new \RuntimeException('Licensed hostname unavailable.');
                $snapshot=PageSeoSchema::installed($pdo)?(new PageSeo($pdo))->publishedForPage((int)$page['id']):null;
                $design['seo_metadata']=PageSeo::presentation($domain,$slug,(string)$page['title'],$snapshot,$liveEditor);
                header('X-Robots-Tag: '.$design['seo_metadata']['robots']);
            }catch(Throwable){
                // Optional/corrupt SEO state must not take a published page
                // offline, but it must fail closed against search indexing.
                try{
                    $license=(new LicenseManager($this->root))->config();$domain=is_array($license)?($license['domain']??null):null;
                    if(is_string($domain))$design['seo_metadata']=PageSeo::presentation($domain,$slug,(string)$page['title'],null,true);
                }catch(Throwable){}
                header('X-Robots-Tag: noindex, nofollow');
            }
            $editorMarkup=null;
            if ($liveEditor) {
                if ($liveLayoutState===null) throw new \RuntimeException('Live page layout editing is not configured.');
                $globalColors=\AdultCore\Design\GlobalColors::installed($pdo)
                    ?(new \AdultCore\Design\GlobalColors($pdo))->load():null;
                $globalStyles=\AdultCore\Design\GlobalTextStyles::installed($pdo)
                    ?(new \AdultCore\Design\GlobalTextStyles($pdo))->load():null;
                if ($liveNavigation) $design['live_navigation_preview']=true;
                $navigationMarkup=$liveNavigation?\AdultCore\Design\NavigationEditor::render($pdo,AdminSession::csrf(),true):null;
                $seoMarkup=null;
                if ($liveSeo&&$actorId!==null&&PageSeoSchema::installed($pdo)) {
                    $seoState=(new PageSeo($pdo))->state($actorId,(int)$page['id']);
                    $seoMarkup=\AdultCore\Http\PageSeoController::editorFields($seoState,AdminSession::csrf(),is_string($_GET['seo_result']??null)?$_GET['seo_result']:null,true);
                }
                $templates=\AdultCore\Design\VisualPageTemplates::installed($pdo)
                    ?(new \AdultCore\Design\VisualPageTemplates($pdo))->all():null;
                $sections=\AdultCore\Design\VisualSectionLibrary::installed($pdo)
                    ?(new \AdultCore\Design\VisualSectionLibrary($pdo))->all():null;
                // An optional history inventory must not prevent ordinary draft editing.
                // No earlier revision can exist before revision 2.
                $history=null;$historyUnavailable=false;
                try {
                    $historyInstalled=$liveRegion!==null
                        ?\AdultCore\Design\GlobalVisualLayoutHistory::installed($pdo)
                        :\AdultCore\Design\VisualLayoutHistory::installed($pdo);
                    if ($historyInstalled) {
                        $history=$liveLayoutState['revision']<2?[]:($liveRegion!==null
                            ?(new \AdultCore\Design\GlobalVisualLayoutHistory($pdo))->all($liveRegion)
                            :(new \AdultCore\Design\VisualLayoutHistory($pdo))->all($slug==='home'?null:(int)$page['id']));
                    }
                } catch (Throwable) {
                    // Do not expose SQL details or construct a restore form without inventory.
                    $historyUnavailable=true;
                }
                $pageDetails=null;
                if ($liveRegion===null&&!$liveNavigation&&!$liveSeo
                    &&PageRevisionSchema::installed($pdo)&&PageNavigationSchema::installed($pdo)&&PageHistorySchema::installed($pdo)) {
                    $pageDetails=$repo->byId((int)$page['id']);
                }
                $editorMarkup=LivePageEditor::render(
                    $liveLayoutState,$slug==='home'?null:(int)$page['id'],(string)$page['title'],
                    $privatePageId!==null?'draft':'published',AdminSession::csrf(),$liveLayoutPublished,
                    ['pages'=>$repo->all(),'current_slug'=>$slug,'page_details'=>$pageDetails,'theme_id'=>$liveEditorThemeId,
                        'theme_page'=>$liveEditorThemePage,'theme_editor'=>$liveEditorThemeState,
                        'assets'=>$liveEditorAssets,'assets_next_before'=>$liveEditorNextBefore,
                        'global_regions_available'=>GlobalVisualLayouts::installed($pdo),'layout_region'=>$liveRegion,
                        'global_colors'=>$globalColors,'global_styles'=>$globalStyles,
                        'live_navigation'=>$liveNavigation,'navigation_markup'=>$navigationMarkup,
                        'private_page_editor'=>$privatePageId!==null,'seo_markup'=>$seoMarkup,
                        'seo_available'=>PageSeoSchema::installed($pdo),'seo_scope'=>$liveSeo,
                        'seo_page_id'=>(int)$page['id'],'saved_templates'=>$templates,'saved_sections'=>$sections,'layout_history'=>$history,'layout_history_unavailable'=>$historyUnavailable],
                );
                header('X-Robots-Tag: noindex, nofollow');
            }
            $this->show((string) $page['title'], (string) $page['body'], $menu, $siteName, $slug === 'home', $design, $slug,$editorMarkup);
        } catch (Throwable) {
            http_response_code(503);
            $this->show('Temporarily unavailable', 'The site is currently undergoing maintenance.', []);
        }
    }

    /** @param list<array<string,mixed>> $menu */
    private function show(string $title, string $body, array $menu, string $siteName = 'Adult Core',
                          bool $homepage = false, array $design = [], ?string $currentSlug = null,
                          ?string $editorMarkup=null): void
    {
        echo Layout::site($title, $body, $menu, $siteName, $homepage, $design, false, $currentSlug,$editorMarkup);
    }

    /**
     * Revalidate only an already-present member cookie. Anonymous public requests
     * remain session-free, and theme/menu data never selects the authenticated route.
     */
    private function memberAuthenticated(PDO $pdo):bool
    {
        if (!is_string($_COOKIE['adultcore_member']??null)||$_COOKIE['adultcore_member']==='') return false;
        try {
            $https=in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1'],true);
            MemberSession::start($this->root,$https);
            $id=MemberSession::id();
            $valid=$id!==null&&(new MemberAccounts($pdo))->byId($id)!==null
                &&MemberSession::generation()===(new PasswordRecovery($pdo))->generation($id);
            if (!$valid&&$id!==null) MemberSession::revoke();
            session_write_close();
            return $valid;
        } catch (Throwable) {
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            return false;
        }
    }
}
