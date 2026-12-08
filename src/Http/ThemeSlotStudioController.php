<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Connection;
use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignRepository;
use AdultCore\Design\GlobalVisualLayouts;
use AdultCore\Design\VisualLayout;
use AdultCore\Design\VisualLayoutPublication;
use AdultCore\Design\VisualNavigation;
use AdultCore\Membership\PublicMembership;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Package\PackageStore;
use AdultCore\Theme\ThemeAssets;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationMutex;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCreatorBatch;
use AdultCore\Theme\ThemeCreatorOnboarding;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemeImagePolicy;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ThemePublicComposition;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\Theme\ThemeVerifiedGeneration;
use AdultCore\UI\Layout;
use AdultCore\Website\PageRepository;
use AdultCore\Website\PublicCatalogs;
use AdultCore\Website\PublicCatalogSchema;
use AdultCore\Website\PublicTeasers;
use AdultCore\Website\PublicTeaserSchema;
use PDO;
use RuntimeException;
use Throwable;

/** Private, core-owned editor for m40 theme slot assignments. */
final class ThemeSlotStudioController
{
    private const WIZARD_SESSION_KEY='theme_creator_batch_wizards';
    private const WIZARD_TTL=1800;
    private const SHELL_PAGES=['signin','global_footer'];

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
        $canvas=in_array($path,['/admin/design/theme-slots/canvas','/admin/design/theme-slots/canvas.css'],true);
        if (!in_array($path,['/admin/design/theme-slots','/admin/design/theme-slots/upload','/admin/design/theme-slots/creator-wizard',
            '/admin/design/theme-slots/canvas','/admin/design/theme-slots/canvas.css'],true)) {
            $this->render(404,'Not found','<p>Unknown theme-slot editor route.</p>');return;
        }
        if (($path==='/admin/design/theme-slots/upload'&&$method!=='POST')
            ||($path==='/admin/design/theme-slots/creator-wizard'&&!in_array($method,['GET','POST'],true))
            ||($canvas&&$method!=='GET')
            ||($path==='/admin/design/theme-slots'&&!in_array($method,['GET','POST'],true))) {
            header('Allow: '.($path==='/admin/design/theme-slots/upload'?'POST':($canvas?'GET':'GET, POST')));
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
            $store=new PackageStore($this->root,null,$pdo);
            if ($path==='/admin/design/theme-slots/canvas') {
                $this->canvas($pdo,$store,$edition,$capabilities);return;
            }
            if ($path==='/admin/design/theme-slots/canvas.css') {
                $this->canvasCss($pdo,$store,$edition,$capabilities);return;
            }
            if ($path==='/admin/design/theme-slots/creator-wizard') {
                $this->creatorWizard($pdo,$store,$edition,$capabilities,$method,$admin);return;
            }
            if ($path==='/admin/design/theme-slots/upload') {
                $this->uploadCutout($pdo,$store,$edition,$capabilities);return;
            }
            if ($method==='POST') {
                $this->mutate($pdo,$store,$edition,$capabilities);return;
            }
            $this->page($pdo,$store,$edition,$capabilities,$admin);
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
        $pageId=self::publicCanvasPage($_POST['canvas_page']??null);
        $action=$_POST['theme_slot_action']??null;
        if (!is_string($action)) throw new RuntimeException('Choose a theme-slot action.');
        $liveReturn=null;
        if ($action==='live-save') {
            $slug=$_POST['live_return']??null;
            if (!is_string($slug)||preg_match('/^[a-z][a-z0-9-]{1,79}$/D',$slug)!==1
                ||ThemePublicPresentation::normalizePageId($slug)!==$pageId) {
                throw new RuntimeException('Invalid live editor return page.');
            }
            $liveReturn=$slug;
        }
        $result=$store->mutatePreviewableThemeCustomization(
            $themeId,$edition,$capabilities,
            function(array $package,PDO $lockedPdo,ThemeCustomizationMutex $mutex)use($pdo,$themeId,$action):string{
                if($lockedPdo!==$pdo)throw new RuntimeException('Theme customization database authority changed.');
                $blueprint=$package['blueprint'];$repository=new ThemeCustomizations($lockedPdo);
                if ($action==='save') {
                    $revision=self::revision($_POST['revision']??null,0);
                    $customization=$this->customizationFromPost($lockedPdo,$themeId,$blueprint);
                    $repository->saveWithMutex($mutex,$themeId,$customization,$revision,$blueprint);
                    return 'saved';
                }
                if ($action==='live-save') {
                    $revision=self::revision($_POST['revision']??null,0);
                    $json=$_POST['customization_json']??null;
                    if (!is_string($json)) throw new RuntimeException('Invalid live theme customization draft.');
                    $customization=ThemeCustomization::decode($json,$themeId,$blueprint);
                    $this->assertCutoutAssignments($lockedPdo,$customization,$blueprint);
                    $repository->saveWithMutex($mutex,$themeId,$customization,$revision,$blueprint);
                    return 'live-saved';
                }
                if ($action==='restore') {
                    if (($_POST['confirm_restore']??null)!=='1') throw new RuntimeException('Confirm restoring the earlier private draft.');
                    $revision=self::revision($_POST['revision']??null,1);
                    $source=self::revision($_POST['source_revision']??null,1);
                    $lockedPdo->beginTransaction();
                    try {
                        $repository->restoreWithMutex($mutex,$themeId,$revision,$source,$blueprint);
                        $this->assertCutoutAssignments($lockedPdo,$repository->load($themeId,$blueprint)['customization'],$blueprint);
                        $lockedPdo->commit();
                    } catch (Throwable $error) {
                        if ($lockedPdo->inTransaction()) $lockedPdo->rollBack();
                        throw $error;
                    }
                    return 'restored';
                }
                if ($action==='publish') {
                    if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm theme customization publication.');
                    $revision=self::revision($_POST['revision']??null,1);
                    $this->assertCutoutAssignments($lockedPdo,$repository->load($themeId,$blueprint)['customization'],$blueprint);
                    $repository->publishWithMutex($mutex,$themeId,$revision,$blueprint);
                    return 'published';
                }
                if ($action==='unpublish') {
                    if (($_POST['confirm_publication']??null)!=='1') throw new RuntimeException('Confirm removing the published customization.');
                    $revision=self::revision($_POST['published_revision']??null,1);
                    $repository->unpublishWithMutex($mutex,$themeId,$revision);
                    return 'unpublished';
                }
                throw new RuntimeException('Unknown theme-slot action.');
            },
        );
        if ($result==='live-saved') {
            $target=$liveReturn==='home'?'/':'/p/'.rawurlencode((string)$liveReturn);
            header('Location: '.$target.'?edit=1&result=theme-saved',true,303);return;
        }
        header('Location: /admin/design/theme-slots?theme='.rawurlencode($themeId).'&page='.rawurlencode($pageId).'&result='.$result,true,303);
    }

    /** @param list<string> $capabilities */
    private function uploadCutout(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themeId=self::themeId($_POST['theme_id']??null);
        $pageId=self::publicCanvasPage($_POST['canvas_page']??null);
        $package=$store->previewableThemeGeneration($themeId,$edition,$capabilities);
        if ($package===null||$package['blueprint']===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        $role=$_POST['slot_role']??null;
        $index=self::revision($_POST['slot_index']??null,0);
        $slotDefinition=is_string($role)?ThemePackageBlueprint::slotDefinition($role):null;
        if (!is_array($slotDefinition)||$slotDefinition['type']!=='creator_cutout'
            ||($slotDefinition['cardinality']==='single'&&$index!==0)||$index>7) {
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
            .'&page='.rawurlencode($pageId).'&replace_role='.rawurlencode($role).'&replace_index='.$index.'&uploaded_asset='.$asset,true,303);
    }

    /** @param list<string> $capabilities @param array{id:int,email:string,role:string} $admin */
    private function creatorWizard(PDO $pdo,PackageStore $store,string $edition,array $capabilities,string $method,array $admin):void
    {
        $themeId=self::themeId($method==='POST'?($_POST['theme_id']??null):($_GET['theme']??null));
        $package=$store->previewableThemeGeneration($themeId,$edition,$capabilities);
        if ($package===null||$package['blueprint']===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        $blueprint=$package['blueprint'];$repository=new ThemeCustomizations($pdo);
        if ($method==='GET') {
            $token=$_GET['wizard']??null;
            if ($token===null) {
                $this->render(200,'Replace Creator Images',$this->wizardStart($themeId,(string)$package['manifest']['name']));return;
            }
            $state=$this->wizardState($token,(int)$admin['id'],$themeId,$blueprint,$pdo);
            $step=self::revision($_GET['step']??'1',1);
            if ($step>5||$step>(int)$state['highest_step']) throw new RuntimeException('Complete the earlier creator-image wizard steps first.');
            $this->render(200,'Replace Creator Images',$this->wizardPage($pdo,$themeId,(string)$package['manifest']['name'],$token,$step,$state,$blueprint));
            return;
        }
        $action=$_POST['wizard_action']??null;
        if (!is_string($action)) throw new RuntimeException('Choose a creator-image wizard action.');
        if ($action==='start') {
            $loaded=$repository->load($themeId,$blueprint);
            $base=ThemeCreatorBatch::withoutDemoAssignments($themeId,$blueprint,$loaded['customization']);
            $token=bin2hex(random_bytes(16));$now=time();
            $state=['admin_id'=>(int)$admin['id'],'theme_id'=>$themeId,'revision'=>(int)$loaded['revision'],
                'created_at'=>$now,'updated_at'=>$now,'highest_step'=>1,'asset_ids'=>[],
                'base'=>$base,'candidate'=>$base];
            $this->storeWizard($token,$state);$this->wizardRedirect($themeId,$token,1);return;
        }
        $token=$_POST['wizard']??null;
        $state=$this->wizardState($token,(int)$admin['id'],$themeId,$blueprint,$pdo);
        if ($action==='cancel') {
            unset($_SESSION[self::WIZARD_SESSION_KEY][$token]);
            header('Location: /admin/design/theme-slots?theme='.rawurlencode($themeId),true,303);return;
        }
        if ($action==='upload') {
            $uploads=$this->wizardUploads($_FILES['creator_cutouts']??null);
            if (count($state['asset_ids'])+count($uploads)>ThemeCreatorBatch::MAX_UPLOADS) throw new RuntimeException('A creator-image batch may contain at most eight uploads.');
            $public=($_POST['public_use_confirm']??null)==='1';
            if (!$public&&($_POST['public_use_confirm']??null)!==null) throw new RuntimeException('Invalid public-use confirmation.');
            foreach ($uploads as $upload) {
                $inspected=DesignImages::inspect($upload['tmp_name']);
                if (!in_array($inspected['mime'],['image/png','image/webp'],true)) throw new RuntimeException('Creator cutouts must be transparent PNG or WebP images.');
                $bytes=file_get_contents($upload['tmp_name']);
                if (!is_string($bytes)) throw new RuntimeException('Unable to inspect creator cutout bytes.');
                ThemeImagePolicy::inspect($bytes,'creator_cutout','assets/creator-cutout.'.$inspected['extension']);
            }
            $images=new DesignImages($this->root,$pdo);
            foreach ($uploads as $upload) $state['asset_ids'][]=$images->upload($upload,$public);
            $state['highest_step']=max(2,(int)$state['highest_step']);$state['updated_at']=time();
            $this->storeWizard($token,$state);$this->wizardRedirect($themeId,$token,2);return;
        }
        if ($action==='assign') {
            $selections=$_POST['assignments']??null;
            if (!is_array($selections)||array_is_list($selections)) throw new RuntimeException('Choose creator-image assignments.');
            $state['candidate']=ThemeCreatorBatch::assign($themeId,$blueprint,$state['base'],$selections,$state['asset_ids']);
            $this->assertCutoutAssignments($pdo,$state['candidate'],$blueprint);
            $state['highest_step']=max(3,(int)$state['highest_step']);$state['updated_at']=time();
            $this->storeWizard($token,$state);$this->wizardRedirect($themeId,$token,3);return;
        }
        if ($action==='adjust') {
            $state['candidate']=$this->wizardCustomizationFromPost($themeId,$blueprint,$state['candidate']);
            $this->assertCutoutAssignments($pdo,$state['candidate'],$blueprint);
            $state['highest_step']=max(4,(int)$state['highest_step']);$state['updated_at']=time();
            $this->storeWizard($token,$state);$this->wizardRedirect($themeId,$token,4);return;
        }
        if ($action==='review') {
            if ((int)$state['highest_step']<4) throw new RuntimeException('Complete responsive creator-image review first.');
            $state['highest_step']=5;$state['updated_at']=time();$this->storeWizard($token,$state);
            $this->wizardRedirect($themeId,$token,5);return;
        }
        if ($action==='save') {
            if (($_POST['confirm_private_save']??null)!=='1') throw new RuntimeException('Confirm saving this private creator-image draft.');
            $store->mutatePreviewableThemeCustomization(
                $themeId,$edition,$capabilities,
                function(array $lockedPackage,PDO $lockedPdo,ThemeCustomizationMutex $mutex)use($pdo,$themeId,$token,$admin):void{
                    if($lockedPdo!==$pdo)throw new RuntimeException('Theme customization database authority changed.');
                    $lockedBlueprint=$lockedPackage['blueprint'];
                    $lockedState=$this->wizardState($token,(int)$admin['id'],$themeId,$lockedBlueprint,$lockedPdo);
                    if((int)$lockedState['highest_step']<5)throw new RuntimeException('Complete creator-image review before saving.');
                    $candidate=ThemeCreatorBatch::withoutDemoAssignments($themeId,$lockedBlueprint,$lockedState['candidate']);
                    $this->assertCutoutAssignments($lockedPdo,$candidate,$lockedBlueprint);
                    (new ThemeCustomizations($lockedPdo))->saveWithMutex(
                        $mutex,$themeId,$candidate,(int)$lockedState['revision'],$lockedBlueprint,
                    );
                },
            );
            unset($_SESSION[self::WIZARD_SESSION_KEY][$token]);
            header('Location: /admin/design/theme-slots?theme='.rawurlencode($themeId).'&result=wizard-saved',true,303);return;
        }
        throw new RuntimeException('Unknown creator-image wizard action.');
    }

    private function wizardStart(string $themeId,string $name):string
    {
        $csrf=self::e(AdminSession::csrf());
        return '<section class="panel creator-wizard-intro"><p class="eyebrow">FIVE-STEP PRIVATE WORKFLOW</p><h2>'.self::e($name).'</h2>'
            .'<p>Upload several transparent creator cutouts, assign only signed blueprint roles, adjust each breakpoint, preview, then save one optimistic private draft. Demo cutouts are preview-only. Backgrounds, package bytes, activation and publication are not changed.</p>'
            .'<form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="wizard_action" value="start"><button class="install-button" type="submit">Start private replacement wizard</button></form>'
            .'<p><a href="/admin/design/theme-slots?theme='.rawurlencode($themeId).'">Return to Theme image slots</a></p></section>';
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $blueprint */
    private function wizardPage(PDO $pdo,string $themeId,string $name,string $token,int $step,array $state,array $blueprint):string
    {
        $csrf=self::e(AdminSession::csrf());$tokenEsc=self::e($token);$themeEsc=self::e($themeId);
        $labels=['Upload images','Assign slots','Adjust devices','Preview','Save draft'];
        $html='<section class="panel creator-wizard" data-creator-wizard><p class="eyebrow">FIVE-STEP PRIVATE WORKFLOW</p><div class="creator-wizard-heading"><div><h2>'.self::e($name).'</h2><p>Draft revision '.(int)$state['revision'].' remains unchanged until step 5.</p></div><a href="/admin/design/theme-slots?theme='.rawurlencode($themeId).'">Exit to slot editor</a></div><ol class="creator-wizard-progress" aria-label="Creator image replacement progress">';
        foreach ($labels as $index=>$label) {
            $number=$index+1;$class=$number===$step?' is-current':($number<$step?' is-complete':'');
            $html.='<li class="'.$class.'"'.($number===$step?' aria-current="step"':'').'><span>'.$number.'</span>'.self::e($label).'</li>';
        }
        $html.='</ol>';
        $hidden='<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.$themeEsc.'"><input type="hidden" name="wizard" value="'.$tokenEsc.'">';
        if ($step===1) {
            $html.='<h3>1. Upload creator images</h3><p>Select up to '.ThemeCreatorBatch::MAX_UPLOADS.' transparent PNG/WebP cutouts. Files are retained in private DesignImages storage; this step does not write a theme draft.</p>'
                .'<form method="post" action="/admin/design/theme-slots/creator-wizard" enctype="multipart/form-data" class="install-form" data-wizard-upload>'.$hidden.'<input type="hidden" name="wizard_action" value="upload">'
                .'<label>Transparent creator images <input name="creator_cutouts[]" type="file" accept="image/png,image/webp" multiple required></label>'
                .'<label><input type="checkbox" name="public_use_confirm" value="1"> Mark every image in this batch as non-explicit, rights-cleared and eligible for a future separately confirmed publication. Leave unchecked for private preview.</label>'
                .'<button class="install-button" type="submit">Upload batch and continue</button></form>';
        } elseif ($step===2) {
            $rows=$this->wizardAssetRows($pdo,$state['asset_ids']);
            $html.='<h3>2. Assign uploaded images</h3><p>Only creator roles declared by the freshly verified signed blueprint are available. One upload may be reused; signed backgrounds are not listed.</p><form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form">'.$hidden.'<input type="hidden" name="wizard_action" value="assign"><div class="creator-wizard-assignments">';
            foreach (ThemeCreatorBatch::positions($blueprint,$state['base'],count($rows)) as $position) {
                $current=$state['base']['slots'][$position['role']][$position['index']]['source']??null;
                $description=is_array($current)?(($current['kind']??null)==='design'?'uploaded image #'.(int)$current['asset_id']:'signed package image'):'no existing assignment';
                $nameField='assignments['.$position['role'].']['.$position['index'].']';
                $html.='<label>'.self::e($position['label']).'<small>Current: '.self::e($description).'</small><select name="'.$nameField.'" required><option value="keep">Keep current assignment</option><option value="none">No creator image</option>';
                foreach ($rows as $asset) $html.='<option value="design:'.(int)$asset['id'].'">Batch image #'.(int)$asset['id'].((int)$asset['public_ok']===1?' — public-safe':' — private preview').'</option>';
                $html.='</select></label>';
            }
            $html.='</div><button class="install-button" type="submit">Apply assignments and continue</button></form>';
        } elseif ($step===3) {
            $assignments=$this->wizardCreatorAssignments($blueprint,$state['candidate']);
            $html.='<h3>3. Adjust desktop, tablet and mobile</h3><p>Replacement keeps the prior transform and effects. Numeric fields are the authoritative no-JavaScript controls.</p><form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form">'.$hidden.'<input type="hidden" name="wizard_action" value="adjust"><div class="creator-wizard-adjustments">';
            if ($assignments===[]) $html.='<p>No creator images are assigned. Continue to verify the background-only result.</p>';
            foreach ($assignments as $item) $html.=$this->wizardAdjustmentCard($themeId,$blueprint,$item['role'],$item['index'],$item['assignment']);
            $html.='</div><button class="install-button" type="submit">Save adjustments in this wizard and preview</button></form>';
        } elseif ($step===4) {
            $assignments=$this->wizardCreatorAssignments($blueprint,$state['candidate']);
            $html.='<h3>4. Preview all responsive placements</h3><p>This authenticated preview reads only the in-session candidate. It does not save, publish or activate a theme.</p><div class="creator-wizard-preview-grid">';
            if ($assignments===[]) $html.='<p>No creator cutouts will be assigned; signed environment artwork remains intact.</p>';
            foreach ($assignments as $item) $html.=$this->wizardPreviewCards($themeId,$blueprint,$item['role'],$item['index'],$item['assignment']);
            $html.='</div><form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form">'.$hidden.'<input type="hidden" name="wizard_action" value="review"><button class="install-button" type="submit">Review final private draft</button></form>';
        } else {
            $assignments=$this->wizardCreatorAssignments($blueprint,$state['candidate']);
            $html.='<h3>5. Save one private draft</h3><p>This is the only step that writes m40 customization state. It uses optimistic revision '.(int)$state['revision'].' and never changes the published snapshot, active theme or page publication.</p><ul class="creator-wizard-review">';
            if ($assignments===[]) $html.='<li>Background-only creator presentation; no cutouts assigned.</li>';
            foreach ($assignments as $item) {
                $source=$item['assignment']['source'];
                $html.='<li><strong>'.self::e(self::label($item['role'])).'</strong> — '.(($source['kind']??null)==='design'?'uploaded image #'.(int)$source['asset_id']:'existing signed package image').'</li>';
            }
            $html.='</ul><form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form">'.$hidden.'<input type="hidden" name="wizard_action" value="save"><label><input type="checkbox" name="confirm_private_save" value="1" required> Save these creator assignments as one new private draft revision. Do not publish or activate anything.</label><button class="install-button" type="submit">Save private creator-image draft</button></form>';
        }
        $html.='<form method="post" action="/admin/design/theme-slots/creator-wizard" class="install-form creator-wizard-cancel">'.$hidden.'<input type="hidden" name="wizard_action" value="cancel"><button class="button-secondary" type="submit">Cancel wizard</button></form></section><script defer src="/assets/theme-creator-wizard.js"></script>';
        return $html;
    }

    /** @return list<array<string,mixed>> */
    private function wizardUploads(mixed $files):array
    {
        if (!is_array($files)||!is_array($files['name']??null)||!is_array($files['type']??null)
            ||!is_array($files['tmp_name']??null)||!is_array($files['error']??null)||!is_array($files['size']??null)) {
            throw new RuntimeException('Select one or more transparent PNG or WebP uploads.');
        }
        $count=count($files['name']);
        if ($count<1||$count>ThemeCreatorBatch::MAX_UPLOADS
            ||count($files['type'])!==$count||count($files['tmp_name'])!==$count
            ||count($files['error'])!==$count||count($files['size'])!==$count) {
            throw new RuntimeException('Select between one and eight creator images.');
        }
        $result=[];
        for ($index=0;$index<$count;++$index) {
            $upload=['name'=>$files['name'][$index]??null,'type'=>$files['type'][$index]??null,
                'tmp_name'=>$files['tmp_name'][$index]??null,'error'=>$files['error'][$index]??null,
                'size'=>$files['size'][$index]??null];
            if (!is_string($upload['name'])||!is_string($upload['type'])||!is_string($upload['tmp_name'])
                ||!is_int($upload['error'])||!is_int($upload['size'])||$upload['error']!==UPLOAD_ERR_OK
                ||!is_uploaded_file($upload['tmp_name'])) {
                throw new RuntimeException('Every creator image must be a valid completed upload.');
            }
            $result[]=$upload;
        }
        return $result;
    }

    /** @param list<int> $ids @return list<array<string,mixed>> */
    private function wizardAssetRows(PDO $pdo,array $ids):array
    {
        $repository=new DesignRepository($pdo);$result=[];$seen=[];
        foreach ($ids as $id) {
            if (!is_int($id)||$id<1||isset($seen[$id])) throw new RuntimeException('Private creator-image batch state is invalid.');
            $row=$repository->asset($id);
            if (!is_array($row)) throw new RuntimeException('A private creator image is no longer available.');
            $this->assertDesignCutout($row);$result[]=$row;$seen[$id]=true;
        }
        return $result;
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $customization
     * @return list<array{role:string,index:int,assignment:array<string,mixed>}>
     */
    private function wizardCreatorAssignments(array $blueprint,array $customization):array
    {
        $result=[];
        foreach (ThemeCreatorBatch::slots($blueprint) as $role=>$slot) {
            foreach (($customization['slots'][$role]??[]) as $index=>$assignment) {
                if (is_array($assignment)) $result[]=['role'=>$role,'index'=>(int)$index,'assignment'=>$assignment];
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $candidate @return array<string,mixed> */
    private function wizardCustomizationFromPost(string $themeId,array $blueprint,array $candidate):array
    {
        $posted=$_POST['cutouts']??null;$assignments=$this->wizardCreatorAssignments($blueprint,$candidate);
        if (!is_array($posted)||array_is_list($posted)) {
            if ($assignments===[]&&$posted===null) return $candidate;
            throw new RuntimeException('Invalid responsive creator-image form.');
        }
        $expected=[];
        foreach ($assignments as $item) $expected[$item['role']][$item['index']]=true;
        foreach ($posted as $role=>$items) {
            if (!is_string($role)||!isset($expected[$role])||!is_array($items)) throw new RuntimeException('Unknown responsive creator slot.');
            foreach ($items as $index=>$item) if (!isset($expected[$role][(int)$index])||!is_array($item)) throw new RuntimeException('Unknown responsive creator slot.');
        }
        foreach ($assignments as $item) {
            $role=$item['role'];$index=$item['index'];$values=$posted[$role][$index]??null;
            if (!is_array($values)||array_is_list($values)) throw new RuntimeException('Complete every responsive creator-image control.');
            $responsive=[];
            foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
                $responsive[$breakpoint]=[
                    'x'=>self::postedInt($values,$breakpoint.'_x'),'y'=>self::postedInt($values,$breakpoint.'_y'),
                    'scale'=>self::postedInt($values,$breakpoint.'_scale'),'layer'=>self::postedInt($values,$breakpoint.'_layer'),
                    'alignment'=>self::postedEnum($values,$breakpoint.'_alignment',['start','center','end']),
                    'visible'=>self::postedEnum($values,$breakpoint.'_visible',['0','1'])==='1',
                ];
            }
            $candidate['slots'][$role][$index]=['source'=>$item['assignment']['source'],'responsive'=>$responsive,'effects'=>[
                'opacity'=>self::postedInt($values,'opacity'),'brightness'=>self::postedInt($values,'brightness'),
                'contrast'=>self::postedInt($values,'contrast'),'shadow'=>self::postedEnum($values,'shadow',['none','soft','strong']),
                'glow'=>self::postedEnum($values,'glow',['none','soft','strong']),
                'outline'=>self::postedEnum($values,'outline',['none','light','dark','accent']),
                'soft_fade'=>self::postedEnum($values,'soft_fade',['none','soft','strong']),
            ]];
            if (isset($item['assignment']['editor'])) $candidate['slots'][$role][$index]['editor']=$item['assignment']['editor'];
        }
        return ThemeCustomization::decode($candidate,$themeId,$blueprint);
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $assignment */
    private function wizardAdjustmentCard(string $themeId,array $blueprint,string $role,int $index,array $assignment):string
    {
        $base='cutouts['.$role.']['.$index.']';$id='wizard-'.str_replace('_','-',$role).'-'.$index;
        $preview=$this->wizardPreviewUrl($themeId,$blueprint,$role,$assignment);
        $html='<article class="creator-wizard-card" data-wizard-adjustment><header><div><span class="theme-slot-kind">Creator cutout</span><h4>'.self::e(self::label($role)).'</h4></div><label>Live preview device<select data-wizard-device><option value="desktop">Desktop</option><option value="tablet">Tablet</option><option value="mobile">Mobile</option></select></label></header>'
            .'<div class="theme-slot-thumb" data-wizard-stage><img src="'.self::e($preview).'" alt="Private creator image preview" data-wizard-image></div><div class="theme-breakpoint-grid">';
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
            $transform=$assignment['responsive'][$breakpoint];$prefix=$base.'['.$breakpoint.'_';
            $html.='<fieldset data-wizard-breakpoint="'.$breakpoint.'"><legend>'.ucfirst($breakpoint).'</legend>'
                .$this->number($prefix.'x]',$id.'-'.$breakpoint.'-x','Horizontal X',(int)$transform['x'],-100,200)
                .$this->number($prefix.'y]',$id.'-'.$breakpoint.'-y','Vertical Y',(int)$transform['y'],-100,200)
                .$this->number($prefix.'scale]',$id.'-'.$breakpoint.'-scale','Scale %',(int)$transform['scale'],10,300)
                .$this->number($prefix.'layer]',$id.'-'.$breakpoint.'-layer','Layer',(int)$transform['layer'],-100,100)
                .'<label>Focal alignment<select name="'.$prefix.'alignment]">';
            foreach (['start','center','end'] as $alignment) $html.='<option value="'.$alignment.'"'.($transform['alignment']===$alignment?' selected':'').'>'.ucfirst($alignment).'</option>';
            $html.='</select></label><label>Visibility<select name="'.$prefix.'visible]"><option value="1"'.($transform['visible']?' selected':'').'>Visible</option><option value="0"'.(!$transform['visible']?' selected':'').'>Hidden</option></select></label></fieldset>';
        }
        $effects=$assignment['effects'];$html.='</div><details><summary>Image effects</summary><div class="theme-effects-grid">'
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

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $assignment */
    private function wizardPreviewCards(string $themeId,array $blueprint,string $role,int $index,array $assignment):string
    {
        $url=$this->wizardPreviewUrl($themeId,$blueprint,$role,$assignment);
        $html='<section class="creator-wizard-preview-set"><h4>'.self::e(self::label($role)).'</h4><div>';
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
            $transform=$assignment['responsive'][$breakpoint];$effects=$assignment['effects'];
            $html.='<article class="creator-wizard-device-preview" data-wizard-static-preview data-x="'.(int)$transform['x'].'" data-y="'.(int)$transform['y'].'" data-scale="'.(int)$transform['scale'].'" data-visible="'.($transform['visible']?'1':'0').'" data-opacity="'.(int)$effects['opacity'].'" data-brightness="'.(int)$effects['brightness'].'" data-contrast="'.(int)$effects['contrast'].'"><h5>'.ucfirst($breakpoint).'</h5><div class="theme-slot-thumb"><img src="'.self::e($url).'" alt="'.self::e(self::label($role).' '.$breakpoint.' preview').'" data-wizard-image></div><dl><div><dt>X / Y</dt><dd>'.(int)$transform['x'].' / '.(int)$transform['y'].'</dd></div><div><dt>Scale</dt><dd>'.(int)$transform['scale'].'%</dd></div><div><dt>Layer</dt><dd>'.(int)$transform['layer'].'</dd></div><div><dt>Visibility</dt><dd>'.($transform['visible']?'Visible':'Hidden').'</dd></div></dl></article>';
        }
        return $html.'</div></section>';
    }

    /** @param array<string,mixed> $blueprint @param array<string,mixed> $assignment */
    private function wizardPreviewUrl(string $themeId,array $blueprint,string $role,array $assignment):string
    {
        $source=$assignment['source']??[];
        if (($source['kind']??null)==='design') return '/admin/design/asset/'.(int)$source['asset_id'];
        if (($source['kind']??null)==='package'&&is_string($source['asset']??null)) {
            $slot=$this->slotMap($blueprint)[$role]??null;
            foreach (($slot['package_assets']??[]) as $asset) {
                if ($asset['path']===$source['asset']&&!str_starts_with($asset['key'],'demo-')) {
                    return '/admin/design/theme-slots/package-asset/'.rawurlencode($asset['key']).'?theme='.rawurlencode($themeId);
                }
            }
        }
        throw new RuntimeException('Creator image preview is unavailable.');
    }

    /** @param array<string,mixed> $blueprint @return array<string,mixed> */
    private function wizardState(mixed $token,int $adminId,string $themeId,array $blueprint,PDO $pdo):array
    {
        if (!is_string($token)||preg_match('/^[a-f0-9]{32}$/D',$token)!==1) throw new RuntimeException('Creator-image wizard session is invalid.');
        $state=$_SESSION[self::WIZARD_SESSION_KEY][$token]??null;$now=time();
        if (!is_array($state)||($state['admin_id']??null)!==$adminId||($state['theme_id']??null)!==$themeId
            ||!is_int($state['revision']??null)||$state['revision']<0||!is_int($state['created_at']??null)
            ||!is_int($state['updated_at']??null)||$state['created_at']>$now||$state['updated_at']>$now
            ||$now-$state['updated_at']>self::WIZARD_TTL||!is_int($state['highest_step']??null)
            ||$state['highest_step']<1||$state['highest_step']>5||!is_array($state['asset_ids']??null)
            ||count($state['asset_ids'])>ThemeCreatorBatch::MAX_UPLOADS||!is_array($state['base']??null)||!is_array($state['candidate']??null)) {
            unset($_SESSION[self::WIZARD_SESSION_KEY][$token]);
            throw new RuntimeException('Creator-image wizard expired or is invalid. Start again.');
        }
        $state['base']=ThemeCreatorBatch::withoutDemoAssignments($themeId,$blueprint,$state['base']);
        $state['candidate']=ThemeCreatorBatch::withoutDemoAssignments($themeId,$blueprint,$state['candidate']);
        $this->wizardAssetRows($pdo,$state['asset_ids']);
        return $state;
    }

    /** @param array<string,mixed> $state */
    private function storeWizard(string $token,array $state):void
    {
        $now=time();$all=$_SESSION[self::WIZARD_SESSION_KEY]??[];
        if (!is_array($all)) $all=[];
        foreach ($all as $key=>$candidate) {
            if (!is_string($key)||!is_array($candidate)||!is_int($candidate['updated_at']??null)
                ||$candidate['updated_at']>$now||$now-$candidate['updated_at']>self::WIZARD_TTL) unset($all[$key]);
        }
        $all[$token]=$state;
        uasort($all,static fn(array $a,array $b):int=>($b['updated_at']??0)<=>($a['updated_at']??0));
        $_SESSION[self::WIZARD_SESSION_KEY]=array_slice($all,0,3,true);
    }

    private function wizardRedirect(string $themeId,string $token,int $step):void
    {
        header('Location: /admin/design/theme-slots/creator-wizard?theme='.rawurlencode($themeId).'&wizard='.rawurlencode($token).'&step='.$step,true,303);
    }

    /** @param list<string> $capabilities */
    private function canvas(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themeId=self::themeId($_GET['theme']??null);$pageId=self::studioCanvasPage($_GET['page']??null);
        $generation=ThemeVerifiedGeneration::preview($this->root,$themeId,$edition,$capabilities);
        if ($generation===null||$generation->blueprint()===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        if ($pageId==='signin') {
            $this->shellCanvasHeaders();
            $identity=ThemePublicComposition::credentialIdentity($themeId);
            $sample='<p class="intro">This inert preview contains no account data and cannot submit credentials.</p>'
                .'<section class="panel theme-studio-credential-sample" aria-label="Inert member sign-in preview">'
                .'<label>Email <input type="email" value="" disabled autocomplete="off"></label>'
                .'<label>Password <input type="password" value="" disabled autocomplete="off"></label>'
                .'<button class="install-button" type="button" disabled>Sign in</button></section>';
            echo Layout::member('Member sign in',$sample,false,false,false,$identity,true);
            return;
        }
        if ($pageId==='global_footer') {
            $this->shellCanvasHeaders();
            $siteName=(string)($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key='site_name'")->fetchColumn()?:'Adult Core');
            $footer=GlobalVisualLayouts::installed($pdo)
                ?(new GlobalVisualLayouts($pdo))->load('footer')
                :['revision'=>0,'layout'=>VisualLayout::empty()];
            $designs=new DesignRepository($pdo);$assetIds=[];
            foreach (VisualLayoutPublication::imageIds($footer['layout']) as $assetId) {
                if (is_array($designs->asset($assetId))) $assetIds[]=$assetId;
            }
            echo Layout::themeStudioFooterPreview($siteName,$themeId,$footer['layout'],$assetIds,(int)$footer['revision']);
            return;
        }
        $blueprint=$generation->blueprint();
        $state=(new ThemeCustomizations($pdo))->load($themeId,$blueprint);
        $customization=$this->uploadedReplacement($pdo,$themeId,$blueprint,$state['customization'])
            ??$state['customization'];
        $designs=new DesignRepository($pdo);
        $presentation=ThemePublicPresentation::composeStudio(
            $generation,$pageId,$customization,
            static fn(int $id):bool=>is_array($designs->asset($id)),
        );
        $defaults=[
            'home'=>['Home','Welcome to the private theme canvas.'],
            'galleries'=>['Galleries','Public gallery copy appears here when the page owner creates it.'],
            'videos'=>['Videos','Public video copy appears here without exposing private member media.'],
            'about'=>['About','Public creator profile copy appears here.'],
            'updates'=>['Updates','Public updates appear here only after their own publication workflow.'],
            'membership'=>['Membership','Review the public membership information supplied by this site owner.'],
            'contact'=>['Contact and support','Use the site owner’s published contact and support information.'],
            'legal_safety'=>['Legal and safety','Privacy, terms, support and reporting remain core-owned routes.'],
        ];
        $q=$pdo->prepare('SELECT id,title,body,status FROM ac_pages WHERE slug=? LIMIT 1');$q->execute([$pageId]);
        $page=$q->fetch(PDO::FETCH_ASSOC);$title=$defaults[$pageId][0];$body=$defaults[$pageId][1];
        if (is_array($page)) {$title=(string)$page['title'];$body=(string)$page['body'];}
        $siteName=(string)($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key='site_name'")->fetchColumn()?:'Adult Core');
        $pages=new PageRepository($pdo);$menu=$pages->publishedMenu();
        $publishedNavigation=VisualNavigation::installed($pdo)?(new VisualNavigation($pdo))->published():null;
        if (is_array($publishedNavigation['items']??null)) $menu=$publishedNavigation['items'];
        $design=[
            'navigation_settings'=>is_array($publishedNavigation['settings']??null)
                ?$publishedNavigation['settings']:VisualNavigation::defaultSettings(),
            'member_authenticated'=>false,
        ];
        if ($presentation!==null) $design['theme_public_presentation']=$presentation;
        if ($pageId==='membership') {
            $design['public_membership_names']=[];
            if (PublicMembershipSchema::installed($pdo)) {
                try {$design['public_membership_names']=(new PublicMembership($pdo))->publishedNames();} catch (Throwable) {}
            }
        }
        if (in_array($pageId,PublicTeasers::SECTIONS,true)) {
            $design['public_teasers']=[];
            if (PublicTeaserSchema::installed($pdo)) {
                try {$design['public_teasers']=(new PublicTeasers($this->root,$pdo))->published($pageId);} catch (Throwable) {}
            }
        }
        if (in_array($pageId,PublicCatalogs::SECTIONS,true)) {
            $design['public_catalog_active']=false;
            $design['public_catalog']=PublicCatalogs::presentation(null);
            if (PublicCatalogSchema::installed($pdo)) {
                $design['public_catalog_active']=true;
                try {$design['public_catalog']=PublicCatalogs::presentation(
                    (new PublicCatalogs($this->root,$pdo))->published($pageId),
                );} catch (Throwable) {}
            }
        }
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
        header('X-Frame-Options: SAMEORIGIN');
        echo Layout::site(
            $title,$body,$menu,$siteName,$pageId==='home',$design,true,$pageId,null,null,
            '/admin/design/theme-slots?theme='.rawurlencode($themeId).'&page='.rawurlencode($pageId),
            'PRIVATE THEME CANVAS — PAGE CONTENT IS READ-ONLY',true,
        );
    }

    /** @param list<string> $capabilities */
    private function canvasCss(PDO $pdo,PackageStore $store,string $edition,array $capabilities):void
    {
        $themeId=self::themeId($_GET['theme']??null);$pageId=self::publicCanvasPage($_GET['page']??null);
        $generation=ThemeVerifiedGeneration::preview($this->root,$themeId,$edition,$capabilities);
        if ($generation===null||$generation->blueprint()===[]) throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
        $state=(new ThemeCustomizations($pdo))->load($themeId,$generation->blueprint());
        $designs=new DesignRepository($pdo);
        $presentation=ThemePublicPresentation::composeStudio(
            $generation,$pageId,$state['customization'],
            static fn(int $id):bool=>is_array($designs->asset($id)),
        );
        header('Content-Type: text/css; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
        echo $presentation===null?'':ThemePublicPresentation::css($presentation);
    }

    /** @param list<string> $capabilities */
    /** @param list<string> $capabilities @param array{id:int,email:string,role:string} $admin */
    private function page(PDO $pdo,PackageStore $store,string $edition,array $capabilities,array $admin):void
    {
        $pageId=self::studioCanvasPage($_GET['page']??null);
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
            $html.='<a class="button-secondary'.($current?' is-current':'').'" href="/admin/design/theme-slots?theme='.rawurlencode($theme['id']).'&amp;page='.rawurlencode($pageId).'"'.($current?' aria-current="page"':'').'>'.self::e($theme['name']).'</a>';
        }
        $html.='</nav>';
        if ($selected===null) {$this->render(200,'Theme image slots',$html);return;}
        if (in_array($pageId,self::SHELL_PAGES,true)) {
            $html.=$this->shellEditor($selected['id'],$selected['name'],$pageId);
            $this->render(200,'Theme shell preview',$html);return;
        }
        $repository=new ThemeCustomizations($pdo);
        $state=$repository->load($selected['id'],$selected['blueprint']);
        $customization=$state['customization'];
        $uploaded=$this->uploadedReplacement($pdo,$selected['id'],$selected['blueprint'],$customization);
        if ($uploaded!==null) $customization=$uploaded;
        $result=$_GET['result']??null;
        $notice=match($result){
            'saved'=>'Private theme customization draft saved.',
            'wizard-saved'=>'Creator-image batch saved as one new private draft. The published snapshot, active theme and pages were not changed.',
            'restored'=>'Earlier customization restored as a new private draft.',
            'published'=>'Saved customization snapshot published for the bounded public presentation. Theme activation and page publication remain separate.',
            'unpublished'=>'Published customization snapshot removed; the private draft remains.',
            default=>$uploaded!==null?'Creator image uploaded privately and placed in the selected slot for review. Save the draft to keep the replacement.':'',
        };
        if ($notice!=='') $html.='<p role="status">'.self::e($notice).'</p>';
        $onboarding=($_GET['onboarding']??null)==='creator-images';
        $preview=($_GET['preview_cutouts']??null)==='without'?'without':'with';
        $coreFragment='';$coreEditorKind=null;$openCoreEditor=false;
        if(in_array($pageId,PublicCatalogs::SECTIONS,true)&&PublicCatalogSchema::installed($pdo)){
            $catalogState=(new PublicCatalogs($this->root,$pdo))->state((int)$admin['id'],$pageId);
            $catalogResult=$_GET['catalog_result']??null;
            if(!is_string($catalogResult)||!in_array($catalogResult,['draft','published','unpublished'],true))$catalogResult=null;
            $coreFragment=(new PublicCatalogController($this->root))->editorFragment(
                $catalogState,true,['kind'=>'theme-studio','theme_id'=>$selected['id']],$catalogResult,
            );
            $coreEditorKind='public-catalogs';
            $openCoreEditor=($_GET['core_editor']??null)===$coreEditorKind;
        }elseif($pageId==='updates'&&PublicTeaserSchema::installed($pdo)){
            $teaserState=(new PublicTeasers($this->root,$pdo))->state((int)$admin['id'],$pageId);
            $teaserResult=$_GET['teaser_result']??null;
            if(!is_string($teaserResult)||!in_array($teaserResult,['draft','published','unpublished'],true))$teaserResult=null;
            $coreFragment=(new PublicTeaserController($this->root))->editorFragment(
                $teaserState,true,['kind'=>'theme-studio','theme_id'=>$selected['id']],$teaserResult,
            );
            $coreEditorKind='public-teasers';
            $openCoreEditor=($_GET['core_editor']??null)===$coreEditorKind;
        }
        $html.=$this->editor($pdo,$selected['id'],$selected['name'],$selected['blueprint'],$customization,$state,
            $onboarding,$preview,$pageId,$coreFragment,$coreEditorKind,$openCoreEditor);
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
            ||!is_array($slotDefinition=ThemePackageBlueprint::slotDefinition($role))
            ||$slotDefinition['type']!=='creator_cutout'
            ||($slotDefinition['cardinality']==='single'&&$position!==0)) return null;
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
    private function editor(PDO $pdo,string $themeId,string $name,array $blueprint,array $customization,array $state,
                            bool $onboarding,string $previewMode,string $pageId,string $coreFragment='',?string $coreEditorKind=null,
                            bool $openCoreEditor=false):string
    {
        $slots=$this->slotMap($blueprint);$designs=new DesignRepository($pdo);$assets=$designs->assets();
        $listed=array_fill_keys(array_map(static fn(array $asset):int=>(int)$asset['id'],$assets),true);
        foreach (ThemeCustomization::designAssetIds($customization) as $assetId) {
            if (isset($listed[$assetId])) continue;
            $asset=$designs->asset($assetId);
            if (is_array($asset)) {$assets[]=$asset;$listed[$assetId]=true;}
        }
        $csrf=self::e(AdminSession::csrf());$hidden=$previewMode==='without';
        $canvasQuery='theme='.rawurlencode($themeId).'&page='.rawurlencode($pageId);
        $uploaded=$_GET['uploaded_asset']??null;$replaceRole=$_GET['replace_role']??null;$replaceIndex=$_GET['replace_index']??null;
        if (is_string($uploaded)&&preg_match('/^[1-9][0-9]{0,17}$/D',$uploaded)===1
            &&is_string($replaceRole)&&ThemePackageBlueprint::slotDefinition($replaceRole)!==null
            &&is_string($replaceIndex)&&preg_match('/^[0-7]$/D',$replaceIndex)===1) {
            $canvasQuery.='&uploaded_asset='.rawurlencode($uploaded).'&replace_role='.rawurlencode($replaceRole)
                .'&replace_index='.rawurlencode($replaceIndex);
        }
        $pageLabels=self::studioPageLabels();
        $hasDemoInventory=false;$hasTransientDemo=false;
        foreach ($slots as $role=>$slot) {
            if (($slot['type']??null)!=='creator_cutout') continue;
            $hasDemoCutout=false;
            foreach (($slot['package_assets']??[]) as $item) {
                if (($item['demo']??false)===true) {$hasDemoCutout=true;break;}
            }
            if (!$hasDemoCutout) continue;
            $hasDemoInventory=true;
            $assignments=$customization['slots'][$role]??[];
            $limit=max(count($assignments),$slot['cardinality']==='single'?1:0);
            if ($limit<($slot['cardinality']==='single'?1:8)) ++$limit;
            for ($index=0;$index<$limit;++$index) {
                if (($assignments[$index]['source']['kind']??'none')==='none') {$hasTransientDemo=true;break 2;}
            }
        }
        $demoVisible=$previewMode==='with'&&$hasTransientDemo;
        $demoNotice=$hasDemoInventory
            ?'<p class="theme-demo-preview-notice" data-demo-preview-notice'.($demoVisible?'':' hidden').'><strong>Preview-only demo;</strong> no creator image is assigned to these demo layers, and demo artwork is never published automatically.</p>':'';
        $html=$onboarding?$this->onboarding($themeId,$blueprint,$customization):'';
        $html.='<div class="theme-slot-workspace'.($hidden?' hide-creator-cutouts':'').'" data-theme-slot-editor data-initial-cutouts="'.($hidden?'without':'with').'"'
            .($coreFragment!==''?' data-core-editor-kind="'.self::e((string)$coreEditorKind).'" data-core-editor-section="'.self::e($pageId).'"':'')
            .($openCoreEditor?' data-initial-core-editor="'.self::e((string)$coreEditorKind).'"':'').'>'
            .'<header class="panel theme-studio-topbar"><div><span class="eyebrow">SIGNED THEME / PRIVATE DRAFT</span><h2>'.self::e($name).'</h2><small>'.self::e($pageLabels[$pageId]).' canvas · revision '.(int)$state['revision'].'</small></div>'
            .'<form method="get" action="/admin/design/theme-slots" class="theme-studio-page-picker"><input type="hidden" name="theme" value="'.self::e($themeId).'"><label for="theme-studio-page">Current page</label><select id="theme-studio-page" name="page" data-studio-page-picker>'
            .implode('',array_map(static fn(string $id,string $label):string=>'<option value="'.self::e($id).'"'.($id===$pageId?' selected':'').'>'.self::e($label).'</option>',array_keys($pageLabels),$pageLabels))
            .'</select><button type="submit" class="button-secondary">Load page</button></form>'
            .'<div class="theme-studio-device-switcher" role="group" aria-label="Canvas preview device"><button type="button" class="button-secondary is-current" data-studio-device="desktop" aria-pressed="true">Desktop</button><button type="button" class="button-secondary" data-studio-device="tablet" aria-pressed="false">Tablet</button><button type="button" class="button-secondary" data-studio-device="mobile" aria-pressed="false">Mobile</button></div>'
            .'<div class="theme-slot-toolbar"><button type="button" class="button-secondary" data-slot-undo disabled>Undo</button>'
            .'<button type="button" class="button-secondary" data-slot-redo disabled>Redo</button>'
            .'<button type="button" class="button-secondary" data-studio-preview aria-pressed="false">Preview page</button>'
            .'<button type="button" class="button-secondary" data-toggle-cutouts aria-pressed="'.($hidden?'true':'false').'">'.($hidden?'Show creator cutouts':'Preview without creator cutouts').'</button>'
            .'<a class="button-secondary" href="#theme-draft-history">History</a><a class="button-secondary" href="#theme-studio-help">Help</a><a class="button-secondary" href="/admin/design">Exit editor</a>'
            .'<button class="install-button" type="submit" form="theme-slot-form">Save draft</button><a class="button-secondary" href="#theme-customization-publication">Publish…</a></div></header>'
            .'<aside class="panel theme-studio-left" aria-label="Design Studio structure"><nav class="theme-studio-tabs" aria-label="Design Studio panels"><a href="/admin/pages">Pages</a><a href="/admin/design#visual-layout">Sections</a><button type="button" class="is-current" data-studio-panel="layers" aria-pressed="true">Layers</button><button type="button" data-studio-panel="images" aria-pressed="false">Images</button><a href="/admin/packages">Themes</a><a href="/admin/design#visual-layout">Templates</a></nav>'
            .'<section data-studio-panel-content="layers"><h3>Page layers</h3><p>Core components keep their existing publication authority. Select an available public component for contextual editing, or a declared image child for its canonical theme slot.</p><ol class="theme-page-layer-tree" data-layer-panel>'.$this->componentLayers($blueprint,$pageId,$coreEditorKind).'</ol></section>'
            .'<section data-studio-panel-content="images" hidden><h3>Image slots</h3><p>Background artwork and replaceable creator images stay independent.</p><div data-slot-inventory></div></section></aside>'
            .'<section class="panel theme-slot-main">'
            .'<div class="theme-slot-heading"><div><span class="eyebrow">LIVE PRIVATE PAGE CANVAS</span><h3>'.self::e($pageLabels[$pageId]).'</h3><p>The real core-owned page composition is read-only except for declared background and creator image slots. Click an image in the page, drag its handles, or use the inspector. Changes remain private until saved.</p>'.$demoNotice.'</div></div>'
            .'<div class="theme-page-canvas-viewport" data-theme-page-canvas-viewport><div class="theme-page-canvas-scale" data-theme-page-canvas-scale><iframe title="Private '.self::e($pageLabels[$pageId]).' theme canvas" src="/admin/design/theme-slots/canvas?'.self::e($canvasQuery).'" data-theme-page-canvas width="1280" height="760" sandbox="allow-same-origin allow-scripts"></iframe></div></div>'
            .'<p class="theme-page-canvas-note">Page copy and core components are previewed read-only. Use the linked Pages, Layout, Navigation, Membership or Public teaser tools to change their own private drafts.</p>'
            .'<form id="theme-slot-form" method="post" action="/admin/design/theme-slots" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.self::e($themeId).'">'
            .'<input type="hidden" name="canvas_page" value="'.self::e($pageId).'"><input type="hidden" name="theme_slot_action" value="save"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<details class="theme-slot-canonical-controls"><summary>All canonical image-slot controls</summary><p>These structured controls are the no-JavaScript fallback and the exact values saved to the private m40 draft.</p><div data-slot-groups>';
        foreach (['background'=>'Background and environment artwork','creator_cutout'=>'Replaceable creator images'] as $type=>$heading) {
            $html.='<section class="theme-slot-group" data-slot-type="'.$type.'"><div><h3>'.$heading.'</h3><p>'.($type==='background'
                ?'Environment layers remain independent and are not removed when creator images change.'
                :'Transparent creator cutouts can be replaced or removed without changing background assignments.').'</p></div>';
            foreach ($slots as $role=>$slot) {
                if ($slot['type']!==$type) continue;
                $assignments=$customization['slots'][$role]??[];
                $minimum=$this->defaultControlCount($slot);
                $controls=max(count($assignments),$minimum);
                for ($index=0;$index<$controls;++$index) {
                    $assignment=$assignments[$index]??(['source'=>['kind'=>'none']]+$this->defaultAssignment($slot));
                    $html.=$this->assignment($role,$slot,$index,$assignment,$assets,!isset($assignments[$index]),$themeId,$previewMode==='with');
                }
                if ($controls<($slot['cardinality']==='single'?1:8)) {
                    $html.=$this->assignment($role,$slot,$controls,['source'=>['kind'=>'none']]+$this->defaultAssignment($slot),$assets,true,$themeId,$previewMode==='with');
                }
                if ($slot['cardinality']==='list') $html.='<button type="button" class="button-secondary slot-add-assignment" data-add-slot="'.self::e($role).'">Add another '.self::e(self::label($role)).'</button>';
            }
            $html.='</section>';
        }
        $html.='</div></details><p role="status" aria-live="polite" data-slot-status>Changes are private until saved. Publication uses only the last saved draft.</p>'
            .'<button class="install-button theme-studio-fallback-save" type="submit">Save private theme draft</button></form></section>'
            .'<aside class="panel theme-studio-properties" aria-label="Selected layer properties">'
            .'<div data-layer-inspector'.($openCoreEditor?' hidden':'').'><p class="eyebrow">SELECTED LAYER</p><h2 data-inspector-title>Choose a layer</h2><p data-inspector-help>Select a layer in the canvas or Layers panel. Creator Cutout means an image layered over the signed environment; replacing it never changes the background.</p>'
            .'<label for="studio-inspector-label">Layer display name<input id="studio-inspector-label" type="text" maxlength="80" data-inspector-label aria-describedby="studio-inspector-label-help"></label><small id="studio-inspector-label-help">A private Studio label only; it never changes signed slot identity or public text.</small>'
            .'<div class="theme-studio-quick-actions" data-inspector-actions><button type="button" class="button-secondary" data-inspector-action="replace">Replace image</button><button type="button" class="button-secondary" data-inspector-action="duplicate">Duplicate</button><button type="button" class="button-secondary" data-inspector-action="visibility">Hide</button><button type="button" class="button-secondary" data-inspector-action="delete">Delete</button><button type="button" class="button-secondary" data-inspector-action="forward">Bring forward</button><button type="button" class="button-secondary" data-inspector-action="backward">Send backward</button><button type="button" class="button-secondary" data-inspector-action="lock" aria-pressed="false">Lock editing</button></div>'
            .'<section class="theme-studio-background-editor" data-background-inspector hidden><p class="eyebrow">BACKGROUND ARTWORK</p><h3>Scene source</h3><p>Choose the signed theme scene, another declared package image, or an uploaded Design Studio image. Creator cutouts and decorative overlays are unchanged.</p>'
            .'<div class="theme-studio-background-preview" data-background-inspector-preview><span>Select a background layer</span></div><p class="muted" data-background-source-status>Theme default</p>'
            .'<label for="studio-background-source">Artwork source<select id="studio-background-source" data-inspector-source-kind><option value="none">Signed theme default</option><option value="package">Signed package artwork</option><option value="design">Uploaded Design Studio image</option></select></label>'
            .'<label for="studio-background-package">Signed artwork<select id="studio-background-package" data-inspector-package-asset><option value="">Choose signed artwork</option></select></label>'
            .'<label for="studio-background-design">Uploaded image<select id="studio-background-design" data-inspector-design-asset><option value="">Choose uploaded image</option></select></label>'
            .'<div class="theme-studio-background-actions"><button type="button" class="button-secondary" data-background-source-action="none">Use theme default</button><button type="button" class="button-secondary" data-background-source-action="package">Use signed artwork</button><button type="button" class="button-secondary" data-background-source-action="design">Use uploaded image</button></div>'
            .'<p class="muted">Need another people-free scene? <a href="/admin/design#design-image-upload">Upload a rights-cleared background</a>, then return here. Uploading never publishes or replaces signed package bytes.</p></section>'
            .'<fieldset class="theme-studio-inspector-grid" data-inspector-controls disabled><legend>Device placement</legend>'
            .$this->inspectorNumber('x','studio-inspector-x','Horizontal X',0,-100,200)
            .$this->inspectorNumber('y','studio-inspector-y','Vertical Y',0,-100,200)
            .$this->inspectorNumber('scale','studio-inspector-scale','Scale %',100,10,300)
            .$this->inspectorNumber('layer','studio-inspector-layer','Layer order',0,-100,100)
            .'<label>Focal alignment<select id="studio-inspector-alignment" data-inspector-field="alignment"><option value="start">Start</option><option value="center">Center</option><option value="end">End</option></select></label><label>Visibility<select id="studio-inspector-visible" data-inspector-field="visible"><option value="1">Visible</option><option value="0">Hidden</option></select></label></fieldset>'
            .'<fieldset class="theme-studio-inspector-grid" data-inspector-effects disabled><legend>Creator image style</legend>'
            .$this->inspectorNumber('opacity','studio-inspector-opacity','Opacity %',100,0,100)
            .$this->inspectorNumber('brightness','studio-inspector-brightness','Brightness %',100,0,200)
            .$this->inspectorNumber('contrast','studio-inspector-contrast','Contrast %',100,0,200)
            .'<label>Shadow<select id="studio-inspector-shadow" data-inspector-field="shadow"><option value="none">None</option><option value="soft">Soft</option><option value="strong">Strong</option></select></label><label>Glow<select id="studio-inspector-glow" data-inspector-field="glow"><option value="none">None</option><option value="soft">Soft</option><option value="strong">Strong</option></select></label><label>Edge outline<select id="studio-inspector-outline" data-inspector-field="outline"><option value="none">None</option><option value="light">Light</option><option value="dark">Dark</option><option value="accent">Accent</option></select></label><label>Soft fade<select id="studio-inspector-soft-fade" data-inspector-field="soft_fade"><option value="none">None</option><option value="soft">Soft</option><option value="strong">Strong</option></select></label></fieldset>'
            .'<section class="theme-studio-replace" id="theme-studio-replace" data-creator-replacement><h3>Replace Creator Images</h3><p>Upload a transparent PNG/WebP into the selected creator slot. Position and styling are preserved by default.</p>'
            .$this->uploadForm($themeId,$slots,$csrf,$pageId).'</section><section id="theme-studio-help"><h3>Editing help</h3><p><strong>Creator Cutout:</strong> the replaceable creator image above the environment. <strong>Hero Background:</strong> signed scene artwork that remains when a cutout is removed.</p></section></div>'
            .($coreFragment!==''?'<section id="theme-studio-core-editor" data-core-editor-panel="'.self::e((string)$coreEditorKind).'" data-core-editor-section="'.self::e($pageId).'"'.($openCoreEditor?'':' hidden').'>'.$coreFragment.'</section>':'')
            .'</aside></div>';
        $history=(new ThemeCustomizations($pdo))->history($themeId);
        $older=array_filter($history,static fn(array $item):bool=>(int)$item['revision']<(int)$state['revision']);
        $html.='<section class="panel" id="theme-draft-history"><h2>Private theme draft history</h2><p>Restoring creates a new private revision and never changes the published snapshot.</p>';
        if ($older!==[]) {
            $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="canvas_page" value="'.self::e($pageId).'"><input type="hidden" name="theme_slot_action" value="restore">'
                .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'"><label>Earlier revision <select name="source_revision">';
            foreach ($older as $item) $html.='<option value="'.(int)$item['revision'].'">Revision '.(int)$item['revision'].' — '.self::e((string)$item['saved_at']).' UTC</option>';
            $html.='</select></label><label><input type="checkbox" name="confirm_restore" value="1" required> Restore this as a new private draft.</label><button class="button-secondary" type="submit">Restore private draft</button></form>';
        } else $html.='<p>No earlier saved revision is available.</p>';
        $html.='</section><section class="panel" id="theme-customization-publication"><h2>Theme customization publication</h2><p>Draft revision '.(int)$state['revision'].'. '
            .($state['published']===null?'No customization snapshot is published.':'Published customization revision '.(int)$state['published']['revision'].'.')
            .' The bounded public presentation consumes only this immutable snapshot when the signed theme and page are separately active.</p>';
        if ((int)$state['revision']>0) $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="canvas_page" value="'.self::e($pageId).'"><input type="hidden" name="theme_slot_action" value="publish">'
            .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'"><label><input type="checkbox" name="confirm_publication" value="1" required> Confirm every local image is non-explicit, rights-cleared and marked public-safe.</label><button class="install-button" type="submit">Publish saved customization snapshot</button></form>';
        if ($state['published']!==null) $html.='<form method="post" action="/admin/design/theme-slots" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="theme_id" value="'.self::e($themeId).'"><input type="hidden" name="canvas_page" value="'.self::e($pageId).'"><input type="hidden" name="theme_slot_action" value="unpublish">'
            .'<input type="hidden" name="published_revision" value="'.(int)$state['published']['revision'].'"><label><input type="checkbox" name="confirm_publication" value="1" required> Remove the published snapshot without deleting the private draft or image bytes.</label><button class="button-secondary" type="submit">Remove published snapshot</button></form>';
        return $html.'</section><script defer src="/assets/theme-slot-editor.js"></script>';
    }

    private function shellEditor(string $themeId,string $name,string $pageId):string
    {
        $labels=self::studioPageLabels();$label=$labels[$pageId];
        $footer=$pageId==='global_footer';
        $layers=$footer
            ?$this->componentLayer('Shared footer layout','Existing private global-layout draft','/admin/design?layout_region=footer#visual-layout',[])
                .$this->componentLayer('18+ and safety links','Fixed core shell','/admin/pages',[])
                .$this->componentLayer('Site identity','Core site settings','/admin/site',[])
            :$this->componentLayer('Site identity','Fixed core credential shell','/admin/site',[])
                .$this->componentLayer('Credential panel','Protected core access','/admin/members',[])
                .$this->componentLayer('Account entry label','Published navigation setting','/admin/design?navigation=1',[])
                .$this->componentLayer('Protected access footer','Fixed core shell','/admin/site',[]);
        $ownerLink=$footer?'/admin/design?layout_region=footer#visual-layout':'/admin/site';
        $description=$footer
            ?'This canvas renders the existing private Shared Footer draft through the validated layout renderer, followed by the fixed 18+, privacy, terms, support and report-content links.'
            :'This canvas renders only Adult Core’s fixed credential shell and a stable core theme identity. It contains no package artwork, package CSS, creator cutouts, account data, secrets or active form.';
        $query='theme='.rawurlencode($themeId).'&page='.rawurlencode($pageId);
        return '<div class="theme-slot-workspace theme-shell-preview-workspace" data-theme-shell-preview data-canvas-device="desktop">'
            .'<header class="panel theme-studio-topbar"><div><span class="eyebrow">CORE SHELL / INERT PREVIEW</span><h2>'.self::e($name).'</h2><small>'.self::e($label).' canvas · no theme-slot mutation</small></div>'
            .$this->studioPagePicker($themeId,$pageId,$labels)
            .'<div class="theme-studio-device-switcher" role="group" aria-label="Canvas preview device"><button type="button" class="button-secondary is-current" data-studio-device="desktop" aria-pressed="true">Desktop</button><button type="button" class="button-secondary" data-studio-device="tablet" aria-pressed="false">Tablet</button><button type="button" class="button-secondary" data-studio-device="mobile" aria-pressed="false">Mobile</button></div>'
            .'<div class="theme-slot-toolbar"><button type="button" class="button-secondary" data-studio-preview aria-pressed="false">Preview page</button><a class="button-secondary" href="'.self::e($ownerLink).'">Open owning editor</a><a class="button-secondary" href="/admin/design">Exit editor</a></div></header>'
            .'<aside class="panel theme-studio-left" aria-label="Design Studio structure"><nav class="theme-studio-tabs" aria-label="Design Studio panels"><a href="/admin/pages">Pages</a><a href="/admin/design#visual-layout">Sections</a><span class="is-current">Layers</span><span>Images</span><a href="/admin/packages">Themes</a><a href="/admin/design#visual-layout">Templates</a></nav>'
            .'<section><h3>Shell layers</h3><p>These layers remain owned by their existing core authorities.</p><ol class="theme-page-layer-tree">'.$layers.'</ol></section></aside>'
            .'<section class="panel theme-slot-main"><div class="theme-slot-heading"><div><span class="eyebrow">LIVE PRIVATE SHELL CANVAS</span><h3>'.self::e($label).'</h3><p>'.self::e($description).'</p></div></div>'
            .'<div class="theme-page-canvas-viewport" data-theme-page-canvas-viewport><div class="theme-page-canvas-scale" data-theme-page-canvas-scale><iframe title="Private '.self::e($label).' shell canvas" src="/admin/design/theme-slots/canvas?'.self::e($query).'" data-theme-page-canvas width="1280" height="760" sandbox="allow-same-origin"></iframe></div></div>'
            .'<p class="theme-page-canvas-note">This is an authenticated, no-store, inert preview. It cannot submit credentials, publish a footer, save theme slots or activate a theme.</p><p role="status" aria-live="polite" data-shell-preview-status>Desktop shell preview loaded.</p></section>'
            .'<aside class="panel theme-studio-properties" aria-label="Shell properties"><p class="eyebrow">CORE-OWNED SURFACE</p><h2>'.self::e($label).'</h2><p>'.self::e($description).'</p><a class="install-button" href="'.self::e($ownerLink).'">Open owning editor</a></aside></div>'
            .'<script defer src="/assets/theme-shell-preview.js"></script>';
    }

    /** @param array<string,string> $labels */
    private function studioPagePicker(string $themeId,string $pageId,array $labels):string
    {
        $options='';
        foreach ($labels as $id=>$label) {
            $options.='<option value="'.self::e($id).'"'.($id===$pageId?' selected':'').'>'.self::e($label).'</option>';
        }
        return '<form method="get" action="/admin/design/theme-slots" class="theme-studio-page-picker"><input type="hidden" name="theme" value="'.self::e($themeId).'"><label for="theme-studio-page">Current page</label><select id="theme-studio-page" name="page" data-studio-page-picker>'.$options.'</select><button type="submit" class="button-secondary">Load page</button></form>';
    }

    private function shellCanvasHeaders():void
    {
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
    }

    /** @param array<string,mixed> $blueprint */
    private function componentLayers(array $blueprint,string $pageId,?string $contextualEditor=null):string
    {
        $pageLink=$pageId==='home'?'/admin/pages':'/admin/pages';
        $html=$this->componentLayer('Header and navigation','Core shell','/admin/design?navigation=1',[]);
        $canonical=ThemePackageBlueprint::pagePresentation($blueprint,$pageId);
        if (is_array($canonical)) {
            $used=[];
            foreach ($canonical['sections'] as $section) {
                if (!is_array($section)) continue;
                $component=(string)$section['component'];$id=(string)$section['id'];$role=$section['asset_key'];
                $roles=[];
                if (is_string($role)&&ThemePackageBlueprint::slotDefinition($role)!==null) {$roles[]=$role;$used[$role]=true;}
                $link=match($component){
                    'owner-content'=>$this->componentEditorLink($pageId),
                    'gallery-collections','video-collections'=>'/admin/public-catalogs',
                    'video-feature'=>'/admin/public-catalogs?section=videos',
                    'update-journal'=>'/admin/public-teasers',
                    'membership-comparison'=>'/admin/tiers',
                    'social-links'=>'/admin/design?navigation=1',
                    'highlights'=>in_array($pageId,PublicCatalogs::SECTIONS,true)?'/admin/public-catalogs'
                        :($pageId==='updates'?'/admin/public-teasers':'/admin/design#visual-layout'),
                    default=>$pageLink,
                };
                $contextualComponents=$contextualEditor==='public-catalogs'
                    ?['owner-content','gallery-collections','video-collections']
                    :['owner-content','update-journal'];
                $contextual=$contextualEditor!==null&&in_array($component,$contextualComponents,true)
                    &&$link===$this->coreEditorLink($contextualEditor);
                $html.=$this->componentLayer(self::label($component).' · '.self::label($id),
                    $contextual?'Core-owned public component':'Read-only signed v2 component',$link,$roles,
                    $contextual?$contextualEditor:null,$contextual?$pageId:null);
            }
            $overlays=[];
            foreach (ThemePublicPresentation::v2GlobalCreatorRoles($pageId) as $role) {
                if (in_array($role,$canonical['slots'],true)&&!isset($used[$role])) $overlays[]=$role;
            }
            if ($overlays!==[]) $html.=$this->componentLayer('Page creator overlays','Editable declared cutouts','#theme-studio-replace',$overlays);
            $artwork=[];
            foreach (ThemePublicPresentation::v2GlobalArtworkRoles() as $role) {
                if (in_array($role,$canonical['slots'],true)&&!isset($used[$role])) $artwork[]=$role;
            }
            if ($artwork!==[]) $html.=$this->componentLayer('Theme artwork layers','Signed backgrounds, overlays and transitions','#theme-studio-slots',$artwork);
        } else {
            $roles=ThemePublicPresentation::studioPageRoles($pageId);$link=$this->componentEditorLink($pageId);
            $contextual=$contextualEditor!==null&&$link===$this->coreEditorLink($contextualEditor);
            $html.=$this->componentLayer('Neutral page composition',$contextual?'Core-owned public component':'Safe v1/core fallback',
                $link,$roles,$contextual?$contextualEditor:null,$contextual?$pageId:null);
        }
        return $html.$this->componentLayer('Footer and safety links','Core shell','/admin/design?layout_region=footer#visual-layout',[]);
    }

    /** @param list<string> $roles */
    private function componentLayer(string $label,string $kind,string $link,array $roles,
                                    ?string $editorKind=null,?string $editorSection=null):string
    {
        $children='';
        foreach ($roles as $role) {
            if (ThemePackageBlueprint::slotDefinition($role)===null) continue;
            $children.='<li class="theme-page-layer-slot"><strong>'.self::e(self::label($role)).'</strong><ol data-component-slot-list data-layer-role="'.self::e($role).'"></ol></li>';
        }
        $actions='<a href="'.self::e($link).'">Open owning editor</a>';
        $attributes='';
        if(in_array($editorKind,['public-teasers','public-catalogs'],true)&&is_string($editorSection)
            &&(($editorKind==='public-teasers'&&$editorSection==='updates')
                ||($editorKind==='public-catalogs'&&in_array($editorSection,PublicCatalogs::SECTIONS,true)))){
            $attributes=' data-core-editor-node="'.self::e($editorKind).'" data-core-editor-section="'.self::e($editorSection).'"';
            $actions='<button type="button" class="theme-core-editor-select" data-select-core-editor="'.self::e($editorKind).'" data-core-editor-section="'.self::e($editorSection).'" aria-pressed="false">Edit in inspector</button>'
                .'<a href="'.self::e($link).'?section='.rawurlencode($editorSection).'">Open full editor</a>';
        }
        return '<li class="theme-page-layer-component" data-core-component-node'.$attributes.'><div><strong>'.self::e($label).'</strong><span>'.self::e($kind).'</span>'.$actions.'</div>'.($children===''?'':'<ol>'.$children.'</ol>').'</li>';
    }

    private function componentEditorLink(string $pageId):string
    {
        return match($pageId){
            'galleries','videos'=>'/admin/public-catalogs',
            'updates'=>'/admin/public-teasers',
            'membership'=>'/admin/tiers',
            'home'=>'/admin/design#visual-layout',
            default=>'/admin/pages',
        };
    }

    private function coreEditorLink(string $kind):string
    {
        return match($kind){'public-catalogs'=>'/admin/public-catalogs','public-teasers'=>'/admin/public-teasers',default=>''};
    }

    /** @param array<string,mixed> $slot @param array<string,mixed> $assignment @param list<array<string,mixed>> $assets */
    private function assignment(string $role,array $slot,int $index,array $assignment,array $assets,bool $new,string $themeId,bool $showDemo):string
    {
        $source=$assignment['source']??['kind'=>'none'];$kind=(string)($source['kind']??'none');
        $editor=is_array($assignment['editor']??null)?$assignment['editor']:[];
        $editorLabel=is_string($editor['label']??null)?(string)$editor['label']:'';
        $editorLocked=($editor['locked']??false)===true;
        $values=$kind==='none'?$this->defaultAssignment($slot):$assignment;
        $base='slots['.$role.']['.$index.']';$id='slot-'.str_replace('_','-',$role).'-'.$index;
        $preview='';
        if ($kind==='design'&&isset($source['asset_id'])) $preview='/admin/design/asset/'.(int)$source['asset_id'];
        if ($kind==='package'&&isset($source['asset'])) {
            foreach ($slot['package_assets'] as $item) if ($item['path']===$source['asset']) $preview='/admin/design/theme-slots/package-asset/'.rawurlencode($item['key']).'?theme='.rawurlencode($themeId);
        }
        $demoFallback='';
        if ($showDemo&&$slot['type']==='creator_cutout') {
            foreach ($slot['package_assets'] as $item) if (str_starts_with($item['key'],'demo-')) {
                $demoFallback='/admin/design/theme-slots/package-asset/'.rawurlencode($item['key']).'?theme='.rawurlencode($themeId);break;
            }
        }
        $demoPreview=$kind==='none'?$demoFallback:'';
        $defaultPreview='';
        if ($kind==='none'&&$slot['type']==='background') {
            $defaults=array_values(array_filter($slot['package_assets'],
                static fn(array $item):bool=>($item['public_default']??false)===true&&($item['demo']??false)===false));
            if (isset($defaults[$index])) $defaultPreview='/admin/design/theme-slots/package-asset/'
                .rawurlencode((string)$defaults[$index]['key']).'?theme='.rawurlencode($themeId);
        }
        $renderPreview=$preview!==''?$preview:($demoPreview!==''?$demoPreview:$defaultPreview);
        $dragPreview=$slot['type']==='creator_cutout';
        $defaultLabel=self::label($role).($slot['cardinality']==='list'?' #'.($index+1):'');
        $displayLabel=$editorLabel!==''?$editorLabel:$defaultLabel;
        $html='<article id="slot-'.self::e(str_replace('_','-',$role)).'-'.$index.'" class="theme-slot-card'.($new?' is-new':'').($editorLocked?' is-editor-locked':'').'" data-slot-assignment data-slot-role="'.self::e($role).'" data-slot-index="'.$index.'" data-slot-type="'.self::e($slot['type']).'" data-slot-cardinality="'.self::e($slot['cardinality']).'" data-default-label="'.self::e($defaultLabel).'" tabindex="0" aria-label="Edit '.self::e($displayLabel).'"'.($demoFallback!==''?' data-demo-preview="'.self::e($demoFallback).'"':'').($defaultPreview!==''?' data-default-preview="'.self::e($defaultPreview).'"':'').'>'
            .'<header><div><span class="theme-slot-kind">'.($slot['type']==='creator_cutout'?'Creator cutout':'Background').'</span><h4>'.self::e($displayLabel).'</h4></div>'
            .'<button type="button" class="button-secondary" data-remove-assignment>Remove assignment</button></header>'
            .'<div class="theme-slot-source"><div class="theme-slot-preview-column"><div class="theme-slot-thumb" data-assignment-preview'.($dragPreview?' data-slot-drag-stage':'').'>'.($renderPreview===''?'<span>No override assigned</span>':'<img src="'.self::e($renderPreview).'" alt="Private slot preview"'.($dragPreview?' data-slot-preview-image':'').'>').'</div>'.($demoPreview!==''?'<small>Preview-only demo; no creator image is assigned to the private draft.</small>':($defaultPreview!==''?'<small>Signed theme default at this stable list position; choose a source to override only this layer.</small>':''))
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
                .'<label>Focal alignment<select name="'.$prefix.'alignment]">';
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
        $html.='</div></details><details><summary>Studio layer settings</summary><div class="theme-effects-grid">'
            .'<label for="'.$id.'-editor-label">Display name<input id="'.$id.'-editor-label" name="'.$base.'[editor_label]" type="text" maxlength="80" value="'.self::e($editorLabel).'" data-editor-label></label>'
            .'<label for="'.$id.'-editor-locked">Editing lock<select id="'.$id.'-editor-locked" name="'.$base.'[editor_locked]" data-editor-locked><option value="0"'.(!$editorLocked?' selected':'').'>Unlocked</option><option value="1"'.($editorLocked?' selected':'').'>Locked</option></select></label>'
            .'</div></details>';
        return $html.'</article>';
    }

    /** @param array<string,array<string,mixed>> $slots */
    private function uploadForm(string $themeId,array $slots,string $csrf,string $pageId):string
    {
        $selectedRole=is_string($_GET['replace_role']??null)?$_GET['replace_role']:'';
        $selectedIndex=is_string($_GET['replace_index']??null)&&preg_match('/^[0-7]$/D',$_GET['replace_index'])===1?$_GET['replace_index']:'0';
        $html='<form method="post" action="/admin/design/theme-slots/upload" enctype="multipart/form-data" class="install-form" data-cutout-upload>'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="theme_id" value="'.self::e($themeId).'">'
            .'<input type="hidden" name="canvas_page" value="'.self::e($pageId).'">'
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
            .'<p><a class="install-button" href="/admin/design/theme-slots/creator-wizard?theme='.rawurlencode($themeId).'">Open five-step batch replacement wizard</a></p>'
            .'<ol class="theme-onboarding-steps"><li><strong>Upload a batch</strong><span>Add several transparent PNG/WebP cutouts without saving the draft.</span></li><li><strong>Assign signed slots</strong><span>Only blueprint-declared creator layers are listed.</span></li><li><strong>Adjust every device</strong><span>Review desktop, tablet and mobile placement.</span></li><li><strong>Preview</strong><span>Verify all responsive positions without publication.</span></li><li><strong>Save once</strong><span>One optimistic private draft is written only at the final step. Publication remains a separate confirmed action and never happens automatically.</span></li></ol>'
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
            ksort($items,SORT_NUMERIC);
            $expectedKeys=$items===[]?[]:range(0,count($items)-1);
            if (array_keys($items)!==$expectedKeys) throw new RuntimeException('Theme-slot assignment positions must be contiguous.');
            $slot=[];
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
                $label=array_key_exists('editor_label',$item)?self::postedLabel($item,'editor_label'):'';
                $locked=array_key_exists('editor_locked',$item)
                    ?self::postedEnum($item,'editor_locked',['0','1'])==='1':false;
                $assignment=['source'=>$source,'responsive'=>$responsive,'effects'=>[
                    'opacity'=>self::postedInt($item,'opacity'),'brightness'=>self::postedInt($item,'brightness'),
                    'contrast'=>self::postedInt($item,'contrast'),'shadow'=>self::postedEnum($item,'shadow',['none','soft','strong']),
                    'glow'=>self::postedEnum($item,'glow',['none','soft','strong']),
                    'outline'=>self::postedEnum($item,'outline',['none','light','dark','accent']),
                    'soft_fade'=>self::postedEnum($item,'soft_fade',['none','soft','strong']),
                ]];
                if ($label!==''||$locked) $assignment['editor']=['label'=>$label,'locked'=>$locked];
                $slot[]=$assignment;
            }
            if ($definition['cardinality']==='list') {
                $minimum=$this->defaultControlCount($definition);
                while (count($slot)>$minimum&&($slot[array_key_last($slot)]['source']['kind']??null)==='none') {
                    array_pop($slot);
                }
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
            $role=$slot['role'];$required=ThemePackageBlueprint::slotDefinition($role);
            if ($required===null) continue;$package=[];
            foreach ($catalog as $key=>$entry) {
                if ($key===$role||$key==='demo-'.$role||str_starts_with($key,$role.'-')
                    ||str_starts_with($key,'demo-'.$role.'-')) {
                    $package[]=['key'=>$key,'path'=>$entry['path'],'demo'=>(bool)$entry['demo'],
                        'public_default'=>(bool)$entry['public_default']];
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

    /** @param array<string,mixed> $slot */
    private function defaultControlCount(array $slot):int
    {
        if (($slot['cardinality']??null)==='single') return 1;
        return count(array_filter($slot['package_assets']??[],
            static fn(array $item):bool=>($item['public_default']??false)===true&&($item['demo']??false)===false));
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
    private function inspectorNumber(string $field,string $id,string $label,int $value,int $min,int $max):string
    {return '<label for="'.$id.'">'.$label.'<input id="'.$id.'" data-inspector-field="'.$field.'" type="number" min="'.$min.'" max="'.$max.'" step="1" value="'.$value.'"></label>';}
    private static function themeId(mixed $value):string
    {if (!is_string($value)||preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$value)!==1) throw new RuntimeException('Choose a valid installed theme.');return $value;}
    /** @return array<string,string> */
    private static function studioPageLabels():array
    {
        return ['home'=>'Home','galleries'=>'Galleries','videos'=>'Videos','about'=>'About','updates'=>'Updates',
            'membership'=>'Membership','contact'=>'Contact / support','legal_safety'=>'Legal / safety',
            'signin'=>'Sign in / member access','global_footer'=>'Global footer'];
    }

    private static function publicCanvasPage(mixed $value):string
    {
        if ($value===null) return 'home';
        if (!is_string($value)||!in_array($value,ThemePublicPresentation::studioPageIds(),true)) {
            throw new RuntimeException('Choose a valid professional-theme page.');
        }
        return $value;
    }
    private static function studioCanvasPage(mixed $value):string
    {
        if ($value===null) return 'home';
        if (!is_string($value)||!array_key_exists($value,self::studioPageLabels())) {
            throw new RuntimeException('Choose a valid Design Studio canvas.');
        }
        return $value;
    }
    private static function revision(mixed $value,int $minimum):int
    {$result=is_string($value)?filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum,'max_range'=>4294967294]]):false;if (!is_int($result)) throw new RuntimeException('Invalid theme customization revision.');return $result;}
    /** @param array<string,mixed> $item */
    private static function postedInt(array $item,string $key):int
    {$value=$item[$key]??null;$result=is_string($value)?filter_var($value,FILTER_VALIDATE_INT):false;if (!is_int($result)) throw new RuntimeException('Invalid theme-slot number.');return $result;}
    /** @param array<string,mixed> $item @param list<string> $allowed */
    private static function postedEnum(array $item,string $key,array $allowed):string
    {$value=$item[$key]??null;if (!is_string($value)||!in_array($value,$allowed,true)) throw new RuntimeException('Invalid theme-slot option.');return $value;}
    /** @param array<string,mixed> $item */
    private static function postedLabel(array $item,string $key):string
    {
        $value=$item[$key]??null;
        if (!is_string($value)||strlen($value)>80||str_contains($value,"\0")||preg_match('/[\x00-\x1F\x7F]/D',$value)===1) {
            throw new RuntimeException('Invalid theme-slot display name.');
        }
        return trim($value);
    }
    private static function label(string $value):string
    {return ucwords(str_replace('_',' ',$value));}

    private function render(int $status,string $title,string $content):void
    {
        http_response_code($status);
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; frame-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        echo Layout::admin($title,'<div class="admin-heading"><div><p class="eyebrow">THEME BUILDER</p><h1>'.self::e($title).'</h1></div><span class="page-heading-tag">Adult Core / Design</span></div>'.$content,
            '/admin/design',AdminSession::csrf(),(new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition']??'unknown');
    }
    private static function e(string $value):string
    {return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
