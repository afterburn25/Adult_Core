<?php
declare(strict_types=1);

namespace AdultCore\Pro;

use AdultCore\Pro\MediaStore\ProMediaStorage;
use AdultCore\Pro\MediaStore\ProMediaProfileLock;
use PDO;
use RuntimeException;

/**
 * Immutable, site-authenticated binding of an existing video row to a private
 * storage profile and verified delivery bytes. This is NOT member entitlement,
 * payment fulfillment, content approval or a public route.
 */
final class VideoAssetBinding
{
    public const CHUNK=4194304;
    private const MAX_DOWNLOAD=268435456;
    private const MAX_RECORD=8192;
    private const MIME='application/vnd.apple.mpegurl';

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /**
     * Trusted CLI provisioning only. An operator must independently authorize
     * the media and supply trusted normalized MP4 identity and manifest length.
     * No database rows or moderation states are created or changed.
     */
    public function register(int $assetId,string $provider,string $downloadKey,int $downloadBytes,
        string $downloadSha256,int $manifestBytes):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Video binding registration requires CLI.');
        if($assetId<1||!self::profileId($provider)||!self::key($downloadKey)
            ||$downloadBytes<12||$downloadBytes>self::MAX_DOWNLOAD
            ||!self::digest($downloadSha256)||$manifestBytes<1||$manifestBytes>32768)
            throw new RuntimeException('Invalid video binding inputs.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        $profileLock=null;$temp=null;$opened=null;
        try{
            $profileLock=ProMediaProfileLock::shared($this->root);
            $this->assertDatabase();
            $row=$this->media($assetId);
            if($row===null||$row['review_status']!=='pending')
                throw new RuntimeException('Only an existing pending video asset may be bound.');
            $dir=$this->directory(true);$path=$dir.'/'.$assetId.'.json';
            if(file_exists($path)||is_link($path))throw new RuntimeException('Video asset already bound.');
            $key=$this->appKey();$bundle=$row['private_storage_key'];
            $store=ProMediaStorage::fromPrivateConfig($this->root);
            $manifest=$store->read($provider,$bundle.'.hls/integrity.json',0,$manifestBytes);
            $inventory=PrivateHlsIntegrity::verifyManifest($manifest,$bundle,$key);
            $master=$inventory['files']['master.m3u8'];
            $bytes=$store->read($provider,$bundle.'.hls/master.m3u8',0,$master['bytes']);
            if(!hash_equals($master['sha256'],hash('sha256',$bytes)))
                throw new RuntimeException('Private HLS master integrity mismatch.');
            $chunks=[];$hash=hash_init('sha256');
            for($offset=0;$offset<$downloadBytes;$offset+=self::CHUNK){
                $bytes=$store->read($provider,$downloadKey.'.mp4',$offset,min(self::CHUNK,$downloadBytes-$offset));
                if($offset===0&&substr($bytes,4,4)!=='ftyp')throw new RuntimeException('Expected a normalized MP4.');
                hash_update($hash,$bytes);$chunks[]=hash('sha256',$bytes);
            }
            if(!hash_equals($downloadSha256,hash_final($hash)))
                throw new RuntimeException('Download identity differs from trusted input.');
            // Do not attach a descriptor to a remapped or newly approved row.
            if($this->media($assetId)!==$row)throw new RuntimeException('Video asset changed during provisioning.');
            $record=['schema'=>'adult-core-video-binding-v1','asset_id'=>$assetId,
                'content_id'=>(int)$row['content_id'],'provider'=>$provider,'bundle_key'=>$bundle,
                'manifest_bytes'=>$manifestBytes,'manifest_sha256'=>hash('sha256',$manifest),
                'download_key'=>$downloadKey,'download_bytes'=>$downloadBytes,
                'download_sha256'=>$downloadSha256,'chunks'=>$chunks];
            $record['mac']=self::mac($record,$key);
            $raw=self::encode($record);
            if(strlen($raw)>self::MAX_RECORD)throw new RuntimeException('Video binding exceeds budget.');
            // Temporary file is in the already excluded storage root namespace.
            $temp=$this->root.'/storage/.video-binding-'.bin2hex(random_bytes(16));
            $mask=umask(0077);
            try{$fp=@fopen($temp,'x+b');}finally{umask($mask);}
            if(!is_resource($fp))throw new RuntimeException('Cannot reserve private binding.');
            try{
                $opened=fstat($fp);
                if(!is_array($opened)||!self::same($temp,$opened)||fwrite($fp,$raw)!==strlen($raw)
                    ||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                    throw new RuntimeException('Cannot persist private binding.');
                $this->assertDatabase();
                ProMediaProfileLock::assertOwned($this->root,$profileLock);
                if($this->media($assetId)!==$row||!self::same($temp,$opened)||!@link($temp,$path))
                    throw new RuntimeException('Video binding publication refused.');
            }finally{fclose($fp);}
        }finally{
            // A successful exclusive hard-link publication temporarily
            // gives BOTH names nlink=2. Do not require nlink=1 when
            // removing our original staging alias; the final bound record
            // then regains nlink=1 and can pass normal reader checks.
            if(is_string($temp)&&is_array($opened)){
                clearstatcache(true,$temp);$remaining=@lstat($temp);
                if(is_array($remaining)&&($remaining['mode']&0170000)===0100000
                    &&($remaining['mode']&0077)===0
                    &&$remaining['ino']===$opened['ino']
                    &&$remaining['dev']===$opened['dev'])@unlink($temp);
            }
            if(is_resource($profileLock))fclose($profileLock);
            fclose($guard);
        }
    }

    /**
     * Inspect authenticated retained descriptors without requiring a current
     * media row. Caller must hold the exclusive profile lock so registration
     * cannot publish a new reference after this check.
     */
    public static function referencesProfile(string $root,string $profile):bool
    {
        if(!self::profileId($profile)||$profile==='local')
            throw new RuntimeException('Invalid remote storage profile.');
        $storage=$root.'/storage';self::privateDirectory($storage);
        $dir=$storage.'/pro-video-bindings';
        if(!file_exists($dir)&&!is_link($dir))return false;
        self::privateDirectory($dir);
        $key=require $root.'/config/app-key.php';
        if(!self::digest($key))throw new RuntimeException('Video binding key unavailable.');
        foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
            $name=$entry->getFilename();
            if(preg_match('/^([1-9][0-9]*)\.json$/D',$name,$m)!==1)
                throw new RuntimeException('Unexpected private video binding entry.');
            $path=$entry->getPathname();clearstatcache(true,$path);$named=@lstat($path);
            if(!is_array($named)||($named['mode']&0170000)!==0100000||($named['mode']&0077)!==0
                ||$named['nlink']!==1||$named['size']<1||$named['size']>self::MAX_RECORD)
                throw new RuntimeException('Unsafe private video binding inventory.');
            $fp=@fopen($path,'rb');
            if(!is_resource($fp))throw new RuntimeException('Cannot inspect private video binding inventory.');
            try{
                $opened=fstat($fp);$raw=stream_get_contents($fp,self::MAX_RECORD+1);$after=fstat($fp);
                if(!is_array($opened)||!is_array($after)||!self::same($path,$opened)
                    ||$opened['ino']!==$named['ino']||$opened['dev']!==$named['dev']
                    ||!is_string($raw)||strlen($raw)!==$opened['size'])
                    throw new RuntimeException('Private video binding inventory changed during inspection.');
                foreach(['size','mtime','ctime','nlink','mode'] as $field)
                    if($after[$field]!==$opened[$field])
                        throw new RuntimeException('Private video binding inventory changed during inspection.');
            }finally{fclose($fp);}
            try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
            catch(\JsonException){throw new RuntimeException('Invalid private video binding inventory.');}
            if(!is_array($record)||array_keys($record)!==['schema','asset_id','content_id','provider','bundle_key',
                'manifest_bytes','manifest_sha256','download_key','download_bytes','download_sha256','chunks','mac']
                ||$record['schema']!=='adult-core-video-binding-v1'||$record['asset_id']!==(int)$m[1]
                ||!self::profileId($record['provider'])||!self::digest($record['mac'])
                ||!hash_equals(self::mac(array_slice($record,0,11,true),$key),$record['mac']))
                throw new RuntimeException('Unauthenticated private video binding inventory.');
            if($record['provider']===$profile)return true;
        }
        return false;
    }

    /**
     * Read-only browser gallery readiness indicator. Authenticates the bound
     * descriptor and current approved media mapping without contacting a
     * remote provider or exposing its key. Every actual HTTP segment still
     * requires fresh member permission and byte-level verification.
     */
    public function hasApprovedBinding(int $assetId): bool
    {
        if ($assetId < 1) return false;
        try {
            $guard=ProWorkerExecutionGuard::enter($this->root);
            try {
                $this->approvedBinding($assetId);
                return true;
            } finally { fclose($guard); }
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Registration recovery and protected moderation probe. This authenticates
     * an existing descriptor only while its media row is still pending. It does
     * not make the asset deliverable; all delivery readers require approval.
     */
    public function hasPendingBinding(int $assetId): bool
    {
        if($assetId<1)return false;
        try{
            $guard=ProWorkerExecutionGuard::enter($this->root);
            try{$this->binding($assetId,'pending');return true;}
            finally{fclose($guard);}
        }catch(\Throwable){return false;}
    }

    /**
     * Internal HLS read after the caller independently authorizes this member,
     * asset, current live license and current request. No HTTP route yet.
     * Returns exact verified bytes, never a provider URL.
     */
    public function readHls(int $assetId,string $relative):array
    {
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{
            $record=$this->approvedBinding($assetId);
            $store=ProMediaStorage::fromPrivateConfig($this->root);
            $prefix=$record['bundle_key'].'.hls/';
            $raw=$store->read($record['provider'],$prefix.'integrity.json',0,$record['manifest_bytes']);
            if(!hash_equals($record['manifest_sha256'],hash('sha256',$raw)))
                throw new RuntimeException('Registered HLS inventory changed.');
            $inventory=PrivateHlsIntegrity::verifyManifest($raw,$record['bundle_key'],$this->appKey());
            $file=$inventory['files'][$relative]??null;
            if(!is_array($file))throw new RuntimeException('Video file not registered.');
            $bytes=$store->read($record['provider'],$prefix.$relative,0,$file['bytes']);
            if(!hash_equals($file['sha256'],hash('sha256',$bytes))||$this->approvedBinding($assetId)!==$record)
                throw new RuntimeException('Video bytes or registration changed.');
            return ['bytes'=>$bytes,'mime_type'=>str_ends_with($relative,'.m3u8')?self::MIME:'video/mp2t'];
        }finally{fclose($guard);}
    }

    /**
     * Internal exact verified download chunk. NOT a purchase authorization
     * method. The caller must reauthorize purchase and current member access
     * before each delivery. Bounded chunks allow future range streaming.
     */
    public function readDownloadChunk(int $assetId,int $index):array
    {
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{
            $record=$this->approvedBinding($assetId);
            if($index<0||!isset($record['chunks'][$index]))
                throw new RuntimeException('Download chunk outside registered object.');
            $offset=$index*self::CHUNK;
            $bytes=ProMediaStorage::fromPrivateConfig($this->root)->read($record['provider'],
                $record['download_key'].'.mp4',$offset,min(self::CHUNK,$record['download_bytes']-$offset));
            if(!hash_equals($record['chunks'][$index],hash('sha256',$bytes))||$this->approvedBinding($assetId)!==$record)
                throw new RuntimeException('Download bytes or registration changed.');
            return ['bytes'=>$bytes,'offset'=>$offset,'total_bytes'=>$record['download_bytes']];
        }finally{fclose($guard);}
    }

    /**
     * Internal bounded inclusive MP4 byte range; never an authorization.
     * Authenticate every complete intersecting chunk against ONE signed
     * descriptor before returning any bytes, including cross-chunk ranges.
     * @return array{bytes:string,offset:int,total_bytes:int,sha256:string}
     */
    public function readDownloadRange(int $assetId,int $start,int $end):array
    {
        if($start<0||$end<$start||$end-$start>=self::CHUNK)
            throw new RuntimeException('Invalid bounded video download range.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{
            $record=$this->approvedBinding($assetId);
            if($end >= $record['download_bytes'])
                throw new RuntimeException('Download range outside registered object.');
            $store=ProMediaStorage::fromPrivateConfig($this->root);
            $bytes='';
            $first=intdiv($start,self::CHUNK);$last=intdiv($end,self::CHUNK);
            for($index=$first;$index<=$last;$index++){
                $offset=$index*self::CHUNK;
                $length=min(self::CHUNK,$record['download_bytes']-$offset);
                $chunk=$store->read($record['provider'],$record['download_key'].'.mp4',$offset,$length);
                if(strlen($chunk)!==$length||!hash_equals($record['chunks'][$index],hash('sha256',$chunk)))
                    throw new RuntimeException('Video download integrity mismatch.');
                $from=max($start,$offset)-$offset;
                $through=min($end,$offset+$length-1)-$offset;
                $bytes.=substr($chunk,$from,$through-$from+1);
            }
            if(strlen($bytes)!==$end-$start+1||$this->approvedBinding($assetId)!==$record)
                throw new RuntimeException('Video download binding changed during range read.');
            return ['bytes'=>$bytes,'offset'=>$start,'total_bytes'=>$record['download_bytes'],'sha256'=>$record['download_sha256']];
        }finally{fclose($guard);}
    }

    private function approvedBinding(int $id):array
    {
        return $this->binding($id,'approved');
    }

    private function binding(int $id,string $requiredStatus):array
    {
        $this->assertDatabase();
        $row=$this->media($id);
        if($row===null||$row['review_status']!==$requiredStatus)
            throw new RuntimeException('Required video registration unavailable.');
        $path=$this->directory(false).'/'.$id.'.json';
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0
            ||$s['nlink']!==1||$s['size']<1||$s['size']>self::MAX_RECORD)
            throw new RuntimeException('Private video binding unavailable.');
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Cannot read private video binding.');
        try{
            $opened=fstat($fp);$raw=stream_get_contents($fp,self::MAX_RECORD+1);$after=fstat($fp);
            if(!is_array($opened)||!is_array($after)||!self::same($path,$opened)
                ||$opened['ino']!==$s['ino']||$opened['dev']!==$s['dev']
                ||!is_string($raw)||strlen($raw)!==$opened['size']||strlen($raw)>self::MAX_RECORD)
                throw new RuntimeException('Video binding read failed.');
            foreach(['size','mtime','ctime','nlink','mode'] as $field)
                if($after[$field]!==$opened[$field])throw new RuntimeException('Video binding changed during read.');
        }finally{fclose($fp);}
        try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid private video binding.');}
        if(!is_array($record)||array_keys($record)!==['schema','asset_id','content_id','provider','bundle_key',
            'manifest_bytes','manifest_sha256','download_key','download_bytes','download_sha256','chunks','mac']
            ||$record['schema']!=='adult-core-video-binding-v1'||$record['asset_id']!==$id
            ||$record['content_id']!==(int)$row['content_id']||$record['bundle_key']!==$row['private_storage_key']
            ||!self::profileId($record['provider'])||!self::key($record['download_key'])
            ||!is_int($record['manifest_bytes'])||$record['manifest_bytes']<1||$record['manifest_bytes']>32768
            ||!self::digest($record['manifest_sha256'])||!is_int($record['download_bytes'])
            ||$record['download_bytes']<12||$record['download_bytes']>self::MAX_DOWNLOAD
            ||!self::digest($record['download_sha256'])||!is_array($record['chunks'])||!array_is_list($record['chunks'])
            ||count($record['chunks'])!==intdiv($record['download_bytes']+self::CHUNK-1,self::CHUNK)
            ||!self::digest($record['mac'])
            ||!hash_equals(self::mac(array_slice($record,0,11,true),$this->appKey()),$record['mac']))
            throw new RuntimeException('Video binding authentication failed.');
        foreach($record['chunks'] as $hash)if(!self::digest($hash))throw new RuntimeException('Invalid signed chunk identity.');
        return $record;
    }

    private function assertDatabase():void
    {
        if($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$this->pdo->inTransaction()
            ||$this->pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro')
            throw new RuntimeException('Current Pro installation database required.');
    }

    private function media(int $id):?array
    {
        if($id<1)return null;
        $q=$this->pdo->prepare('SELECT content_id,private_storage_key,review_status FROM ac_media
            WHERE id=? AND mime_type=? LIMIT 1');
        $q->execute([$id,self::MIME]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        return is_array($row)&&(int)$row['content_id']>0&&self::key($row['private_storage_key'])?$row:null;
    }

    private function directory(bool $create):string
    {
        $storage=$this->root.'/storage';$dir=$storage.'/pro-video-bindings';
        self::privateDirectory($storage);
        if($create&&!file_exists($dir)&&!is_link($dir))@mkdir($dir,0700);
        self::privateDirectory($dir);
        return $dir;
    }

    private static function privateDirectory(string $p):void
    {
        clearstatcache(true,$p);$s=@lstat($p);
        if(!is_array($s)||($s['mode']&0170000)!==0040000||($s['mode']&0077)!==0)
            throw new RuntimeException('Unsafe private video binding directory.');
    }

    private function appKey():string
    {
        // Signed Pro lifetime guard already checks the installed key and state.
        $key=require $this->root.'/config/app-key.php';
        if(!self::digest($key))throw new RuntimeException('Video binding key unavailable.');
        return $key;
    }

    private static function same(string $path,array $opened):bool
    {
        clearstatcache(true,$path);$s=@lstat($path);
        return is_array($s)&&($s['mode']&0170000)===0100000&&($s['mode']&0077)===0
            &&($opened['mode']&0170000)===0100000&&($opened['mode']&0077)===0
            &&$s['nlink']===1&&$opened['nlink']===1
            &&$s['dev']===$opened['dev']&&$s['ino']===$opened['ino'];
    }

    private static function key(mixed $key):bool{return is_string($key)&&preg_match('/^[a-f0-9]{40}$/D',$key)===1;}
    private static function digest(mixed $hash):bool{return is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)===1;}
    private static function profileId(mixed $id):bool{return is_string($id)&&preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$id)===1;}
    private static function encode(array $r):string{return json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
    private static function mac(array $r,string $key):string{return hash_hmac('sha256',"adult-core-video-binding-v1\n".self::encode($r),hex2bin($key));}
}
