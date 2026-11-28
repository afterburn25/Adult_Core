<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Installer\InstallationState;
use AdultCore\Pro\JobEnvelope;
use AdultCore\Pro\JobInbox;
use AdultCore\Pro\PrivateVideoTranscode;
use AdultCore\Pro\PrivateVideoHls;
use AdultCore\Pro\ProQueueRunner;
use AdultCore\Pro\ProJobReceiptAudit;
use AdultCore\Release\BackupMaintenanceAdmission;

$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);
    ++$checks;
};
$reject=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(RuntimeException){$check(true,$label);return;}
    $check(false,$label);
};
$remove=static function(string $p)use(&$remove):void{
    if(is_link($p)||is_file($p)){unlink($p);return;}
    if(!is_dir($p))return;
    foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $e)$remove($e->getPathname());
    rmdir($p);
};
$root=sys_get_temp_dir().'/ac-private-hls-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    mkdir($root.'/storage',0700);mkdir($root.'/config',0700);
    $dir=$root.'/storage/pro-video-work';mkdir($dir,0700);
    $key=bin2hex(random_bytes(32));$secret=str_repeat('h',40);
    file_put_contents($root.'/config/app-key.php','<?php return '.var_export($key,true).';');
    file_put_contents($root.'/config/database.php',"<?php return ['driver'=>'mysql','database'=>'fixture','username'=>'fixture'];");
    $state=$root.'/storage/install-state.json';
    $original=str_repeat('a',40);$normalized=str_repeat('b',40);
    $bundle=str_repeat('c',40);$unused=str_repeat('d',40);
    $mask=umask(0077);
    try{
        $proc=proc_open(['/usr/bin/ffmpeg','-v','error','-nostdin','-f','lavfi',
            '-i','testsrc2=size=320x240:rate=10','-f','lavfi','-i','sine=frequency=440:sample_rate=48000',
            '-t','4.2','-c:v','mpeg4','-threads','1','-c:a','aac',$dir.'/'.$original.'.mp4'],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
        if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Cannot generate synthetic HLS source.');
    }finally{umask($mask);}
    $before=hash_file('sha256',$dir.'/'.$original.'.mp4');
    $hls=new PrivateVideoHls($root);
    $transcode=new PrivateVideoTranscode($root);
    file_put_contents($state,InstallationState::encode('lite',$key));
    $reject(static fn()=>$hls->render($original,$bundle),'Lite cannot generate HLS');
    file_put_contents($state,InstallationState::encode('pro',$key));
    $reject(static fn()=>$hls->render('../outside',$bundle),'Input traversal refused');
    $reject(static fn()=>$hls->render($original,'../outside'),'Bundle traversal refused');
    $reject(static fn()=>$hls->render($original,$bundle),'Unnormalized MPEG4 source refused');
    $maintenance=BackupMaintenanceAdmission::begin($root);
    try{$reject(static fn()=>$hls->render($original,$bundle),'Maintenance refuses HLS processing');}
    finally{BackupMaintenanceAdmission::finish($root,$maintenance['finish_token']);}
    $check(!file_exists($dir.'/'.$bundle.'.hls'),'Rejected HLS leaves no published directory');
    $inbox=new JobInbox($root);
    $inbox->accept(JobEnvelope::create('hls-pipeline-0001','video.transcode',['asset_id'=>42],$secret),$secret);
    $report=null;$normalizedHash=null;
    $runner=new ProQueueRunner($root);
    $check($runner->runNext($secret,static function(array $job)use(
        $transcode,$hls,$original,$normalized,$bundle,$dir,&$report,&$normalizedHash
    ):bool{
        if($job['type']!=='video.transcode'||$job['payload']!==['asset_id'=>42])return false;
        $transcode->render($original,$normalized);
        $normalizedHash=hash_file('sha256',$dir.'/'.$normalized.'.mp4');
        $report=$hls->render($normalized,$bundle);
        return true;
    })==='done','Actual normalization and HLS preparation complete a signed queue job');
    $dest=$dir.'/'.$bundle.'.hls';
    $check(is_array($report)&&$report['renditions']['low']['height']===360
        &&$report['renditions']['high']['height']===720
        &&$report['renditions']['low']['segments']===3&&$report['renditions']['high']['segments']===3
        &&abs($report['duration_seconds']-4.2)<0.1,'Distinct quality levels with aligned segments');
    $master=file_get_contents($dest.'/master.m3u8');
    $check(is_string($master)&&str_contains($master,"low/index.m3u8\n")
        &&str_contains($master,"high/index.m3u8\n")&&!str_contains($master,$root),
        'Master references private relative rendition paths only');
    foreach(['low','high'] as $variant){
        $playlist=file_get_contents($dest.'/'.$variant.'/index.m3u8');
        $check(is_string($playlist)&&str_contains($playlist,'#EXT-X-ENDLIST')
            &&!str_contains($playlist,'://')&&!str_contains($playlist,'..'),'Local complete VOD playlist');
        for($i=0;$i<3;$i++){
            $segment=$dest.'/'.$variant.'/'.sprintf('seg-%05d.ts',$i);
            $check(is_file($segment)&&filesize($segment)>0&&(fileperms($segment)&0077)===0,
                'Nonempty owner-only private segment');
        }
    }
    $check((fileperms($dest)&0077)===0&&(fileperms($dest.'/master.m3u8')&0077)===0
        &&$report['bytes']<=100663296,'Private bounded HLS bundle');
    $check(hash_file('sha256',$dir.'/'.$original.'.mp4')===$before
        &&hash_file('sha256',$dir.'/'.$normalized.'.mp4')===$normalizedHash
        &&ProJobReceiptAudit::inspect($root,$secret)['done_receipts']===1,'Source bytes unchanged and signed receipt done');
    $read=static fn(string $relative,?string $siteKey=null)=>\AdultCore\Pro\PrivateHlsIntegrity::read($root,$bundle,$relative,$siteKey??$key);
    $manifest=$dest.'/integrity.json';
    $check(is_file($manifest)&&(fileperms($manifest)&0077)===0,'Site-signed owner-private integrity inventory published');
    $check($read('master.m3u8')===['bytes'=>$master,'mime_type'=>'application/vnd.apple.mpegurl'],
        'Only exact authenticated master bytes returned');
    $segment=$dest.'/high/seg-00000.ts';
    $segmentBytes=file_get_contents($segment);
    $check($read('high/seg-00000.ts')===['bytes'=>$segmentBytes,'mime_type'=>'video/mp2t'],
        'Exact authenticated MPEG-TS bytes returned');
    $reject(static fn()=>$read('high/seg-00000.ts',str_repeat('0',64)),'Wrong site key refused');
    $reject(static fn()=>$read('integrity.json'),'Private manifest cannot be requested as media');
    $reject(static fn()=>$read('high/seg-00003.ts'),'Unregistered segment refused');
    $reject(static fn()=>$read('../master.m3u8'),'Traversal refused');
    $mutated=$segmentBytes;
    $mutated[100]=chr(ord($mutated[100])^1);
    file_put_contents($segment,$mutated);
    $reject(static fn()=>$read('high/seg-00000.ts'),'Same-length tampered segment refused');
    file_put_contents($segment,$segmentBytes);
    chmod($segment,0644);
    $reject(static fn()=>$read('high/seg-00000.ts'),'Nonprivate segment refused');
    chmod($segment,0600);
    $originalManifest=file_get_contents($manifest);
    $record=json_decode($originalManifest,true,12,JSON_THROW_ON_ERROR);
    $record['files']['high/seg-00000.ts']['sha256']=hash('sha256',$mutated);
    file_put_contents($manifest,json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    $reject(static fn()=>$read('master.m3u8'),'Tampered manifest refused even for unchanged master');
    file_put_contents($manifest,$originalManifest);
    $moved=$dir.'/'.$unused.'.hls';
    rename($dest,$moved);
    try{
        $reject(static fn()=>\AdultCore\Pro\PrivateHlsIntegrity::read($root,$unused,'master.m3u8',$key),
            'Manifest copied or moved to another bundle key refused');
    }finally{rename($moved,$dest);}
    $check($read('high/seg-00000.ts')['bytes']===$segmentBytes,'Restored signed bundle verifies');
    $masterHash=hash_file('sha256',$dest.'/master.m3u8');
    $reject(static fn()=>$hls->render($normalized,$bundle),'Existing bundle cannot be overwritten');
    $check(hash_file('sha256',$dest.'/master.m3u8')===$masterHash,'Existing bundle intact');
    $link=$dir.'/'.$unused.'.mp4';
    if(!symlink($dir.'/'.$normalized.'.mp4',$link))throw new RuntimeException('Cannot create link fixture.');
    $reject(static fn()=>$hls->render($unused,$unused),'Symlink input refused');
    unlink($link);
    $check(!file_exists($dir.'/'.$unused.'.hls')&&glob($dir.'/.hls-*')===[],'Refusals leave no staged bundle');
    echo "Passed {$checks} real private HLS checks.\n";
}finally{$remove($root);}
