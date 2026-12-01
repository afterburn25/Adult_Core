<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoJobQueue;
use AdultCore\Creator\CreatorVideoProcessingSchema;
use AdultCore\Creator\CreatorVideoProcessor;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallationGate;

$args=array_slice($argv,1);
$validOnce=$args===['--once'];
$validRecovery=count($args)===4&&$args[0]==='--recover-stale'&&ctype_digit($args[1])
    &&$args[2]==='--actor-id'&&ctype_digit($args[3])&&(int)$args[1]>0&&(int)$args[3]>0;
if(PHP_SAPI!=='cli'||(!$validOnce&&!$validRecovery)){
    fwrite(STDERR,"Usage:\n  php scripts/process-creator-video.php --once\n  php scripts/process-creator-video.php --recover-stale JOB_ID --actor-id OWNER_ID\n");
    exit(64);
}
$root=dirname(__DIR__);
try{
    if((new InstallationGate($root))->status()!==InstallationGate::READY)
        throw new RuntimeException('Creator video processing requires a ready installed site.');
    $pdo=Connection::open($root);
    if(!CreatorVideoProcessingSchema::installed($pdo))
        throw new RuntimeException('Creator video processing migration is not installed.');
    $processor=new CreatorVideoProcessor($root,$pdo,new CreatorVideoJobQueue($pdo));
    if($validRecovery){
        $processor->recoverStale((int)$args[1],(int)$args[3]);
        echo "Stale creator video claim moved to retained failed state. No output was approved or published.\n";
        exit(0);
    }
    $result=$processor->processNext();
    if($result===null){echo "No queued creator video job.\n";exit(0);}
    echo "Creator video job {$result['job_id']} attempt {$result['attempt']} staged pending scanner and owner review. No media was approved or published.\n";
}catch(Throwable){
    fwrite(STDERR,"Creator video processing failed closed; inspect the private retained job evidence.\n");
    exit(1);
}
