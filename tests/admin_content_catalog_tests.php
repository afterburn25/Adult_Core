<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Http\AdminContentLibraryController;
use AdultCore\Media\AdminContentCatalog;

$passed=0;$failed=[];
function contentCatalogCheck(string $name,bool $value):void
{
    global $passed,$failed;
    if($value)++$passed;else $failed[]=$name;
}
function contentCatalogRefuses(string $name,callable $action):void
{
    try{$action();contentCatalogCheck($name,false);}catch(RuntimeException){contentCatalogCheck($name,true);}
}

$filters=AdminContentCatalog::filters([
    'q'=>'  retained title  ','status'=>'draft','review'=>'pending','media'=>'image','source'=>'creator',
]);
contentCatalogCheck('Content filters normalize a bounded private search',$filters===[
    'q'=>'retained title','status'=>'draft','review'=>'pending','media'=>'image','source'=>'creator',
]);
contentCatalogRefuses('Array search input is refused',static fn()=>AdminContentCatalog::filters(['q'=>['private']]));
contentCatalogRefuses('Unsupported lifecycle filter is refused',static fn()=>AdminContentCatalog::filters(['status'=>'scheduled']));
contentCatalogRefuses('Control characters are refused',static fn()=>AdminContentCatalog::filters(['q'=>"private\nrecord"]));
contentCatalogRefuses('Oversized search is refused',static fn()=>AdminContentCatalog::filters(['q'=>str_repeat('x',81)]));
contentCatalogCheck('Empty and canonical keyset cursors normalize safely',AdminContentCatalog::cursor('')===null&&AdminContentCatalog::cursor('42')===42);
contentCatalogRefuses('Forged keyset cursor is refused',static fn()=>AdminContentCatalog::cursor('4 OR 1=1'));

$items=[
    ['id'=>9,'title'=>'<script>private</script>','status'=>'draft','visibility'=>'private','review_status'=>'pending',
        'creator_owned'=>1,'media_count'=>2,'image_count'=>1,'video_count'=>1,'pending_media'=>1,'approved_media'=>1,
        'latest_clean_scans'=>1,'performer_count'=>1,'approved_performers'=>0,'open_reports'=>1,'takedown_records'=>0,
        'presentation_revision'=>2,'active_video_inputs'=>1,'registered_videos'=>0],
    ['id'=>8,'title'=>'Published','status'=>'published','visibility'=>'members','review_status'=>'approved',
        'creator_owned'=>0,'media_count'=>1,'image_count'=>1,'video_count'=>0,'pending_media'=>0,'approved_media'=>1,
        'latest_clean_scans'=>1,'performer_count'=>0,'approved_performers'=>0,'open_reports'=>0,'takedown_records'=>0,
        'presentation_revision'=>null,'active_video_inputs'=>0,'registered_videos'=>0],
];
$summary=AdminContentCatalog::summary($items);
contentCatalogCheck('Page summary distinguishes lifecycle and attention without global totals',$summary===['shown'=>2,'drafts'=>1,'published'=>1,'attention'=>1]);
$html=AdminContentLibraryController::content(AdminContentCatalog::filters([]),['items'=>$items,'next'=>8]);
contentCatalogCheck('Renderer escapes retained private titles',str_contains($html,'&lt;script&gt;private&lt;/script&gt;')&&!str_contains($html,'<script>private</script>'));
contentCatalogCheck('Renderer exposes generic state but no private storage metadata',
    str_contains($html,'Revision 2 retained')&&str_contains($html,'awaiting processing/review')
    &&!str_contains($html,'private_storage_key')&&!str_contains($html,'input_key')&&!str_contains($html,'provider'));
contentCatalogCheck('Renderer retains normalized filters in bounded continuation',
    str_contains($html,'before=8')&&str_contains($html,'Older matching content'));
contentCatalogCheck('Workspace contains no state-changing form',
    !str_contains($html,'method="post"')&&!str_contains($html,'name="action"')
    &&!str_contains($html,'name="csrf"'));
$ownerHtml=AdminContentLibraryController::content(AdminContentCatalog::filters([]),['items'=>$items,'next'=>null],false,str_repeat('a',64),[]);
contentCatalogCheck('Publisher view exposes only CSRF-protected schedule intent for private drafts',
    str_contains($ownerHtml,'method="post"')&&str_contains($ownerHtml,'name="csrf"')
    &&str_contains($ownerHtml,'name="action" value="schedule"')
    &&str_contains($ownerHtml,'Schedule publication'));

if($failed!==[]){fwrite(STDERR,"Failed:\n - ".implode("\n - ",$failed)."\n");exit(1);}
echo "Admin content catalog tests passed: {$passed}\n";
