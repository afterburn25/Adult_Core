<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Support\Gate8Acceptance;
use AdultCore\Support\ReleaseReadiness;
$dir=sys_get_temp_dir().'/ac-gate8-'.bin2hex(random_bytes(12));
if(!mkdir($dir,0700))throw new RuntimeException('Cannot create fixture.');
try {
    $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
    $pub=openssl_pkey_get_details($key)['key'];
    $pin=hash('sha256',$pub);
    $commit=str_repeat('a',40);
    $now=time();
    $checks=[];
    foreach(Gate8Acceptance::CRITERIA as $id){
        $file=$dir.'/'.$id.'.json';
        $bytes=json_encode(['synthetic_fixture_only'=>$id],JSON_THROW_ON_ERROR);
        file_put_contents($file,$bytes);
        chmod($file,0600);
        $checks[$id]=['result'=>'pass','sha256'=>hash('sha256',$bytes)];
    }
    $record=['schema'=>'adult-core-gate8-acceptance-v1','gate'=>8,
        'commit'=>$commit,'reviewed_at_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now),'checks'=>$checks];
    $signed=static function(array $r)use($key):array{
        $raw=json_encode($r,JSON_THROW_ON_ERROR);
        if(!openssl_sign($raw,$sig,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException('Fixture signing failed.');
        return [$raw,base64_encode($sig)];
    };
    [$raw,$sig]=$signed($record);
    $verify=static fn(string $raw,string $sig,?string $pinArg=null,?string $commitArg=null)=>
        Gate8Acceptance::verify($raw,$sig,$pub,$pinArg??$pin,$commitArg??$commit,$dir,$now);
    $reject=static function(callable $fn):void{
        try{$fn();}catch(Throwable){return;}
        throw new RuntimeException('Invalid acceptance fixture was accepted.');
    };
    $ok=$verify($raw,$sig);
    if($ok['signed_acceptance_verified']!==true||$ok['production_ready']!==false
        ||$ok['criteria_verified']!==Gate8Acceptance::CRITERIA||ReleaseReadiness::productionReady())
        throw new RuntimeException('Signed synthetic evidence must not authorize release.');
    $reject(static fn()=>$verify($raw,$sig,str_repeat('0',64)));
    $reject(static fn()=>$verify($raw,$sig,$pin,str_repeat('b',40)));
    $reject(static fn()=>$verify($raw,base64_encode(str_repeat('x',256))));
    $reject(static fn()=>$verify($raw." ",$sig));
    foreach(['missing','failed','stale','future','wrong_gate'] as $case){
        $bad=$record;
        if($case==='missing')unset($bad['checks'][Gate8Acceptance::CRITERIA[0]]);
        if($case==='failed')$bad['checks'][Gate8Acceptance::CRITERIA[0]]['result']='fail';
        if($case==='stale')$bad['reviewed_at_utc']=gmdate('Y-m-d\TH:i:s\Z',$now-31*86400);
        if($case==='future')$bad['reviewed_at_utc']=gmdate('Y-m-d\TH:i:s\Z',$now+60);
        if($case==='wrong_gate')$bad['gate']=7;
        [$badRaw,$badSig]=$signed($bad);
        $reject(static fn()=>$verify($badRaw,$badSig));
    }
    $file=$dir.'/'.Gate8Acceptance::CRITERIA[0].'.json';
    $original=file_get_contents($file);
    file_put_contents($file,'tampered');
    $reject(static fn()=>$verify($raw,$sig));
    file_put_contents($file,$original);
    chmod($file,0644);
    $reject(static fn()=>$verify($raw,$sig));
    chmod($file,0600);
    if(!link($file,$dir.'/alias'))throw new RuntimeException('Cannot create hardlink fixture.');
    $reject(static fn()=>$verify($raw,$sig));
    unlink($dir.'/alias');
    foreach(['record.json'=>$raw,'record.sig'=>$sig,'reviewer.pem'=>$pub] as $name=>$bytes)
        file_put_contents($dir.'/'.$name,$bytes);
    $cmd=implode(' ',array_map('escapeshellarg',[PHP_BINARY,dirname(__DIR__).'/scripts/verify-gate8-acceptance.php',
        $dir.'/record.json',$dir.'/record.sig',$dir.'/reviewer.pem',$pin,$commit,$dir]));
    $out=[];exec($cmd.' 2>&1',$out,$exit);
    if($exit!==0||!str_contains(implode("\n",$out),'"production_ready": false'))
        throw new RuntimeException('Acceptance CLI rejected signed fixture or omitted release denial.');
    echo "Gate 8 signed evidence and negative acceptance checks passed. No production approval.\n";
}finally{
    foreach(scandir($dir) as $name)if($name!=='.'&&$name!=='..')unlink($dir.'/'.$name);
    rmdir($dir);
}
