<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\UI\Layout;
use AdultCore\Website\PageSeo;
use AdultCore\Website\PageSeoSchema;
use RuntimeException;
use Throwable;

/** Manager-only per-page SEO drafts and explicit publication controls. */
final class PageSeoController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex, nofollow');
        if(!RolePolicy::allows($admin['role'],'site.settings.manage')){
            $this->render(403,'Access denied','<p>SEO management requires site settings permission.</p>',$admin['role']);return;
        }
        if(!in_array($method,['GET','POST'],true)){
            header('Allow: GET, POST');$this->render(405,'Method not allowed','<p>Unsupported request.</p>',$admin['role']);return;
        }
        if($method==='POST'&&!AdminSession::csrfValid($_POST['csrf']??null)){
            $this->render(403,'Invalid token','<p>Reload the SEO editor before making changes.</p>',$admin['role']);return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!PageSeoSchema::installed($pdo)){
                $this->render(503,'Setup required','<p>Apply the additive page SEO schema under <a href="/admin/setup">Site setup</a> first.</p>',$admin['role']);return;
            }
            $seo=new PageSeo($pdo);$pages=$seo->pages();
            if($pages===[]){$this->render(503,'Pages required','<p>Create a website page before configuring SEO.</p>',$admin['role']);return;}
            $pageId=$method==='POST'?self::positive($_POST['page_id']??null):self::selectedPage($_GET['page']??null,$pages);
            if($method==='POST'){
                $action=$_POST['action']??null;
                if($action==='save'){
                    $seo->saveDraft((int)$admin['id'],$pageId,self::revision($_POST['revision']??null),[
                        'meta_title'=>self::string($_POST['meta_title']??null),
                        'meta_description'=>self::string($_POST['meta_description']??null),
                        'social_title'=>self::string($_POST['social_title']??null),
                        'social_description'=>self::string($_POST['social_description']??null),
                        'indexable'=>isset($_POST['indexable'])?'1':'0',
                    ]);$result='draft';
                }elseif($action==='publish'){
                    $seo->publish((int)$admin['id'],$pageId,self::revision($_POST['revision']??null),self::string($_POST['confirmation']??null));$result='published';
                }elseif($action==='unpublish'){
                    $seo->unpublish((int)$admin['id'],$pageId,self::positive($_POST['published_revision']??null),self::string($_POST['confirmation']??null));$result='unpublished';
                }else throw new RuntimeException('Unsupported page SEO action.');
                if (($_GET['live']??null)==='1') {
                    $saved=$seo->state((int)$admin['id'],$pageId)['page'];
                    $slug=$saved['slug'];
                    if ($saved['status']==='draft') {
                        $target=$slug==='home'?'/admin/page?id='.$pageId:'/admin/page/preview?id='.$pageId.'&edit=1&seo=1';
                        header('Location: '.$target.'&seo_result='.$result,true,303);return;
                    }
                    if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1) throw new RuntimeException('Choose an existing public page.');
                    $target=$slug==='home'?'/':'/p/'.rawurlencode($slug);
                    header('Location: '.$target.'?edit=1&seo=1&seo_result='.$result,true,303);return;
                }
                header('Location: /admin/marketing/seo?page='.$pageId.'&result='.$result,true,303);return;
            }
            $state=$seo->state((int)$admin['id'],$pageId);
            $this->render(200,'Search & social',$this->html($pages,$state,is_string($_GET['result']??null)?$_GET['result']:null),$admin['role']);
        }catch(RuntimeException $e){
            $allowed=['Choose an existing public page.','Invalid page SEO revision.','Invalid page SEO fields.',
                'Use a plain bounded SEO title without markup or control characters.',
                'Use a plain bounded meta description without markup or control characters.',
                'Use a plain bounded social title without markup or control characters.',
                'Use a plain bounded social description without markup or control characters.',
                'Page SEO draft changed; reload before saving.','Page SEO draft changed; reload before publishing.',
                'Published page SEO snapshot changed; reload before removing it.',
                'Type the page SEO publication confirmation exactly.','Type the page SEO removal confirmation exactly.',
                'Page SEO management permission required.','Unsupported page SEO action.'];
            $message=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'Could not update page SEO.';
            $this->render(422,'SEO change refused','<p role="alert">'.self::e($message).'</p>',$admin['role']);
        }catch(Throwable){$this->render(503,'SEO unavailable','<p>Page SEO data is temporarily unavailable.</p>',$admin['role']);}
    }

    /** @param list<array{id:int,slug:string,title:string,status:string}> $pages @param array<string,mixed> $state */
    private function html(array $pages,array $state,?string $result):string
    {
        $page=$state['page'];$options='';foreach($pages as $candidate){
            $options.='<option value="'.$candidate['id'].'"'.($candidate['id']===$page['id']?' selected':'').'>'
                .self::e($candidate['title']).' · '.self::e($candidate['slug']).' · '.self::e($candidate['status']).'</option>';
        }
        return '<p class="eyebrow">MARKETING / PUBLIC DISCOVERY</p><h1>Search &amp; social metadata</h1>'
            .'<p class="intro">Configure plain public metadata for one CMS page at a time. Canonical URLs and sitemap locations are derived only from the licensed HTTPS hostname. There are no fields for URLs, markup, scripts, private media, prices, entitlements, or member records.</p>'
            .'<section class="panel"><h2>Choose page</h2><form method="get" action="/admin/marketing/seo" class="install-form">'
            .'<label for="seo-page">Website page</label><select id="seo-page" name="page">'.$options.'</select><button class="button-secondary" type="submit">Open SEO draft</button></form></section>'
            .self::editorFields($state,AdminSession::csrf(),$result);
    }

    /** Reuse the same bounded per-page forms in Design Studio. State must come from PageSeo::state. */
    public static function editorFields(array $state,string $csrf,?string $result=null,bool $live=false):string
    {
        $page=$state['page'];
        $action=$live?'/admin/marketing/seo?live=1':'/admin/marketing/seo';
        $notice=match($result){
            'draft'=>'<p role="status">Private SEO draft saved. Public metadata and discovery files were not changed.</p>',
            'published'=>'<p role="status">SEO snapshot published. Only this page’s bounded public metadata changed.</p>',
            'unpublished'=>'<p role="status">SEO snapshot removed. The published page keeps its safe title and canonical defaults.</p>',
            default=>'',
        };
        $draft=$state['draft'];$published=$state['published'];$publishedRevision=$state['published_revision'];
        $status=$published===null?'<div class="notice"><strong>No SEO snapshot.</strong> The published page uses its CMS title, canonical licensed-domain URL, and normal public indexing.</div>'
            :'<dl class="summary-list"><div><dt>Search title</dt><dd>'.self::e($published['meta_title']!==''?$published['meta_title']:'CMS page title').'</dd></div>'
                .'<div><dt>Indexing</dt><dd>'.($published['indexable']?'Index and follow':'No index, no follow').'</dd></div>'
                .'<div><dt>Meta description</dt><dd>'.self::e($published['meta_description']!==''?$published['meta_description']:'Not set').'</dd></div></dl>';
        $csrf=self::e($csrf);$id=(int)$page['id'];$revision=(int)$state['revision'];
        return $notice.'<section class="panel"><h2>Private SEO draft — '.self::e($page['title']).'</h2><p><strong>Page status:</strong> '.self::e($page['status']).'</p>'
            .'<form method="post" action="'.$action.'" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save"><input type="hidden" name="page_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$revision.'">'
            .'<label for="seo-title">Search title (optional, 70 bytes)<input id="seo-title" name="meta_title" maxlength="70" value="'.self::e($draft['meta_title']).'"></label>'
            .'<label for="seo-description">Meta description (optional, 10–300 bytes)<textarea id="seo-description" name="meta_description" maxlength="300">'.self::e($draft['meta_description']).'</textarea></label>'
            .'<label for="seo-social-title">Social title (optional, 120 bytes)<input id="seo-social-title" name="social_title" maxlength="120" value="'.self::e($draft['social_title']).'"></label>'
            .'<label for="seo-social-description">Social description (optional, 10–300 bytes)<textarea id="seo-social-description" name="social_description" maxlength="300">'.self::e($draft['social_description']).'</textarea></label>'
            .'<label><input type="checkbox" name="indexable" value="1"'.($draft['indexable']?' checked':'').'> Allow search indexing and sitemap inclusion while the CMS page is published</label>'
            .'<button class="button-secondary" type="submit">Save private SEO draft</button></form></section>'
            .'<section class="panel"><h2>Explicit publication</h2>'.$status.'<div class="public-membership-publication-grid">'
            .'<form method="post" action="'.$action.'" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="publish"><input type="hidden" name="page_id" value="'.$id.'"><input type="hidden" name="revision" value="'.$revision.'">'
            .'<label>Type <code>'.PageSeo::PUBLISH_CONFIRMATION.'</code> to publish this saved metadata<input name="confirmation" autocomplete="off" required></label><button class="install-button" type="submit"'.($revision<1?' disabled':'').'>Publish SEO snapshot</button></form>'
            .(is_int($publishedRevision)?'<form method="post" action="'.$action.'" class="install-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="unpublish"><input type="hidden" name="page_id" value="'.$id.'"><input type="hidden" name="published_revision" value="'.$publishedRevision.'">'
                .'<label>Type <code>'.PageSeo::UNPUBLISH_CONFIRMATION.'</code> to remove this snapshot<input name="confirmation" autocomplete="off" required></label><button class="button-secondary" type="submit">Remove SEO snapshot</button></form>':'')
            .'</div><p class="muted">Publishing SEO never publishes a draft CMS page, media, membership, offer, or entitlement. Unpublishing the CMS page immediately removes it from the sitemap.</p></section>';
    }

    /** @param list<array{id:int}> $pages */
    private static function selectedPage(mixed $value,array $pages):int
    {
        if($value===null)return (int)$pages[0]['id'];$id=self::positive($value);
        foreach($pages as $page)if($page['id']===$id)return $id;throw new RuntimeException('Choose an existing public page.');
    }

    private static function revision(mixed $value):int
    {
        if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1)throw new RuntimeException('Invalid page SEO revision.');return (int)$value;
    }

    private static function positive(mixed $value):int
    {
        if(!is_string($value)||preg_match('/^[1-9][0-9]{0,17}$/D',$value)!==1)throw new RuntimeException('Choose an existing public page.');return (int)$value;
    }

    private static function string(mixed $value):string
    {
        if(!is_string($value))throw new RuntimeException('Invalid page SEO fields.');return $value;
    }

    private function render(int $status,string $title,string $content,string $role):void
    {
        http_response_code($status);$edition='unknown';try{$edition=(new LicenseManager($this->root))->config()['edition']??'unknown';}catch(Throwable){}
        echo Layout::admin($title,$content,'/admin/marketing/seo',AdminSession::csrf(),$edition,$role);
    }

    private static function e(string $value):string{return Layout::escape($value);}
}
