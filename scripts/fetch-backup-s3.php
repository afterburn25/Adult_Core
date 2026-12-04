<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'||count($argv)!==4){
    fwrite(STDERR,"Usage: AC_BACKUP_KEY=<64-hex-offline-key> php scripts/fetch-backup-s3.php adult-core-TIMESTAMP-ID.acfull /private/recovery-directory EXPECTED_SHA256\n");exit(2);
}
require dirname(__DIR__).'/src/Support/Autoload.php';
try{
    $root=dirname(__DIR__);$key=getenv('AC_BACKUP_KEY');$appKey=null;$appKeyPath=$root.'/config/app-key.php';
    if(file_exists($appKeyPath)||is_link($appKeyPath)){
        if((new \AdultCore\Installer\InstallationGate($root))->status()!==\AdultCore\Installer\InstallationGate::READY)
            throw new RuntimeException('Installed site identity is not in a ready signed state.');
        if(is_link($appKeyPath)||!is_file($appKeyPath))throw new RuntimeException('Installed site identity is unsafe.');
        $appKey=require $appKeyPath;
        if(!is_string($appKey)||preg_match('/^[a-f0-9]{64}$/D',$appKey)!==1)throw new RuntimeException('Installed site identity is unavailable.');
    }
    $result=(new \AdultCore\Backup\S3BackupVault($root))->fetch($argv[1],$argv[2],is_string($key)?$key:'',$appKey,$argv[3]);
    echo "Remote backup retrieved and fully verified at {$result['archive']}; SHA-256 {$result['sha256']}.\n";
    echo "Do not restore over an installed site. Follow the empty-target recovery procedure and complete an isolated drill.\n";
}catch(Throwable $error){fwrite(STDERR,"Remote backup retrieval failed: ".$error->getMessage()."\n");exit(1);}
