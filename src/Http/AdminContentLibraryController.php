<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Media\AdminContentCatalog;
use AdultCore\UI\Layout;
use RuntimeException;
use Throwable;

/** Read-only private catalog; every state transition remains in moderation. */
final class AdminContentLibraryController
{
    public function __construct(private readonly string $root){}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if(!RolePolicy::allows($admin['role'],'content.moderate')){
            $this->render(403,'Access denied','<p>Moderation permission required.</p>',$admin['role']);return;
        }
        if($method!=='GET'){
            header('Allow: GET');
            $this->render(405,'Method not allowed','<p>The content library is read-only.</p>',$admin['role']);return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!AdminContentCatalog::installed($pdo)){
                $this->render(503,'Content library unavailable',
                    '<p><a href="/admin/setup">Apply the installed media and gallery migrations</a> before using this workspace.</p>',
                    $admin['role']);return;
            }
            $filters=AdminContentCatalog::filters($_GET);
            $before=AdminContentCatalog::cursor($_GET['before']??null);
            $page=(new AdminContentCatalog($pdo))->page($filters,$before);
            $this->render(200,'Content library',self::content($filters,$page,$before!==null),$admin['role']);
        }catch(RuntimeException $error){
            $allowed=['Invalid content library filters.','Invalid content library cursor.',
                'Search must be valid text no longer than 80 bytes.'];
            if(in_array($error->getMessage(),$allowed,true)){
                $this->render(422,'Content library error','<p>'.self::e($error->getMessage()).'</p>'
                    .'<p><a href="/admin/content">Return to the content library</a>.</p>',$admin['role']);return;
            }
            $this->render(503,'Content library unavailable','<p>Private content records could not be read.</p>',$admin['role']);
        }catch(Throwable){
            $this->render(503,'Content library unavailable','<p>Private content records could not be read.</p>',$admin['role']);
        }
    }

    /** @param array{q:string,status:string,review:string,media:string,source:string} $filters
     *  @param array{items:list<array<string,mixed>>,next:?int} $page */
    public static function content(array $filters,array $page,bool $older=false):string
    {
        $summary=AdminContentCatalog::summary($page['items']);
        $html='<section class="content-library-hero"><div><p class="section-overline">ADVANCED CONTENT MANAGEMENT</p>'
            .'<h1>Content library</h1><p>Find retained content and review its local lifecycle, safety, media, presentation and processing state. '
            .'This workspace cannot approve, publish, restore, schedule or grant access.</p></div>'
            .'<a class="btn btn-ghost" href="/admin/moderation">Open moderation</a></section>'
            .'<section class="content-library-metrics" aria-label="Current page summary">'
            .self::metric('Shown',$summary['shown']).self::metric('Drafts',$summary['drafts'])
            .self::metric('Published',$summary['published']).self::metric('Needs review',$summary['attention']).'</section>'
            .'<section class="panel"><h2>Search and organize</h2><form class="content-library-filters" method="get" action="/admin/content">'
            .'<label for="content-q">Title search</label><input id="content-q" name="q" maxlength="80" value="'.self::e($filters['q']).'" placeholder="Search retained titles">'
            .self::select('status','Lifecycle',['all'=>'All lifecycle states','draft'=>'Draft','published'=>'Published','quarantined'=>'Quarantined','rejected'=>'Rejected'],$filters['status'])
            .self::select('review','Review',['all'=>'All review states','pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected'],$filters['review'])
            .self::select('media','Media',['all'=>'All media','image'=>'Has images','video'=>'Has video','empty'=>'No media'],$filters['media'])
            .self::select('source','Source',['all'=>'All sources','site'=>'Site-managed','creator'=>'Creator-owned'],$filters['source'])
            .'<button class="btn" type="submit">Apply filters</button><a href="/admin/content">Clear</a></form></section>';
        if($page['items']===[]){
            $html.='<section class="panel content-library-empty"><h2>No matching content</h2>'
                .'<p>No retained record matched these private filters. No content state was changed.</p></section>';
        }else{
            $html.='<section aria-labelledby="content-results"><div class="package-catalog-heading"><div><h2 id="content-results">Content records</h2>'
                .'<p class="muted">Newest first; up to 24 records per bounded page.</p></div></div><div class="content-library-grid">';
            foreach($page['items'] as $item)$html.=self::card($item);
            $html.='</div></section>';
        }
        $query=$filters;
        if($page['next']!==null){$query['before']=(string)$page['next'];$html.='<p class="content-library-pagination"><a class="btn btn-ghost" href="/admin/content?'.self::e(http_build_query($query,'','&',PHP_QUERY_RFC3986)).'">Older matching content</a></p>';}
        if($older)$html.='<p class="content-library-pagination"><a href="/admin/content?'.self::e(http_build_query($filters,'','&',PHP_QUERY_RFC3986)).'">Back to newest matching content</a></p>';
        return $html;
    }

    /** @param array<string,mixed> $item */
    private static function card(array $item):string
    {
        $id=(int)$item['id'];$media=(int)$item['media_count'];$clean=(int)$item['latest_clean_scans'];
        $creator=(int)$item['creator_owned']===1;
        $presentation=$creator
            ?($item['presentation_revision']===null?'Missing presentation':'Revision '.(int)$item['presentation_revision'].' retained')
            :'Not creator-managed';
        $processing=(int)$item['active_video_inputs']>0
            ?(int)$item['active_video_inputs'].' input(s) awaiting processing/review'
            :((int)$item['registered_videos']>0?(int)$item['registered_videos'].' registered video(s)':'No active video work');
        $alerts=[];
        if((int)$item['open_reports']>0)$alerts[]=(int)$item['open_reports'].' open report(s)';
        if((int)$item['takedown_records']>0)$alerts[]=(int)$item['takedown_records'].' retained/open takedown record(s)';
        if($item['review_status']!=='approved')$alerts[]='Content review '.(string)$item['review_status'];
        $reviewUrl=$item['visibility']==='private'&&in_array($item['status'],['draft','quarantined','rejected'],true)
            ?'/admin/moderation/draft/'.$id:'/admin/moderation?audit_content='.$id;
        return '<article class="content-library-card" data-content-id="'.$id.'"><header><div><span class="pill">#'.$id.'</span> '
            .'<span class="pill">'.self::e((string)$item['status']).'</span></div><span class="content-source">'.($creator?'Creator':'Site').'</span></header>'
            .'<h3>'.self::e((string)$item['title']).'</h3><p class="content-card-state">'.self::e((string)$item['visibility'])
            .' · review '.self::e((string)$item['review_status']).'</p><dl>'
            .'<div><dt>Media</dt><dd>'.$media.' total · '.(int)$item['image_count'].' image · '.(int)$item['video_count'].' video</dd></div>'
            .'<div><dt>Latest scan records</dt><dd>'.$clean.' clean of '.$media.' retained media</dd></div>'
            .'<div><dt>Human media review</dt><dd>'.(int)$item['approved_media'].' approved · '.(int)$item['pending_media'].' pending</dd></div>'
            .'<div><dt>Performer records</dt><dd>'.(int)$item['approved_performers'].' approved of '.(int)$item['performer_count'].'</dd></div>'
            .'<div><dt>Gallery presentation</dt><dd>'.self::e($presentation).'</dd></div>'
            .'<div><dt>Processing</dt><dd>'.self::e($processing).'</dd></div></dl>'
            .($alerts===[]?'<p class="content-card-alert is-clear">No local report/takedown flags on this record.</p>'
                :'<p class="content-card-alert">'.self::e(implode(' · ',$alerts)).'</p>')
            .'<a class="content-card-action" href="'.self::e($reviewUrl).'">Review authoritative record <span aria-hidden="true">→</span></a></article>';
    }

    private static function metric(string $label,int $value):string{return '<article><strong>'.$value.'</strong><span>'.self::e($label).'</span></article>';}
    /** @param array<string,string> $options */
    private static function select(string $name,string $label,array $options,string $current):string
    {
        $html='<label for="content-'.self::e($name).'">'.self::e($label).'</label><select id="content-'.self::e($name).'" name="'.self::e($name).'">';
        foreach($options as $value=>$text)$html.='<option value="'.self::e($value).'"'.($value===$current?' selected':'').'>'.self::e($text).'</option>';
        return $html.'</select>';
    }

    private function render(int $status,string $title,string $content,string $role):void
    {
        http_response_code($status);
        $edition=(new LicenseManager($this->root))->config()['edition']??'unknown';
        echo Layout::admin($title,$content,'/admin/content',AdminSession::csrf(),$edition,$role);
    }
    private static function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
