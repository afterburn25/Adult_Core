<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoWorkerTelemetry;
use AdultCore\Database\Connection;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){
    fwrite(STDERR,"Refusing worker alert fixture without disposable database confirmation.\n");exit(2);
}
$action=$argv[1]??'';
if(PHP_SAPI!=='cli'||count($argv)!==2||!in_array($action,['fail','recover','state'],true)){
    fwrite(STDERR,"Usage: php tests/pro_worker_alert_fixture.php fail|recover|state\n");exit(64);
}
$root=dirname(__DIR__);
if($action==='fail'){
    CreatorVideoWorkerTelemetry::start($root);
    CreatorVideoWorkerTelemetry::finish($root,'failed');
    echo "Synthetic retained worker failure published.\n";exit;
}
if($action==='recover'){
    CreatorVideoWorkerTelemetry::start($root);
    CreatorVideoWorkerTelemetry::finish($root,'idle');
    echo "Synthetic worker recovery published.\n";exit;
}
$pdo=Connection::open($root);
$q=$pdo->prepare("SELECT setting_value FROM ac_settings WHERE setting_key='pro_video_worker_alert_v1'");
$q->execute();$raw=$q->fetchColumn();
if(!is_string($raw))throw new RuntimeException('Worker alert state was not persisted.');
echo $raw;
