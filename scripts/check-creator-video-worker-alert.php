<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoWorkerAlert;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallationGate;

$action=$argv[1]??'';
if(PHP_SAPI!=='cli'||count($argv)!==2||!in_array($action,['--status','--dispatch'],true)){
    fwrite(STDERR,"Usage: php scripts/check-creator-video-worker-alert.php --status|--dispatch\n");exit(64);
}
$root=dirname(__DIR__);
try{
    if((new InstallationGate($root))->status()!==InstallationGate::READY)
        throw new RuntimeException('Worker alert check requires a ready installed site.');
    $alert=new CreatorVideoWorkerAlert($root,Connection::open($root));
    $report=$action==='--dispatch'?$alert->dispatch():$alert->status();
    echo json_encode($report,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    if($action==='--dispatch'&&($report['attempted']??false)&&!($report['accepted']??false))exit(1);
}catch(Throwable){
    fwrite(STDERR,"Pro video worker alert check failed closed; inspect private configuration and diagnostics.\n");exit(1);
}
