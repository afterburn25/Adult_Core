<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'||count($argv)!==3){
    fwrite(STDERR,"Usage: AC_BACKUP_KEY=<64-hex-offline-key> php scripts/check-backup-s3.php /private/working-directory MAX_AGE_HOURS\n");exit(2);
}
require dirname(__DIR__).'/src/Support/Autoload.php';
$root=dirname(__DIR__);$recordFailure=false;$maxAgeHours=null;
try{
    $key=getenv('AC_BACKUP_KEY');
    if(preg_match('/^[1-9][0-9]{0,3}$/D',$argv[2])!==1||(int)$argv[2]>8760)
        throw new RuntimeException('Maximum age must be 1 through 8760 whole hours.');
    $maxAgeHours=(int)$argv[2];
    if((new \AdultCore\Installer\InstallationGate($root))->status()!==\AdultCore\Installer\InstallationGate::READY)
        throw new RuntimeException('Remote backup monitoring requires a ready signed installation.');
    $appKeyPath=$root.'/config/app-key.php';
    if(is_link($appKeyPath)||!is_file($appKeyPath))throw new RuntimeException('Installed site identity is unsafe.');
    $appKey=require $appKeyPath;
    if(!is_string($appKey)||preg_match('/^[a-f0-9]{64}$/D',$appKey)!==1)
        throw new RuntimeException('Installed site identity is unavailable.');
    $recordFailure=true;
    $result=(new \AdultCore\Backup\S3BackupVault($root))->checkLatest(
        $argv[1],is_string($key)?$key:'',$appKey,$maxAgeHours
    );
    \AdultCore\Backup\RemoteBackupMonitorReceipt::publish($root,$result,$maxAgeHours);
    echo "Remote backup healthy: archive {$result['archive']}; SHA-256 {$result['sha256']}; authenticated created_at {$result['created_at']}; age_seconds {$result['age_seconds']}; recognized_objects {$result['recognized_objects']}.\n";
}catch(Throwable $error){
    if($recordFailure&&is_int($maxAgeHours)){
        try{\AdultCore\Backup\RemoteBackupMonitorReceipt::publishFailure($root,$maxAgeHours);}
        catch(Throwable){}
    }
    fwrite(STDERR,"Remote backup monitor failed: ".$error->getMessage()."\n");exit(1);
}
