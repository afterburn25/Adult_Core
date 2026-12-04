<?php

declare(strict_types=1);

if(getenv('AC_TEST_MINIO_CONFIRM')!=='YES_DISPOSABLE_LOCAL_MINIO'){
    fwrite(STDERR,"Refusing without AC_TEST_MINIO_CONFIRM=YES_DISPOSABLE_LOCAL_MINIO.\n");exit(2);
}
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Backup\S3BackupTransport;
use AdultCore\Backup\S3BackupVault;
use AdultCore\Backup\RemoteBackupMonitorReceipt;
use AdultCore\Backup\PinnedHttpsS3Transport;
use AdultCore\Backup\S3RequestSigner;
use AdultCore\Backup\StreamArchive;
use AdultCore\Installer\InstallationState;

final class LocalMinioTransport implements S3BackupTransport
{
    public int $requests=0;
    /** @var list<string> */ public array $methods=[];
    public function send(array $request,?string $body=null,?array $upload=null,mixed $download=null,int $maxResponse=1048576):array
    {
        $this->requests++;$this->methods[]=$request['method'];$url=str_replace('https://minio.localhost/','http://127.0.0.1:9000/',$request['url']);
        if($url===$request['url'])throw new RuntimeException('Integration request escaped local MinIO fixture.');
        $headers=[];foreach($request['headers'] as $name=>$value)$headers[]=$name.': '.$value;
        $response='';$received=[];$bytes=0;$source=null;$remaining=0;
        if($upload!==null){$source=fopen($upload['path'],'rb');if(!is_resource($source)||fseek($source,$upload['offset'])!==0)throw new RuntimeException('Cannot read integration upload.');$remaining=$upload['length'];}
        $ch=curl_init($url);if($ch===false)throw new RuntimeException('Cannot initialize integration request.');
        try{
            $options=[CURLOPT_CUSTOMREQUEST=>$request['method'],CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_RETURNTRANSFER=>false,CURLOPT_TIMEOUT=>60,
                CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$received):int{if(str_starts_with($line,'HTTP/')){$received=[];return strlen($line);}if(str_contains($line,':')){[$name,$value]=explode(':',$line,2);$received[strtolower(trim($name))]=trim($value);}return strlen($line);},
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response,&$bytes,$download,$maxResponse):int{if($bytes+strlen($chunk)>$maxResponse)return 0;if(is_resource($download)){if(fwrite($download,$chunk)!==strlen($chunk))return 0;}else{$response.=$chunk;}$bytes+=strlen($chunk);return strlen($chunk);}];
            if($upload!==null){$options[CURLOPT_UPLOAD]=true;$options[CURLOPT_INFILESIZE]=$upload['length'];$options[CURLOPT_READFUNCTION]=static function($handle,$fd,int $wanted)use($source,&$remaining):string{if($remaining<=0)return '';$chunk=fread($source,min($wanted,$remaining));if(!is_string($chunk))return '';$remaining-=strlen($chunk);return $chunk;};}
            elseif($body!==null)$options[CURLOPT_POSTFIELDS]=$body;
            if(!curl_setopt_array($ch,$options)||curl_exec($ch)===false||$remaining!==0)throw new RuntimeException('Local MinIO protocol request failed: '.curl_error($ch));
            return ['status'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'headers'=>$received,'body'=>$response,'bytes'=>$bytes];
        }finally{curl_close($ch);if(is_resource($source))fclose($source);}
    }
}

function minioFixture(string $path,string $key,string $appKey):void{
    $files=['config/app-key.php'=>"<?php return '$appKey';\n",'config/license.php'=>"<?php return ['fixture'=>true];\n",
        'storage/install-state.json'=>InstallationState::encode('lite',$appKey,'2026-12-04T00:00:00Z'),'storage/license-cache.json'=>'{}',
        'storage/private-media/minio.bin'=>str_repeat('actual-minio-s3-protocol-content',30000)];
    StreamArchive::write($path,$key,static function(callable $emit)use($files):void{$emit(['type'=>'meta','source_version'=>'1.0.0-beta.2','edition'=>'lite','tables'=>5,'created_at'=>'2026-12-04T00:00:00+00:00']);for($i=0;$i<5;$i++)$emit(['type'=>'table','name'=>'ac_minio_'.$i,'ddl'=>'CREATE TABLE `ac_minio_'.$i.'` (`id` int NOT NULL) ENGINE=InnoDB']);$emit(['type'=>'row','table'=>'ac_minio_0','fields'=>['id'=>base64_encode('1')]]);$bytes=0;foreach($files as $name=>$content){$emit(['type'=>'file_start','path'=>$name,'bytes'=>strlen($content)]);for($offset=0;$offset<strlen($content);$offset+=65536)$emit(['type'=>'file_chunk','path'=>$name,'data'=>base64_encode(substr($content,$offset,65536))]);$emit(['type'=>'file_end','path'=>$name,'sha256'=>hash('sha256',$content)]);$bytes+=strlen($content);}$emit(['type'=>'end','tables'=>5,'rows'=>1,'files'=>count($files),'file_bytes'=>$bytes]);});
}
function minioDelete(string $path):void{if(!is_dir($path))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}rmdir($path);}

$tmp=sys_get_temp_dir().'/adult-core-minio-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/site/config',0700,true);mkdir($tmp.'/site/storage',0700);mkdir($tmp.'/stage',0700);mkdir($tmp.'/recovery',0700);mkdir($tmp.'/monitor',0700);
try{
    $config=['enabled'=>true,'host'=>'minio.localhost','region'=>'us-east-1','bucket'=>'adult-core-ci','prefix'=>'encrypted-backups',
        'access_key'=>'MINIOACCESS123','secret_key'=>'minio-secret-key-for-disposable-ci-only','retain'=>2,'timeout_seconds'=>300];
    $transport=new LocalMinioTransport();$signer=new S3RequestSigner($config['host'],$config['region'],$config['bucket'],$config['access_key'],$config['secret_key']);
    $create=$signer->sign('PUT','',[],['content-length'=>'0'],hash('sha256',''),new DateTimeImmutable('now'));
    try{(new PinnedHttpsS3Transport(300))->send($create,'');throw new RuntimeException('Production transport accepted local fixture endpoint.');}
    catch(RuntimeException $error){if(!str_contains($error->getMessage(),'Private or reserved'))throw $error;}
    $created=$transport->send($create,'');if(!in_array($created['status'],[200,409],true))throw new RuntimeException('Cannot create disposable MinIO bucket.');
    $backupKey=bin2hex(random_bytes(32));$appKey=bin2hex(random_bytes(32));
    file_put_contents($tmp.'/site/config/app-key.php',"<?php return '$appKey';\n");chmod($tmp.'/site/config/app-key.php',0600);
    $archive=$tmp.'/stage/source.acfull';minioFixture($archive,$backupKey,$appKey);
    $vault=new S3BackupVault($tmp.'/site',$config,$transport);$result=$vault->ship($archive,$backupKey,2,$appKey);
    if($result['sha256']!==hash_file('sha256',$archive)||$result['retained']!==1)throw new RuntimeException('MinIO upload/retrieval verification disagreed.');
    $beforeMonitorRequests=count($transport->methods);
    $monitored=$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T01:00:00Z'));
    if($monitored['archive']!==$result['archive']||$monitored['sha256']!==$result['sha256']||$monitored['age_seconds']!==3600)
        throw new RuntimeException('MinIO read-only monitor verification disagreed.');
    if(array_slice($transport->methods,$beforeMonitorRequests)!==['GET','GET'])
        throw new RuntimeException('MinIO monitor issued a mutating request.');
    RemoteBackupMonitorReceipt::publish($tmp.'/site',$monitored,2,new DateTimeImmutable('2026-12-04T01:00:00Z'));
    if(RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']!==true)
        throw new RuntimeException('MinIO monitor did not publish a current authenticated local receipt.');
    $beforeFailureRequests=count($transport->methods);
    try{$vault->checkLatest($tmp.'/monitor',str_repeat('0',64),$appKey,2,new DateTimeImmutable('2026-12-04T01:01:00Z'));
        throw new RuntimeException('MinIO negative monitor unexpectedly succeeded.');
    }catch(RuntimeException $error){
        if($error->getMessage()==='MinIO negative monitor unexpectedly succeeded.')throw $error;
        RemoteBackupMonitorReceipt::publishFailure($tmp.'/site',2,new DateTimeImmutable('2026-12-04T01:01:00Z'));
    }
    $failedMethods=array_slice($transport->methods,$beforeFailureRequests);
    if($failedMethods===[]||array_diff($failedMethods,['GET'])!==[]
        ||RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:01:01Z'))['pass']!==false)
        throw new RuntimeException('MinIO failed monitor did not invalidate local health without mutation.');
    $monitored=$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T01:02:00Z'));
    RemoteBackupMonitorReceipt::publish($tmp.'/site',$monitored,2,new DateTimeImmutable('2026-12-04T01:02:00Z'));
    if(RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']!==true)
        throw new RuntimeException('MinIO monitor health did not recover after a later verified success.');
    $fetched=$vault->fetch($result['archive'],$tmp.'/recovery',$backupKey,null,$result['sha256']);
    if(hash_file('sha256',$fetched['archive'])!==$result['sha256']||$transport->requests<8)throw new RuntimeException('MinIO recovery fetch was not verified.');
    echo "Passed real disposable MinIO multipart upload, list, read-only success/failure/recovery monitoring, full retrieval, archive verification and recovery fetch ({$transport->requests} signed requests).\n";
}finally{minioDelete($tmp);}
