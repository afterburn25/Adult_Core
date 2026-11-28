<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Installer\InstallationState;
use AdultCore\Pro\PrivateVideoTranscode;
use AdultCore\Pro\JobInbox;
use AdultCore\Pro\JobEnvelope;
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
$remove=static function(string $path)use(&$remove):void{
    if(is_link($path)||is_file($path)){unlink($path);return;}
    if(!is_dir($path))return;
    foreach(new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $e)$remove($e->getPathname());
    rmdir($path);
};
$root=sys_get_temp_dir().'/ac-video-transcode-'.bin2hex(random_bytes(8));
mkdir($root,0700);
try{
    mkdir($root.'/storage',0700);mkdir($root.'/config',0700);
    $dir=$root.'/storage/pro-video-work';mkdir($dir,0700);
    $key=bin2hex(random_bytes(32));$secret=str_repeat('t',40);
    file_put_contents($root.'/config/app-key.php','<?php return '.var_export($key,true).';');
    file_put_contents($root.'/config/database.php',"<?php return ['driver'=>'mysql','database'=>'fixture','username'=>'fixture'];");
    $state=$root.'/storage/install-state.json';
    $input=str_repeat('a',40);$output=str_repeat('b',40);$other=str_repeat('c',40);
    $long=str_repeat('d',40);$silent=str_repeat('e',40);$silentOut=str_repeat('f',40);
    $source=$dir.'/'.$input.'.mp4';
    $generate=static function(string $path,string $duration,bool $audio,bool $tiny=false):void{
        $args=['/usr/bin/ffmpeg','-hide_banner','-loglevel','error','-nostdin','-f','lavfi',
            '-i',$tiny?'testsrc2=size=16x16:rate=1':'testsrc2=size=320x240:rate=5'];
        if($audio)$args=array_merge($args,['-f','lavfi','-i','sine=frequency=440:sample_rate=48000']);
        $args=array_merge($args,['-t',$duration,'-c:v','mpeg4','-threads','1']);
        if($audio)$args=array_merge($args,['-c:a','aac']);
        $args[]=$path;
        $mask=umask(0077);
        try{
            $proc=proc_open($args,[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],
                2=>['file','/dev/null','w']],$pipes);
            if(!is_resource($proc)||proc_close($proc)!==0)
                throw new RuntimeException('Cannot generate synthetic MP4 fixture.');
        }finally{umask($mask);}
    };
    $generate($source,'1',true);
    $before=hash_file('sha256',$source);
    $renderer=new PrivateVideoTranscode($root);
    file_put_contents($state,InstallationState::encode('lite',$key));
    $reject(static fn()=>$renderer->render($input,$output),'Lite transcode refused');
    file_put_contents($state,InstallationState::encode('pro',$key));
    $reject(static fn()=>$renderer->render('../outside',$output),'Input traversal refused');
    $reject(static fn()=>$renderer->render($input,'../outside'),'Output traversal refused');
    $reject(static fn()=>$renderer->render($input,$input),'In-place conversion refused');
    chmod($source,0644);
    $reject(static fn()=>$renderer->render($input,$output),'Insecure input refused');
    chmod($source,0600);
    $guard=BackupMaintenanceAdmission::begin($root);
    try{$reject(static fn()=>$renderer->render($input,$output),'Maintenance refuses transcoding');}
    finally{BackupMaintenanceAdmission::finish($root,$guard['finish_token']);}
    $check(!file_exists($dir.'/'.$output.'.mp4'),'Denied conversion leaves no output');
    $inbox=new JobInbox($root);
    $inbox->accept(JobEnvelope::create('transcode-test-01','video.transcode',['asset_id'=>42],$secret),$secret);
    $runner=new ProQueueRunner($root);$result=null;
    $check($runner->runNext($secret,static function(array $job)use($renderer,$input,$output,&$result):bool{
        if($job['type']!=='video.transcode'||$job['payload']!==['asset_id'=>42])return false;
        $result=$renderer->render($input,$output);
        return true;
    })==='done','Actual H.264/AAC transcode completes signed queue job');
    $dest=$dir.'/'.$output.'.mp4';
    $check(is_array($result)&&$result['width']===960&&$result['height']===720
        &&$result['has_audio']===true&&abs($result['duration_seconds']-1.0)<0.1
        &&$result['bytes']===filesize($dest)&&$result['bytes']<67108864
        &&(fileperms($dest)&0077)===0,'Validated private MP4 preserves audio and duration');
    $check(ProJobReceiptAudit::inspect($root,$secret)['done_receipts']===1
        &&hash_file('sha256',$source)===$before,'Authenticated terminal receipt and original input unchanged');
    $digest=hash_file('sha256',$dest);
    $reject(static fn()=>$renderer->render($input,$output),'Existing output cannot be overwritten');
    $check(hash_file('sha256',$dest)===$digest,'Existing MP4 retained');
    $generate($dir.'/'.$silent.'.mp4','1',false);
    $muted=$renderer->render($silent,$silentOut);
    $check($muted['has_audio']===false&&abs($muted['duration_seconds']-1.0)<0.1,
        'Silent source remains silent');
    $generate($dir.'/'.$long.'.mp4','122',false,true);
    $reject(static fn()=>$renderer->render($long,$other),'Over-duration source rejected');
    $bad=$dir.'/'.$other.'.mp4';
    file_put_contents($bad,'not a video');chmod($bad,0600);
    $reject(static fn()=>$renderer->render($other,$long),'Nonvideo input refused');
    unlink($bad);
    if(!symlink($source,$bad))throw new RuntimeException('Cannot prepare symlink fixture.');
    $reject(static fn()=>$renderer->render($other,$long),'Symlinked private input refused');
    unlink($bad);
    $check(!file_exists($bad)&&glob($dir.'/.transcode-*')===[],
        'Rejected transcoding leaves no private output or staging file');
    echo "Passed {$checks} real private MP4 transcode checks.\n";
}finally{$remove($root);}
