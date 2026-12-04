<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'||!in_array(count($argv),[2,3],true)){
    fwrite(STDERR,"Usage: AC_BACKUP_KEY=<64-hex-offline-key> php scripts/ship-backup-s3.php /private/archive.acfull [retain]\n");exit(2);
}
require dirname(__DIR__).'/src/Support/Autoload.php';
try{
    $root=dirname(__DIR__);$key=getenv('AC_BACKUP_KEY');$retain=$argv[2]??null;
    if($retain!==null&&preg_match('/^(?:[1-9]|[1-9][0-9]{1,2})$/D',$retain)!==1)
        throw new RuntimeException('Retention must be 1 through 365.');
    if((new \AdultCore\Installer\InstallationGate($root))->status()!==\AdultCore\Installer\InstallationGate::READY)
        throw new RuntimeException('Remote transfer requires a ready signed installation after backup maintenance is released.');
    $appKey=require $root.'/config/app-key.php';
    if(!is_string($appKey)||preg_match('/^[a-f0-9]{64}$/D',$appKey)!==1)throw new RuntimeException('Installed site identity is unavailable.');
    $result=(new \AdultCore\Backup\S3BackupVault($root))->ship($argv[1],is_string($key)?$key:'',
        $retain===null?null:(int)$retain,$appKey);
    echo "Encrypted backup uploaded and retrieved byte-for-byte as {$result['archive']}; SHA-256 {$result['sha256']}; retained {$result['retained']}, pruned {$result['pruned']}, preserved invalid/unreadable {$result['skipped_invalid']}.\n";
    echo "This proves this transfer and retrieval only; complete an independent isolated restore and provider/host acceptance.\n";
}catch(Throwable $error){fwrite(STDERR,"Remote backup transfer failed: ".$error->getMessage()."\n");exit(1);}
