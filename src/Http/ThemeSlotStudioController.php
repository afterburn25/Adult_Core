<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Connection;
use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignRepository;
use AdultCore\Package\PackageStore;
use AdultCore\Theme\ThemeAssets;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCreatorOnboarding;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemeImagePolicy;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\UI\Layout;
use PDO;
use RuntimeException;
use Throwable;

/** Private, core-owned editor for m40 theme slot assignments. */
final class ThemeSlotStudioController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $path,string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {
            $this->render(403,'Access denied','<p>Not authorized.</p>');return;
        }
        $packageAsset=preg_match('#^/admin/design/theme-slots/package-asset/([a-z][a-z0-9_-]{1,95})$#D',$path,$match)===1;
        if ($packageAsset) {$this->packageAsset($match[1],$method);return;}
        if (!in_array($path,['/admin/design/theme-slots','/admin/design/theme-slots/upload'],true)) {
            $this->render(404,'Not found','<p>Unknown theme-slot editor route.</p>');return;
        }
        if (($path==='/admin/design/theme-slots/upload'&&$method!=='POST')
            ||($path==='/admin/design/theme-slots'&&!in_array($method,['GET','POST'],true))) {
            header('Allow: '.($path==='/admin/design/theme-slots'?'GET, POST':'POST'));
            $this->render(405,'Method not allowed','<p>Method not allowed.</p>');return;
        }
        if ($method==='POST'&&!AdminSession::csrfValid($_POST['csrf']??null)) {
            $this->render(403,'Security token expired','<p>Reload Theme slots and try again.</p>');return;
        }
        try {
            $pdo=Connection::open($this->root);
            if (!ThemeCustomizationSchema::installed($pdo)) {
                $this->render(503,'Theme-slot setup required',
                    '<p>Back up the database, then apply private theme customization persistence in <a href="/admin/setup">Site setup</a>.</p>');
                return;
            }
            [$edition,$capabilities]=$this->runtime();
            $store=new PackageStore($this->root);
            if ($path==='/admin/design/theme-slots/upload') {
                $this->uploadCutout($pdo,$store,$edition,$capabilities);return;
            }
            if ($method==='POST') {
                $this->mutate($pdo,$store,$edition,$capabilities);return;
            }
            $this->page($pdo,$store,$edition,$capabilities);
        } catch (Throwable $error) {
            $message=($error instanceof RuntimeException&&!($error instanceof \PDOException))
                ?$error->getMessage():'The private theme-slot editor is temporarily unavailable.';
            $this->render(422,'Theme-slot action unsuccessful','<p role="alert">'.self::e($message).'</p>');
        }
    }

    /** @param list<string> $capabilities */
    private function mutate(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themeId=self::themeId($_POST['theme_id']??null);
        $package=$store->previewableThemeGeneration($themeId,$edition,$capabilities);
        if ($package===null||$package['blueprint']===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        $repository=new ThemeCustomizations($pdo);
        $action=$_POST['theme_slot_action']??null;
        if (!is_string($action)) throw new RuntimeException('Choose a theme-slot action.');
        if ($action==='save') {
            $revision=self::revision($_POST['revision']??null,0);
            $customization=$this->customizationFromPost($pdo,$themeId,$package['blueprint']);
            $repository->save($themeId,$customization,$revision,$package['blueprint']);
            $result='saved';
        } elseif ($action==='restore') {
            if (($_POST['confirm_restore']??null)!=='1') throw new RuntimeException('Confirm restoring the earlier private draft.');
            $revision=self::revision($_POST['revision']??null,1);
            $source=self::revision($_POST['source_revision']??null,1);
            $pdo->beginTransaction();
            try {
                $repository->restore($themeId,$revision,$source,$package['blueprint']);
                $this->assertCutoutAssignments($pdo,$repository->load($themeId,$package['blueprint'])['customization'],$package['blueprint']);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            $result='restored';
        } elseif ($action==='publish') {
            if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm theme customization publication.');
            $revision=self::revision($_POST['revision']??null,1);
            $this->assertCutoutAssignments($pdo,$repository->load($themeId,$package['blueprint'])['customization'],$package['blueprint']);
            $repository->publish($themeId,$revision,$package['blueprint']);$result='published';
        } elseif ($action==='unpublish') {
            if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm removing the published customization.');
            $revision=self::revision($_POST['published_revision']??null,1);
            $repository->unpublish($themeId,$revision);$result='unpublished';
        } else throw new RuntimeException('Unknown theme-slot action.');
        header('Location: /admin/design/theme-slots?theme='.rawurlencode($themeId).'&result='.$result,true,303);
    }

    /** @param list<string> $capabilities */
    private function uploadCutout(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themeId=self::themeId($_POST['theme_id']??null);
        $package=$store->previewableThemeGeneration($themeId,$edition,$capabilities);
        if ($package===null||$package['blueprint']===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        $role=$_POST['slot_role']??null;
        $index=self::revision($_POST['slot_index']??null,0);
        if (!is_string($role)||!isset(ThemePackageBlueprint::REQUIRED_SLOTS[$role])
            ||ThemePackageBlueprint::REQUIRED_SLOTS[$role]['type']!=='creator_cutout'
            ||(ThemePackageBlueprint::REQUIRED_SLOTS[$role]['cardinality']==='single'&&$index!==0)||$index>7) {
            throw new RuntimeException('Choose a valid creator cutout slot.');
        }
        $upload=$_FILES['creator_cutout']??null;
        if (!is_array($upload)||($upload['error']??null)!==UPLOAD_ERR_OK
            ||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])) {
            throw new RuntimeException('Select a valid transparent PNG or WebP upload.');
        }
        $inspected=DesignImages::inspect($upload['tmp_name']);
        if (!in_array($inspected['mime'],['image/png','image/webp'],true)) {
            throw new RuntimeException('Creator cutouts must be transparent PNG or WebP images.');
        }
        $bytes=file_get_contents($upload['tmp_name']);
        if (!is_string($bytes)) throw new RuntimeException('Unable to inspect creator cutout bytes.');
        ThemeImagePolicy::inspect($bytes,'creator_cutout','assets/creator-cutout.'.$inspected['extension']);
        $public=($_POST['public_use_confirm']??null)==='1';
        if (!$public&&($_POST['public_use_confirm']??null)!==null) throw new RuntimeException('Invalid public-use confirmation.');
        $asset=(new DesignImages($this->root,$pdo))->upload($upload,$public);
        header('Location: /admin/design/theme-slots?theme='.rawurlencode($themeId)
            .'&replace_role='.rawurlencode($role).'&replace_index='.$index.'&uploaded_asset='.$asset,true,303);
    }

    /** @param list<string> $capabilities */
    private function page(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themes=[];
        foreach ($store->listPackages($edition,$capabilities) as $item) {
            if (($item['type']??null)!=='theme') continue;
            $generation=$store->previewableThemeGeneration((string)$item['id'],$edition,$capabilities);
            if ($generation!==null&&$generation['blueprint']!==[]) {
                $themes[]=['id'=>(string)$item['id'],'name'=>(string)$item['name'],'blueprint'=>$generation['blueprint']];
            }
        }
        $requested=$_GET['theme']??null;
        $themeId=is_string($requested)&&preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$requested)===1?$requested:null;
        if ($themeId===null&&$themes!==[]) $themeId=$themes[0]['id'];
        $selected=null;
        foreach ($themes as $theme) if ($theme['id']===$themeId) {$selected=$theme;break;}
        $html='<p class="intro">Edit verified named background and creator-cutout slots as private drafts. Package artwork, uploaded images and UI controls stay separate; saving here does not render or activate a public theme.</p>';
        $html.='<nav class="theme-slot-theme-list" aria-label="Installed blueprint themes">';
        if ($themes===[]) $html.='<p>No installed signed theme with a verified blueprint is available. Install one in <a href="/admin/packages">Add-ons &amp; themes</a>.</p>';
        foreach ($themes as $theme) {
            $current=$theme['id']===$themeId;
            $html.='<a class="button-secondary'.($current?' is-current':'').'" href="/admin/design/theme-slots?theme='.rawurlencode($theme['id']).'"'.($current?' aria-current="page"':'').'>'.self::e($theme['name']).'</a>';
        }
        $html.='</nav>';
        if ($selected===null) {$this->render(200,'Theme image slots',$html);return;}
        $repository=new ThemeCustomizations($pdo);
        $state=$repository->load($selected['id'],$selected['blueprint']);
        $customization=$state['customization'];
        $uploaded=$this->uploadedReplacement($pdo,$selected['id'],$selected['blueprint'],$customization);
        if ($uploaded!==null) $customization=$uploaded;
        $result=$_GET['result']??null;
        $notice=match($result){
            'saved'=>'Private theme customization draft saved.',
            'restored'=>'Earlier customization restored as a new private draft.',
            'published'=>'Saved customization snapshot published for the bounded public presentation. Theme activation and page publication remain separate.',
            'unpublished'=>'Published customization snapshot removed; the private draft remains.',
            default=>$uploaded!==null?'Creator image uploaded privately and placed in the selected slot for review. Save the draft to keep the replacement.':'',
        };
        if ($notice!=='') $html.='<p role="status">'.self::e($notice).'</p>';
        $onboarding=($_GET['onboarding']??null)==='creator-images';
        $preview=($_GET['preview_cutouts']??null)==='without'?'without':'with';
        $html.=$this->editor($pdo,$selected['id'],$selected['name'],$selected['blueprint'],$customization,$state,$onboarding,$preview);
        $this->render(200,'Theme image slots',$html);
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $customization
     * @return null|array<string,mixed>
     */
    private function uploadedReplacement(PDO $pdo,string $themeId,array $blueprint,array $customization):?array
    {
        $asset=$_GET['uploaded_asset']??null;$role=$_GET['replace_role']??null;$index=$_GET['replace_index']??null;
        if (!is_string($asset)||!is_string($role)||!is_string($index)) return null;
        $assetId=filter_var($asset,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $position=filter_var($index,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>7]]);
        $assetRow=is_int($assetId)?(new DesignRepository($pdo))->asset($assetId):null;
        if (!is_int($assetId)||!is_int($position)||!is_array($assetRow)
            ||!isset(ThemePackageBlueprint::REQUIRED_SLOTS[$role])
            ||ThemePackageBlueprint::REQUIRED_SLOTS[$role]['type']!=='creator_cutout'
            ||(ThemePackageBlueprint::REQUIRED_SLOTS[$role]['cardinality']==='single'&&$position!==0)) return null;
        try {$this->assertDesignCutout($assetRow);} catch (Throwable) {return null;}
        $definitions=$this->slotMap($blueprint);
        if (!isset($definitions[$role])) return null;
        $assignment=$customization['slots'][$role][$position]??$this->defaultAssignment($definitions[$role]);
        $assignment['source']=['kind'=>'design','asset_id'=>$assetId];
        $customization['slots'][$role][$position]=$assignment;
        ksort($customization['slots'],SORT_STRING);
        return ThemeCustomization::decode($customization,$themeId,$blueprint);
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $customization @param array<string,mixed> $state */
    private function editor(PDO $pdo,string $themeId,string $name,array $blueprint,array $customization,array $state,bool $onboarding,string $previewMode):string
    {
        $slots=$this->slotMap($blueprint);$designs=new DesignRepository($pdo);$assets=$designs->assets();
        $listed=array_fill_keys(array_map(static fn(array $asset):int=>(int)$asset['id'],$assets),true);
        foreach (ThemeCustomization::designAssetIds($customization) as $assetId) {
            if (isset($listed[$assetId])) continue;
            $asset=$designs->asset($assetId);
            if (is_array($asset)) {$assets[]=$asset;$listed[$assetId]=true;}
        }
        $csrf=self::e(AdminSession::csrf());$hidden=$previewMode==='without';
        $html=$onboarding?$this->onboarding($themeId,$blueprint,$customization):'';
        $html.='<div class="theme-slot-workspace'.($hidden?' hide-creator-cutouts':'').'" data-theme-slot-editor data-initial-cutouts="'.($hidden?'without':'with').'"><section class="panel theme-slot-main">'
            .'<div class="theme-slot-heading"><div><span class="eyebrow">SIGNED THEME / PRIVATE OVERRIDES</span><h2>'.self::e($name).'</h2></div>'
            .'<div class="theme-slot-toolbar"><button type="button" class="button-secondary" data-slot-undo disabled>Undo</button>'
            .'<button type="button" class="button-secondary" data-slot-redo disabled>Redo</button>'
            .'<button type="button" class="button-secondary" data-toggle-cutouts aria-pressed="'.($hidden?'true':'false').'">'.($hidden?'Show creator cutouts':'Preview without creator cutouts').'</button></div></div>'
            .'<form id="theme-slot-form" method="post" action="/admin/design/theme-slots" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.self::e($themeId).'">'
            .'<input type="hidden" name="theme_slot_action" value="save"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<div data-slot-groups>';
        foreach (['background'=>'Background and environment artwork','creator_cutout'=>'Replaceable creator images'] as $type=>$heading) {
            $html.='<section class="theme-slot-group" data-slot-type="'.$type.'"><div><h3>'.$heading.'</h3><p>'.($type==='background'
                ?'Environment layers remain independent and are not removed when creator images change.'
                :'Transparent creator cutouts can be replaced or removed without changing background assignments.').'</p></div>';
            foreach ($slots as $role=>$slot) {
                if ($slot['type']!==$type) continue;
                $assignments=$customization['slots'][$role]??[];
                foreach ($assignments as $index=>$assignment) $html.=$this->assignment($role,$slot,(int)$index,$assignment,$assets,false,$themeId,$previewMode==='with');
                if (count($assignments)<($slot['cardinality']==='single'?1:8)) {
                    $html.=$this->assignment($role,$slot,count($assignments),['source'=>['kind'=>'none']]+$this->defaultAssignment($slot),$assets,true,$themeId,$previewMode==='with');
                }
                if ($slot['cardinality']==='list') $html.='<button type="button" class="button-secondary slot-add-assignment" data-add-slot="'.self::e($role).'">Add another '.self::e(self::label($role)).'</button>';
            }
            $html.='</section>';
        }
        $html.='</div><p role="status" aria-live="polite" data-slot-status>Changes are private until saved. Publication uses only the last saved draft.</p>'
            .'<button class="install-button" type="submit">Save private theme draft</button></form></section>'
            .'<aside class="panel theme-layer-panel"><h2>Layer panel</h2><p>Backgrounds, cutouts and their current per-device layer values.</p><ol data-layer-panel></ol>'
            .'<h3>Replace Creator Images</h3><p>Choose a creator slot, upload a transparent PNG/WebP, then review and save. Replacing keeps the slot transforms and effects. Uploading or removing never deletes other assets.</p>'
            .$this->uploadForm($themeId,$slots,$csrf).'</aside></div>';
        $history=(new ThemeCustomizations($pdo))->history($themeId);
        $older=array_filter($history,static fn(array $item):bool=>(int)$item['revision']<(int)$state['revision']);
        $html.='<section class="panel"><h2>Private theme draft history</h2><p>Restoring creates a new private revision and never changes the published snapshot.</p>';
        if ($older!==[]) {
            $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="theme_slot_action" value="restore">'
                .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'"><label>Earlier revision <select name="source_revision">';
            foreach ($older as $item) $html.='<option value="'.(int)$item['revision'].'">Revision '.(int)$item['revision'].' — '.self::e((string)$item['saved_at']).' UTC</option>';
            $html.='</select></label><label><input type="checkbox" name="confirm_restore" value="1" required> Restore this as a new private draft.</label><button class="button-secondary" type="submit">Restore private draft</button></form>';
        } else $html.='<p>No earlier saved revision is available.</p>';
        $html.='</section><section class="panel"><h2>Theme customization publication</h2><p>Draft revision '.(int)$state['revision'].'. '
            .($state['published']===null?'No customization snapshot is published.':'Published customization revision '.(int)$state['published']['revision'].'.')
            .' The bounded public presentation consumes only this immutable snapshot when the signed theme and page are separately active.</p>';
        if ((int)$state['revision']>0) $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="theme_slot_action" value="publish">'
            .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'"><label><input type="checkbox" name="confirm_publication" value="1" required> Confirm every local image is non-explicit, rights-cleared and marked public-safe.</label><button class="install-button" type="submit">Publish saved customization snapshot</button></form>';
        if ($state['published']!==null) $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="theme_slot_action" value="unpublish">'
            .'<input type="hidden" name="published_revision" value="'.(int)$state['published']['revision'].'"><label><input type="checkbox" name="confirm_publication" value="1" required> Remove the published snapshot without deleting the private draft or image bytes.</label><button class="button-secondary" type="submit">Remove published snapshot</button></form>';
        return $html.'</section><script defer src="/assets/theme-slot-editor.js"></script>';
    }

    /** @param array<string,mixed> $slot @param array<string,mixed> $assignment @param list<array<string,mixed>> $assets */
    private function assignment(string $role,array $slot,int $index,array $assignment,array $assets,bool $new,string $themeId,bool $showDemo):string
    {
        $source=$assignment['source']??['kind'=>'none'];$kind=(string)($source['kind']??'none');
        $values=$kind==='none'?$this->defaultAssignment($slot):$assignment;
        $base='slots['.$role.']['.$index.']';$id='slot-'.str_replace('_','-',$role).'-'.$index;
        $preview='';
        if ($kind==='design'&&isset($source['asset_id'])) $preview='/admin/design/asset/'.(int)$source['asset_id'];
        if ($kind==='package'&&isset($source['asset'])) {
            foreach ($slot['package_assets'] as $item) if ($item['path']===$source['asset']) $preview='/admin/design/theme-slots/package-asset/'.rawurlencode($item['key']).'?theme='.rawurlencode($themeId);
        }
        $demoPreview='';
        if ($showDemo&&$kind==='none'&&$slot['type']==='creator_cutout') {
            foreach ($slot['package_assets'] as $item) if (str_starts_with($item['key'],'demo-')) {
                $demoPreview='/admin/design/theme-slots/package-asset/'.rawurlencode($item['key']).'?theme='.rawurlencode($themeId);break;
            }
        }
        $renderPreview=$preview!==''?$preview:$demoPreview;
        $dragPreview=$slot['type']==='creator_cutout';
        $html='<article id="slot-'.self::e(str_replace('_','-',$role)).'-'.$index.'" class="theme-slot-card'.($new?' is-new':'').'" data-slot-assignment data-slot-role="'.self::e($role).'" data-slot-index="'.$index.'" data-slot-type="'.self::e($slot['type']).'"'.($demoPreview!==''?' data-demo-preview="'.self::e($demoPreview).'"':'').'>'
            .'<header><div><span class="theme-slot-kind">'.($slot['type']==='creator_cutout'?'Creator cutout':'Background').'</span><h4>'.self::e(self::label($role)).($slot['cardinality']==='list'?' #'.($index+1):'').'</h4></div>'
            .'<button type="button" class="button-secondary" data-remove-assignment>Remove assignment</button></header>'
            .'<div class="theme-slot-source"><div class="theme-slot-preview-column"><div class="theme-slot-thumb" data-assignment-preview'.($dragPreview?' data-slot-drag-stage':'').'>'.($renderPreview===''?'<span>No override assigned</span>':'<img src="'.self::e($renderPreview).'" alt="Private slot preview"'.($dragPreview?' data-slot-preview-image':'').'>').'</div>'.($demoPreview!==''?'<small>Preview-only demo; no creator image is assigned to the private draft.</small>':'')
            .($dragPreview?'<label class="theme-slot-preview-device">Drag preview device<select data-preview-breakpoint><option value="desktop">Desktop</option><option value="tablet">Tablet</option><option value="mobile">Mobile</option></select></label>':'').'</div>'
            .'<div><label for="'.$id.'-source">Image source</label><select id="'.$id.'-source" name="'.$base.'[source_kind]" data-source-kind>';
        foreach (['none'=>'None / theme default','package'=>'Signed package artwork','design'=>'Uploaded design image'] as $value=>$caption) $html.='<option value="'.$value.'"'.($kind===$value?' selected':'').'>'.$caption.'</option>';
        $html.='</select><label>Package artwork<select name="'.$base.'[package_asset]" data-package-asset><option value="">Choose signed artwork</option>';
        foreach ($slot['package_assets'] as $item) {
            $url='/admin/design/theme-slots/package-asset/'.rawurlencode($item['key']).'?theme='.rawurlencode($themeId);
            $html.='<option value="'.self::e($item['path']).'" data-preview-src="'.self::e($url).'"'.(($source['asset']??null)===$item['path']?' selected':'').'>'.self::e(basename($item['path'])).'</option>';
        }
        $html.='</select></label><label>Uploaded image<select name="'.$base.'[design_asset]" data-design-asset><option value="">Choose uploaded image</option>';
        foreach ($assets as $asset) {
            if ($slot['type']==='creator_cutout'&&!in_array($asset['mime'],['image/png','image/webp'],true)) continue;
            $assetId=(int)$asset['id'];
            $html.='<option value="'.$assetId.'" data-preview-src="/admin/design/asset/'.$assetId.'"'.(($source['asset_id']??null)===$assetId?' selected':'').'>Image #'.$assetId.((int)$asset['public_ok']===1?' — public-safe':' — private preview').'</option>';
        }
        $html.='</select></label><div class="theme-slot-source-actions"><button type="button" class="button-secondary" data-use-source="package"'.($slot['package_assets']===[]?' disabled':'').'>Use package artwork</button><button type="button" class="button-secondary" data-use-source="design">Use uploaded image</button></div></div></div>'
            .'<details><summary>Responsive position, scale and layer</summary><div class="theme-breakpoint-grid">';
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
            $transform=$values['responsive'][$breakpoint];$prefix=$base.'['.$breakpoint.'_';
            $html.='<fieldset><legend>'.ucfirst($breakpoint).'</legend>'
                .$this->number($prefix.'x]',$id.'-'.$breakpoint.'-x','Horizontal X',(int)$transform['x'],-100,200)
                .$this->number($prefix.'y]',$id.'-'.$breakpoint.'-y','Vertical Y',(int)$transform['y'],-100,200)
                .$this->number($prefix.'scale]',$id.'-'.$breakpoint.'-scale','Scale %',(int)$transform['scale'],10,300)
                .$this->number($prefix.'layer]',$id.'-'.$breakpoint.'-layer','Layer',(int)$transform['layer'],-100,100)
                .'<label>Alignment<select name="'.$prefix.'alignment]">';
            foreach (['start','center','end'] as $alignment) $html.='<option value="'.$alignment.'"'.($transform['alignment']===$alignment?' selected':'').'>'.ucfirst($alignment).'</option>';
            $html.='</select></label><label>Visibility<select name="'.$prefix.'visible]"><option value="1"'.($transform['visible']?' selected':'').'>Visible</option><option value="0"'.(!$transform['visible']?' selected':'').'>Hidden</option></select></label></fieldset>';
        }
        $effects=$values['effects'];$html.='</div></details><details><summary>Image effects</summary><div class="theme-effects-grid">'
            .$this->number($base.'[opacity]',$id.'-opacity','Opacity %',(int)$effects['opacity'],0,100)
            .$this->number($base.'[brightness]',$id.'-brightness','Brightness %',(int)$effects['brightness'],0,200)
            .$this->number($base.'[contrast]',$id.'-contrast','Contrast %',(int)$effects['contrast'],0,200);
        foreach (['shadow'=>['none','soft','strong'],'glow'=>['none','soft','strong'],'outline'=>['none','light','dark','accent'],'soft_fade'=>['none','soft','strong']] as $field=>$options) {
            $html.='<label>'.self::label($field).'<select name="'.$base.'['.$field.']">';
            foreach ($options as $option) $html.='<option value="'.$option.'"'.($effects[$field]===$option?' selected':'').'>'.ucfirst($option).'</option>';
            $html.='</select></label>';
        }
        return $html.'</div></details></article>';
    }

    /** @param array<string,array<string,mixed>> $slots */
    private function uploadForm(string $themeId,array $slots,string $csrf):string
    {
        $selectedRole=is_string($_GET['replace_role']??null)?$_GET['replace_role']:'';
        $selectedIndex=is_string($_GET['replace_index']??null)&&preg_match('/^[0-7]$/D',$_GET['replace_index'])===1?$_GET['replace_index']:'0';
        $html='<form method="post" action="/admin/design/theme-slots/upload" enctype="multipart/form-data" class="install-form" data-cutout-upload>'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.self::e($themeId).'">'
            .'<label>Creator slot<select name="slot_role" data-upload-role required>';
        foreach ($slots as $role=>$slot) if ($slot['type']==='creator_cutout') $html.='<option value="'.self::e($role).'" data-cardinality="'.$slot['cardinality'].'"'.($role===$selectedRole?' selected':'').'>'.self::e(self::label($role)).'</option>';
        return $html.'</select></label><label>Assignment position <input type="number" name="slot_index" min="0" max="7" value="'.self::e($selectedIndex).'" required> <small>Use 0 for single slots.</small></label>'
            .'<label>Transparent creator image <input name="creator_cutout" type="file" accept="image/png,image/webp" required></label>'
            .'<label><input type="checkbox" name="public_use_confirm" value="1"> I confirm this non-explicit, rights-cleared cutout may be used in a future public rendering. Leave unchecked for private preview only.</label>'
            .'<button class="button-secondary" type="submit">Upload and preview replacement</button></form>';
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $customization */
    private function onboarding(string $themeId,array $blueprint,array $customization):string
    {
        $progress=ThemeCreatorOnboarding::progress($blueprint,$customization);
        $html='<section class="panel theme-creator-onboarding" aria-labelledby="creator-onboarding-title"><p class="eyebrow">GUIDED SETUP</p><h2 id="creator-onboarding-title">Replace Creator Images</h2>'
            .'<p>Work through each verified creator slot used by the bounded public presentation without changing the signed environment artwork. Demo cutouts are authenticated previews only and never become a public default.</p>'
            .'<ol class="theme-onboarding-steps"><li><strong>Choose a slot</strong><span>Only blueprint-declared creator layers are listed.</span></li><li><strong>Upload and position</strong><span>Use a transparent PNG/WebP, then adjust responsive controls.</span></li><li><strong>Save the private draft</strong><span>Publication remains a separate confirmed action and never happens automatically.</span></li></ol>'
            .'<p><strong>'.$progress['replaced'].' of '.$progress['total'].'</strong> creator slots currently use uploaded images.</p><div class="theme-onboarding-slots">';
        foreach ($progress['slots'] as $slot) {
            $anchor='slot-'.str_replace('_','-',$slot['role']).'-'.$slot['index'];
            $html.='<article><strong>'.self::e($slot['label']).'</strong><span>'.self::e(match($slot['status']){'replaced'=>'Uploaded replacement','demo-preview'=>'Demo preview only','signed-package'=>'Signed package image',default=>'Ready to replace'}).'</span>'
                .'<a href="/admin/design/theme-slots?theme='.rawurlencode($themeId).'&amp;onboarding=creator-images&amp;replace_role='.rawurlencode($slot['role']).'&amp;replace_index='.$slot['index'].'#'.$anchor.'">Replace this image</a></article>';
        }
        return $html.'</div></section>';
    }

    /** @param array<string,mixed> $blueprint @return array<string,mixed> */
    private function customizationFromPost(PDO $pdo,string $themeId,array $blueprint):array
    {
        $definitions=$this->slotMap($blueprint);$posted=$_POST['slots']??null;
        if (!is_array($posted)||array_is_list($posted)) throw new RuntimeException('Invalid theme-slot form.');
        foreach (array_keys($posted) as $role) if (!is_string($role)||!isset($definitions[$role])) throw new RuntimeException('Unknown theme slot submitted.');
        $slots=[];
        foreach ($definitions as $role=>$definition) {
            $items=$posted[$role]??[];
            if (!is_array($items)||count($items)>($definition['cardinality']==='single'?1:8)) throw new RuntimeException('Invalid theme-slot assignments.');
            ksort($items,SORT_NUMERIC);$slot=[];
            foreach ($items as $item) {
                if (!is_array($item)||array_is_list($item)) throw new RuntimeException('Invalid theme-slot assignment.');
                $kind=$item['source_kind']??null;
                if ($kind==='none') {$slot[]=['source'=>['kind'=>'none']];continue;}
                if ($kind==='package') {
                    $path=$item['package_asset']??null;if (!is_string($path)) throw new RuntimeException('Choose signed package artwork.');
                    $source=['kind'=>'package','asset'=>$path];
                } elseif ($kind==='design') {
                    $id=$item['design_asset']??null;
                    if (!is_string($id)||preg_match('/^[1-9][0-9]{0,17}$/D',$id)!==1) throw new RuntimeException('Choose an uploaded design image.');
                    $source=['kind'=>'design','asset_id'=>(int)$id];
                } else throw new RuntimeException('Choose a valid image source.');
                $responsive=[];
                foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
                    $responsive[$breakpoint]=[
                        'x'=>self::postedInt($item,$breakpoint.'_x'),'y'=>self::postedInt($item,$breakpoint.'_y'),
                        'scale'=>self::postedInt($item,$breakpoint.'_scale'),'layer'=>self::postedInt($item,$breakpoint.'_layer'),
                        'alignment'=>self::postedEnum($item,$breakpoint.'_alignment',['start','center','end']),
                        'visible'=>self::postedEnum($item,$breakpoint.'_visible',['0','1'])==='1',
                    ];
                }
                $slot[]=['source'=>$source,'responsive'=>$responsive,'effects'=>[
                    'opacity'=>self::postedInt($item,'opacity'),'brightness'=>self::postedInt($item,'brightness'),
                    'contrast'=>self::postedInt($item,'contrast'),'shadow'=>self::postedEnum($item,'shadow',['none','soft','strong']),
                    'glow'=>self::postedEnum($item,'glow',['none','soft','strong']),
                    'outline'=>self::postedEnum($item,'outline',['none','light','dark','accent']),
                    'soft_fade'=>self::postedEnum($item,'soft_fade',['none','soft','strong']),
                ]];
            }
            if ($slot!==[]) $slots[$role]=$slot;
        }
        $customization=ThemeCustomization::decode(['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>$slots],$themeId,$blueprint);
        $this->assertCutoutAssignments($pdo,$customization,$blueprint);
        return $customization;
    }

    /** @param array<string,mixed> $customization @param array<string,mixed> $blueprint */
    private function assertCutoutAssignments(PDO $pdo,array $customization,array $blueprint):void
    {
        $definitions=$this->slotMap($blueprint);$repo=new DesignRepository($pdo);
        foreach (($customization['slots']??[]) as $role=>$items) {
            if (($definitions[$role]['type']??null)!=='creator_cutout') continue;
            foreach ($items as $item) {
                if (($item['source']['kind']??null)!=='design') continue;
                $asset=$repo->asset((int)$item['source']['asset_id']);
                if (!is_array($asset)) throw new RuntimeException('Creator cutout assignment is unavailable.');
                $this->assertDesignCutout($asset);
            }
        }
    }

    /** @param array<string,mixed> $asset */
    private function assertDesignCutout(array $asset):void
    {
        if (!in_array($asset['mime']??null,['image/png','image/webp'],true)) throw new RuntimeException('Creator cutout assignments require transparent PNG or WebP images.');
        $filename=(string)($asset['filename']??'');
        if (preg_match('/^[a-f0-9]{40}\.(png|webp)$/D',$filename)!==1) throw new RuntimeException('Creator cutout file identity is invalid.');
        $storage=$this->root.'/storage';$directory=$storage.'/design-assets';$path=$directory.'/'.$filename;
        if (!is_dir($storage)||is_link($storage)||!is_dir($directory)||is_link($directory)
            ||!DesignImages::safeToServe($path,(string)$asset['mime'],(int)$asset['byte_size'])) {
            throw new RuntimeException('Creator cutout bytes are unavailable or unsafe.');
        }
        $bytes=file_get_contents($path);if (!is_string($bytes)) throw new RuntimeException('Creator cutout bytes are unavailable.');
        ThemeImagePolicy::inspect($bytes,'creator_cutout','assets/creator-cutout.'.pathinfo($filename,PATHINFO_EXTENSION));
    }

    /** @param array<string,mixed> $blueprint @return array<string,array<string,mixed>> */
    private function slotMap(array $blueprint):array
    {
        // This authenticated editor may preview demo cutouts that are
        // intentionally absent from the public-default catalog.
        $catalog=ThemePackageBlueprint::assetCatalog($blueprint,true);$result=[];
        foreach (($blueprint['slots']??[]) as $slot) {
            if (!is_array($slot)||!is_string($slot['role']??null)) continue;
            $role=$slot['role'];$required=ThemePackageBlueprint::REQUIRED_SLOTS[$role]??null;
            if ($required===null) continue;$package=[];
            foreach ($catalog as $key=>$entry) {
                if ($key===$role||$key==='demo-'.$role||str_starts_with($key,$role.'-')
                    ||str_starts_with($key,'demo-'.$role.'-')) {
                    $package[]=['key'=>$key,'path'=>$entry['path']];
                }
            }
            $result[$role]=['type'=>$required['type'],'cardinality'=>$required['cardinality'],
                'responsive'=>$slot['responsive'],'effects'=>$slot['effects'],'layer'=>$slot['layer'],'package_assets'=>$package];
        }
        return $result;
    }

    /** @param array<string,mixed> $slot @return array<string,mixed> */
    private function defaultAssignment(array $slot):array
    {
        $responsive=[];
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) $responsive[$breakpoint]=$slot['responsive'][$breakpoint]+['layer'=>$slot['layer']['z_index']];
        return ['responsive'=>$responsive,'effects'=>$slot['effects']+['brightness'=>100,'contrast'=>100,'soft_fade'=>'none']];
    }

    private function packageAsset(string $key,string $method):void
    {
        if (!in_array($method,['GET','HEAD'],true)) {header('Allow: GET, HEAD');http_response_code(405);return;}
        try {
            $theme=self::themeId($_GET['theme']??null);[$edition,$capabilities]=$this->runtime();
            $asset=(new ThemeAssets($this->root))->previewAsset($theme,$key,$edition,$capabilities);
            if ($asset===null) {http_response_code(404);return;}
            ThemeAssetController::serve($asset,$method,true);
        } catch (Throwable) {http_response_code(404);}
    }

    /** @return array{0:string,1:list<string>} */
    private function runtime():array
    {
        $installed=json_decode((string)file_get_contents($this->root.'/storage/install-state.json'),true,8,JSON_THROW_ON_ERROR);
        $edition=$installed['edition']??null;
        if (!in_array($edition,['lite','pro'],true)) throw new RuntimeException('Unknown installed edition.');
        $capabilities=(new HostInspector($this->root))->inspect($_SERVER['DOCUMENT_ROOT']??null)['capabilities'];
        return [$edition,$capabilities];
    }

    private function number(string $name,string $id,string $label,int $value,int $min,int $max):string
    {return '<label for="'.$id.'">'.$label.'<input id="'.$id.'" name="'.$name.'" type="number" min="'.$min.'" max="'.$max.'" step="1" value="'.$value.'"></label>';}
    private static function themeId(mixed $value):string
    {if (!is_string($value)||preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$value)!==1) throw new RuntimeException('Choose a valid installed theme.');return $value;}
    private static function revision(mixed $value,int $minimum):int
    {$result=is_string($value)?filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum,'max_range'=>4294967294]]):false;if (!is_int($result)) throw new RuntimeException('Invalid theme customization revision.');return $result;}
    /** @param array<string,mixed> $item */
    private static function postedInt(array $item,string $key):int
    {$value=$item[$key]??null;$result=is_string($value)?filter_var($value,FILTER_VALIDATE_INT):false;if (!is_int($result)) throw new RuntimeException('Invalid theme-slot number.');return $result;}
    /** @param array<string,mixed> $item @param list<string> $allowed */
    private static function postedEnum(array $item,string $key,array $allowed):string
    {$value=$item[$key]??null;if (!is_string($value)||!in_array($value,$allowed,true)) throw new RuntimeException('Invalid theme-slot option.');return $value;}
    private static function label(string $value):string
    {return ucwords(str_replace('_',' ',$value));}

    private function render(int $status,string $title,string $content):void
    {
        http_response_code($status);
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        echo Layout::admin($title,'<div class="admin-heading"><div><p class="eyebrow">THEME BUILDER</p><h1>'.self::e($title).'</h1></div><span class="page-heading-tag">Adult Core / Design</span></div>'.$content,
            '/admin/design',AdminSession::csrf(),(new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition']??'unknown');
    }
    private static function e(string $value):string
    {return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
