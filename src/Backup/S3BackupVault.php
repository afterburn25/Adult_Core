<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;
use Throwable;

/** Encrypted archive transfer, retrieval verification and site-scoped rotation. */
final class S3BackupVault
{
    private const MATCH='/^adult-core-\d{8}T\d{6}Z(?:\.\d{6})?-[a-f0-9]{12}\.acfull$/D';
    private readonly array $config;
    private readonly S3BackupClient $client;

    /** @param array<string,mixed>|null $config */
    public function __construct(private readonly string $siteRoot,?array $config=null,?S3BackupTransport $transport=null)
    {
        $loaded=$config??RemoteBackupConfig::load($siteRoot);
        if(!is_array($loaded))throw new RuntimeException('Remote backup vault is not enabled.');
        RemoteBackupConfig::validate($loaded);$this->config=$loaded;
        $this->client=new S3BackupClient($loaded,$transport);
    }

    public function __debugInfo():array
    {
        return ['siteRoot'=>'[private]','host'=>$this->config['host'],'bucket'=>$this->config['bucket'],
            'prefix'=>$this->config['prefix'],'access_key'=>'[redacted]','secret_key'=>'[redacted]'];
    }

    public function __serialize():array{throw new RuntimeException('Remote backup vaults cannot be serialized.');}
    public function __unserialize(array $data):void{throw new RuntimeException('Remote backup vaults cannot be unserialized.');}

    /** @return array{archive:string,sha256:string,retained:int,pruned:int,skipped_invalid:int} */
    public function ship(string $source,string $key,?int $retain=null,?string $expectedInstalledAppKey=null,?string $expectedArchiveSha256=null):array
    {
        $retain??=$this->config['retain'];
        if($retain<1||$retain>365)throw new RuntimeException('Remote vault retention must be between 1 and 365 verified archives.');
        $sourceFile=realpath($source);$directory=realpath(dirname($source));
        if($sourceFile===false||$directory===false||is_link($source)||!is_file($sourceFile))
            throw new RuntimeException('Remote vault transfer requires a regular private archive.');
        self::privateDirectory($directory);
        $verifier=new BackupVerifier();$original=$verifier->verifyForVault($sourceFile,$key,$expectedInstalledAppKey);
        if($expectedArchiveSha256!==null&&(!preg_match('/^[a-f0-9]{64}$/D',$expectedArchiveSha256)
            ||!hash_equals($expectedArchiveSha256,$original['sha256'])))
            throw new RuntimeException('Staging archive differs from the previously verified backup.');
        $sitePrefix=$this->config['prefix'].'/sites/'.$original['vault_site_binding'].'/';
        $lockKey=$sitePrefix.'.adult-core-vault.lock';$token=bin2hex(random_bytes(32));$locked=false;
        $temporary=$directory.'/.adult-core-remote-verify-'.bin2hex(random_bytes(8)).'.partial';
        try{
            if(!$this->client->putIfAbsent($lockKey,$token))
                throw new RuntimeException('Remote vault is busy or has a stale lock; inspect before retrying.');
            $locked=true;
            $name='adult-core-'.(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Ymd\THis\Z.u')
                .'-'.bin2hex(random_bytes(6)).'.acfull';
            $objectKey=$sitePrefix.$name;$this->client->uploadMultipart($objectKey,$sourceFile);
            $sourceSize=filesize($sourceFile);
            if(!is_int($sourceSize)||$sourceSize<1)throw new RuntimeException('Verified backup size is unavailable.');
            $verified=$this->downloadAndVerify($objectKey,$temporary,$key,$expectedInstalledAppKey,$sourceSize);
            if(!hash_equals($original['sha256'],$verified['sha256'])
                ||!hash_equals($original['vault_site_binding'],$verified['vault_site_binding']))
                throw new RuntimeException('The retrieved remote vault copy differs from the verified source.');

            $objects=$this->client->list($sitePrefix);$candidates=[];
            foreach($objects as $object){
                $entry=substr($object['key'],strlen($sitePrefix));
                if(preg_match(self::MATCH,$entry)!==1)continue;
                $candidates[$entry]=$object;
            }
            if(!isset($candidates[$name]))throw new RuntimeException('Verified remote backup is absent from the vault inventory.');
            krsort($candidates,SORT_STRING);$new=$candidates[$name];unset($candidates[$name]);$candidates=[$name=>$new]+$candidates;
            $sameSite=1;$pruned=0;$skipped=0;
            foreach(array_slice($candidates,1,null,true) as $object){
                try{
                    $historic=$this->downloadAndVerify($object['key'],$temporary,$key,null,$object['size']);
                    if(!hash_equals($original['vault_site_binding'],$historic['vault_site_binding'])){$skipped++;continue;}
                }catch(Throwable){$skipped++;continue;}
                if($sameSite<$retain){$sameSite++;continue;}
                $this->client->delete($object['key']);$pruned++;
            }
            return ['archive'=>$name,'sha256'=>$verified['sha256'],'retained'=>count($candidates)-$pruned,
                'pruned'=>$pruned,'skipped_invalid'=>$skipped];
        }finally{
            if(is_file($temporary))@unlink($temporary);
            if($locked){
                $remoteToken=$this->client->getString($lockKey,128);
                if(!hash_equals($token,$remoteToken))throw new RuntimeException('Remote vault lock ownership changed; lock retained for review.');
                $this->client->delete($lockKey);
            }
        }
    }

    /** @return array{archive:string,sha256:string} */
    public function fetch(string $archiveName,string $destinationDirectory,string $key,?string $installedAppKey=null,?string $expectedSha256=null):array
    {
        if(preg_match(self::MATCH,$archiveName)!==1)throw new RuntimeException('Remote backup archive name is invalid.');
        $destination=realpath($destinationDirectory);
        if($destination===false||!is_dir($destination)||is_link($destinationDirectory))
            throw new RuntimeException('Remote backup destination must be a private directory.');
        self::privateDirectory($destination);
        if($expectedSha256!==null&&preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)!==1)
            throw new RuntimeException('Expected remote backup digest is invalid.');
        if($installedAppKey!==null){
            $binding=self::siteBinding($key,$installedAppKey);$prefix=$this->config['prefix'].'/sites/'.$binding.'/';
            $objectKey=$prefix.$archiveName;$inventory=$this->client->list($prefix);$size=null;
            foreach($inventory as $object)if(hash_equals($objectKey,$object['key'])){$size=$object['size'];break;}
        }else{
            if($expectedSha256===null)throw new RuntimeException('Empty-target recovery requires the recorded archive digest.');
            $prefix=$this->config['prefix'].'/sites/';$inventory=$this->client->list($prefix);$matches=[];
            foreach($inventory as $object){
                if(preg_match('~^'.preg_quote($prefix,'~').'[a-f0-9]{64}/'.preg_quote($archiveName,'~').'$~D',$object['key'])===1)
                    $matches[]=$object;
            }
            if(count($matches)!==1)throw new RuntimeException('Requested remote backup archive is unavailable or ambiguous.');
            $objectKey=$matches[0]['key'];$size=$matches[0]['size'];
        }
        if(!is_int($size))throw new RuntimeException('Requested remote backup archive is unavailable.');
        $temporary=$destination.'/.adult-core-remote-fetch-'.bin2hex(random_bytes(8)).'.partial';
        $final=$destination.'/'.$archiveName;
        if(file_exists($final)||is_link($final))throw new RuntimeException('Remote backup destination already exists.');
        try{
            $verified=$this->downloadAndVerify($objectKey,$temporary,$key,$installedAppKey,$size,false);
            if($expectedSha256!==null&&!hash_equals($expectedSha256,$verified['sha256']))
                throw new RuntimeException('Retrieved remote backup differs from the recorded digest.');
            if(!rename($temporary,$final)){throw new RuntimeException('Verified remote backup could not be published locally.');}
            @chmod($final,0600);return ['archive'=>$final,'sha256'=>$verified['sha256']];
        }finally{if(is_file($temporary))@unlink($temporary);}
    }

    /**
     * Read-only scheduled health check of the newest recognized archive for
     * this installed site. The authenticated archive timestamp, rather than
     * provider metadata or the upload filename, determines freshness.
     *
     * @return array{archive:string,sha256:string,created_at:string,age_seconds:int,recognized_objects:int}
     */
    public function checkLatest(string $workingDirectory,string $key,string $installedAppKey,int $maxAgeHours,
        ?\DateTimeImmutable $now=null):array
    {
        if($maxAgeHours<1||$maxAgeHours>8760)
            throw new RuntimeException('Remote backup maximum age must be between 1 and 8760 hours.');
        $working=realpath($workingDirectory);
        if($working===false||!is_dir($working)||is_link($workingDirectory))
            throw new RuntimeException('Remote backup monitor requires a private working directory.');
        self::privateDirectory($working);
        $binding=self::siteBinding($key,$installedAppKey);
        $prefix=$this->config['prefix'].'/sites/'.$binding.'/';
        $objects=$this->client->list($prefix);$candidates=[];
        foreach($objects as $object){
            $entry=substr($object['key'],strlen($prefix));
            if(preg_match(self::MATCH,$entry)===1)$candidates[$entry]=$object;
        }
        if($candidates===[])throw new RuntimeException('No recognized remote backup is available for this installed site.');
        krsort($candidates,SORT_STRING);$archive=array_key_first($candidates);$object=$candidates[$archive];
        $temporary=$working.'/.adult-core-remote-monitor-'.bin2hex(random_bytes(8)).'.partial';
        try{$verified=$this->downloadAndVerify($object['key'],$temporary,$key,$installedAppKey,$object['size']);}
        finally{if(is_file($temporary))@unlink($temporary);}
        if(!hash_equals($binding,$verified['vault_site_binding']))
            throw new RuntimeException('Newest remote backup belongs to a different installed site.');
        $created=$verified['created_at']??null;
        $date=is_string($created)&&strlen($created)===25
            ?\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$created):false;
        if($date===false||$date->format('Y-m-d\\TH:i:sP')!==$created||$date->getOffset()!==0)
            throw new RuntimeException('Newest remote backup has no monitorable authenticated timestamp.');
        $now??=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $age=$now->getTimestamp()-$date->getTimestamp();
        if($age < -300)throw new RuntimeException('Newest remote backup has an implausible future timestamp.');
        $age=max(0,$age);
        if($age>$maxAgeHours*3600)throw new RuntimeException('Newest fully verified remote backup is stale.');
        return ['archive'=>$archive,'sha256'=>$verified['sha256'],'created_at'=>$created,'age_seconds'=>$age,
            'recognized_objects'=>count($candidates)];
    }

    /** @return array<string,mixed> */
    private function downloadAndVerify(string $objectKey,string $temporary,string $key,?string $expectedAppKey,int $maximum,bool $remove=true):array
    {
        if($maximum<1||$maximum>5497558138880)throw new RuntimeException('Remote backup object size is invalid.');
        if(file_exists($temporary)||is_link($temporary))throw new RuntimeException('Remote backup verification target already exists.');
        $target=@fopen($temporary,'x+b');if(!is_resource($target))throw new RuntimeException('Cannot create private remote backup verification file.');
        @chmod($temporary,0600);
        try{$bytes=$this->client->download($objectKey,$target,$maximum);}
        finally{fclose($target);}
        if($bytes!==$maximum)throw new RuntimeException('Remote backup inventory and retrieved size disagree.');
        try{return (new BackupVerifier())->verifyForVault($temporary,$key,$expectedAppKey);}
        finally{if($remove)@unlink($temporary);}
    }

    private static function siteBinding(string $backupKey,string $appKey):string
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$backupKey)!==1||preg_match('/^[a-f0-9]{64}$/D',$appKey)!==1)
            throw new RuntimeException('Remote backup recovery identity is invalid.');
        return hash_hmac('sha256',"adult-core-backup-vault-site-v1\n".$appKey,hex2bin($backupKey));
    }

    private static function privateDirectory(string $directory):void
    {
        $info=@lstat($directory);
        if(!is_array($info)||($info['mode']&0170000)!==0040000||is_link($directory)||!is_writable($directory)
            ||(DIRECTORY_SEPARATOR==='/'&&($info['mode']&0077)!==0))
            throw new RuntimeException('Remote backup staging directory must be private and owner-only (chmod 0700).');
    }
}
