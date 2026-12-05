<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\UI\Layout;
use AdultCore\Website\PublicCatalogSchema;
use AdultCore\Website\PublicCatalogs;
use RuntimeException;
use Throwable;

/** Manager-only workflow for deliberately public catalog snapshots. */
final class PublicCatalogController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex, nofollow');
        if(!RolePolicy::allows($admin['role'],'site.settings.manage')){
            $this->render(403,'Access denied','<p>Public catalog management requires site settings permission.</p>',$admin['role']);return;
        }
        if(!in_array($method,['GET','POST'],true)){
            header('Allow: GET, POST');$this->render(405,'Method not allowed','<p>Unsupported request.</p>',$admin['role']);return;
        }
        if($method==='POST'&&!AdminSession::csrfValid($_POST['csrf']??null)){
            $this->render(403,'Invalid token','<p>Reload the public catalog editor before making changes.</p>',$admin['role']);return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!PublicCatalogSchema::installed($pdo)){
                $this->render(503,'Setup required','<p>Apply the additive public catalog schema under '
                    .'<a href="/admin/setup">Site setup</a> first.</p>',$admin['role']);return;
            }
            $section=self::section($method==='POST'?($_POST['section']??null):($_GET['section']??'galleries'));
            $catalogs=new PublicCatalogs($this->root,$pdo);
            if($method==='POST'){
                $action=$_POST['action']??null;
                if($action==='save'){
                    $catalogs->saveDraft((int)$admin['id'],$section,self::revision($_POST['revision']??null,false),self::items($_POST));
                    $result='draft';
                }elseif($action==='publish'){
                    $catalogs->publish((int)$admin['id'],$section,self::revision($_POST['revision']??null,false),self::string($_POST['confirmation']??null));
                    $result='published';
                }elseif($action==='unpublish'){
                    $catalogs->unpublish((int)$admin['id'],$section,self::revision($_POST['published_revision']??null,true),self::string($_POST['confirmation']??null));
                    $result='unpublished';
                }else throw new RuntimeException('Unsupported public catalog action.');
                header('Location: /admin/public-catalogs?section='.$section.'&result='.$result,true,303);return;
            }
            $this->render(200,'Public catalogs',$this->html($catalogs->state((int)$admin['id'],$section)),$admin['role']);
        }catch(RuntimeException $e){
            $allowed=[
                'Choose a supported public catalog section.','Invalid public catalog revision.',
                'Invalid published public catalog revision.','Invalid public catalog fields.',
                'Choose 1–48 public catalog entries.','Use a unique lowercase public entry key.',
                'Use a normalized public category label.','Choose only approved public-safe catalog preview images.',
                'Use bounded public catalog copy without URLs, prices, checkout or entitlement claims.',
                'Public catalog draft changed; reload before saving.','Public catalog draft changed; reload before publishing.',
                'Published public catalog snapshot changed; reload before removing it.',
                'Type the public catalog publication confirmation exactly.',
                'Type the public catalog removal confirmation exactly.',
                'Save at least one public catalog entry before publishing.',
                'Public catalog management permission required.','Unsupported public catalog action.',
            ];
            $message=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'Could not update public catalogs.';
            $this->render(422,'Public catalog change refused','<p role="alert">'.self::e($message).'</p>',$admin['role']);
        }catch(Throwable){
            $this->render(503,'Public catalogs unavailable','<p>Public catalog data is temporarily unavailable.</p>',$admin['role']);
        }
    }

    /** @param array<string,mixed> $state */
    private function html(array $state):string
    {
        $section=(string)$state['section'];$labels=['galleries'=>'Galleries','videos'=>'Videos'];$csrf=self::e(AdminSession::csrf());$tabs='';
        foreach($labels as $key=>$label)$tabs.='<a class="btn '.($key===$section?'btn-primary':'btn-outline')
            .'" href="/admin/public-catalogs?section='.$key.'"'.($key===$section?' aria-current="page"':'').'>'.$label.'</a>';
        $status=match($_GET['result']??''){
            'draft'=>'<p role="status">Private catalog draft saved. The public website was not changed.</p>',
            'published'=>'<p role="status">Public catalog snapshot published. No private media or access state was exposed.</p>',
            'unpublished'=>'<p role="status">Public catalog snapshot removed. The private draft remains.</p>',default=>'',
        };
        $assets=[];foreach($state['assets'] as $asset)$assets[(int)$asset['id']]=$asset;
        $assetOptions='<option value="">No preview image</option>';
        foreach($assets as $id=>$asset)$assetOptions.='<option value="'.$id.'">Approved design image '.$id.' · '
            .self::e((string)$asset['mime']).' · '.(int)$asset['byte_size'].' bytes</option>';
        $draft=is_array($state['draft'])?$state['draft']:[];$rows='';
        for($index=0;$index<PublicCatalogs::MAX_ITEMS;$index++){
            $item=is_array($draft[$index]??null)?$draft[$index]:[];$number=$index+1;
            $selected=$item['preview_asset_id']??null;$options=$assetOptions;
            if(is_int($selected))$options=str_replace('value="'.$selected.'"','value="'.$selected.'" selected',$options);
            $locked=($item['locked']??false)===true;$action=(string)($item['entry_action']??'none');
            $rows.='<details class="panel public-catalog-admin-entry"'.($item!==[]?' open':'').'><summary>Public entry '.$number
                .($item!==[]?' — '.self::e((string)$item['title']):' — unused').'</summary><div class="public-catalog-admin-fields">'
                .'<label for="catalog-key-'.$index.'">Public key</label><input id="catalog-key-'.$index.'" name="key[]" value="'.self::e((string)($item['key']??''))
                .'" pattern="[a-z0-9][a-z0-9-]{0,39}" maxlength="40" autocomplete="off">'
                .'<label for="catalog-title-'.$index.'">Public title</label><input id="catalog-title-'.$index.'" name="title[]" value="'.self::e((string)($item['title']??''))
                .'" maxlength="120" autocomplete="off">'
                .'<label for="catalog-category-'.$index.'">Public category</label><input id="catalog-category-'.$index.'" name="category[]" value="'.self::e((string)($item['category']??''))
                .'" maxlength="40" autocomplete="off">'
                .'<label for="catalog-description-'.$index.'">Safe public description</label><textarea id="catalog-description-'.$index.'" name="description[]" maxlength="320">'
                .self::e((string)($item['description']??'')).'</textarea>'
                .'<label for="catalog-locked-'.$index.'">Public indicator</label><select id="catalog-locked-'.$index.'" name="locked[]">'
                .'<option value="public"'.(!$locked?' selected':'').'>Public preview</option><option value="locked"'.($locked?' selected':'').'>Locked</option></select>'
                .'<label for="catalog-action-'.$index.'">Core destination</label><select id="catalog-action-'.$index.'" name="entry_action[]">'
                .'<option value="none"'.($action==='none'?' selected':'').'>No entry link</option>'
                .'<option value="sign_in"'.($action==='sign_in'?' selected':'').'>Member sign in</option>'
                .'<option value="member_library"'.($action==='member_library'?' selected':'').'>Protected member library</option></select>'
                .'<label for="catalog-asset-'.$index.'">Optional approved preview image</label><select id="catalog-asset-'.$index.'" name="asset_id[]">'.$options.'</select>'
                .($selected!==null&&isset($assets[$selected])?'<img class="public-teaser-admin-thumb" loading="lazy" src="/admin/design/asset/'.(int)$selected
                    .'" alt="Approved preview image '.(int)$selected.'">':'').'</div></details>';
        }
        $published=is_array($state['published'])?$state['published']:[];$publishedHtml='';
        if($published===[])$publishedHtml='<div class="notice"><strong>No public snapshot.</strong> The published page shows a truthful empty catalog.</div>';
        else{
            $publishedHtml='<h3>Currently published immutable snapshot</h3><ol class="public-teaser-admin-list">';
            foreach($published as $item)$publishedHtml.='<li><strong>'.self::e((string)$item['title']).'</strong> · '
                .self::e((string)$item['category']).' · '.(($item['locked']??false)?'Locked':'Public preview').'<p>'
                .self::e((string)$item['description']).'</p></li>';
            $publishedHtml.='</ol>';
        }
        $publishedRevision=$state['published_revision']??null;
        return '<p class="eyebrow">EXPLICIT PUBLIC CATALOG SNAPSHOTS</p><h1>Public catalogs</h1>'
            .'<p class="intro">Author deliberately public Gallery and Video entries without importing private titles, media, counts, pricing, membership or entitlement state. '
            .'Video actions can route only to the existing sign-in or protected member library.</p>'
            .'<nav class="page-actions" aria-label="Public catalog sections">'.$tabs.'</nav>'.$status
            .'<section class="panel"><h2>'.$labels[$section].' private draft</h2><form method="post" action="/admin/public-catalogs" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save">'
            .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .$rows.'<button class="button-secondary" type="submit">Save private catalog draft</button></form></section>'
            .'<section class="panel"><h2>Publication</h2>'.$publishedHtml
            .'<div class="public-membership-publication-grid"><form method="post" action="/admin/public-catalogs" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="publish">'
            .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<label>Type <code>'.PublicCatalogs::PUBLISH_CONFIRMATION.'</code> to publish the saved entries'
            .'<input name="confirmation" autocomplete="off" required></label><button class="install-button" type="submit"'.($draft===[]?' disabled':'').'>Publish saved catalog</button></form>'
            .(is_int($publishedRevision)?'<form method="post" action="/admin/public-catalogs" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="unpublish">'
                .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="published_revision" value="'.$publishedRevision.'">'
                .'<label>Type <code>'.PublicCatalogs::UNPUBLISH_CONFIRMATION.'</code> to remove the public snapshot'
                .'<input name="confirmation" autocomplete="off" required></label><button class="button-secondary" type="submit">Remove public catalog</button></form>':'')
            .'</div><p class="muted">Publishing a catalog snapshot does not publish its CMS page or any private content, media, price, entitlement or access decision.</p></section>';
    }

    /** @param array<string,mixed> $post @return list<array<string,mixed>> */
    private static function items(array $post):array
    {
        $names=['key','title','category','description','locked','entry_action','asset_id'];$values=[];
        foreach($names as $name){$value=$post[$name]??null;if(!is_array($value)||count($value)!==PublicCatalogs::MAX_ITEMS)throw new RuntimeException('Invalid public catalog fields.');$values[$name]=$value;}
        $items=[];
        for($i=0;$i<PublicCatalogs::MAX_ITEMS;$i++){
            $row=[];foreach($names as $name){$value=$values[$name][$i]??null;if(!is_string($value))throw new RuntimeException('Invalid public catalog fields.');$row[$name]=$value;}
            if($row['key']===''&&$row['title']===''&&$row['category']===''&&$row['description']===''&&$row['asset_id']==='')continue;
            if(!in_array($row['locked'],['public','locked'],true)
                ||!in_array($row['entry_action'],PublicCatalogs::ENTRY_ACTIONS,true)){
                throw new RuntimeException('Invalid public catalog fields.');
            }
            $asset=null;if($row['asset_id']!==''){
                if(preg_match('/^[1-9][0-9]{0,17}$/D',$row['asset_id'])!==1||(int)$row['asset_id']<1)throw new RuntimeException('Invalid public catalog fields.');
                $asset=(int)$row['asset_id'];
            }
            $items[]=['key'=>$row['key'],'title'=>$row['title'],'category'=>$row['category'],'description'=>$row['description'],
                'locked'=>$row['locked']==='locked','entry_action'=>$row['entry_action'],
                'preview_asset_id'=>$asset,'preview_asset_sha256'=>null];
        }
        return $items;
    }

    private static function section(mixed $value):string
    {
        if(!is_string($value)||!in_array($value,PublicCatalogs::SECTIONS,true))throw new RuntimeException('Choose a supported public catalog section.');return $value;
    }

    private static function string(mixed $value):string
    {
        if(!is_string($value))throw new RuntimeException('Invalid public catalog fields.');return $value;
    }

    private static function revision(mixed $value,bool $positive):int
    {
        $message=$positive?'Invalid published public catalog revision.':'Invalid public catalog revision.';
        if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1)throw new RuntimeException($message);
        $number=(int)$value;if($positive&&$number<1)throw new RuntimeException($message);return $number;
    }

    private function render(int $status,string $title,string $content,string $role):void
    {
        http_response_code($status);$edition='unknown';try{$edition=(new LicenseManager($this->root))->config()['edition']??'unknown';}catch(Throwable){}
        echo Layout::admin($title,$content,'/admin/public-catalogs',AdminSession::csrf(),$edition,$role);
    }

    private static function e(string $value):string{return Layout::escape($value);}
}
