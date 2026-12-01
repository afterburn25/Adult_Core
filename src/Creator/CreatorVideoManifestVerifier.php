<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Pro\PrivateHlsIntegrity;
use RuntimeException;

/** Reauthenticates one retained m28 manifest and every exact private output. */
final class CreatorVideoManifestVerifier
{
    private const MAX_MANIFEST_BYTES=32768;

    public function __construct(private readonly string $root){}

    /** @return array<string,mixed> */
    public function verify(string $raw,string $expectedSha256):array
    {
        if(strlen($raw)<2||strlen($raw)>self::MAX_MANIFEST_BYTES
            ||preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)!==1
            ||!hash_equals($expectedSha256,hash('sha256',$raw)))
            throw new RuntimeException('Creator video manifest identity changed.');
        try{$m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Creator video manifest is invalid.');}
        if(!is_array($m)||array_keys($m)!==['schema','job_id','attempt','input','normalized','thumbnail','hls','mac']
            ||$m['schema']!=='adult-core-creator-video-processing-manifest-v1'
            ||!is_int($m['job_id'])||$m['job_id']<1||!is_int($m['attempt'])||$m['attempt']<1||$m['attempt']>3
            ||!self::input($m['input'])||!self::normalized($m['normalized'])
            ||!self::thumbnail($m['thumbnail'])||!self::hls($m['hls'])||!self::digest($m['mac']))
            throw new RuntimeException('Creator video manifest is invalid.');
        $unsigned=array_slice($m,0,7,true);
        $expected=hash_hmac('sha256',"adult-core-creator-video-processing-manifest-v1\n".
            json_encode($unsigned,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),hex2bin($this->appKey()));
        if(!hash_equals($expected,$m['mac']))throw new RuntimeException('Creator video manifest authentication failed.');
        $dir=$this->workspace();$n=$m['normalized'];$t=$m['thumbnail'];$h=$m['hls'];
        if(!hash_equals($n['sha256'],$this->hashPrivate($dir.'/'.$n['key'].'.mp4',$n['bytes']))
            ||!hash_equals($t['sha256'],$this->hashPrivate($dir.'/'.$t['key'].'.jpg',$t['bytes'])))
            throw new RuntimeException('Creator video derived output changed after processing.');
        $hlsRaw=$this->readPrivate($dir.'/'.$h['bundle_key'].'.hls/integrity.json',$h['manifest_bytes']);
        if(!hash_equals($h['manifest_sha256'],hash('sha256',$hlsRaw)))
            throw new RuntimeException('Creator video HLS manifest changed after processing.');
        $inventory=PrivateHlsIntegrity::verifyManifest($hlsRaw,$h['bundle_key'],$this->appKey());
        $bytes=strlen($hlsRaw);
        foreach($inventory['files'] as $relative=>$file){
            PrivateHlsIntegrity::read($this->root,$h['bundle_key'],$relative,$this->appKey());
            $bytes+=(int)$file['bytes'];
        }
        if($bytes!==$h['bundle_bytes']||$inventory['segments_per_rendition']!==$h['segments_per_rendition'])
            throw new RuntimeException('Creator video HLS inventory changed after processing.');
        return $m;
    }

    private static function input(mixed $v):bool{return is_array($v)&&array_keys($v)===['key','sha256','bytes']
        &&self::key($v['key'])&&self::digest($v['sha256'])&&self::bytes($v['bytes']);}
    private static function normalized(mixed $v):bool{return is_array($v)
        &&array_keys($v)===['key','sha256','bytes','width','height','duration_ms','has_audio']
        &&self::key($v['key'])&&self::digest($v['sha256'])&&self::bytes($v['bytes'])
        &&self::dimension($v['width'])&&self::dimension($v['height'])
        &&is_int($v['duration_ms'])&&$v['duration_ms']>0&&$v['duration_ms']<=7200000&&is_bool($v['has_audio']);}
    private static function thumbnail(mixed $v):bool{return is_array($v)
        &&array_keys($v)===['key','sha256','bytes','width','height']&&self::key($v['key'])
        &&self::digest($v['sha256'])&&self::bytes($v['bytes'])&&self::dimension($v['width'])&&self::dimension($v['height']);}
    private static function hls(mixed $v):bool
    {
        if(!is_array($v)||array_keys($v)!==['bundle_key','manifest_sha256','manifest_bytes','bundle_bytes',
            'duration_ms','segments_per_rendition','renditions']||!self::key($v['bundle_key'])
            ||!self::digest($v['manifest_sha256'])||!is_int($v['manifest_bytes'])||$v['manifest_bytes']<1
            ||$v['manifest_bytes']>self::MAX_MANIFEST_BYTES||!self::bytes($v['bundle_bytes'])
            ||!is_int($v['duration_ms'])||$v['duration_ms']<1||$v['duration_ms']>7200000
            ||!is_int($v['segments_per_rendition'])||$v['segments_per_rendition']<1
            ||!is_array($v['renditions'])||array_keys($v['renditions'])!==['low','high'])return false;
        foreach($v['renditions'] as $rendition){
            if(!is_array($rendition)||array_keys($rendition)!==['width','height','segments','bandwidth']
                ||!self::dimension($rendition['width'])||!self::dimension($rendition['height'])
                ||!is_int($rendition['segments'])||$rendition['segments']!==$v['segments_per_rendition']
                ||!is_int($rendition['bandwidth'])||$rendition['bandwidth']<1)return false;
        }
        return true;
    }
    private static function key(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{40}$/D',$v)===1;}
    private static function digest(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
    private static function bytes(mixed $v):bool{return is_int($v)&&$v>=1&&$v<=268435456;}
    private static function dimension(mixed $v):bool{return is_int($v)&&$v>=1&&$v<=8192;}

    private function workspace():string
    {
        $dir=$this->root.'/storage/pro-video-work';clearstatcache(true,$dir);$s=@lstat($dir);
        if(!is_array($s)||($s['mode']&0170000)!==0040000||($s['mode']&0077)!==0)
            throw new RuntimeException('Private creator video workspace unavailable.');
        return $dir;
    }

    private function readPrivate(string $path,int $expected):string
    {
        if($expected<1||$expected>self::MAX_MANIFEST_BYTES)throw new RuntimeException('Invalid private manifest size.');
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0||$s['nlink']!==1||$s['size']!==$expected)
            throw new RuntimeException('Unsafe private manifest file.');
        $fp=@fopen($path,'rb');if(!is_resource($fp))throw new RuntimeException('Private manifest read failed.');
        try{
            $opened=fstat($fp);$raw=stream_get_contents($fp,self::MAX_MANIFEST_BYTES+1);$after=fstat($fp);
            clearstatcache(true,$path);$current=@lstat($path);
            if(!is_array($opened)||!is_array($after)||!is_array($current)||!is_string($raw)||strlen($raw)!==$expected)
                throw new RuntimeException('Private manifest read failed.');
            foreach(['dev','ino','size','mtime','ctime','mode','nlink'] as $field)
                if($opened[$field]!==$s[$field]||$opened[$field]!==$after[$field]||$opened[$field]!==$current[$field])
                    throw new RuntimeException('Private manifest changed during read.');
            return $raw;
        }finally{fclose($fp);}
    }

    private function hashPrivate(string $path,int $expected):string
    {
        if($expected<1||$expected>268435456)throw new RuntimeException('Invalid private output size.');
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0||$s['nlink']!==1||$s['size']!==$expected)
            throw new RuntimeException('Unsafe private output file.');
        $fp=@fopen($path,'rb');if(!is_resource($fp))throw new RuntimeException('Private output hash failed.');
        try{
            $opened=fstat($fp);$hash=hash_init('sha256');$read=0;
            if(!is_array($opened))throw new RuntimeException('Private output changed before hashing.');
            while(!feof($fp)){$chunk=fread($fp,1048576);if(!is_string($chunk)||($chunk===''&&!feof($fp)))
                throw new RuntimeException('Private output hash failed.');if($chunk==='')break;$read+=strlen($chunk);hash_update($hash,$chunk);}
            $after=fstat($fp);clearstatcache(true,$path);$current=@lstat($path);
            if(!is_array($after)||!is_array($current)||$read!==$expected)throw new RuntimeException('Private output hash failed.');
            foreach(['dev','ino','size','mtime','ctime','mode','nlink'] as $field)
                if($opened[$field]!==$s[$field]||$opened[$field]!==$after[$field]||$opened[$field]!==$current[$field])
                    throw new RuntimeException('Private output changed during hashing.');
            return hash_final($hash);
        }finally{fclose($fp);}
    }

    private function appKey():string
    {
        $key=require $this->root.'/config/app-key.php';
        if(!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1)throw new RuntimeException('Creator video site key unavailable.');
        return $key;
    }
}
