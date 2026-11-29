<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Package\PackageStore;
use AdultCore\Capability\HostInspector;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\LicenseManager;
if(PHP_SAPI!=='cli'||count($argv)!==2||$argv[1]!=='--confirm-finish-interrupted-data-update'){
    fwrite(STDERR,"Usage: php scripts/recover-package-update.php --confirm-finish-interrupted-data-update\n");
    exit(64);
}
try{
    $root=dirname(__DIR__);
    if((new InstallationGate($root))->status()!==InstallationGate::READY){
        throw new RuntimeException('Another installation or maintenance operation blocks recovery.');
    }
    $license=(new LicenseManager($root))->config();
    if($license===null)throw new RuntimeException('Cannot identify signed installed edition.');
    $caps=(new HostInspector($root))->inspect($root.'/public')['capabilities'];
    $result=(new PackageStore($root))->recoverInterruptedUpdate($license['edition'],$caps);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),"\n";
}catch(Throwable){
    fwrite(STDERR,"Package recovery refused. Preserve the private journal and all generations; inspect with a trusted operator.\n");
    exit(1);
}
