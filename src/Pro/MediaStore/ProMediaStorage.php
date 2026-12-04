<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use AdultCore\Pro\ProWorkerExecutionGuard;
use AdultCore\Pro\VideoAssetBinding;
use RuntimeException;

/**
 * Server-owned provider registry, scoped to one installed site. Caller must
 * enforce the live license, customer authorization and integrity separately.
 * Neither profile IDs nor storage keys should come directly from a browser.
 */
final class ProMediaStorage
{
    /** @param array<string,MediaObjectStore> $providers */
    public function __construct(private readonly string $root,private readonly array $providers)
    {
        if(count($providers)>32)throw new RuntimeException('Too many private storage providers.');
        foreach($providers as $id=>$provider){
            if(!is_string($id)||preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$id)!==1
                ||!$provider instanceof MediaObjectStore)
                throw new RuntimeException('Invalid private storage provider registry.');
        }
    }

    /**
     * Load optional owner-private per-installation profiles. No credentials
     * are loaded for Lite or during maintenance. Absence means local only.
     */
    public static function fromPrivateConfig(string $root):self
    {
        $guard=ProWorkerExecutionGuard::enter($root);
        try{
            $record=self::loadRecord($root);
            $providers=self::buildProviders($root,$record);
            return new self($root,$providers);
        }finally{fclose($guard);}
    }

    /** Credential-free local profile overview. Never contacts a provider. */
    public static function profiles(string $root):array
    {
        $guard=ProWorkerExecutionGuard::enter($root);
        try{
            $record=self::loadRecord($root);
            self::buildProviders($root,$record);
            $result=[['id'=>'local','type'=>'local','host'=>'','bucket'=>'']];
            foreach($record['providers'] as $id=>$p)
                $result[]=['id'=>$id,'type'=>'s3','host'=>$p['host'],'bucket'=>$p['bucket']];
            return $result;
        }finally{fclose($guard);}
    }

    /**
     * Create-only configuration. Existing profile identities cannot be
     * reassigned, deleted or silently changed. The HTTP caller must enforce
     * license, authenticated manager permission, CSRF and recent step-up.
     */
    public static function addProfile(string $root,string $id,#[\SensitiveParameter] array $profile):void
    {
        self::mutateProfile($root,$id,$profile,'add');
    }

    /** Rotate credentials only; endpoint, region, bucket and ID are immutable. */
    public static function rotateCredentials(string $root,string $id,#[\SensitiveParameter] string $accessKey,#[\SensitiveParameter] string $secretKey):void
    {
        self::mutateProfile($root,$id,['access_key'=>$accessKey,'secret_key'=>$secretKey],'rotate');
    }

    /** Remove only a remote profile that has no authenticated retained video binding. */
    public static function removeProfile(string $root,string $id):void
    {
        self::mutateProfile($root,$id,[],'remove');
    }

    private static function mutateProfile(string $root,string $id,#[\SensitiveParameter] array $profile,string $operation):void
    {
        $guard=ProWorkerExecutionGuard::enter($root);
        $lock=null;$temp=null;$opened=null;
        try{
            $lock=ProMediaProfileLock::exclusive($root);
            $record=self::loadRecord($root);
            self::buildProviders($root,$record);
            $next=$record;
            if($operation==='rotate'){
                if($id==='local'||!isset($record['providers'][$id]))
                    throw new RuntimeException('Remote storage profile unavailable.');
                $next['providers'][$id]['access_key']=$profile['access_key'];
                $next['providers'][$id]['secret_key']=$profile['secret_key'];
            }elseif($operation==='add'){
                if($id==='local'||isset($record['providers'][$id])||count($record['providers'])>=31)
                    throw new RuntimeException('Storage profile ID already exists or profile limit reached.');
                $next['providers'][$id]=$profile;
            }elseif($operation==='remove'){
                if($id==='local'||!isset($record['providers'][$id]))
                    throw new RuntimeException('Remote storage profile unavailable.');
                if(VideoAssetBinding::referencesProfile($root,$id))
                    throw new RuntimeException('Retained video bindings still require this storage profile.');
                unset($next['providers'][$id]);
            }else{
                throw new RuntimeException('Invalid storage profile operation.');
            }
            self::buildProviders($root,$next);
            $raw=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if(strlen($raw)>65536)throw new RuntimeException('Private storage profile budget exceeded.');
            $path=$root.'/config/pro-media-storage.json';
            $temp=$root.'/config/.pro-media-profile-'.bin2hex(random_bytes(16));
            $mask=umask(0077);
            try{$fp=@fopen($temp,'x+b');}finally{umask($mask);}
            if(!is_resource($fp))throw new RuntimeException('Cannot stage storage profile.');
            try{
                $opened=fstat($fp);
                if(!is_array($opened)||!self::sameFile($temp,$opened)
                    ||fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                    throw new RuntimeException('Cannot persist private storage profile.');
                ProMediaProfileLock::assertOwned($root,$lock);
                if(self::loadRecord($root)!==$record||!self::sameFile($temp,$opened)||!rename($temp,$path))
                    throw new RuntimeException('Private storage profile changed before publication.');
            }finally{fclose($fp);}
        }finally{
            if(is_string($temp)&&is_array($opened)&&self::sameFile($temp,$opened))@unlink($temp);
            if(is_resource($lock))fclose($lock);
            fclose($guard);
        }
    }

    private static function sameFile(string $path,array $opened):bool
    {
        clearstatcache(true,$path);$s=@lstat($path);
        return is_array($s)&&($s['mode']&0170000)===0100000&&($s['mode']&0077)===0
            &&$s['ino']===$opened['ino']&&$s['dev']===$opened['dev'];
    }

    private static function loadRecord(string $root):array
    {
            $config=$root.'/config';
            clearstatcache(true,$config);
            $dir=@lstat($config);
            if(!is_array($dir)||($dir['mode']&0170000)!==0040000||($dir['mode']&0022)!==0)
                throw new RuntimeException('Unsafe private storage configuration directory.');
            $path=$config.'/pro-media-storage.json';
            if(!file_exists($path)&&!is_link($path))return ['schema'=>'adult-core-pro-storage-v1','providers'=>[]];
            clearstatcache(true,$path);$named=@lstat($path);
            if(!is_array($named)||($named['mode']&0170000)!==0100000||($named['mode']&0077)!==0
                ||$named['size']<2||$named['size']>65536)
                throw new RuntimeException('Unsafe private storage profile file.');
            $fp=@fopen($path,'rb');
            if(!is_resource($fp))throw new RuntimeException('Cannot open private storage profiles.');
            try{
                $opened=fstat($fp);
                if(!is_array($opened)||$opened['ino']!==$named['ino']||$opened['dev']!==$named['dev']
                    ||($opened['mode']&0170000)!==0100000||($opened['mode']&0077)!==0
                    ||$opened['size']!==$named['size'])
                    throw new RuntimeException('Private storage profile changed before read.');
                $raw=stream_get_contents($fp,65537);
                clearstatcache(true,$path);$after=@lstat($path);$end=fstat($fp);
                if(!is_string($raw)||strlen($raw)!==$opened['size']||!is_array($after)||!is_array($end))
                    throw new RuntimeException('Private storage profile read failed.');
                foreach(['mode','ino','dev','size','mtime','ctime'] as $field)
                    if($opened[$field]!==$after[$field]||$opened[$field]!==$end[$field])
                        throw new RuntimeException('Private storage profile changed during read.');
            }finally{fclose($fp);}
            try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
            catch(\JsonException){throw new RuntimeException('Invalid private storage profile JSON.');}
            if(!is_array($record)||array_keys($record)!==['schema','providers']
                ||$record['schema']!=='adult-core-pro-storage-v1'||!is_array($record['providers'])
                ||count($record['providers'])>31)
                throw new RuntimeException('Invalid private storage profile format.');
            return $record;
    }

    private static function buildProviders(string $root,#[\SensitiveParameter] array $record):array
    {
            $providers=['local'=>new LocalMediaObjectStore($root)];
            foreach($record['providers'] as $id=>$p){
                if(!is_string($id)||$id==='local'||preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$id)!==1
                    ||!is_array($p)||array_keys($p)!==['type','host','region','bucket','access_key','secret_key']
                    ||$p['type']!=='s3'||count(array_filter($p,'is_string'))!==6)
                    throw new RuntimeException('Invalid remote storage profile.');
                $providers[$id]=new S3MediaObjectStore($p['host'],$p['region'],$p['bucket'],$p['access_key'],$p['secret_key']);
            }
            return $providers;
    }

    /**
     * Verify an exact range against a SHA-256 digest from trusted, authenticated
     * server-side metadata. Never accept the expected digest from a client.
     * This is an integrity primitive, not a license or entitlement decision.
     */
    public function readVerified(string $providerId,string $key,int $offset,int $length,string $expectedSha256):string
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)!==1)
            throw new RuntimeException('Invalid trusted range digest.');
        $bytes=$this->read($providerId,$key,$offset,$length);
        if(!hash_equals($expectedSha256,hash('sha256',$bytes)))
            throw new RuntimeException('Private media range integrity check failed.');
        return $bytes;
    }

    /**
     * Perform one real authenticated range read without returning object bytes
     * or the private key to the administrator UI. This proves only that the
     * configured endpoint accepted this exact read at this moment.
     * @return array<string,bool|int|string>
     */
    public function probe(string $providerId,#[\SensitiveParameter] string $key):array
    {
        if($providerId==='local'||preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$providerId)!==1
            ||!isset($this->providers[$providerId]))
            throw new RuntimeException('Remote storage profile unavailable.');
        $this->read($providerId,$key,0,1);
        return [
            'schema'=>'adult-core-pro-storage-probe-v1',
            'provider_id'=>$providerId,
            'authenticated_range_accepted'=>true,
            'verified_bytes'=>1,
            'provider_policy_verified'=>false,
            'upload_verified'=>false,
            'production_ready'=>false,
        ];
    }

    public function read(string $providerId,string $key,int $offset,int $length):string
    {
        MediaObjectKey::assertValid($key,$offset,$length);
        // Required for EVERY operation, not just provider selection or UI.
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{
            $provider=$this->providers[$providerId]??null;
            if(!$provider instanceof MediaObjectStore)throw new RuntimeException('Private storage provider unavailable.');
            $bytes=$provider->read($key,$offset,$length);
            if(strlen($bytes)!==$length)throw new RuntimeException('Private media range incomplete.');
            return $bytes;
        }finally{fclose($guard);}
    }
}
