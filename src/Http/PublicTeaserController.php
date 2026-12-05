<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\UI\Layout;
use AdultCore\Website\PublicTeaserSchema;
use AdultCore\Website\PublicTeasers;
use RuntimeException;
use Throwable;

/** Authenticated manager workflow for deliberately public, non-private teaser copy. */
final class PublicTeaserController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if(!RolePolicy::allows($admin['role'],'site.settings.manage')){
            $this->render(403,'Access denied','<p>Public teaser management requires site settings permission.</p>',$admin['role']);return;
        }
        if(!in_array($method,['GET','POST'],true)){
            header('Allow: GET, POST');$this->render(405,'Method not allowed','<p>Unsupported request.</p>',$admin['role']);return;
        }
        if($method==='POST'&&!AdminSession::csrfValid($_POST['csrf']??null)){
            $this->render(403,'Invalid token','<p>Reload the public teaser editor before making changes.</p>',$admin['role']);return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!PublicTeaserSchema::installed($pdo)){
                $this->render(503,'Setup required','<p>Apply the additive public teaser schema under '
                    .'<a href="/admin/setup">Site setup</a> first.</p>',$admin['role']);return;
            }
            $section=self::section($method==='POST'?($_POST['section']??null):($_GET['section']??'galleries'));
            $teasers=new PublicTeasers($this->root,$pdo);
            if($method==='POST'){
                $action=$_POST['action']??null;
                if($action==='save'){
                    $teasers->saveDraft((int)$admin['id'],$section,
                        self::positiveOrZero($_POST['revision']??null,'Invalid public teaser revision.'),self::items($_POST));
                    $result='draft';
                }elseif($action==='publish'){
                    $teasers->publish((int)$admin['id'],$section,
                        self::positiveOrZero($_POST['revision']??null,'Invalid public teaser revision.'),
                        self::string($_POST['confirmation']??null));$result='published';
                }elseif($action==='unpublish'){
                    $teasers->unpublish((int)$admin['id'],$section,
                        self::positive($_POST['published_revision']??null,'Invalid published public teaser revision.'),
                        self::string($_POST['confirmation']??null));$result='unpublished';
                }else throw new RuntimeException('Unsupported public teaser action.');
                header('Location: /admin/public-teasers?section='.$section.'&result='.$result,true,303);return;
            }
            $this->render(200,'Public teasers',$this->html($teasers->state((int)$admin['id'],$section)),$admin['role']);
        }catch(RuntimeException $e){
            $allowed=[
                'Choose a supported public teaser section.','Invalid public teaser revision.',
                'Invalid published public teaser revision.','Invalid public teaser fields.',
                'Choose 1–8 public teasers.','Choose only approved public-safe preview images.',
                'Use bounded public teaser copy without prices, counts, checkout or access claims.',
                'Choose public teaser copy from the fixed safe vocabulary.',
                'Public teaser draft changed; reload before saving.',
                'Public teaser draft changed; reload before publishing.',
                'Published public teaser snapshot changed; reload before removing it.',
                'Type the public teaser publication confirmation exactly.',
                'Type the public teaser removal confirmation exactly.',
                'Save at least one public teaser before publishing.',
                'Public teaser management permission required.','Unsupported public teaser action.',
            ];
            $message=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'Could not update public teasers.';
            $this->render(422,'Public teaser change refused','<p role="alert">'.self::e($message).'</p>',$admin['role']);
        }catch(Throwable){
            $this->render(503,'Public teasers unavailable','<p>Public teaser data is temporarily unavailable.</p>',$admin['role']);
        }
    }

    /** @param array<string,mixed> $state */
    private function html(array $state):string
    {
        $section=(string)$state['section'];$labels=[
            'galleries'=>'Galleries','videos'=>'Videos','updates'=>'Updates',
        ];$csrf=self::e(AdminSession::csrf());$tabs='';
        foreach($labels as $key=>$label)$tabs.='<a class="btn '.($key===$section?'btn-primary':'btn-outline')
            .'" href="/admin/public-teasers?section='.$key.'"'.($key===$section?' aria-current="page"':'').'>'.$label.'</a>';
        $status=match($_GET['result']??''){
            'draft'=>'<p role="status">Private teaser draft saved. The public website was not changed.</p>',
            'published'=>'<p role="status">Public teaser snapshot published. No private media or access state was exposed.</p>',
            'unpublished'=>'<p role="status">Public teaser snapshot removed. The private draft remains.</p>',
            default=>'',
        };
        $assets=[];foreach($state['assets'] as $asset)$assets[(int)$asset['id']]=$asset;
        $options='<option value="">No preview image</option>';
        foreach($assets as $id=>$asset)$options.='<option value="'.$id.'">Approved design image '.$id.' · '
            .self::e((string)$asset['mime']).' · '.(int)$asset['byte_size'].' bytes</option>';
        $draft=is_array($state['draft'])?$state['draft']:[];$rows='';
        for($index=0;$index<PublicTeasers::MAX_ITEMS;$index++){
            $item=is_array($draft[$index]??null)?$draft[$index]:[];
            $title=(string)($item['title']??'');$summary=(string)($item['summary']??'');
            $selected=$item['preview_asset_id']??null;$select=$options;
            if(is_int($selected))$select=str_replace('value="'.$selected.'"','value="'.$selected.'" selected',$select);
            $number=$index+1;
            $titleOptions='<option value="">Unused teaser slot</option>';
            foreach(PublicTeasers::TITLE_OPTIONS as $choice)$titleOptions.='<option value="'.self::e($choice).'"'
                .($choice===$title?' selected':'').'>'.self::e($choice).'</option>';
            $summaryOptions='<option value="">No public summary</option>';
            foreach(PublicTeasers::SUMMARY_OPTIONS as $choice)$summaryOptions.='<option value="'.self::e($choice).'"'
                .($choice===$summary?' selected':'').'>'.self::e($choice).'</option>';
            $rows.='<fieldset class="panel"><legend>Public teaser '.$number.'</legend>'
                .'<label for="teaser-title-'.$index.'">Public title</label><select id="teaser-title-'.$index.'" name="title[]">'
                .$titleOptions.'</select>'
                .'<label for="teaser-summary-'.$index.'">Public summary</label><select id="teaser-summary-'.$index.'" '
                .'name="summary[]">'.$summaryOptions.'</select>'
                .'<label for="teaser-asset-'.$index.'">Optional approved preview image</label><select id="teaser-asset-'.$index.'" '
                .'name="asset_id[]">'.$select.'</select>'
                .($selected!==null&&isset($assets[$selected])?'<img class="public-teaser-admin-thumb" loading="lazy" '
                    .'src="/admin/design/asset/'.(int)$selected.'" alt="Approved preview image '.(int)$selected.'">':'')
                .'</fieldset>';
        }
        $published=is_array($state['published'])?$state['published']:[];$publishedHtml='';
        if($published===[])$publishedHtml='<div class="notice"><strong>No public snapshot.</strong> The published page shows a truthful empty state.</div>';
        else{
            $publishedHtml='<h3>Currently published snapshot</h3><ol class="public-teaser-admin-list">';
            foreach($published as $item)$publishedHtml.='<li><strong>'.self::e((string)$item['title']).'</strong><p>'
                .self::e((string)$item['summary']).'</p><small>'.($item['preview_asset_id']===null?'No preview image':'Approved preview image '.(int)$item['preview_asset_id']).'</small></li>';
            $publishedHtml.='</ol>';
        }
        $publishedRevision=$state['published_revision']??null;
        return '<p class="eyebrow">EXPLICIT PUBLIC SNAPSHOTS</p><h1>Public teasers</h1>'
            .'<p class="intro">Select deliberately public, non-explicit teaser copy for published Galleries, Videos, and Updates pages. '
            .'This workflow never reads private content titles or member media. Copy is selected from a fixed non-commerce vocabulary.</p>'
            .'<nav class="page-actions" aria-label="Public teaser sections">'.$tabs.'</nav>'.$status
            .'<section class="panel"><h2>'.$labels[$section].' draft</h2><form method="post" action="/admin/public-teasers" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save">'
            .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .$rows.'<button class="button-secondary" type="submit">Save private teaser draft</button></form></section>'
            .'<section class="panel"><h2>Publication</h2>'.$publishedHtml
            .'<div class="public-membership-publication-grid"><form method="post" action="/admin/public-teasers" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="publish">'
            .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<label>Type <code>'.PublicTeasers::PUBLISH_CONFIRMATION.'</code> to publish the saved copy and order'
            .'<input name="confirmation" autocomplete="off" required></label><button class="install-button" type="submit"'
            .($draft===[]?' disabled':'').'>Publish saved teasers</button></form>'
            .(is_int($publishedRevision)?'<form method="post" action="/admin/public-teasers" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="unpublish">'
                .'<input type="hidden" name="section" value="'.$section.'"><input type="hidden" name="published_revision" value="'.$publishedRevision.'">'
                .'<label>Type <code>'.PublicTeasers::UNPUBLISH_CONFIRMATION.'</code> to remove the public snapshot'
                .'<input name="confirmation" autocomplete="off" required></label><button class="button-secondary" type="submit">Remove public teasers</button></form>':'')
            .'</div><p class="muted">Publishing teaser copy does not publish a CMS page, private content, media, pricing, membership or entitlement state.</p></section>';
    }

    /** @param array<string,mixed> $post @return list<array{title:string,summary:string,preview_asset_id:?int}> */
    private static function items(array $post):array
    {
        $titles=$post['title']??null;$summaries=$post['summary']??null;$assets=$post['asset_id']??null;
        if(!is_array($titles)||!is_array($summaries)||!is_array($assets)
            ||count($titles)!==count($summaries)||count($titles)!==count($assets)
            ||count($titles)!==PublicTeasers::MAX_ITEMS)throw new RuntimeException('Invalid public teaser fields.');
        $items=[];
        for($i=0;$i<PublicTeasers::MAX_ITEMS;$i++){
            $title=$titles[$i]??null;$summary=$summaries[$i]??null;$asset=$assets[$i]??null;
            if(!is_string($title)||!is_string($summary)||!is_string($asset))throw new RuntimeException('Invalid public teaser fields.');
            if($title===''&&$summary===''&&$asset==='')continue;
            $assetId=null;
            if($asset!==''){
                if(preg_match('/^[1-9][0-9]{0,17}$/D',$asset)!==1||(int)$asset<1)throw new RuntimeException('Invalid public teaser fields.');
                $assetId=(int)$asset;
            }
            $items[]=['title'=>$title,'summary'=>$summary,'preview_asset_id'=>$assetId,'preview_asset_sha256'=>null];
        }
        return $items;
    }

    private static function section(mixed $value):string
    {
        if(!is_string($value)||!in_array($value,PublicTeasers::SECTIONS,true))throw new RuntimeException('Choose a supported public teaser section.');
        return $value;
    }

    private static function string(mixed $value):string
    {
        if(!is_string($value))throw new RuntimeException('Invalid public teaser fields.');return $value;
    }

    private static function positiveOrZero(mixed $value,string $message):int
    {
        if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1)throw new RuntimeException($message);
        return (int)$value;
    }

    private static function positive(mixed $value,string $message):int
    {
        $number=self::positiveOrZero($value,$message);if($number<1)throw new RuntimeException($message);return $number;
    }

    private function render(int $status,string $title,string $content,string $role):void
    {
        http_response_code($status);$edition='unknown';
        try{$edition=(new LicenseManager($this->root))->config()['edition']??'unknown';}catch(Throwable){}
        echo Layout::admin($title,$content,'/admin/public-teasers',AdminSession::csrf(),$edition,$role);
    }

    private static function e(string $value):string{return Layout::escape($value);}
}
