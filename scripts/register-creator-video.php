<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoRegistration;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallationGate;

$args=array_slice($argv,1);
if(PHP_SAPI!=='cli'||count($args)!==4||$args[0]!=='--job-id'||!ctype_digit($args[1])
    ||$args[2]!=='--actor-id'||!ctype_digit($args[3])||(int)$args[1]<1||(int)$args[3]<1){
    fwrite(STDERR,"Usage: php scripts/register-creator-video.php --job-id JOB_ID --actor-id OWNER_ID\n");exit(64);
}
$root=dirname(__DIR__);
try{
    if((new InstallationGate($root))->status()!==InstallationGate::READY)
        throw new RuntimeException('Creator video registration requires a ready installed site.');
    $pdo=Connection::open($root);
    if(!CreatorVideoRegistrationSchema::installed($pdo))throw new RuntimeException('Creator video registration migration is not installed.');
    $result=(new CreatorVideoRegistration($root,$pdo))->register((int)$args[1],(int)$args[3]);
    echo "Creator video registration {$result['registration_id']} retained media {$result['media_id']} as pending private delivery metadata. No approval, entitlement, or publication occurred.\n";
}catch(Throwable){fwrite(STDERR,"Creator video registration failed closed; inspect retained private evidence.\n");exit(1);}
