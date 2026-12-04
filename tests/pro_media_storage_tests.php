<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Installer\InstallationState;
use AdultCore\Pro\MediaStore\LocalMediaObjectStore;
use AdultCore\Pro\MediaStore\MediaObjectStore;
use AdultCore\Pro\MediaStore\ProMediaProfileLock;
use AdultCore\Pro\MediaStore\ProMediaStorage;
use AdultCore\Pro\MediaStore\S3MediaObjectStore;
use AdultCore\Release\BackupMaintenanceAdmission;

$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);
    ++$checks;
};
$reject=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(RuntimeException){$check(true,$label);return;}
    $check(false,$label);
};
$remove=static function(string $path)use(&$remove):void{
    if(is_link($path)||is_file($path)){unlink($path);return;}
    if(!is_dir($path))return;
    foreach(new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $e)$remove($e->getPathname());
    rmdir($path);
};
$root=sys_get_temp_dir().'/ac-media-storage-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    mkdir($root.'/config',0700);mkdir($root.'/storage',0700);
    $dir=$root.'/storage/pro-video-work';mkdir($dir,0700);
    $appKey=bin2hex(random_bytes(32));$key=str_repeat('a',40).'.mp4';
    file_put_contents($root.'/config/app-key.php','<?php return '.var_export($appKey,true).';');
    file_put_contents($root.'/config/database.php',"<?php return ['driver'=>'mysql','database'=>'fixture','username'=>'fixture'];");
    $state=$root.'/storage/install-state.json';
    file_put_contents($dir.'/'.$key,'0123456789');chmod($dir.'/'.$key,0600);
    $fake=new class implements MediaObjectStore{
        public int $calls=0;
        public function read(string $key,int $offset,int $length):string{
            ++$this->calls;return substr('abcdefghij',$offset,$length);
        }
    };
    $storage=new ProMediaStorage($root,['local'=>new LocalMediaObjectStore($root),'remote-test'=>$fake]);
    file_put_contents($state,InstallationState::encode('lite',$appKey));
    $reject(static fn()=>$storage->read('local',$key,2,4),'Lite cannot use the Pro local video storage registry');
    $reject(static fn()=>$storage->read('remote-test',$key,2,4),'Lite cannot dispatch a remote storage operation');
    $check($fake->calls===0,'Lite denial precedes remote calls');
    $profile=$root.'/config/pro-media-storage.json';
    file_put_contents($profile,'malformed-private-profile');chmod($profile,0600);
    $reject(static fn()=>ProMediaStorage::fromPrivateConfig($root),'Lite cannot load remote profile configuration');
    file_put_contents($state,InstallationState::encode('pro',$appKey));
    $reject(static fn()=>ProMediaStorage::fromPrivateConfig($root),'Malformed remote profile refused on Pro');
    unlink($profile);
    $check(ProMediaStorage::fromPrivateConfig($root)->read('local',$key,2,4)==='2345','Absent profiles default to private local storage only');
    $config=['schema'=>'adult-core-pro-storage-v1','providers'=>[
        'remote-one'=>['type'=>'s3','host'=>'objects.example.com','region'=>'us-east-1','bucket'=>'private-video',
            'access_key'=>'TESTACCESS123','secret_key'=>'test-secret-key-only'],
        'remote-two'=>['type'=>'s3','host'=>'objects.example.net','region'=>'us-east-1','bucket'=>'second-video',
            'access_key'=>'TESTACCESS456','secret_key'=>'other-test-secret-only'],
    ]];
    file_put_contents($profile,json_encode($config,JSON_THROW_ON_ERROR));chmod($profile,0600);
    $check(ProMediaStorage::fromPrivateConfig($root)->read('local',$key,2,4)==='2345',
        'Multiple private provider profiles load without external requests');
    chmod($profile,0644);
    $reject(static fn()=>ProMediaStorage::fromPrivateConfig($root),'World-readable provider credentials refused');
    chmod($profile,0600);
    $listed=ProMediaStorage::profiles($root);
    $check(count($listed)===3&&!str_contains(json_encode($listed),'test-secret-key-only')
        &&!str_contains(json_encode($listed),'TESTACCESS123'),'Profile listing never exposes credentials');
    $prior=file_get_contents($profile);
    $reject(static fn()=>ProMediaStorage::addProfile($root,'remote-one',$config['providers']['remote-two']),
        'Existing profile identity cannot be replaced');
    $check(file_get_contents($profile)===$prior,'Rejected replacement preserves exact prior config');
    ProMediaStorage::addProfile($root,'remote-three',$config['providers']['remote-two']);
    $check(count(ProMediaStorage::profiles($root))===4&&(fileperms($profile)&0077)===0,
        'New private profile atomically saved');
    $saved=file_get_contents($profile);
    $bad=$config['providers']['remote-two'];$bad['host']='http://bad.example.com';
    $reject(static fn()=>ProMediaStorage::addProfile($root,'bad-profile',$bad),'Invalid profile refused');
    $check(file_get_contents($profile)===$saved,'Invalid addition leaves configuration unchanged');
    $beforeRotation=ProMediaStorage::profiles($root);
    ProMediaStorage::rotateCredentials($root,'remote-one','NEWACCESS123','new-secret-key-only');
    $rotated=file_get_contents($profile);
    $check(ProMediaStorage::profiles($root)===$beforeRotation,'Rotation preserves provider identity and public summary');
    $record=json_decode($rotated,true,8,JSON_THROW_ON_ERROR);
    $check($record['providers']['remote-one']['access_key']==='NEWACCESS123'
        &&$record['providers']['remote-one']['secret_key']==='new-secret-key-only'
        &&$record['providers']['remote-two']===$config['providers']['remote-two'],
        'Rotation replaces only selected credentials');
    $reject(static fn()=>ProMediaStorage::rotateCredentials($root,'remote-one','bad','short'),'Invalid rotation refused');
    $reject(static fn()=>ProMediaStorage::rotateCredentials($root,'local','NEWACCESS123','new-secret-key-only'),'Local rotation refused');
    $reject(static fn()=>ProMediaStorage::rotateCredentials($root,'unknown','NEWACCESS123','new-secret-key-only'),'Unknown profile rotation refused');
    file_put_contents($state,InstallationState::encode('lite',$appKey));
    $reject(static fn()=>ProMediaStorage::rotateCredentials($root,'remote-one','NEWACCESS456','other-new-secret-key'),'Lite rotation refused');
    file_put_contents($state,InstallationState::encode('pro',$appKey));
    $check(file_get_contents($profile)===$rotated&&(fileperms($profile)&0077)===0,'Rejected rotations preserve private configuration');
    $check($storage->read('local',$key,2,4)==='2345','Pro local exact byte range');
    $check($storage->read('remote-test',$key,2,4)==='cdef'&&$fake->calls===1,'Pro server-selected remote profile');
    $reject(static fn()=>$storage->read('unknown',$key,0,1),'Unknown provider refused');
    $reject(static fn()=>$storage->read('local','../secret',0,1),'Traversal refused');
    $reject(static fn()=>$storage->read('local',$key,9,2),'Incomplete local range refused');
    $reject(static fn()=>$storage->read('local',$key,-1,1),'Negative range refused');
    $reject(static fn()=>$storage->read('local',$key,PHP_INT_MAX,1),'Overflow range refused');
    $reject(static fn()=>$storage->read('remote-test',$key,0,8388609),'Over-budget read refused');
    $reject(static fn()=>$storage->read('remote-test',$key,9,2),'Short remote read refused');
    $guard=BackupMaintenanceAdmission::begin($root);
    try{
        $reject(static fn()=>$storage->read('local',$key,0,1),'Maintenance blocks local media read');
        $reject(static fn()=>$storage->read('remote-test',$key,0,1),'Maintenance blocks remote media read');
    }finally{BackupMaintenanceAdmission::finish($root,$guard['finish_token']);}
    $check($fake->calls===2,'Invalid and maintenance-denied reads never invoke remote provider');
    $probe=$storage->probe('remote-test',$key);
    $encodedProbe=json_encode($probe,JSON_THROW_ON_ERROR);
    $check($probe===[
        'schema'=>'adult-core-pro-storage-probe-v1','provider_id'=>'remote-test',
        'authenticated_range_accepted'=>true,'verified_bytes'=>1,
        'provider_policy_verified'=>false,'upload_verified'=>false,'production_ready'=>false,
    ]&&!str_contains($encodedProbe,$key)&&!str_contains($encodedProbe,'abcdefghij'),
        'Remote probe reads one byte and returns only redacted limited evidence');
    $probeCalls=$fake->calls;
    $reject(static fn()=>$storage->probe('local',$key),'Local profile cannot be misrepresented as remote connectivity');
    $reject(static fn()=>$storage->probe('unknown',$key),'Unknown remote probe profile refused');
    $reject(static fn()=>$storage->probe('remote-test','../secret'),'Invalid remote probe key refused before dispatch');
    $check($fake->calls===$probeCalls,'Rejected probes never invoke a provider');
    $bindings=$root.'/storage/pro-video-bindings';mkdir($bindings,0700);
    $binding=['schema'=>'adult-core-video-binding-v1','asset_id'=>17,'content_id'=>23,
        'provider'=>'remote-one','bundle_key'=>str_repeat('b',40),'manifest_bytes'=>128,
        'manifest_sha256'=>str_repeat('c',64),'download_key'=>str_repeat('d',40),
        'download_bytes'=>128,'download_sha256'=>str_repeat('e',64),'chunks'=>[str_repeat('f',64)]];
    $binding['mac']=hash_hmac('sha256',"adult-core-video-binding-v1\n".
        json_encode($binding,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),hex2bin($appKey));
    $bindingPath=$bindings.'/17.json';file_put_contents($bindingPath,
        json_encode($binding,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));chmod($bindingPath,0600);
    $beforeRemoval=file_get_contents($profile);
    $reject(static fn()=>ProMediaStorage::removeProfile($root,'remote-one'),
        'Profile retirement refuses an authenticated retained video binding');
    $check(file_get_contents($profile)===$beforeRemoval,'Refused profile retirement preserves exact private config');
    ProMediaStorage::removeProfile($root,'remote-two');
    $check(!in_array('remote-two',array_column(ProMediaStorage::profiles($root),'id'),true),
        'Binding for one profile does not prevent retirement of an unrelated unused profile');
    unlink($bindingPath);
    file_put_contents($bindingPath,'malformed-binding');chmod($bindingPath,0600);
    $reject(static fn()=>ProMediaStorage::removeProfile($root,'remote-three'),
        'Profile retirement fails closed on an unauthenticated binding inventory');
    unlink($bindingPath);rmdir($bindings);
    ProMediaStorage::removeProfile($root,'remote-one');
    $remaining=ProMediaStorage::profiles($root);
    $check(count($remaining)===2&&!in_array('remote-one',array_column($remaining,'id'),true),
        'Unused remote profile and credentials are atomically retired');
    $profileGuard=ProMediaProfileLock::shared($root);
    try{$reject(static fn()=>ProMediaStorage::removeProfile($root,'remote-three'),
        'Profile retirement refuses concurrent video-binding registration');}
    finally{fclose($profileGuard);}
    $reject(static fn()=>ProMediaStorage::removeProfile($root,'local'),'Local profile retirement refused');
    $reject(static fn()=>ProMediaStorage::removeProfile($root,'unknown'),'Unknown profile retirement refused');
    $check($storage->readVerified('local',$key,2,4,hash('sha256','2345'))==='2345','Verified local range');
    $check($storage->readVerified('remote-test',$key,2,4,hash('sha256','cdef'))==='cdef','Verified remote range');
    $reject(static fn()=>$storage->readVerified('remote-test',$key,2,4,hash('sha256','xxxx')),'Same-length tampered bytes refused');
    $calls=$fake->calls;
    $reject(static fn()=>$storage->readVerified('remote-test',$key,2,4,'bad'),'Malformed trusted digest refused');
    $check($fake->calls===$calls,'Invalid digest does not invoke provider');
    file_put_contents($state,InstallationState::encode('lite',$appKey));
    $reject(static fn()=>$storage->readVerified('remote-test',$key,2,4,hash('sha256','cdef')),'Verified read remains Pro-only');
    $check($fake->calls===$calls,'Lite verified read does not invoke provider');
    file_put_contents($state,InstallationState::encode('pro',$appKey));
    chmod($dir.'/'.$key,0644);
    $reject(static fn()=>$storage->read('local',$key,0,1),'Nonprivate source denied');
    chmod($dir.'/'.$key,0600);
    $link=str_repeat('b',40).'.mp4';symlink($dir.'/'.$key,$dir.'/'.$link);
    $reject(static fn()=>$storage->read('local',$link,0,1),'Symlink source denied');
    $s3=new S3MediaObjectStore('objects.example.com','us-east-1','private-video','TESTACCESS123','test-secret-key-only');
    ob_start();
    var_dump($s3);
    $dump=ob_get_clean();
    $check(is_string($dump)&&!str_contains($dump,'TESTACCESS123')
        &&!str_contains($dump,'test-secret-key-only')&&str_contains($dump,'[redacted]'),
        'Provider debug dump redacts static credentials');
    $reject(static fn()=>serialize($s3),'Provider serialization refused');
    $parameter=(new ReflectionMethod(ProMediaStorage::class,'addProfile'))->getParameters()[2];
    $check(count($parameter->getAttributes(SensitiveParameter::class))===1,
        'Profile mutation argument marked sensitive');
    $parameter=(new ReflectionMethod(ProMediaStorage::class,'buildProviders'))->getParameters()[1];
    $check(count($parameter->getAttributes(SensitiveParameter::class))===1,
        'Provider record argument marked sensitive');
    $parameter=(new ReflectionMethod(ProMediaStorage::class,'probe'))->getParameters()[1];
    $check(count($parameter->getAttributes(SensitiveParameter::class))===1,
        'Connectivity probe object key marked sensitive');
    $signed=$s3->signedRequest($key,2,4,new DateTimeImmutable('2026-11-28T12:00:00Z'));
    $check($signed['url']==='https://objects.example.com/private-video/'.$key
        &&$signed['headers']['range']==='bytes=2-5'
        &&str_ends_with($signed['headers']['authorization'],'Signature=0b0d6e764e3742181ce235d0b2ad53413117fff5097983cad73372a87ccda898'),
        'Deterministic SigV4 signing matches independently calculated test vector');
    foreach(['127.0.0.1','http://objects.example.com','objects.example.com:443','objects.example.com/path'] as $host)
        $reject(static fn()=>new S3MediaObjectStore($host,'us-east-1','private-video','TESTACCESS123','test-secret-key-only'),
            'Noncanonical remote endpoint refused');
    echo "Passed {$checks} Pro media storage checks.\n";
}finally{$remove($root);}
