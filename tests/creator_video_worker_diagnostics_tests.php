<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoWorkerLifecycle;
use AdultCore\Creator\CreatorVideoWorkerTelemetry;

$root=sys_get_temp_dir().'/ac-worker-diagnostics-'.bin2hex(random_bytes(8));
$storage=$root.'/storage';$config=$root.'/config';
if(!mkdir($storage,0700,true)||!mkdir($config,0700)||!chmod($storage,0700)||!chmod($config,0700))
    throw new RuntimeException('Cannot create private worker diagnostics fixture.');
$key=bin2hex(random_bytes(32));
file_put_contents($config.'/app-key.php','<?php return '.var_export($key,true).';');
chmod($config.'/app-key.php',0600);
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $call,string $message):void{
    try{$call();}catch(Throwable){return;}throw new RuntimeException($message);
};
try{
    $check(CreatorVideoWorkerTelemetry::inspect($root)===null,'Missing telemetry must be reported as not observed.');
    $idle=CreatorVideoWorkerLifecycle::status($root);
    $check(!$idle['local_worker_running']&&!file_exists($storage.'/.creator-video-worker.lock'),
        'Read-only lifecycle status must not create a worker lock file.');

    $start=CreatorVideoWorkerTelemetry::start($root);
    $check($start['sequence']===1&&$start['state']==='running'&&$start['last_outcome']==='none'
        &&$start['consecutive_failures']===0,'First worker start must publish authenticated running telemetry.');
    $settled=CreatorVideoWorkerTelemetry::finish($root,'idle');
    $check($settled['sequence']===2&&$settled['state']==='idle'&&$settled['last_outcome']==='idle'
        &&$settled['last_success_at']!==null&&$settled['consecutive_failures']===0,
        'Idle poll must retain a successful authenticated heartbeat.');

    CreatorVideoWorkerTelemetry::start($root);
    $interrupted=CreatorVideoWorkerTelemetry::start($root);
    $check($interrupted['sequence']===4&&$interrupted['state']==='running'
        &&$interrupted['last_outcome']==='interrupted'&&$interrupted['consecutive_failures']===1
        &&$interrupted['last_failure_at']!==null,
        'A replacement start must preserve an abandoned prior invocation as failure evidence.');
    $failed=CreatorVideoWorkerTelemetry::finish($root,'failed');
    $check($failed['sequence']===5&&$failed['state']==='failed'&&$failed['last_outcome']==='failed'
        &&$failed['consecutive_failures']===2,'A failed retry must increment retained failure diagnostics.');

    CreatorVideoWorkerTelemetry::start($root);
    $processed=CreatorVideoWorkerTelemetry::finish($root,'processed');
    $check($processed['sequence']===7&&$processed['state']==='idle'&&$processed['last_outcome']==='processed'
        &&$processed['consecutive_failures']===0&&CreatorVideoWorkerTelemetry::inspect($root)===$processed,
        'A completed job must reset consecutive failures and verify from exact stored bytes.');

    $path=$storage.'/.creator-video-worker-status.json';
    $tampered=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
    $tampered['sequence']++;
    file_put_contents($path,json_encode($tampered,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
    chmod($path,0600);
    $reject(static fn()=>CreatorVideoWorkerTelemetry::inspect($root),'Changed telemetry must fail authentication.');
    $reject(static fn()=>CreatorVideoWorkerTelemetry::start($root),'A new worker must not overwrite changed telemetry evidence.');

    $controller=(string)file_get_contents(dirname(__DIR__).'/src/Http/ProVideoWorkerController.php');
    $monitor=(string)file_get_contents(dirname(__DIR__).'/src/Creator/CreatorVideoWorkerMonitor.php');
    $alert=(string)file_get_contents(dirname(__DIR__).'/src/Creator/CreatorVideoWorkerAlert.php');
    $processor=(string)file_get_contents(dirname(__DIR__).'/src/Creator/CreatorVideoProcessor.php');
    $admin=(string)file_get_contents(dirname(__DIR__).'/src/Http/AdminController.php');
    $service=(string)file_get_contents(dirname(__DIR__).'/examples/pro-worker/adult-core-creator-video.service');
    $check(str_contains($monitor,'adult-core-pro-video-worker-diagnostics-v1')
        &&str_contains($monitor,"'production_ready'=>false")
        &&str_contains($controller,'Export redacted worker diagnostics')
        &&str_contains($controller,'Recipients and transport credentials are never displayed')
        &&str_contains($alert,'adult-core-pro-video-worker-alert-v1')
        &&str_contains($alert,"SELECT GET_LOCK(?,0)")
        &&str_contains($processor,'CreatorVideoWorkerAlert')
        &&str_contains($admin,"'/admin/pro-video-worker'")
        &&str_contains($service,'Restart=on-failure')&&str_contains($service,'StartLimitBurst=3')
        &&str_contains($service,'StandardError=journal'),
        'Installed Pro diagnostics, bounded email alerts and systemd restart/journal policy must remain wired.');
}finally{
    foreach(array_reverse(glob($storage.'/*')?:[]) as $path)@unlink($path);
    foreach(array_reverse(glob($storage.'/.*')?:[]) as $path)
        if(!in_array(basename($path),['.','..'],true))@unlink($path);
    @unlink($config.'/app-key.php');@rmdir($storage);@rmdir($config);@rmdir($root);
}

echo "Passed creator video worker telemetry, tamper, route and restart diagnostics checks.\n";
