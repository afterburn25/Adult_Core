<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Backup\RemoteBackupMonitorReceipt;

$checks=0;
$check=static function(bool $condition,string $label)use(&$checks):void{
    if(!$condition)throw new RuntimeException('Remote backup monitor receipt: '.$label);$checks++;
};
$reject=static function(callable $callback,string $label)use($check):void{
    try{$callback();}catch(Throwable){$check(true,$label);return;}
    throw new RuntimeException('Remote backup monitor receipt failed to reject '.$label);
};
$remove=static function(string $path)use(&$remove):void{
    if(is_file($path)||is_link($path)){unlink($path);return;}
    if(!is_dir($path))return;
    foreach(scandir($path)?:[] as $entry)if($entry!=='.'&&$entry!=='..')$remove($path.'/'.$entry);
    rmdir($path);
};

$tmp=sys_get_temp_dir().'/adult-core-remote-monitor-receipt-'.bin2hex(random_bytes(6));
mkdir($tmp,0700);mkdir($tmp.'/config',0700);mkdir($tmp.'/storage',0700);
try{
    $appKey=bin2hex(random_bytes(32));
    file_put_contents($tmp.'/config/app-key.php',"<?php return '$appKey';\n");chmod($tmp.'/config/app-key.php',0600);
    $result=['archive'=>'adult-core-20261204T010000Z.123456-012345abcdef.acfull',
        'sha256'=>str_repeat('a',64),'created_at'=>'2026-12-04T00:00:00+00:00',
        'age_seconds'=>3600,'recognized_objects'=>3];
    $record=RemoteBackupMonitorReceipt::publish($tmp,$result,2,new DateTimeImmutable('2026-12-04T01:00:00Z'));
    $check(RemoteBackupMonitorReceipt::inspect($tmp)===$record,'Published record verifies exactly');
    $health=RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T01:30:00Z'));
    $rendered=json_encode($health,JSON_THROW_ON_ERROR);
    $check($health['pass']===true&&!str_contains($rendered,$result['archive'])
        &&!str_contains($rendered,$result['sha256'])&&!str_contains($rendered,$tmp),
        'Current health is generic and redacted');
    $failed=RemoteBackupMonitorReceipt::publishFailure($tmp,2,new DateTimeImmutable('2026-12-04T01:01:00Z'));
    $failedRaw=json_encode($failed,JSON_THROW_ON_ERROR);
    $check(array_keys($failed)===['schema','status','checked_at','max_age_hours','mac']
        &&$failed['status']==='failure'&&!str_contains($failedRaw,$result['archive'])
        &&!str_contains($failedRaw,$result['sha256'])&&!str_contains($failedRaw,$tmp)
        &&RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T01:01:01Z'))['pass']===false,
        'Later failure immediately replaces success with generic authenticated state');
    $recovered=$result;$recovered['age_seconds']=3720;
    RemoteBackupMonitorReceipt::publish($tmp,$recovered,2,new DateTimeImmutable('2026-12-04T01:02:00Z'));
    $check(RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===true,
        'Later fully verified success recovers health after failure');
    $check(RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T03:00:01Z'))['pass']===false,
        'Recorded threshold expires archive and check evidence');
    $check(RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-03T23:00:00Z'))['pass']===false,
        'Future-dated receipt evidence fails closed');
    $path=$tmp.'/storage/.remote-backup-monitor.json';$raw=(string)file_get_contents($path);
    file_put_contents($path,str_replace(str_repeat('a',64),str_repeat('b',64),$raw));chmod($path,0600);
    $check(RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===false,
        'Tampered private receipt becomes an undetailed failure');
    file_put_contents($path,$raw);chmod($path,0600);
    if(DIRECTORY_SEPARATOR==='/'&&link($path,$tmp.'/storage/hardlink')){
        $reject(static fn()=>RemoteBackupMonitorReceipt::inspect($tmp),'multiply linked receipt');
        unlink($tmp.'/storage/hardlink');
    }
    $replacement=RemoteBackupMonitorReceipt::publish($tmp,$result,2,new DateTimeImmutable('2026-12-04T01:01:00Z'));
    $check($replacement['checked_at']==='2026-12-04T01:01:00Z'
        &&RemoteBackupMonitorReceipt::inspect($tmp)===$replacement,'Atomic replacement publishes and rereads exact new record');
    $reject(static fn()=>RemoteBackupMonitorReceipt::publish($tmp,$result,0),'zero maximum age');
    $reject(static fn()=>RemoteBackupMonitorReceipt::publishFailure($tmp,0),'zero failure maximum age');
    $wrongAge=$result;$wrongAge['age_seconds']=1;
    $reject(static fn()=>RemoteBackupMonitorReceipt::publish($tmp,$wrongAge,2,new DateTimeImmutable('2026-12-04T01:00:00Z')),
        'freshness result detached from authenticated archive time');
    $invalid=$result;$invalid['archive']='../escape.acfull';
    $reject(static fn()=>RemoteBackupMonitorReceipt::publish($tmp,$invalid,2),'unsafe archive identity');
    $legacy=['schema'=>'adult-core-remote-backup-monitor-v1','archive'=>$result['archive'],
        'sha256'=>$result['sha256'],'archive_created_at'=>$result['created_at'],
        'checked_at'=>'2026-12-04T01:01:00Z','max_age_hours'=>2,
        'recognized_objects'=>$result['recognized_objects']];
    $legacy['mac']=hash_hmac('sha256',$legacy['schema']."\n".json_encode($legacy,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        (string)hex2bin($appKey));
    file_put_contents($path,json_encode($legacy,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");chmod($path,0600);
    $check(RemoteBackupMonitorReceipt::inspect($tmp)===$legacy
        &&RemoteBackupMonitorReceipt::health($tmp,new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===true,
        'Existing v1 success receipt remains readable across runtime upgrade');
    $beforeMissingKey=(string)file_get_contents($path);unlink($tmp.'/config/app-key.php');
    $reject(static fn()=>RemoteBackupMonitorReceipt::publishFailure($tmp,2),'unavailable installation identity');
    $check(file_get_contents($path)===$beforeMissingKey,'Identity failure cannot replace existing monitor state');
    file_put_contents($tmp.'/config/app-key.php',"<?php return '$appKey';\n");chmod($tmp.'/config/app-key.php',0600);
    unlink($path);
    $check(RemoteBackupMonitorReceipt::inspect($tmp)===null
        &&RemoteBackupMonitorReceipt::health($tmp)['pass']===false,'Missing receipt remains an explicit local failure');
    echo "Passed $checks remote backup monitor receipt checks.\n";
}finally{$remove($tmp);}
