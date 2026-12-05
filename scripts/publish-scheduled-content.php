<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Connection;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Media\ContentScheduleSchema;
use AdultCore\Media\ScheduledPublicationRunner;

$root=dirname(__DIR__);
if(PHP_SAPI!=='cli'||$argc!==1){fwrite(STDERR,"Run without arguments from the installed application.\n");exit(64);}
try{
    if((new InstallationGate($root))->status()!==InstallationGate::READY)
        throw new RuntimeException('Installed application is not ready.');
    if((new LicenseManager($root))->status()!=='valid')throw new RuntimeException('Installed license is not valid.');
    $pdo=Connection::open($root);
    if(!ContentScheduleSchema::installed($pdo))throw new RuntimeException('Apply scheduled publication setup first.');
    $result=(new ScheduledPublicationRunner($root,$pdo))->run(10);
    echo 'Scheduled publication run complete: claimed '.$result['claimed'].', published '.$result['published']
        .', reconciled '.$result['reconciled'].', refused '.$result['failed'].".\n";
    exit($result['failed']>0?2:0);
}catch(Throwable){fwrite(STDERR,"Scheduled publication run refused; review the private content calendar.\n");exit(1);}
