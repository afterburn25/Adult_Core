<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Backup\RemoteBackupConfig;
use AdultCore\Backup\RemoteBackupMonitorReceipt;
use AdultCore\Backup\S3BackupTransport;
use AdultCore\Backup\S3BackupVault;
use AdultCore\Backup\S3RequestSigner;
use AdultCore\Backup\StreamArchive;
use AdultCore\Installer\InstallationState;

$checks=0;
function s3Check(bool $condition,string $message):void{global $checks;if(!$condition)throw new RuntimeException('S3 backup: '.$message);$checks++;}
function s3Reject(callable $callback,string $message):void{try{$callback();}catch(Throwable){s3Check(true,$message);return;}throw new RuntimeException('S3 backup failed to reject '.$message);}
function s3DeleteTree(string $path):void{if(!is_dir($path))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}rmdir($path);}
function s3Fixture(string $path,string $backupKey,string $appKey):void{
    $files=['config/app-key.php'=>"<?php return '$appKey';\n",'config/license.php'=>"<?php return ['fixture'=>true];\n",
        'storage/install-state.json'=>InstallationState::encode('lite',$appKey,'2026-12-04T00:00:00Z'),
        'storage/license-cache.json'=>'{}','storage/private-media/file.bin'=>str_repeat('remote-vault-fixture',20000)];
    StreamArchive::write($path,$backupKey,static function(callable $emit)use($files):void{
        $emit(['type'=>'meta','source_version'=>'1.0.0-beta.2','edition'=>'lite','tables'=>5,'created_at'=>'2026-12-04T00:00:00+00:00']);
        for($i=0;$i<5;$i++)$emit(['type'=>'table','name'=>'ac_fixture_'.$i,'ddl'=>'CREATE TABLE `ac_fixture_'.$i.'` (`id` int NOT NULL) ENGINE=InnoDB']);
        $emit(['type'=>'row','table'=>'ac_fixture_0','fields'=>['id'=>base64_encode('1')]]);$bytes=0;
        foreach($files as $name=>$content){$emit(['type'=>'file_start','path'=>$name,'bytes'=>strlen($content)]);for($offset=0;$offset<strlen($content);$offset+=65536)$emit(['type'=>'file_chunk','path'=>$name,'data'=>base64_encode(substr($content,$offset,65536))]);$emit(['type'=>'file_end','path'=>$name,'sha256'=>hash('sha256',$content)]);$bytes+=strlen($content);}
        $emit(['type'=>'end','tables'=>5,'rows'=>1,'files'=>count($files),'file_bytes'=>$bytes]);
    });
}

final class MemoryS3Transport implements S3BackupTransport
{
    /** @var array<string,string> */ public array $objects=[];
    /** @var list<string> */ public array $methods=[];
    /** @var array<string,array<int,string>> */ private array $uploads=[];
    private int $sequence=0;

    public function send(array $request,?string $body=null,?array $upload=null,mixed $download=null,int $maxResponse=1048576):array
    {
        s3Check(str_starts_with($request['url'],'https://s3.example.com/test-bucket/'),'Requests remain on configured HTTPS endpoint');
        s3Check(preg_match('/^AWS4-HMAC-SHA256 Credential=TESTACCESS123\//',$request['headers']['authorization']??'')===1,'Every request has scoped SigV4 authorization');
        $url=parse_url($request['url']);parse_str($url['query']??'',$query);$path=$url['path']??'';
        $key=rawurldecode(substr($path,strlen('/test-bucket/')));$method=$request['method'];
        $this->methods[]=$method;
        if($method==='POST'&&array_key_exists('uploads',$query)){
            $id='upload-'.(++$this->sequence);$this->uploads[$id]=[];
            return $this->response(200,'<InitiateMultipartUploadResult><UploadId>'.$id.'</UploadId></InitiateMultipartUploadResult>');
        }
        if($method==='PUT'&&isset($query['uploadId'],$query['partNumber'])){
            $id=$query['uploadId'];$number=(int)$query['partNumber'];if(!isset($this->uploads[$id]))return $this->response(404,'');
            $bytes=$this->uploadBytes($upload);s3Check(hash('sha256',$bytes)===($request['headers']['x-amz-content-sha256']??null),'Part payload hash matches streamed bytes');
            $this->uploads[$id][$number]=$bytes;return $this->response(200,'',['etag'=>'"'.md5($bytes).'"']);
        }
        if($method==='POST'&&isset($query['uploadId'])){
            $id=$query['uploadId'];if(!isset($this->uploads[$id]))return $this->response(404,'');ksort($this->uploads[$id]);
            $this->objects[$key]=implode('',$this->uploads[$id]);unset($this->uploads[$id]);
            return $this->response(200,'<CompleteMultipartUploadResult><ETag>"complete"</ETag></CompleteMultipartUploadResult>');
        }
        if($method==='DELETE'&&isset($query['uploadId'])){unset($this->uploads[$query['uploadId']]);return $this->response(204,'');}
        if($method==='PUT'){
            if(($request['headers']['if-none-match']??null)==='*'&&isset($this->objects[$key]))return $this->response(412,'');
            $value=$body??$this->uploadBytes($upload);s3Check(hash('sha256',$value)===($request['headers']['x-amz-content-sha256']??null),'Object payload hash matches bytes');
            $this->objects[$key]=$value;return $this->response(200,'');
        }
        if($method==='GET'&&$key===''&&($query['list-type']??null)==='2'){
            $prefix=$query['prefix']??'';$xml='<ListBucketResult><IsTruncated>false</IsTruncated>';
            $keys=array_keys($this->objects);sort($keys,SORT_STRING);
            foreach($keys as $candidate)if(str_starts_with($candidate,$prefix))$xml.='<Contents><Key>'.htmlspecialchars($candidate,ENT_XML1|ENT_QUOTES,'UTF-8').'</Key><Size>'.strlen($this->objects[$candidate]).'</Size></Contents>';
            return $this->response(200,$xml.'</ListBucketResult>');
        }
        if($method==='GET'){
            if(!isset($this->objects[$key]))return $this->response(404,'');$value=$this->objects[$key];
            if(strlen($value)>$maxResponse)return $this->response(500,'');
            if(is_resource($download)&&fwrite($download,$value)!==strlen($value))throw new RuntimeException('Fixture write failed.');
            return ['status'=>200,'headers'=>['content-length'=>(string)strlen($value)],'body'=>is_resource($download)?'':$value,'bytes'=>strlen($value)];
        }
        if($method==='DELETE'){unset($this->objects[$key]);return $this->response(204,'');}
        return $this->response(400,'');
    }

    private function uploadBytes(?array $upload):string
    {
        if(!is_array($upload))return '';$stream=fopen($upload['path'],'rb');fseek($stream,$upload['offset']);$value='';$remaining=$upload['length'];while($remaining>0){$chunk=fread($stream,$remaining);if($chunk==='')throw new RuntimeException('Fixture read failed.');$value.=$chunk;$remaining-=strlen($chunk);}fclose($stream);return $value;
    }
    private function response(int $status,string $body,array $headers=[]):array{return ['status'=>$status,'headers'=>['content-length'=>(string)strlen($body)]+$headers,'body'=>$body,'bytes'=>strlen($body)];}
}

$tmp=sys_get_temp_dir().'/adult-core-s3-backup-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/site/config',0700,true);mkdir($tmp.'/stage',0700);mkdir($tmp.'/recovery',0700);mkdir($tmp.'/monitor',0700);
try{
    $config=['enabled'=>true,'host'=>'s3.example.com','region'=>'us-east-1','bucket'=>'test-bucket','prefix'=>'adult-core-test',
        'access_key'=>'TESTACCESS123','secret_key'=>'test-secret-key-value-1234567890','retain'=>2,'timeout_seconds'=>300];
    RemoteBackupConfig::validate($config);s3Reject(static fn()=>RemoteBackupConfig::validate(array_replace($config,['prefix'=>'../escape'])),'Unsafe prefix rejected');
    s3Check(!RemoteBackupConfig::ready($tmp.'/site'),'Missing private configuration is not locally ready');
    file_put_contents($tmp.'/site/config/backup-remote.php',"<?php return ".var_export($config,true).";\n");
    chmod($tmp.'/site/config/backup-remote.php',0600);
    s3Check(RemoteBackupConfig::load($tmp.'/site')['bucket']==='test-bucket','Private enabled configuration loads');
    if(DIRECTORY_SEPARATOR==='/'){
        chmod($tmp.'/site/config/backup-remote.php',0644);
        s3Reject(static fn()=>RemoteBackupConfig::load($tmp.'/site'),'Group/world-readable remote credentials rejected');
        chmod($tmp.'/site/config/backup-remote.php',0600);
    }
    $signer=new S3RequestSigner('s3.example.com','us-east-1','test-bucket','TESTACCESS123','test-secret-key-value-1234567890');
    $signed=$signer->sign('GET','folder/a_b.acfull',['versionId'=>'abc'],[],hash('sha256',''),new DateTimeImmutable('2026-12-04T01:02:03Z'));
    s3Check($signed['url']==='https://s3.example.com/test-bucket/folder/a_b.acfull?versionId=abc','Canonical path and query are encoded once');
    s3Check(str_contains($signed['headers']['authorization'],'20261204/us-east-1/s3/aws4_request'),'SigV4 scope binds date, region and service');
    s3Check(str_ends_with($signed['headers']['authorization'],'Signature=fd799ae40c882f25c9a1127273186182e8eb34a778a71e9e5ad60fac2bccbaf2'),
        'Fixed SigV4 request remains byte-deterministic');

    $backupKey=bin2hex(random_bytes(32));$appKey=bin2hex(random_bytes(32));
    mkdir($tmp.'/site/storage',0700);file_put_contents($tmp.'/site/config/app-key.php',"<?php return '$appKey';\n");chmod($tmp.'/site/config/app-key.php',0600);
    $archive=$tmp.'/stage/source.acfull';s3Fixture($archive,$backupKey,$appKey);
    $transport=new MemoryS3Transport();$vault=new S3BackupVault($tmp.'/site',$config,$transport);
    $first=$vault->ship($archive,$backupKey,2,$appKey);s3Check($first['sha256']===hash_file('sha256',$archive)&&$first['retained']===1,'First archive is uploaded, retrieved and verified');
    usleep(2000);$second=$vault->ship($archive,$backupKey,2,$appKey);usleep(2000);$third=$vault->ship($archive,$backupKey,2,$appKey);
    s3Check($third['pruned']===1&&$third['retained']===2,'Only oldest verified same-site archive is pruned');
    $binding=hash_hmac('sha256',"adult-core-backup-vault-site-v1\n".$appKey,hex2bin($backupKey));$prefix='adult-core-test/sites/'.$binding.'/';
    $transport->objects[$prefix.'adult-core-20000101T000000Z-012345abcdef.acfull']='corrupt';
    $fourth=$vault->ship($archive,$backupKey,2,$appKey);
    s3Check($fourth['skipped_invalid']===1&&isset($transport->objects[$prefix.'adult-core-20000101T000000Z-012345abcdef.acfull']),'Corrupt historical object is retained for review');
    $beforeMonitor=$transport->objects;$beforeMonitorRequests=count($transport->methods);
    $monitored=$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T01:00:00Z'));
    s3Check($monitored['archive']===$fourth['archive']&&$monitored['sha256']===$fourth['sha256']
        &&$monitored['created_at']==='2026-12-04T00:00:00+00:00'&&$monitored['age_seconds']===3600
        &&$monitored['recognized_objects']===3,'Monitor deeply verifies newest archive and authenticated freshness');
    s3Check(array_slice($transport->methods,$beforeMonitorRequests)===['GET','GET'],'Monitor sends only inventory and object GET requests');
    s3Check($transport->objects===$beforeMonitor&&array_values(array_diff(scandir($tmp.'/monitor')?:[],['.','..']))===[],
        'Monitor is read-only and removes its private temporary file');
    $receipt=RemoteBackupMonitorReceipt::publish($tmp.'/site',$monitored,2,new DateTimeImmutable('2026-12-04T01:00:00Z'));
    s3Check(RemoteBackupMonitorReceipt::inspect($tmp.'/site')===$receipt
        &&RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===true,
        'Successful full retrieval publishes an authenticated locally current receipt');
    $health=RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'));
    s3Check(!str_contains(json_encode($health,JSON_THROW_ON_ERROR),$monitored['archive'])
        &&!str_contains(json_encode($health,JSON_THROW_ON_ERROR),$monitored['sha256'])
        &&!str_contains(json_encode($health,JSON_THROW_ON_ERROR),$config['host']),
        'Administrator receipt health redacts archive, digest and provider identity');
    s3Check(RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T03:00:01Z'))['pass']===false,
        'Authenticated receipt becomes unhealthy after its recorded threshold');
    $receiptPath=$tmp.'/site/storage/.remote-backup-monitor.json';$receiptRaw=file_get_contents($receiptPath);
    file_put_contents($receiptPath,str_replace($monitored['sha256'],str_repeat('0',64),$receiptRaw));chmod($receiptPath,0600);
    s3Check(RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===false,
        'Tampered monitor receipt fails closed without exposing receipt details');
    file_put_contents($receiptPath,$receiptRaw);chmod($receiptPath,0600);
    if(DIRECTORY_SEPARATOR==='/'&&link($receiptPath,$tmp.'/site/storage/receipt-hardlink')){
        s3Reject(static fn()=>RemoteBackupMonitorReceipt::inspect($tmp.'/site'),'Multiply linked monitor receipt rejected');
        unlink($tmp.'/site/storage/receipt-hardlink');
    }
    RemoteBackupMonitorReceipt::publish($tmp.'/site',$monitored,2,new DateTimeImmutable('2026-12-04T01:01:00Z'));
    s3Check(RemoteBackupMonitorReceipt::health($tmp.'/site',new DateTimeImmutable('2026-12-04T01:30:00Z'))['pass']===true,
        'Atomic monitor receipt replacement restores authenticated current state');
    s3Reject(static fn()=>$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T03:00:01Z')),'Stale authenticated backup rejected');
    s3Reject(static fn()=>$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-03T23:00:00Z')),'Implausible future authenticated timestamp rejected');
    $transport->objects[$prefix.'adult-core-99991231T235959Z-012345abcdef.acfull']='corrupt';
    s3Reject(static fn()=>$vault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T01:00:00Z')),'Corrupt newest recognized object fails closed');
    unset($transport->objects[$prefix.'adult-core-99991231T235959Z-012345abcdef.acfull']);
    $emptyVault=new S3BackupVault($tmp.'/site',$config,new MemoryS3Transport());
    s3Reject(static fn()=>$emptyVault->checkLatest($tmp.'/monitor',$backupKey,$appKey,2,new DateTimeImmutable('2026-12-04T01:00:00Z')),'Missing remote backup rejected');
    $fetched=$vault->fetch($fourth['archive'],$tmp.'/recovery',$backupKey,$appKey,$fourth['sha256']);
    s3Check(hash_file('sha256',$fetched['archive'])===$fourth['sha256'],'Recovery fetch publishes only a fully verified archive');
    mkdir($tmp.'/disaster-recovery',0700);
    $disaster=$vault->fetch($fourth['archive'],$tmp.'/disaster-recovery',$backupKey,null,$fourth['sha256']);
    s3Check(hash_file('sha256',$disaster['archive'])===$fourth['sha256'],'Empty-target disaster fetch uses unique name plus recorded digest without installed app key');
    mkdir($tmp.'/missing-digest',0700);
    s3Reject(static fn()=>$vault->fetch($fourth['archive'],$tmp.'/missing-digest',$backupKey),'Empty-target fetch without recorded digest rejected');
    s3Reject(static fn()=>$vault->fetch('../escape.acfull',$tmp.'/recovery',$backupKey,$appKey,$fourth['sha256']),'Unsafe recovery name rejected');
    $transport->objects[$prefix.'.adult-core-vault.lock']='stale-token';
    s3Reject(static fn()=>$vault->ship($archive,$backupKey,2,$appKey),'Stale remote mutex blocks mutation');
    s3Check($transport->objects[$prefix.'.adult-core-vault.lock']==='stale-token','Foreign or stale lock is never removed');
    s3Check(!str_contains(print_r($vault,true),$config['secret_key']),'Debug output redacts credentials');
    echo "Passed $checks S3 backup vault tests.\n";
}finally{s3DeleteTree($tmp);}
