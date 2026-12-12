<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignRepository;
use AdultCore\Design\DesignSchema;
use AdultCore\Design\HighlightSchema;
use AdultCore\Design\CutoutPlacement;
use AdultCore\Design\ThemeCatalog;
use AdultCore\Design\ThemeStarterLayouts;
use AdultCore\Design\BrandStylePresets;
use AdultCore\Design\VisualLayoutDrafts;
use AdultCore\Design\VisualLayoutPublication;
use AdultCore\Design\VisualLayoutRenderer;
use AdultCore\Design\PageVisualLayouts;
use AdultCore\Design\VisualSectionLibrary;
use AdultCore\Design\VisualLayoutHistory;
use AdultCore\Design\GlobalVisualLayouts;
use AdultCore\Design\GlobalVisualLayoutHistory;
use AdultCore\Design\VisualNavigation;
use AdultCore\Design\GlobalNavigationSchema;
use AdultCore\Design\VisualPageTemplates;
use AdultCore\Design\GlobalTextStyles;
use AdultCore\Design\GlobalColors;
use AdultCore\Design\SiteDesignBundle;
use AdultCore\UI\Layout;
use AdultCore\Website\PageRepository;
use AdultCore\Website\PageRevisionSchema;
use AdultCore\Website\PageNavigationSchema;
use AdultCore\Website\PageHistorySchema;
use PDO;
use RuntimeException;
use Throwable;

/** Visual homepage editor; can never bypass the admin gate or publish protected media. */
final class DesignController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $path, string $method, array $admin): void
    {
        if (!RolePolicy::allows($admin['role'], 'site.settings.manage')) {
            $this->render(403, 'Access denied', '<p>Not authorized.</p>'); return;
        }
        if ($path==='/admin/design/live.css') {
            if ($method!=='GET') {header('Allow: GET');http_response_code(405);return;}
            try {
                $pdo=Connection::open($this->root);
                if (array_key_exists('layout_region',$_GET)&&array_key_exists('layout_page',$_GET)) {
                    throw new RuntimeException('Ambiguous live layout scope.');
                }
                $draft=array_key_exists('layout_region',$_GET)
                    ?(new GlobalVisualLayouts($pdo))->load(GlobalVisualLayouts::region($_GET['layout_region']))
                    :(array_key_exists('layout_page',$_GET)
                        ?(new PageVisualLayouts($pdo))->load(self::layoutPageId($_GET['layout_page']))
                        :(new VisualLayoutDrafts($pdo))->load());
                header('Content-Type: text/css; charset=UTF-8');
                header('Cache-Control: private, no-store, max-age=0');
                header('X-Content-Type-Options: nosniff');
                echo VisualLayoutRenderer::colorsCss($draft['layout']);
                if (GlobalTextStyles::installed($pdo)) echo "\n".GlobalTextStyles::css((new GlobalTextStyles($pdo))->load()['styles']);
                if (GlobalColors::installed($pdo)) echo "\n".GlobalColors::css((new GlobalColors($pdo))->load()['styles']);
            } catch (Throwable) {http_response_code(404);}
            return;
        }
        if ($path==='/admin/design/assets') {
            if ($method!=='GET') {header('Allow: GET');http_response_code(405);return;}
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            $before=null;
            if (array_key_exists('before',$_GET)) {
                $raw=$_GET['before'];
                $before=is_string($raw)&&preg_match('/^[1-9][0-9]{0,18}$/D',$raw)===1
                    ?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                if (!is_int($before)) {http_response_code(400);echo '{"error":"Invalid image cursor."}';return;}
            }
            try {
                $pdo=Connection::open($this->root);
                echo json_encode((new DesignRepository($pdo))->assetsPage($before),JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                http_response_code(503);echo '{"error":"Image library unavailable."}';
            }
            return;
        }
        $imageRoute = preg_match('#^/admin/design/asset/([1-9][0-9]{0,18})$#D', $path, $matches) === 1;
        if ($imageRoute) {
            if (!in_array($method, ['GET','HEAD'], true)) { header('Allow: GET, HEAD'); http_response_code(405); return; }
            try {
                $pdo = Connection::open($this->root);
                $asset = (new DesignRepository($pdo))->asset((int)$matches[1]);
                if ($asset === null) { http_response_code(404); return; }
                (new DesignImages($this->root, $pdo))->serve($asset);
            } catch (Throwable) { http_response_code(503); }
            return;
        }
        if (!in_array($path, ['/admin/design','/admin/design/upload'], true)) { http_response_code(404); return; }
        if (($path === '/admin/design/upload' && $method !== 'POST')
            || ($path === '/admin/design' && !in_array($method,['GET','POST'],true))) {
            header('Allow: ' . ($path === '/admin/design' ? 'GET, POST' : 'POST'));
            http_response_code(405); return;
        }
        if ($method === 'POST' && !AdminSession::csrfValid($_POST['csrf'] ?? null)) {
            $this->render(403,'Security token expired','<p>Reload the studio and try again.</p>'); return;
        }
        try {
            $pdo = Connection::open($this->root);
            $m = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $m->execute([DesignSchema::VERSION]);
            if ((int)$m->fetchColumn() === 0) {
                $this->render(503, 'Setup required', '<p>Apply the additive design schema from <a href="/admin/setup">Site setup</a> before editing.</p>'); return;
            }
            if (!CutoutPlacement::installed($pdo)) {
                $this->render(503, 'Setup required', '<p>Back up the database, then apply the additive cutout-placement migration from <a href="/admin/setup">Site setup</a> before editing.</p>'); return;
            }
            if (!PageRevisionSchema::installed($pdo)
                || !PageNavigationSchema::installed($pdo)) {
                $this->render(503,'Page editor setup required',
                    '<p>Back up the database, then apply the additive page editor migrations in <a href="/admin/setup">Site setup</a> before editing.</p>');
                return;
            }
            if (!HighlightSchema::installed($pdo)) {
                $this->render(503,'Homepage card setup required',
                    '<p>Back up the database, then apply the additive homepage cards migration in <a href="/admin/setup">Site setup</a> before editing.</p>');
                return;
            }
            if (!PageHistorySchema::installed($pdo)) {
                $this->render(503,'Page history setup required',
                    '<p>Back up the database, then apply the additive private page history migration in <a href="/admin/setup">Site setup</a> before editing.</p>');
                return;
            }
            $repo = new DesignRepository($pdo);
            $frontend=($_GET['frontend']??null)==='1';
            $frontendQuery=$frontend?'frontend=1&':'';
            $live=($_GET['live']??null)==='1';
            if ($method === 'POST') {
                if ($path === '/admin/design/upload') {
                    $public = ($_POST['public_use_confirm'] ?? null) === '1';
                    if (!$public && ($_POST['public_use_confirm'] ?? null) !== null) {
                        throw new RuntimeException('Invalid public-use confirmation.');
                    }
                    $assetId=(new DesignImages($this->root, $pdo))->upload($_FILES['design_image'] ?? [], $public);
                    if (($_GET['live']??null)==='1') {
                        $asset=$repo->asset($assetId);
                        if ($asset===null) throw new RuntimeException('Uploaded image could not be retrieved.');
                        header('Content-Type: application/json; charset=UTF-8');
                        header('Cache-Control: private, no-store, max-age=0');
                        header('X-Content-Type-Options: nosniff');
                        http_response_code(201);
                        echo json_encode(['asset'=>[
                            'id'=>(int)$asset['id'],'mime'=>(string)$asset['mime'],
                            'byte_size'=>(int)$asset['byte_size'],'public_ok'=>(int)$asset['public_ok']===1,
                        ]],JSON_THROW_ON_ERROR);
                        return;
                    }
                    header('Location: /admin/design?result=uploaded',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['template_save','template_apply','template_delete','template_export','template_import','template_rename','template_duplicate'],true)) {
                    $pageId=array_key_exists('layout_page',$_POST)?self::layoutPageId($_POST['layout_page']):null;
                    $region=array_key_exists('layout_region',$_POST)?GlobalVisualLayouts::region($_POST['layout_region']):null;
                    if ($region!==null&&$pageId!==null) throw new RuntimeException('Ambiguous template scope.');
                    $scope=$region!==null?'layout_region='.$region.'&':($pageId===null?'':'layout_page='.$pageId.'&');
                    $templates=new VisualPageTemplates($pdo);
                    $action=$_POST['design_action'];
                    if (in_array($action,['template_save','template_apply'],true)) {
                        $revision=$_POST['layout_revision']??null;
                        $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]):false;
                        if (!is_int($revision)) throw new RuntimeException('Invalid template revision.');
                        if ($action==='template_save') {
                            $name=$_POST['template_name']??null;
                            if (!is_string($name)) throw new RuntimeException('Invalid template name.');
                            $templates->saveFromDraft($pageId,$region,$revision,$name);
                        } else {
                            if (($_POST['confirm_template']??null)!=='1') throw new RuntimeException('Confirm replacing the saved draft.');
                            $templates->apply(self::layoutPageId($_POST['template_id']??null),$pageId,$region,$revision);
                        }
                    } elseif ($action==='template_import') {
                        $name=$_POST['template_name']??null;
                        $json=$_POST['template_json']??null;
                        if (!is_string($name)||!is_string($json)) throw new RuntimeException('Invalid portable template.');
                        $templates->import($name,$json);
                    } elseif (in_array($action,['template_rename','template_duplicate'],true)) {
                        $name=$_POST['template_name']??null;
                        if (!is_string($name)) throw new RuntimeException('Invalid template name.');
                        $id=self::layoutPageId($_POST['template_id']??null);
                        if ($action==='template_rename') {
                            $expected=$_POST['template_expected_name']??null;
                            if (!is_string($expected)) throw new RuntimeException('Invalid original template name.');
                            $templates->rename($id,$expected,$name);
                        } else {
                            $templates->duplicate($id,$name);
                        }
                    } elseif ($action==='template_delete') {
                        if (($_POST['confirm_template']??null)!=='1') throw new RuntimeException('Confirm deleting the template.');
                        $templates->delete(self::layoutPageId($_POST['template_id']??null));
                    } else {
                        $id=self::layoutPageId($_POST['template_id']??null);
                        $layout=VisualPageTemplates::portable($templates->get($id)['layout']);
                        $json=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                        header('Content-Type: application/json; charset=UTF-8');
                        header('Content-Disposition: attachment; filename="layout-template-'.$id.'.json"');
                        header('Cache-Control: no-store');
                        header('X-Content-Type-Options: nosniff');
                        echo $json; return;
                    }
                    header('Location: /admin/design?'.$frontendQuery.$scope.'result=template-updated#visual-layout',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['site_bundle_export','site_bundle_import'],true)) {
                    $bundle=new SiteDesignBundle($pdo);
                    if ($_POST['design_action']==='site_bundle_export') {
                        $json=SiteDesignBundle::encode($bundle->exportPublished());
                        header('Content-Type: application/json; charset=UTF-8');
                        header('Content-Disposition: attachment; filename="site-design-bundle.json"');
                        header('Cache-Control: private, no-store');
                        header('X-Content-Type-Options: nosniff');
                        echo $json;return;
                    }
                    if (($_POST['confirm_bundle']??null)!=='1') throw new RuntimeException('Confirm importing private templates and replacing style drafts.');
                    $json=$_POST['bundle_json']??null;
                    $colorRevision=$_POST['colors_revision']??null;
                    $textRevision=$_POST['styles_revision']??null;
                    $colorRevision=is_string($colorRevision)?filter_var($colorRevision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    $textRevision=is_string($textRevision)?filter_var($textRevision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_string($json)||!is_int($colorRevision)||!is_int($textRevision)) throw new RuntimeException('Invalid bundle import form.');
                    $bundle->import($json,$colorRevision,$textRevision);
                    header('Location: /admin/design?site_bundle=1&result=bundle-imported',true,303);return;
                }
                if (($_POST['design_action']??null)==='brand_style_apply') {
                    if (($_POST['confirm_brand_style']??null)!=='1') throw new RuntimeException('Confirm replacing both private style drafts.');
                    $preset=$_POST['brand_style_id']??null;
                    $colorRevision=$_POST['colors_revision']??null;
                    $textRevision=$_POST['styles_revision']??null;
                    $colorRevision=is_string($colorRevision)?filter_var($colorRevision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    $textRevision=is_string($textRevision)?filter_var($textRevision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_string($preset)||!is_int($colorRevision)||!is_int($textRevision)) throw new RuntimeException('Invalid brand style form.');
                    (new BrandStylePresets($pdo))->apply($preset,$colorRevision,$textRevision);
                    header('Location: /admin/design?brand_styles=1&result=brand-style-applied',true,303);return;
                }
                if (in_array(($_POST['design_action']??null),['global_colors_save','global_colors_publish'],true)) {
                    $palette=new GlobalColors($pdo);
                    $revision=$_POST['colors_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid palette revision.');
                    if ($_POST['design_action']==='global_colors_save') {
                        $values=$_POST['colors']??null;
                        if (!is_array($values)) throw new RuntimeException('Invalid palette form.');
                        $palette->save($values,$revision);
                    } else {
                        if (($_POST['confirm_colors']??null)!=='1') throw new RuntimeException('Confirm site-wide palette publication.');
                        $palette->publish($revision);
                    }
                    if ($live) {header('Location: /?edit=1&result=colors-updated',true,303);return;}
                    header('Location: /admin/design?global_colors=1&result=colors-updated',true,303);return;
                }
                if (in_array(($_POST['design_action']??null),['global_styles_save','global_styles_publish'],true)) {
                    $styles=new GlobalTextStyles($pdo);
                    $revision=$_POST['styles_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid style revision.');
                    if ($_POST['design_action']==='global_styles_save') {
                        $values=$_POST['styles']??null;
                        if (!is_array($values)) throw new RuntimeException('Invalid global style form.');
                        foreach ($values as &$value) {
                            if (!is_array($value)||!is_string($value['line_height']??null)) throw new RuntimeException('Invalid line height.');
                            $value['line_height']=filter_var($value['line_height'],FILTER_VALIDATE_INT);
                        }
                        unset($value);
                        $styles->save($values,$revision);
                    } else {
                        if (($_POST['confirm_styles']??null)!=='1') throw new RuntimeException('Confirm site-wide style publication.');
                        $styles->publish($revision);
                    }
                    if ($live) {header('Location: /?edit=1&result=styles-updated',true,303);return;}
                    header('Location: /admin/design?global_styles=1&result=styles-updated',true,303);return;
                }
                if (in_array(($_POST['design_action']??null),['navigation_save','navigation_publish','navigation_reset','navigation_restore'],true)) {
                    $revision=$_POST['navigation_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid navigation revision.');
                    $navigation=new VisualNavigation($pdo);
                    if ($_POST['design_action']==='navigation_save') {
                        $json=$_POST['navigation_json']??null;
                        if (!is_string($json)) throw new RuntimeException('Invalid navigation draft.');
                        $navigation->save($json,$revision,self::navigationSettingsFromPost($_POST['navigation_settings']??null));
                    } elseif ($_POST['design_action']==='navigation_restore') {
                        $source=$_POST['source_revision']??null;
                        $source=is_string($source)?filter_var($source,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                        if (!is_int($source)) throw new RuntimeException('Choose an earlier navigation revision.');
                        $navigation->restore($revision,$source);
                    } else {
                        if (($_POST['confirm_navigation']??null)!=='1') throw new RuntimeException('Confirm navigation publication first.');
                        if ($_POST['design_action']==='navigation_publish') $navigation->publish($revision);
                        else $navigation->reset($revision);
                    }
                    header('Location: /admin/design?navigation=1&result=navigation-updated',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['global_layout_draft','global_layout_publish','global_layout_unpublish'],true)) {
                    $region=GlobalVisualLayouts::region($_POST['layout_region']??null);
                    if (array_key_exists('layout_page',$_POST)) throw new RuntimeException('Ambiguous global layout scope.');
                    $revision=$_POST['layout_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid global layout revision.');
                    $global=new GlobalVisualLayouts($pdo);
                    if ($_POST['design_action']==='global_layout_draft') {
                        $json=$_POST['layout_json']??null;
                        if (!is_string($json)) throw new RuntimeException('Invalid global layout draft.');
                        $global->save($region,$json,$revision);
                        if (($_POST['layout_autosave']??null)==='1') {self::autosaveResponse($revision+1); return;}
                        $result='layout-saved';
                    } else {
                        if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm the global layout action first.');
                        if ($_POST['design_action']==='global_layout_publish') {
                            $global->publish($region,$revision);$result='layout-published';
                        } else {
                            $global->unpublish($region,$revision);$result='layout-unpublished';
                        }
                    }
                    if ($live) {header('Location: /?edit=1&layout_region='.$region.'&result='.$result,true,303);return;}
                    header('Location: /admin/design?'.$frontendQuery.'layout_region='.$region.'&result='.$result.'#visual-layout',true,303); return;
                }
                if (($_POST['design_action']??null)==='layout_restore') {
                    if (($_POST['confirm_restore']??null)!=='1') throw new RuntimeException('Confirm restoring this layout draft.');
                    $pageId=array_key_exists('layout_page',$_POST)?self::layoutPageId($_POST['layout_page']):null;
                    $region=array_key_exists('layout_region',$_POST)?GlobalVisualLayouts::region($_POST['layout_region']):null;
                    if ($region!==null&&$pageId!==null) throw new RuntimeException('Ambiguous layout scope.');
                    $scope=$region!==null?'layout_region='.$region.'&':($pageId===null?'':'layout_page='.$pageId.'&');
                    $revision=$_POST['layout_revision']??null;
                    $source=$_POST['source_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    $source=is_string($source)?filter_var($source,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)||!is_int($source)) throw new RuntimeException('Invalid layout revision.');
                    if ($region!==null) (new GlobalVisualLayoutHistory($pdo))->restore($region,$revision,$source);
                    else (new VisualLayoutHistory($pdo))->restore($pageId,$revision,$source);
                    header('Location: /admin/design?'.$frontendQuery.$scope.'result=layout-restored#visual-layout',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['section_save','section_delete','section_rename','section_duplicate'],true)) {
                    $pageId=array_key_exists('layout_page',$_POST)?self::layoutPageId($_POST['layout_page']):null;
                    $region=array_key_exists('layout_region',$_POST)?GlobalVisualLayouts::region($_POST['layout_region']):null;
                    if ($region!==null&&$pageId!==null) throw new RuntimeException('Ambiguous layout scope.');
                    $scope=$region!==null?'layout_region='.$region.'&':($pageId===null?'':'layout_page='.$pageId.'&');
                    if ($pageId!==null) (new PageVisualLayouts($pdo))->page($pageId);
                    $library=new VisualSectionLibrary($pdo);
                    if ($_POST['design_action']==='section_save') {
                        $revision=$_POST['layout_revision']??null;
                        $row=$_POST['section_row']??null;
                        $name=$_POST['section_name']??null;
                        $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                        $row=is_string($row)?filter_var($row,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>29]]):false;
                        if (!is_int($revision)||!is_int($row)||!is_string($name)) throw new RuntimeException('Invalid section selection.');
                        $library->saveFromDraft($pageId,$revision,$row,$name,$region);
                    } elseif (in_array($_POST['design_action'],['section_rename','section_duplicate'],true)) {
                        $name=$_POST['section_name']??null;
                        if (!is_string($name)) throw new RuntimeException('Invalid section name.');
                        $id=self::layoutPageId($_POST['section_id']??null);
                        if ($_POST['design_action']==='section_rename') {
                            $expected=$_POST['section_expected_name']??null;
                            if (!is_string($expected)) throw new RuntimeException('Invalid original section name.');
                            $library->rename($id,$expected,$name);
                        } else {
                            $library->duplicate($id,$name);
                        }
                    } else {
                        if (($_POST['confirm_delete']??null)!=='1') throw new RuntimeException('Confirm section removal first.');
                        $library->delete(self::layoutPageId($_POST['section_id']??null));
                    }
                    header('Location: /admin/design?'.$frontendQuery.$scope.'result=section-updated#visual-layout',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['page_layout_publish','page_layout_unpublish'],true)) {
                    if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm the saved layout action first.');
                    $pageId=self::layoutPageId($_POST['layout_page']??null);
                    $revision=$_POST['layout_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid layout revision.');
                    $layouts=new PageVisualLayouts($pdo);
                    if ($_POST['design_action']==='page_layout_publish') {
                        $layouts->publish($pageId,$revision);
                        $result='layout-published';
                    } else {
                        $layouts->unpublish($pageId,$revision);
                        $result='layout-unpublished';
                    }
                    if ($live) {header('Location: '.$this->liveEditorLocation($pdo,$pageId,$result),true,303);return;}
                    header('Location: /admin/design?'.$frontendQuery.'layout_page='.$pageId.'&result='.$result.'#visual-layout',true,303); return;
                }
                if (($_POST['design_action']??null)==='page_layout_draft') {
                    $pageId=self::layoutPageId($_POST['layout_page']??null);
                    $revision=$_POST['layout_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]):false;
                    $json=$_POST['layout_json']??null;
                    if (!is_int($revision)||!is_string($json)) throw new RuntimeException('Invalid page layout draft submission.');
                    (new PageVisualLayouts($pdo))->save($pageId,$json,$revision);
                    if (($_POST['layout_autosave']??null)==='1') {self::autosaveResponse($revision+1); return;}
                    if ($live) {header('Location: '.$this->liveEditorLocation($pdo,$pageId,'layout-saved'),true,303);return;}
                    header('Location: /admin/design?'.$frontendQuery.'layout_page='.$pageId.'&result=layout-saved#visual-layout',true,303); return;
                }
                if (($_POST['design_action'] ?? null)==='layout_draft') {
                    if (!VisualLayoutDrafts::installed($pdo)) throw new RuntimeException('Apply the visual layout migration in Site setup.');
                    $json=$_POST['layout_json']??null;
                    $revision=$_POST['layout_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_string($json)||!is_int($revision)) throw new RuntimeException('Invalid layout draft submission.');
                    (new VisualLayoutDrafts($pdo))->save($json,$revision);
                    if (($_POST['layout_autosave']??null)==='1') {self::autosaveResponse($revision+1); return;}
                    if ($live) {header('Location: '.$this->liveEditorLocation($pdo,null,'layout-saved'),true,303);return;}
                    header('Location: /admin/design?'.$frontendQuery.'result=layout-saved#visual-layout',true,303); return;
                }
                if (in_array(($_POST['design_action']??null),['layout_publish','layout_unpublish'],true)) {
                    if (!VisualLayoutPublication::installed($pdo)) throw new RuntimeException('Apply the layout publication migration in Site setup.');
                    if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm the saved layout action first.');
                    $revision=$_POST['layout_revision']??null;
                    $revision=is_string($revision)?filter_var($revision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                    if (!is_int($revision)) throw new RuntimeException('Invalid layout revision.');
                    $publication=new VisualLayoutPublication($pdo);
                    if ($_POST['design_action']==='layout_publish') {
                        $publication->publish($revision);
                        if ($live) {header('Location: '.$this->liveEditorLocation($pdo,null,'layout-published'),true,303);return;}
                        header('Location: /admin/design?'.$frontendQuery.'result=layout-published#visual-layout',true,303); return;
                    }
                    $publication->unpublish($revision);
                    if ($live) {header('Location: '.$this->liveEditorLocation($pdo,null,'layout-unpublished'),true,303);return;}
                    header('Location: /admin/design?'.$frontendQuery.'result=layout-unpublished#visual-layout',true,303); return;
                }
                $this->save($pdo,$repo);
                header('Location: /admin/design?result=saved',true,303); return;
            }
            if (($_GET['site_bundle']??null)==='1') {
                $this->render(200,'Portable site design bundle',$this->siteBundleEditor($pdo));return;
            }
            if (($_GET['brand_styles']??null)==='1') {
                $this->render(200,'Brand style recipes',$this->brandStylesEditor($pdo));return;
            }
            if (($_GET['global_colors']??null)==='1') {
                $this->render(200,'Global color palette',$this->globalColorsEditor($pdo));return;
            }
            if (($_GET['global_styles']??null)==='1') {
                $this->render(200,'Global text styles',$this->globalStylesEditor($pdo));return;
            }
            if ($frontend) {
                if (array_key_exists('layout_region',$_GET)||array_key_exists('navigation',$_GET)) {
                    throw new RuntimeException('Front-end editing supports individual pages only.');
                }
                $pageId=array_key_exists('layout_page',$_GET)?self::layoutPageId($_GET['layout_page']):null;
                header('Location: '.$this->liveEditorLocation($pdo,$pageId,null),true,302);return;
            }
            if (($_GET['navigation']??null)==='1') {
                $this->render(200,'Visual navigation',$this->navigationEditor($pdo));
                return;
            }
            if (array_key_exists('layout_region',$_GET)) {
                $region=GlobalVisualLayouts::region($_GET['layout_region']);
                $this->render(200,ucfirst($region).' visual builder',$this->layoutEditor($pdo,$repo,null,$region));
                return;
            }
            if (array_key_exists('layout_page',$_GET)) {
                $pageId=self::layoutPageId($_GET['layout_page']);
                $this->render(200,'Visual page builder',$this->layoutEditor($pdo,$repo,$pageId));
                return;
            }
            $this->studio($pdo,$repo);
        } catch (Throwable $e) {
            if ($path==='/admin/design/upload'&&($_GET['live']??null)==='1') {
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: private, no-store, max-age=0');
                header('X-Content-Type-Options: nosniff');
                http_response_code(422);
                echo '{"error":"Image upload unsuccessful. Check the format, size and metadata, or reload the editor."}';
                return;
            }
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The design studio is temporarily unavailable.';
            $this->render(422, 'Design action unsuccessful', '<p role="alert">' . self::e($message) . '</p>');
        }
    }

    private function save(PDO $pdo, DesignRepository $repo): void
    {
        $theme = $_POST['theme'] ?? null;
        $accent = $_POST['accent'] ?? null;
        $side = $_POST['image_side'] ?? null;
        $size = $_POST['image_size'] ?? null;
        $title = $_POST['title'] ?? null;
        $body = $_POST['body'] ?? null;
        $choice = $_POST['hero_asset'] ?? null;
        $placement = CutoutPlacement::validate($_POST['cutout_x'] ?? null, $_POST['cutout_y'] ?? null, $_POST['cutout_width'] ?? null);
        if (!is_string($theme) || !is_string($accent) || !is_string($side) || !is_string($size)
            || !is_string($title) || !is_string($body) || !is_string($choice)) {
            throw new RuntimeException('Invalid design settings.');
        }
        ThemeCatalog::validate($theme,$accent,$side,$size);
        $hasCards=false;
        $fields=0;
        $cards=[];
        for ($i=1;$i<=3;$i++) {
            $cardTitle=$_POST['highlight_'.$i.'_title']??null;
            $cardBody=$_POST['highlight_'.$i.'_body']??null;
            if ($cardTitle!==null) ++$fields;
            if ($cardBody!==null) ++$fields;
            $cards[]=['title'=>$cardTitle,'body'=>$cardBody];
        }
        if ($fields!==0 && $fields!==6) {
            throw new RuntimeException('Incomplete homepage cards. Reload the editor and try again.');
        }
        $highlights=$fields===6?HighlightSchema::validate($cards):null;
        $assetId = null;
        if ($choice !== 'none') {
            if (preg_match('/^[1-9][0-9]{0,17}$/D', $choice) !== 1) throw new RuntimeException('Invalid image selection.');
            $assetId = (int)$choice;
        }
        $pageRepo = new PageRepository($pdo);
        $rawRevision=$_POST['page_revision']??null;
        $expectedRevision=is_string($rawRevision)
            ? filter_var($rawRevision,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])
            : false;
        if (!is_int($expectedRevision)) {
            throw new RuntimeException('Homepage changed; reload Design Studio before saving.');
        }
        $home = $pdo->query("SELECT id, status FROM ac_pages WHERE slug='home' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($home)) throw new RuntimeException('Create the homepage first in Pages.');
        PageRepository::validate('home',$title,$body,(string)$home['status']);
        $pdo->beginTransaction();
        try {
            $repo->save($theme,$accent,$side,$size,$assetId,$placement,$highlights);
            $pageRepo->save((int)$home['id'],'home',trim($title),$body,(string)$home['status'],$expectedRevision);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof RuntimeException
                && $e->getMessage()==='Page changed; reload before saving.') {
                throw new RuntimeException('Homepage changed; reload Design Studio before saving.');
            }
            throw $e;
        }
    }

    private function studio(PDO $pdo, DesignRepository $repo): void
    {
        $current = $repo->current();
        $home = $pdo->query("SELECT id,title,body,status,revision FROM ac_pages WHERE slug='home' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $title = is_array($home) ? (string)$home['title'] : 'Your members-only space';
        $body = is_array($home) ? (string)$home['body'] : 'An intimate, beautifully designed membership experience.';
        $selected = $current['hero_asset_id'] ?? null;
        $placement = CutoutPlacement::validate(
            (string)$current['cutout_x'], (string)$current['cutout_y'], (string)$current['cutout_width']
        );
        $notice = match ($_GET['result'] ?? '') {
            'saved' => '<p role="status">Your design and homepage text were saved. Publishing status is unchanged.</p>',
            'uploaded' => '<p role="status">Image uploaded privately. Choose it below and save the design to use it.</p>',
            default => '',
        };
        $csrf = self::e(AdminSession::csrf(), (new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition'] ?? 'unknown');
        $html = '<p class="intro">Choose a layout, change its colors, click the headline or paragraph to edit directly, and layer your own transparent cutout image over the theme background. Installed professional themes use the separate <a href="/admin/design/theme-slots">Theme image slots</a> workspace.</p>' . $notice;
        $html .= '<div class="design-studio"><section class="panel studio-controls"><h2>Theme & palette</h2><p class="muted">Four original themes—one selection each. Switching themes keeps their distinct layout and background styling; the model cutout is optional.</p>'
            . '<form id="design-form" method="post" action="/admin/design" class="install-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="page_revision" value="'.(int)($home['revision']??0).'">'
            . '<fieldset class="theme-picker"><legend>Choose a layout</legend>';
        foreach (ThemeCatalog::THEMES as $id=>$item) {
            $selectedTheme = $current['theme_key'] === $id;
            $html .= '<label class="theme-choice"><input type="radio" name="theme" value="' . self::e($id) . '" data-accent="' . self::e($item['accent']) . '"' . ($selectedTheme ? ' checked' : '') . '>'
                . '<span class="theme-choice-body"><span class="theme-choice-swatches">';
            foreach ($item['swatches'] as $swatch) {
                // Inline style is deliberately avoided under the site's strict CSP.
                $html .= '<i class="swatch swatch-' . self::e($id) . '-' . array_search($swatch,$item['swatches'],true) . '"></i>';
            }
            $html .= '</span><strong>' . self::e($item['name']) . '</strong><small>' . self::e($item['description']) . '</small></span></label>';
        }
        $html .= '</fieldset><label for="design-accent">Accent color</label>'
            . '<input type="color" id="design-accent" name="accent" value="' . self::e((string)$current['accent_color']) . '">'
            . '<label for="image-side">Cutout position</label><select id="image-side" name="image_side">';
        foreach (['right'=>'Right side','left'=>'Left side'] as $v=>$caption) {
            $html .= '<option value="' . $v . '"' . ($current['image_side']===$v?' selected':'') . '>' . $caption . '</option>';
        }
        $html .= '</select><label for="image-size">Initial size preset</label><select id="image-size" name="image_size">';
        foreach (['small'=>'Small','medium'=>'Medium','large'=>'Large'] as $v=>$caption) {
            $html .= '<option value="' . $v . '"' . ($current['image_size']===$v?' selected':'') . '>' . $caption . '</option>';
        }
        $html .= '</select><fieldset class="cutout-placement-controls"><legend>Drag & resize your cutout</legend>'
            . '<p class="muted">Drag the image or its Move handle over the background. Pull the corner handle to resize it live, or use these keyboard-friendly sliders.</p>';
        foreach ([
            ['cutout_x','Horizontal position',0,100,'X'],
            ['cutout_y','Vertical position',0,100,'Y'],
            ['cutout_width','Image width',20,100,'Size'],
        ] as [$field,$label,$min,$max,$short]) {
            $value = $placement[$field];
            $html .= '<label class="placement-slider-label" for="' . $field . '"><span>' . $label . '</span><output id="out-' . $field . '" for="' . $field . '">' . $value . '%</output></label>'
                . '<input class="placement-range" id="' . $field . '" name="' . $field . '" type="range" min="' . $min . '" max="' . $max . '" step="1" value="' . $value . '">';
        }
        $html .= '<button id="cutout-reset" type="button" class="button-secondary">Center and reset size</button></fieldset>'
            . '<fieldset class="asset-picker"><legend>Hero image</legend>'
            . '<label class="asset-choice"><input type="radio" name="hero_asset" value="none"' . ($selected === null?' checked':'') . '> No cutout — keep theme background</label>';
        foreach ($repo->assets() as $asset) {
            $id=(int)$asset['id'];
            $html .= '<label class="asset-choice"><input type="radio" name="hero_asset" value="' . $id . '"' . ($id===$selected?' checked':'') . '>'
                . '<img loading="lazy" src="/admin/design/asset/' . $id . '" alt="Uploaded image ' . $id . '">'
                . '<span>Image #' . $id . '<small>' . ((int)$asset['public_ok'] === 1 ? 'Public-safe asset' : 'Private preview only') . '</small></span></label>';
        }
        $html .= '</fieldset><label for="studio-title">Homepage headline</label><input id="studio-title" name="title" required maxlength="190" value="' . self::e($title) . '">'
            . '<label for="studio-body">Homepage text</label><textarea id="studio-body" name="body" maxlength="30000" rows="5">' . self::e($body) . '</textarea>'
            . '<fieldset class="home-info-card-editor"><legend>Homepage information cards</legend>'
            . '<p class="muted">Customize the three public information tiles under the homepage banner. Plain text only; no HTML, performer evidence or protected media.</p>';
        foreach (($current['highlights']??HighlightSchema::defaults()) as $index=>$card) {
            $number=$index+1;
            $html.='<label for="highlight-title-'.$number.'">Card '.$number.' heading</label>'
                .'<input id="highlight-title-'.$number.'" name="highlight_'.$number.'_title" maxlength="80" required value="'
                .self::e((string)$card['title']).'">'
                .'<label for="highlight-body-'.$number.'">Card '.$number.' description</label>'
                .'<textarea id="highlight-body-'.$number.'" name="highlight_'.$number.'_body" maxlength="240" rows="2" required>'
                .self::e((string)$card['body']).'</textarea>';
        }
        $html .= '</fieldset><button class="install-button" type="submit">Save design changes</button></form>'
            . '<hr id="design-image-upload"><h2>Upload photos & cutouts</h2><p class="muted">Transparent PNG and WebP work best. JPG is also supported. Maximum 5 MB / 4096 px. Images with EXIF, GPS, text notes or unsupported metadata are rejected; export a metadata-free image first. No automatic background removal yet.</p>'
            . '<form method="post" action="/admin/design/upload" enctype="multipart/form-data" class="install-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<label for="design-upload">Picture</label><input id="design-upload" name="design_image" type="file" accept="image/png,image/webp,image/jpeg" required>'
            . '<label class="design-confirm"><input type="checkbox" name="public_use_confirm" value="1"> I confirm this is non-explicit, rights-cleared imagery suitable for the public website. Otherwise keep it private for preview.</label>'
            . '<button class="button-secondary" type="submit">Upload picture</button></form>'
            . '</section><section class="studio-preview-col"><div class="studio-preview-header"><div><p class="eyebrow">LIVE VISUAL EDITOR</p><h2>Click the words to edit</h2></div><a href="/" target="_blank" rel="noopener noreferrer" class="button-secondary">Open published site ↗</a></div>';
        $assetHtml = $selected !== null
            ? '<div class="cutout-positioner" id="studio-cutout">'
                . '<img class="design-portrait" alt="Selected decorative image preview" src="/admin/design/asset/' . (int)$selected . '">'
                . '<button class="cutout-move-handle" type="button" aria-label="Drag cutout to move">Move ✥</button>'
                . '<button class="cutout-resize-handle" type="button" aria-label="Drag cutout corner to resize">↘</button></div>'
            : '<span class="studio-preview-placeholder" role="status">+ Add your cutout photo<small>Theme background stays in place</small></span>';
        $html .= '<div class="studio-canvas theme-' . self::e((string)$current['theme_key']) . ' image-' . self::e((string)$current['image_side']) . ' image-size-' . self::e((string)$current['image_size']) . '" id="studio-canvas">'
            . '<div class="studio-canvas-copy"><p class="hero-kicker">PRIVATE · PERSONAL · YOURS</p>'
            . '<h2 id="visual-title" contenteditable="plaintext-only" role="textbox" aria-label="Edit homepage headline" aria-multiline="false" spellcheck="true">' . self::e($title) . '</h2>'
            . '<p id="visual-body" contenteditable="plaintext-only" role="textbox" aria-label="Edit homepage paragraph" aria-multiline="true" spellcheck="true">' . nl2br(self::e($body),false) . '</p>'
            . '<span class="btn btn-primary">Explore membership ↗</span></div>'
            . '<div class="studio-canvas-visual" id="studio-canvas-visual">' . $assetHtml . '</div></div>'
            . '<section class="site-highlights studio-info-preview" id="studio-info-cards" aria-label="Preview homepage information cards">';
        foreach (($current['highlights']??HighlightSchema::defaults()) as $index=>$card) {
            $number=$index+1;
            $html.='<div><span class="highlight-number">0'.$number.'</span>'
                .'<strong id="preview-highlight-title-'.$number.'">'.self::e((string)$card['title']).'</strong>'
                .'<p id="preview-highlight-body-'.$number.'">'.self::e((string)$card['body']).'</p></div>';
        }
        $html .= '</section>'
            . '<p class="studio-drag-hint" role="status" aria-live="polite" id="studio-drag-status">Select a cutout, then drag to move or pull its corner to resize. Changes are live until you save.</p>'
            . '<button class="button-secondary studio-change-image" id="studio-change-image" type="button">Change preview picture ↗</button>'
            . '<p class="muted">This preview is visible to administrators only. A private image will not appear on your published website until it has been marked suitable for public decorative use and selected in a saved design. Homepage draft/published status remains controlled in Pages.</p>'
            . '</section></div><script defer src="/assets/design-editor.js"></script>';
        $html=$this->layoutEditor($pdo,$repo).$html;
        $this->render(200,'Visual Design Studio',$html);
    }

    private static function autosaveResponse(int $revision): void
    {
        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode(['saved'=>true,'revision'=>$revision],JSON_THROW_ON_ERROR);
    }

    private static function layoutPageId(mixed $value): int
    {
        $id=is_string($value)?filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
        if (!is_int($id)) throw new RuntimeException('Invalid page selection.');
        return $id;
    }

    private function liveEditorLocation(PDO $pdo,?int $pageId,?string $result):string
    {
        $path='/';
        if ($pageId!==null) {
            $page=(new PageVisualLayouts($pdo))->page($pageId);
            $slug=(string)($page['slug']??'');
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1) {
                throw new RuntimeException('Invalid live editor page route.');
            }
            $path='/p/'.rawurlencode($slug);
        }
        $query='edit=1';
        if ($result!==null) {
            if (!in_array($result,['layout-saved','layout-published','layout-unpublished'],true)) {
                throw new RuntimeException('Invalid live editor result.');
            }
            $query.='&result='.rawurlencode($result);
        }
        return $path.'?'.$query;
    }

    private function siteBundleEditor(PDO $pdo): string
    {
        if (!VisualPageTemplates::installed($pdo)||!GlobalColors::installed($pdo)||!GlobalTextStyles::installed($pdo)
            ||!PageVisualLayouts::publicationInstalled($pdo)||!GlobalVisualLayouts::installed($pdo)) {
            return '<p>Back up and complete visual design migrations in <a href="/admin/setup">Site setup</a>.</p>';
        }
        $csrf=self::e(AdminSession::csrf());
        $colors=(new GlobalColors($pdo))->load();
        $styles=(new GlobalTextStyles($pdo))->load();
        $start='<form method="post" action="/admin/design" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">';
        $html='<section class="panel"><h2>Portable site design bundle</h2><p><a href="/admin/design#visual-layout">Return to visual editor</a></p>'
            .'<p>Export up to 30 published visual layouts, shared header/footer and published colors and text styles. Local image references are removed. No private media, accounts, payment data or unpublished layouts are exported.</p>';
        if (($_GET['result']??null)==='bundle-imported') $html.='<p role="status">Bundle imported to private templates and style drafts. Live website unchanged.</p>';
        return $html.$start.'<input type="hidden" name="design_action" value="site_bundle_export"><button type="submit">Export published site design</button></form>'
             .str_replace('<form ','<form data-site-bundle-import ',$start).'<input type="hidden" name="design_action" value="site_bundle_import">'
            .'<input type="hidden" name="colors_revision" value="'.$colors['revision'].'"><input type="hidden" name="styles_revision" value="'.$styles['revision'].'">'
            .'<p>Import creates private templates and replaces the saved global style drafts. It does not create CMS pages or publish any content. Review imported text and links before applying.</p>'
            .'<div data-bundle-picker hidden><label>Load exported JSON file<input type="file" accept=".json,application/json" data-bundle-file></label><p role="status" data-bundle-status></p></div>'
            .'<label>Bundle JSON (maximum 1 MB)<textarea name="bundle_json" rows="12" maxlength="1048576" required></textarea></label>'
            .'<label><input type="checkbox" name="confirm_bundle" value="1" required> Import templates and replace private style drafts.</label>'
            .'<button type="submit">Import private site design</button></form></section><script defer src="/assets/visual-layout-editor.js"></script>';
    }

    private function brandStylesEditor(PDO $pdo): string
    {
        if (!GlobalColors::installed($pdo)||!GlobalTextStyles::installed($pdo)) {
            return '<p>Back up and apply the global color and text style migrations in <a href="/admin/setup">Site setup</a>.</p>';
        }
        $colors=(new GlobalColors($pdo))->load();
        $styles=(new GlobalTextStyles($pdo))->load();
        $csrf=self::e(AdminSession::csrf());
        $html='<section class="panel brand-style-studio"><div class="brand-style-heading"><div><span class="eyebrow">Coordinated brand system</span><h2>Professional style recipes</h2></div>'
            .'<p>Start with a coordinated palette and typography system, then customize either private draft before publishing. Recipes never switch the active theme, alter layouts, or change the live website.</p></div>'
            .'<p><a href="/admin/design#visual-layout">Return to visual editor</a> · <a href="/admin/design?global_colors=1">Customize colors</a> · <a href="/admin/design?global_styles=1">Customize typography</a></p>'
            .'<p>Color draft revision '.$colors['revision'].' · Typography draft revision '.$styles['revision'].'. Published snapshots remain independent.</p>';
        if (($_GET['result']??null)==='brand-style-applied') {
            $html.='<p role="status">Recipe copied to both private style drafts. Review and customize them before separate publication.</p>';
        }
        $html.='<div class="brand-style-grid">';
        foreach (BrandStylePresets::all() as $id=>$preset) {
            $theme=ThemeCatalog::THEMES[$id];
            $paletteDescription=[];
            foreach ($preset['colors'] as $role=>$color) $paletteDescription[]=ucfirst($role).' '.$color;
            $html.='<article class="brand-style-card brand-style-'.self::e($id).'">'
                .'<div class="brand-style-preview" aria-label="'.self::e($preset['name']).' style preview">'
                .'<span class="brand-style-caption">Private collection</span><strong>Distinctly yours.</strong>'
                .'<p>A considered space for work, stories and membership.</p><span class="brand-style-action">Explore the edition</span></div>'
                .'<div class="brand-style-details"><span class="eyebrow">Pairs with '.self::e($theme['name']).'</span><h3>'.self::e($preset['name']).'</h3>'
                .'<p>'.self::e($preset['description']).'</p><small>Best for: '.self::e($preset['best_for']).'</small>'
                .'<div class="brand-style-swatches" aria-label="Palette">';
            foreach (array_keys($preset['colors']) as $role) {
                $html.='<i class="brand-style-swatch brand-style-swatch-'.self::e($role).'" aria-hidden="true"></i>';
            }
            $html.='<span class="sr-only">'.self::e(implode(', ',$paletteDescription)).'</span></div></div><form method="post" action="/admin/design" class="brand-style-apply">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="design_action" value="brand_style_apply">'
                .'<input type="hidden" name="brand_style_id" value="'.self::e($id).'">'
                .'<input type="hidden" name="colors_revision" value="'.$colors['revision'].'"><input type="hidden" name="styles_revision" value="'.$styles['revision'].'">'
                .'<label><input type="checkbox" name="confirm_brand_style" value="1" required> Replace both private style drafts.</label>'
                .'<button type="submit" class="button-secondary">Use '.self::e($preset['name']).'</button></form></article>';
        }
        return $html.'</div><p class="muted">Only visual-builder rows and text explicitly linked to global color or text roles use these settings. Existing local widget styles remain unchanged.</p></section>';
    }

    private function globalColorsEditor(PDO $pdo): string
    {
        if (!GlobalColors::installed($pdo)) return '<p>Back up and apply the global color migration in <a href="/admin/setup">Site setup</a>.</p>';
        $record=(new GlobalColors($pdo))->load();
        $csrf=self::e(AdminSession::csrf());
        $start='<form method="post" action="/admin/design" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="colors_revision" value="'.$record['revision'].'">';
        $html='<section class="panel"><h2>Site-wide linked colors</h2><p>Only explicitly linked text and row backgrounds use these colors. Check contrast before publishing.</p><p><a href="/admin/design#visual-layout">Return to visual editor</a> · <a href="/admin/design?brand_styles=1">Brand style recipes</a></p>';
        if (($_GET['result']??null)==='colors-updated') $html.='<p role="status">Global palette action completed.</p>';
        $html.='<p>Draft revision '.$record['revision'].' · Published '.($record['published_revision']===null?'built-in defaults':('revision '.$record['published_revision'])).'</p>';
        $html.=$start.'<input type="hidden" name="design_action" value="global_colors_save">';
        foreach ($record['styles'] as $key=>$color) {
            $html.='<label>'.ucfirst($key).' <input type="color" name="colors['.$key.']" value="'.self::e($color).'" required></label>';
        }
        return $html.'<button type="submit">Save private palette</button></form>'.$start
            .'<input type="hidden" name="design_action" value="global_colors_publish"><label><input type="checkbox" name="confirm_colors" value="1" required> Apply the saved palette to all linked published widgets and rows.</label>'
            .'<button type="submit">Publish global colors</button></form></section>';
    }

    private function globalStylesEditor(PDO $pdo): string
    {
        if (!GlobalTextStyles::installed($pdo)) return '<p>Back up and apply the global text style migration in <a href="/admin/setup">Site setup</a>.</p>';
        $record=(new GlobalTextStyles($pdo))->load();
        $csrf=self::e(AdminSession::csrf());
        $start='<form method="post" action="/admin/design" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="styles_revision" value="'.$record['revision'].'">';
        $html='<section class="panel"><h2>Site-wide linked typography</h2><p>Only text widgets explicitly linked to Body, Heading or Caption use these settings. Draft style changes stay private until published.</p><p><a href="/admin/design#visual-layout">Return to visual editor</a> · <a href="/admin/design?brand_styles=1">Brand style recipes</a></p>';
        if (($_GET['result']??null)==='styles-updated') $html.='<p role="status">Global style action completed.</p>';
        $html.='<p>Draft revision '.$record['revision'].' · Published '.($record['published_revision']===null?'built-in defaults':('revision '.$record['published_revision'])).'</p>';
        $html.=$start.'<input type="hidden" name="design_action" value="global_styles_save">';
        foreach ($record['styles'] as $key=>$style) {
            $html.='<fieldset><legend>'.ucfirst($key).'</legend>';
            foreach (['font'=>['inherit','sans','serif','mono'],'weight'=>['normal','medium','bold']] as $field=>$options) {
                $html.='<label>'.ucfirst($field).' <select name="styles['.$key.']['.$field.']">';
                foreach ($options as $option) $html.='<option value="'.$option.'"'.($style[$field]===$option?' selected':'').'>'.ucfirst($option).'</option>';
                $html.='</select></label>';
            }
            $html.='<label>Color (inherit or #RRGGBB) <input name="styles['.$key.'][color]" value="'.self::e($style['color']).'" maxlength="7" required></label>'
                .'<label>Line height × 0.1 <input type="number" min="10" max="22" name="styles['.$key.'][line_height]" value="'.$style['line_height'].'" required></label></fieldset>';
        }
        $html.='<button type="submit">Save private global styles</button></form>'.$start
            .'<input type="hidden" name="design_action" value="global_styles_publish"><label><input type="checkbox" name="confirm_styles" value="1" required> Apply this saved revision to linked text on all published layouts.</label>'
            .'<button type="submit">Publish global styles</button></form></section>';
        return $html;
    }

    private function navigationEditor(PDO $pdo): string
    {
        if (!VisualNavigation::installed($pdo)) return '<p>Apply the navigation migration in <a href="/admin/setup">Site setup</a>.</p>';
        if (!GlobalNavigationSchema::installed($pdo)) return '<section class="panel"><h2>Global Navigation Builder</h2>'
            .'<p>Back up the database and apply the additive global navigation builder migration in <a href="/admin/setup">Site setup</a>.</p></section>';
        $nav=new VisualNavigation($pdo);
        $draft=$nav->load();
        $preview=$nav->preview();
        $settings=$draft['settings'];
        $csrf=self::e(AdminSession::csrf());
        $html='<section class="panel"><p class="eyebrow">DESIGN STUDIO</p><h2>Global Navigation Builder</h2><p>Add, remove, rename and reorder internal pages, or add a validated public HTTPS link. '
            .'Guest and member destinations remain fixed server routes; this workspace can change only their labels and visibility. Saving does not change the live menu.</p>'
            .'<p><a href="/admin/design">Return to Design Studio</a></p>'
            .'<p>'.($draft['published_revision']===null?'Default page menu active.':'Custom menu revision '.$draft['published_revision'].' active.').'</p>'
            .'<form method="post" action="/admin/design" data-visual-navigation>'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="design_action" value="navigation_save">'
            .'<input type="hidden" name="navigation_revision" value="'.$draft['revision'].'">'
            .'<input type="hidden" name="navigation_json" value="'.self::e(json_encode($draft['items'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)).'">'
            .'<label>Choose a page <select data-nav-page><option value="">Select page</option>';
        foreach ($nav->candidates() as $page) {
            $id=(int)$page['id'];
            if ($id>9007199254740991) continue;
            $html.='<option value="'.$id.'">'.self::e((string)$page['title']).'</option>';
        }
        $html.='</select></label><button type="button" class="button-secondary" data-nav-add>Add internal link</button>'
            .'<fieldset class="navigation-settings-group"><legend>Validated external link</legend><p class="form-help">Public HTTPS only. Credentials, fragments, IP addresses, localhost and nonstandard ports are refused.</p>'
            .'<div class="navigation-settings-grid"><label class="navigation-setting-control" for="nav-external-label"><span>Link label</span><input id="nav-external-label" data-nav-external-label maxlength="80"></label>'
            .'<label class="navigation-setting-control" for="nav-external-url"><span>HTTPS URL</span><input id="nav-external-url" data-nav-external-url type="url" maxlength="500" placeholder="https://example.com/path"></label></div>'
            .'<button type="button" class="button-secondary" data-nav-add-external>Add external link</button></fieldset>'
            .self::navigationSettingsFields($settings)
            .'<div data-nav-items></div><p role="status" data-nav-status></p>'
            .'<section class="navigation-builder-preview" data-nav-preview aria-label="Private navigation preview"><h3>Private responsive preview</h3>'
            .self::navigationPreviewHtml($preview).'</section>'
            .'<button type="submit" class="install-button" data-nav-save disabled>Save private menu</button></form>'
            .'<script defer src="/assets/visual-navigation.js"></script></section>';
        $html.='<section class="panel"><h2>Navigation publication</h2><p>Publishes the last saved menu. Hidden or unpublished pages and their dropdown children are omitted automatically.</p>'
            .'<form class="navigation-publication-form" method="post" action="/admin/design"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="design_action" value="navigation_publish"><input type="hidden" name="navigation_revision" value="'.$draft['revision'].'">'
            .'<label class="navigation-publication-confirm"><input type="checkbox" name="confirm_navigation" value="1" required><span>Publish the saved menu across public pages (an empty menu shows Home only).</span></label>'
            .'<button type="submit" class="install-button">Publish saved menu</button></form>';
        if ($draft['published_revision']!==null) {
            $html.='<form class="navigation-publication-form" method="post" action="/admin/design"><input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="design_action" value="navigation_reset"><input type="hidden" name="navigation_revision" value="'.$draft['published_revision'].'">'
                .'<label class="navigation-publication-confirm"><input type="checkbox" name="confirm_navigation" value="1" required><span>Restore default page menu without deleting custom draft.</span></label>'
                .'<button type="submit" class="button-secondary">Restore default navigation</button></form>';
        }
        $history=$nav->history();
        if ($history!==[]) {
            $html.='<h3>Private draft history</h3><p>Restoring creates a new draft revision and never changes the published snapshot.</p><ul class="navigation-history">';
            foreach ($history as $entry) {
                $source=(int)$entry['revision'];
                if ($source>=$draft['revision']) continue;
                $html.='<li><span>Revision '.$source.' · '.self::e((string)$entry['saved_at']).'</span><form method="post" action="/admin/design">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="design_action" value="navigation_restore">'
                    .'<input type="hidden" name="navigation_revision" value="'.$draft['revision'].'"><input type="hidden" name="source_revision" value="'.$source.'">'
                    .'<button type="submit" class="button-secondary">Restore as new draft</button></form></li>';
            }
            $html.='</ul>';
        }
        return $html.'</section>';
    }

    /** @return array<string,mixed> */
    private static function navigationSettingsFromPost(mixed $raw):array
    {
        if (!is_array($raw)) throw new RuntimeException('Invalid navigation presentation settings.');
        $signin=is_array($raw['signin']??null)?$raw['signin']:[];
        $membership=is_array($raw['membership']??null)?$raw['membership']:[];
        $member=is_array($raw['member']??null)?$raw['member']:[];
        $desktop=is_array($raw['desktop']??null)?$raw['desktop']:[];
        $mobile=is_array($raw['mobile']??null)?$raw['mobile']:[];
        return [
            'format'=>'adult-core-global-navigation-v1',
            'signin'=>['visible'=>($signin['visible']??null)==='1','label'=>$signin['label']??null],
            'membership'=>['visible'=>($membership['visible']??null)==='1','label'=>$membership['label']??null],
            'member'=>['visible'=>($member['visible']??null)==='1','label'=>$member['label']??null],
            'desktop'=>['layout'=>$desktop['layout']??null,'density'=>$desktop['density']??null],
            'mobile'=>['layout'=>$mobile['layout']??null,'actions'=>$mobile['actions']??null],
            'position'=>$raw['position']??null,
            'sticky'=>($raw['sticky']??null)==='1','transparent'=>($raw['transparent']??null)==='1',
        ];
    }

    /** @param array<string,mixed> $settings */
    private static function navigationSettingsFields(array $settings):string
    {
        $option=static function(string $value,string $selected,string $label):string {
            return '<option value="'.$value.'"'.($value===$selected?' selected':'').'>'.$label.'</option>';
        };
        return '<fieldset class="navigation-settings-group" data-nav-settings><legend>Server-owned actions</legend><div class="navigation-action-grid">'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[signin][visible]" value="1"'.($settings['signin']['visible']?' checked':'').'><span>Show sign-in action</span></label>'
            .'<label class="navigation-setting-control"><span>Sign-in label</span><input name="navigation_settings[signin][label]" maxlength="40" value="'.self::e($settings['signin']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/members/login</code>. The destination is not editable.</p></section>'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[membership][visible]" value="1"'.($settings['membership']['visible']?' checked':'').'><span>Show membership action</span></label>'
            .'<label class="navigation-setting-control"><span>Membership label</span><input name="navigation_settings[membership][label]" maxlength="40" value="'.self::e($settings['membership']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/join</code>. Billing and entitlement decisions remain server-owned.</p></section></div></fieldset>'
            .'<fieldset class="navigation-settings-group" data-nav-settings><legend>Authenticated member action</legend><div class="navigation-action-grid">'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[member][visible]" value="1"'.($settings['member']['visible']?' checked':'').'><span>Show member-account action after verified sign-in</span></label>'
            .'<label class="navigation-setting-control"><span>Member label</span><input name="navigation_settings[member][label]" maxlength="40" value="'.self::e($settings['member']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/members</code>. The public controller revalidates the existing member session; themes cannot choose authentication or entitlement state.</p></section></div></fieldset>'
            .'<fieldset class="navigation-settings-group" data-nav-settings><legend>Responsive presentation</legend><div class="navigation-settings-grid">'
            .'<label class="navigation-setting-control"><span>Desktop layout</span><select name="navigation_settings[desktop][layout]">'
            .$option('balanced',$settings['desktop']['layout'],'Balanced').$option('left',$settings['desktop']['layout'],'Left aligned').$option('centered',$settings['desktop']['layout'],'Centered').'</select></label>'
            .'<label class="navigation-setting-control"><span>Desktop density</span><select name="navigation_settings[desktop][density]">'
            .$option('comfortable',$settings['desktop']['density'],'Comfortable').$option('compact',$settings['desktop']['density'],'Compact').'</select></label>'
            .'<label class="navigation-setting-control"><span>Mobile links</span><select name="navigation_settings[mobile][layout]">'
            .$option('scroll',$settings['mobile']['layout'],'Horizontal scroll').$option('wrap',$settings['mobile']['layout'],'Wrapped rows').'</select></label>'
            .'<label class="navigation-setting-control"><span>Mobile actions</span><select name="navigation_settings[mobile][actions]">'
            .$option('inline',$settings['mobile']['actions'],'Inline').$option('stacked',$settings['mobile']['actions'],'Stacked full width').'</select></label>'
            .'<label class="navigation-setting-control"><span>Header position</span><select name="navigation_settings[position]">'
            .$option('standard',$settings['position'],'Standard document flow').$option('overlay',$settings['position'],'Overlay first section').'</select></label>'
            .'<label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[sticky]" value="1"'.($settings['sticky']?' checked':'').'><span>Sticky public header</span></label>'
            .'<label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[transparent]" value="1"'.($settings['transparent']?' checked':'').'><span>Transparent header over the first section</span></label></div>'
            .'<p class="form-help">These closed presets select core CSS only. They cannot accept package CSS, markup, scripts or arbitrary style values.</p></fieldset>';
    }

    /** @param array{items:array,settings:array<string,mixed>} $preview */
    private static function navigationPreviewHtml(array $preview):string
    {
        $settings=$preview['settings'];
        $classes='nav-preview-links nav-desktop-'.$settings['desktop']['layout'].' nav-density-'.$settings['desktop']['density']
            .' nav-mobile-'.$settings['mobile']['layout'].' nav-mobile-actions-'.$settings['mobile']['actions']
            .' nav-position-'.$settings['position']
            .($settings['sticky']?' is-sticky':'').($settings['transparent']?' is-transparent':'');
        $html='<div class="'.self::e($classes).'"><span>Home</span>';
        foreach ($preview['items'] as $item) {
            $external=isset($item['external_url']);
            $html.='<span'.($external?' data-external-preview':'').'>'.self::e((string)($item['title']??'Page')).($external?' ↗':'').'</span>';
        }
        $html.='</div><div class="nav-preview-actions">';
        if ($settings['signin']['visible']) $html.='<span data-nav-guest>'.self::e($settings['signin']['label']).'</span>';
        if ($settings['membership']['visible']) $html.='<strong data-nav-guest>'.self::e($settings['membership']['label']).'</strong>';
        if ($settings['member']['visible']) $html.='<span data-nav-member-preview>'.self::e($settings['member']['label']).' (signed-in preview)</span>';
        return $html.'</div><p class="form-help">Preview links are intentionally inactive. Published internal links are rechecked against current page publication and menu visibility.</p>';
    }

    private function pageTemplates(PDO $pdo,array $draft,?int $pageId,?string $region): string
    {
        $templates=(new VisualPageTemplates($pdo))->all();
        $scope=$region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">':($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">');
        $start='<form method="post" action="/admin/design" class="install-form"><input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'.$scope;
        $mutation=str_replace('<form ','<form data-template-mutation ',$start);
        $revision='<input type="hidden" name="layout_revision" value="'.$draft['revision'].'">';
        $html='<section class="panel"><h2>Full-layout template library</h2><p>'.count($templates).' of '.VisualPageTemplates::MAX_TEMPLATES.' template slots used.</p><p>Save independent copies of entire layouts, including local image references. Applying a template replaces only the private saved draft.</p>';
        if (($_GET['result']??null)==='template-updated') $html.='<p role="status">Template action completed.</p>';
        if ($draft['layout']['rows']!==[]) {
            $html.=$start.$revision.'<input type="hidden" name="design_action" value="template_save">'
                .'<label>Template name <input name="template_name" maxlength="80" required></label>'
                .'<button type="submit" class="button-secondary">Save entire layout as template</button></form>';
        }
        if ($templates!==[]) {
            $options='<label>Choose template <select name="template_id" required><option value="">Select template</option>';
            foreach ($templates as $template) $options.='<option value="'.(int)$template['id'].'">'.self::e((string)$template['name']).'</option>';
            $options.='</select></label>';
            $html.=$start.$revision.'<input type="hidden" name="design_action" value="template_apply">'.$options
                .'<label><input type="checkbox" name="confirm_template" value="1" required> Replace the saved private draft.</label>'
                .'<button type="submit" class="button-secondary">Apply template</button></form>'
                .$start.'<input type="hidden" name="design_action" value="template_export">'.$options
                .'<p>Portable JSON omits all local image and gallery widgets and background images. Text and local page links remain; review before sharing.</p>'
                .'<button type="submit" class="button-secondary">Export portable JSON</button></form>'
                .$mutation.'<input type="hidden" name="design_action" value="template_delete">'.$options
                .'<label><input type="checkbox" name="confirm_template" value="1" required> Remove this template only.</label>'
                .'<button type="submit" class="button-secondary">Delete template</button></form>'
                .$mutation.'<input type="hidden" name="design_action" value="template_duplicate">'.$options
                .'<label>Name for independent copy <input name="template_name" maxlength="80" required></label>'
                .'<button type="submit" class="button-secondary">Duplicate template</button></form>'
                .'<details><summary>Rename saved templates</summary>';
            foreach ($templates as $template) {
                $name=self::e((string)$template['name']);
                $html.=$mutation.'<input type="hidden" name="design_action" value="template_rename">'
                    .'<input type="hidden" name="template_id" value="'.(int)$template['id'].'">'
                    .'<input type="hidden" name="template_expected_name" value="'.$name.'">'
                    .'<label>Rename '.$name.' <input name="template_name" value="'.$name.'" maxlength="80" required></label>'
                    .'<button type="submit" class="button-secondary">Rename template</button></form>';
            }
            $html.='</details>';
        }
        $html.=str_replace('<form ','<form data-layout-template-import ',$mutation).'<input type="hidden" name="design_action" value="template_import">'
            .'<label>Imported template name <input name="template_name" maxlength="80" required></label>'
            .'<div data-bundle-picker hidden><label>Load exported template file<input type="file" accept=".json,application/json" data-bundle-file></label><p role="status" data-bundle-status></p></div>'
            .'<label>Portable layout JSON <textarea name="template_json" rows="6" maxlength="131072" required></textarea></label>'
            .'<p>Choose an exported JSON file or paste its contents. Import creates a private library entry; it never publishes or replaces a draft.</p>'
            .'<button type="submit" class="button-secondary">Import portable template</button></form>';
        return $html.'</section>';
    }

    private function layoutEditor(PDO $pdo, DesignRepository $repo, ?int $pageId=null, ?string $region=null): string
    {
        if (!VisualLayoutDrafts::installed($pdo)) {
            return '<section class="panel"><h2>Visual page builder</h2><p>Back up the database and apply the private layout draft migration in <a href="/admin/setup">Site setup</a>.</p></section>';
        }
        $page=null;
        if ($region!==null) {
            $draft=(new GlobalVisualLayouts($pdo))->load($region);
        } elseif ($pageId!==null) {
            $pages=new PageVisualLayouts($pdo);
            $page=$pages->page($pageId);
            $draft=$pages->load($pageId);
        } else {
            $draft=(new VisualLayoutDrafts($pdo))->load();
        }
        $sections=(new VisualSectionLibrary($pdo))->all();
        $sectionReady=VisualSectionLibrary::installed($pdo);
        $json=json_encode($draft['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $globalStyles=(new GlobalTextStyles($pdo))->published();
        $globalColors=(new GlobalColors($pdo))->published();
        $starterHtml='';
        if ($region===null) {
            $starterHtml='<div class="theme-starter-library"><div class="theme-starter-heading"><div><span class="eyebrow">Professional starting points</span><h3>Start polished, then make it yours</h3></div><p>Each image-free layout is paired with one of the four built-in themes. Loading one replaces only the unsaved builder canvas; review it, undo it, or save it as a private draft.</p></div><div class="theme-starter-grid">';
            foreach (ThemeStarterLayouts::all() as $id=>$starter) {
                $layout=json_encode($starter['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $theme=ThemeCatalog::THEMES[$id];
                $starterHtml.='<article class="theme-starter-card theme-starter-'.self::e($id).'">'
                    .'<div class="theme-starter-preview" aria-hidden="true"><span></span><span></span><span></span><i></i></div>'
                    .'<div class="theme-starter-copy"><span class="eyebrow">Pairs with '.self::e($theme['name']).'</span>'
                    .'<h4>'.self::e($starter['name']).'</h4><p>'.self::e($starter['description']).'</p>'
                    .'<small>Best for: '.self::e($starter['best_for']).'</small></div>'
                    .'<button class="button-secondary" type="button" data-starter-layout="'.self::e($layout).'" data-starter-name="'.self::e($starter['name']).'">Load this layout</button></article>';
            }
            $starterHtml.='</div></div>';
        }
        $html='<section class="panel visual-layout-editor" id="visual-layout" data-visual-layout-editor data-global-text-styles="'.self::e(json_encode($globalStyles,JSON_THROW_ON_ERROR)).'" data-global-colors="'.self::e(json_encode($globalColors,JSON_THROW_ON_ERROR)).'">'
            .'<h2>Visual page builder'.($region!==null?' — Shared '.ucfirst($region):($page===null?' — Homepage':' — '.self::e((string)$page['title']))).'</h2>'
            .'<p>Build a private layout with rows, columns, text and local design images. Saving does not change the published website.</p>'
            .'<p><a href="/admin/pages">Choose a page in Pages</a> · <a href="/admin/design">Homepage builder</a>'
            .($region===null?' · <a href="/admin/design?frontend=1'.($pageId===null?'':'&amp;layout_page='.$pageId).'#visual-layout">Edit in site theme</a>':'')
            .(GlobalVisualLayouts::installed($pdo)?' · <a href="/admin/design?layout_region=header">Shared header</a> · <a href="/admin/design?layout_region=footer">Shared footer</a>':'')
            .(VisualNavigation::installed($pdo)?' · <a href="/admin/design?navigation=1">Custom navigation</a>':'')
            .(GlobalColors::installed($pdo)&&GlobalTextStyles::installed($pdo)?' · <a href="/admin/design?brand_styles=1">Brand style recipes</a>':'')
            .(GlobalTextStyles::installed($pdo)?' · <a href="/admin/design?global_styles=1">Global text styles</a>':'')
            .(GlobalColors::installed($pdo)?' · <a href="/admin/design?global_colors=1">Global colors</a>':'')
            .(VisualPageTemplates::installed($pdo)?' · <a href="/admin/design?site_bundle=1">Site design bundle</a>':'').'</p>'
            .($region===null?'':'<p>Shared decorative content appears on all published CMS pages. Built-in navigation and account links remain available.</p>')
            .$starterHtml
            .'<form method="post" action="/admin/design">'
            .'<input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'
            .'<input type="hidden" name="design_action" value="'.($region!==null?'global_layout_draft':($pageId===null?'layout_draft':'page_layout_draft')).'">'
            .($region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">':($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">'))
            .'<input type="hidden" name="layout_revision" value="'.$draft['revision'].'">'
            .'<input type="hidden" name="layout_json" data-layout-json value="'.self::e($json).'">'
            .'<div class="visual-toolbar" aria-label="Add a row">';
        foreach ([1,2,3,4,5,6] as $count) {
            $html.='<button class="button-secondary" type="button" data-add-columns="'.$count.'">+ '.$count.' column'.($count===1?'':'s').'</button>';
        }
        $html.='<button class="button-secondary" type="button" data-action="undo" disabled>Undo</button>'
            .'<button class="button-secondary" type="button" data-action="redo" disabled>Redo</button></div>'
            .'<div class="visual-toolbar" aria-label="Insert starter section">'
            .'<button class="button-secondary" type="button" data-layout-template="intro">+ Intro section</button>'
            .'<button class="button-secondary" type="button" data-layout-template="two-column">+ Two-column section</button>'
            .'<button class="button-secondary" type="button" data-layout-template="three-column">+ Three-column section</button></div>'
            .'<label>Image to insert <select data-layout-assets><option value="">Select an uploaded image</option>';
        foreach ($repo->assets() as $asset) {
            $id=(int)$asset['id'];
            if ($id>9007199254740991) continue;
            $html.='<option value="'.$id.'">Image #'.$id.((int)$asset['public_ok']===1?' — public-safe':' — private preview').'</option>';
        }
        $html.='</select></label>';
        if ($sections!==[]) {
            $html.='<div class="visual-toolbar"><label>Reusable section <select data-section-choice><option value="">Select a saved section</option>';
            foreach ($sections as $section) {
                $html.='<option value="'.$section['id'].'" data-section-row="'.self::e(json_encode($section['row'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)).'">'.self::e($section['name']).'</option>';
            }
            $html.='</select></label><label>Insert position <select data-section-position><option value="end">End of layout</option></select></label><button class="button-secondary" type="button" data-section-insert>Insert saved section</button></div>';
        }
        $html.='<div class="visual-toolbar visual-preview-controls" aria-label="Layout preview">'
            .'<button class="button-secondary" type="button" data-preview-size="desktop" aria-pressed="true">Desktop</button>'
            .'<button class="button-secondary" type="button" data-preview-size="tablet" aria-pressed="false">Tablet</button>'
            .'<button class="button-secondary" type="button" data-preview-size="phone" aria-pressed="false">Phone</button>'
            .'<button class="button-secondary" type="button" data-preview-toggle aria-pressed="false">Clean preview</button>'
            .'<button class="button-secondary" type="button" data-studio-panel-toggle="components" aria-controls="visual-component-panel" aria-expanded="true">Hide components</button>'
            .'<button class="button-secondary" type="button" data-studio-panel-toggle="layers" aria-controls="visual-layers-panel" aria-expanded="true">Hide layers &amp; properties</button>'
            .'<button class="button-secondary" type="button" data-workspace-toggle aria-expanded="false">Expand editor</button></div>'
            .'<div class="visual-toolbar" data-layout-palette aria-label="Drag elements into a column"><strong>Elements</strong>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="text">Text</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="image">Image</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="divider">Divider</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="spacer">Spacer</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="button">Button</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="gallery">Gallery</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="tabs">Tabs</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="carousel">Carousel</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="member_links">Member links</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="benefits">Benefits</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="accordion">Accordion</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="callout">Callout</button>'
            .'<button class="button-secondary" type="button" draggable="true" data-palette-type="container">Container</button>'
            .'<small>Drag into a column or use its add buttons.</small></div>'
            .'<div class="visual-preview-viewport"><div class="visual-canvas" data-layout-canvas></div></div>'
            .'<p role="status" data-layout-status>'.(($_GET['result']??null)==='layout-saved'?'Private layout draft saved.':'Add a row to begin, or edit your saved draft.').'</p>'
            .'<label><input type="checkbox" data-layout-autosave> Automatically save private drafts after editing</label>'
            .'<p data-autosave-notice hidden>Draft saved automatically. Reload the editor to refresh publication, saved-section and history controls.</p>'
            .'<button class="install-button" type="submit" data-layout-save disabled>Save private draft</button>'
            .'<noscript><p>JavaScript is required for visual editing.</p></noscript></form></section>'
            .'<script defer src="/assets/visual-widgets.js"></script><script defer src="/assets/visual-layout-editor.js"></script>';
        if ($sectionReady) {
            $pageField=$region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">':($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">');
            $csrf=self::e(AdminSession::csrf());
            $html.='<section class="panel"><h2>Reusable section library</h2><p>'.count($sections).' of '.VisualSectionLibrary::MAX_SECTIONS.' section slots used.</p><p>Save a row from the last saved draft. Inserting a section creates an independent editable copy.</p>';
            if (($_GET['result']??null)==='section-updated') $html.='<p role="status">Section library updated.</p>';
            if ($draft['revision']>0 && $draft['layout']['rows']!==[]) {
                $html.='<form method="post" action="/admin/design" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="design_action" value="section_save">'.$pageField
                    .'<input type="hidden" name="layout_revision" value="'.$draft['revision'].'">'
                    .'<label>Saved row <select name="section_row" required>';
                foreach ($draft['layout']['rows'] as $index=>$row) {
                    $html.='<option value="'.$index.'">Row '.($index+1).' ('.count($row['columns']).' columns)</option>';
                }
                $html.='</select></label><label>Section name <input name="section_name" maxlength="80" required></label>'
                    .'<button class="button-secondary" type="submit">Save reusable section</button></form>';
            }
            if ($sections!==[]) {
                $sectionForm='<form method="post" action="/admin/design" class="install-form" data-section-mutation>'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'.$pageField;
                $html.=$sectionForm.'<input type="hidden" name="design_action" value="section_delete">'
                    .'<label>Saved section <select name="section_id" required>';
                foreach ($sections as $section) $html.='<option value="'.$section['id'].'">'.self::e($section['name']).'</option>';
                $html.='</select></label><label><input type="checkbox" name="confirm_delete" value="1" required> Remove from library (existing inserted copies remain).</label>'
                    .'<button class="button-secondary" type="submit">Remove saved section</button></form>';
                $html.=$sectionForm.'<input type="hidden" name="design_action" value="section_duplicate">'
                    .'<label>Saved section <select name="section_id" required>';
                foreach ($sections as $section) $html.='<option value="'.$section['id'].'">'.self::e($section['name']).'</option>';
                $html.='</select></label><label>Name for independent copy <input name="section_name" maxlength="80" required></label>'
                    .'<button type="submit" class="button-secondary">Duplicate section</button></form><details><summary>Rename saved sections</summary>';
                foreach ($sections as $section) {
                    $name=self::e($section['name']);
                    $html.=$sectionForm.'<input type="hidden" name="design_action" value="section_rename">'
                        .'<input type="hidden" name="section_id" value="'.$section['id'].'">'
                        .'<input type="hidden" name="section_expected_name" value="'.$name.'">'
                        .'<label>Rename '.$name.' <input name="section_name" value="'.$name.'" maxlength="80" required></label>'
                        .'<button type="submit" class="button-secondary">Rename section</button></form>';
                }
                $html.='</details>';
            }
            $html.='</section>';
        } else {
            $html.='<p>Apply the reusable section library migration in Site setup to save sections.</p>';
        }
        if ($region!==null?GlobalVisualLayoutHistory::installed($pdo):VisualLayoutHistory::installed($pdo)) {
            $history=$region!==null?(new GlobalVisualLayoutHistory($pdo))->all($region):(new VisualLayoutHistory($pdo))->all($pageId);
            $pageField=$region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">':($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">');
            $html.='<section class="panel"><h2>Private layout revision history</h2>'
                .'<p>Up to 30 saved draft revisions are retained. Restoring makes a new private draft; it never changes the published page.</p>';
            if (($_GET['result']??null)==='layout-restored') $html.='<p role="status">Earlier layout restored as a private draft.</p>';
            $older=array_filter($history,static fn(array $entry): bool => (int)$entry['revision']<$draft['revision']);
            if ($older!==[]) {
                $html.='<form method="post" action="/admin/design" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'
                    .'<input type="hidden" name="design_action" value="layout_restore">'.$pageField
                    .'<input type="hidden" name="layout_revision" value="'.$draft['revision'].'">'
                    .'<label>Earlier saved draft <select name="source_revision" required>';
                foreach ($older as $entry) {
                    $html.='<option value="'.(int)$entry['revision'].'">Revision '.(int)$entry['revision'].' — '.self::e((string)$entry['saved_at']).' UTC</option>';
                }
                $html.='</select></label><label><input type="checkbox" name="confirm_restore" value="1" required> Replace the current draft with this earlier version.</label>'
                    .'<button class="button-secondary" type="submit">Restore as private draft</button></form>';
            } else {
                $html.='<p>No earlier saved revisions yet.</p>';
            }
            $html.='</section>';
        }
        if (VisualPageTemplates::installed($pdo)) {
            $html.=$this->pageTemplates($pdo,$draft,$pageId,$region);
        }
        $publicationReady=$region!==null?GlobalVisualLayouts::installed($pdo):($pageId===null?VisualLayoutPublication::installed($pdo):PageVisualLayouts::publicationInstalled($pdo));
        if ($publicationReady) {
            $snapshot=$region!==null?(new GlobalVisualLayouts($pdo))->snapshot($region):($pageId===null?(new VisualLayoutPublication($pdo))->snapshot():(new PageVisualLayouts($pdo))->snapshot($pageId,false));
            $pageField=$region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">':($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">');
            $html.='<section class="panel"><h2>'.($region!==null?'Shared '.ucfirst($region):($pageId===null?'Homepage':'Page')).' layout publication</h2>'
                .'<p>Saved draft revision '.$draft['revision'].'. '
                .($snapshot===null?'The existing theme is active.':'Published layout revision '.$snapshot['revision'].'.')
                .' Publication uses only the last saved draft. The underlying page must also be published in Pages.</p>';
            $result=$_GET['result']??null;
            if ($result==='layout-published') $html.='<p role="status">Saved layout published.</p>';
            if ($result==='layout-unpublished') $html.='<p role="status">Default theme restored.</p>';
            $csrf=self::e(AdminSession::csrf());
            $html.='<form method="post" action="/admin/design" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="design_action" value="'.($region!==null?'global_layout_publish':($pageId===null?'layout_publish':'page_layout_publish')).'">'.$pageField
                .'<input type="hidden" name="layout_revision" value="'.$draft['revision'].'">'
                .'<label><input type="checkbox" name="confirm_publication" value="1" required> I confirm all saved text and decorative images are suitable for the public website.</label>'
                .'<button class="install-button" type="submit"'.($draft['layout']['rows']===[]?' disabled':'').'>Publish saved layout</button></form>';
            if ($snapshot!==null) {
                $html.='<form method="post" action="/admin/design" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="design_action" value="'.($region!==null?'global_layout_unpublish':($pageId===null?'layout_unpublish':'page_layout_unpublish')).'">'.$pageField
                    .'<input type="hidden" name="layout_revision" value="'.$snapshot['revision'].'">'
                    .'<label><input type="checkbox" name="confirm_publication" value="1" required> Restore the existing theme without deleting the saved draft.</label>'
                    .'<button class="button-secondary" type="submit">Remove published layout</button></form>';
            }
            $html.='</section>';
        } else {
            $html.='<p>Apply the layout publication migration in Site setup to enable publishing.</p>';
        }
        return $html;
    }

    private function render(int $code, string $title, string $content): void
    {
        http_response_code($code);
        // Only this authenticated editor needs same-origin fetch for private autosaves.
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        echo Layout::admin($title,
            '<div class="admin-heading"><div><p class="eyebrow">THEME BUILDER</p><h1>' . self::e($title) . '</h1></div><span class="page-heading-tag">Adult Core / Design</span></div>' . $content,
            '/admin/design',AdminSession::csrf(), (new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition'] ?? 'unknown');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
