<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use RuntimeException;

/**
 * Site-keyed integrity inventory for trusted generated HLS bundles.
 * A valid manifest is not permission to deliver media. Future HTTP callers
 * must separately authenticate, authorize and retain the maintenance guard.
 */
final class PrivateHlsIntegrity
{
    private const NAME='integrity.json';
    private const MAX_MANIFEST=32768;
    private const MAX_BUNDLE=100663296;
    private const MAX_SEGMENT=8388608;

    /**
     * Seal an exclusively owned, already playlist-validated private stage.
     * No public API or general-purpose file signing is exposed by the app.
     */
    public static function seal(string $stage,string $bundleKey,string $appKey,int $segments):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Private HLS sealing requires CLI.');
        self::validateKeys($bundleKey,$appKey);
        self::directory($stage);
        $files=[];
        $total=0;
        foreach(self::paths($segments) as $path){
            $bytes=self::readPrivate($stage,$path,self::limit($path));
            $total+=strlen($bytes);
            if($total>self::MAX_BUNDLE)throw new RuntimeException('HLS inventory exceeds byte budget.');
            $files[$path]=['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
        }
        // The generator must not silently sign an incomplete/extra stage.
        $expected=array_fill_keys(array_keys($files),true);
        $walk=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST);
        foreach($walk as $entry){
            $relative=substr($entry->getPathname(),strlen($stage)+1);
            if($entry->isDir()&&!$entry->isLink()){
                if(!in_array($relative,['low','high'],true))throw new RuntimeException('Unexpected HLS stage directory.');
                self::directory($entry->getPathname());
                continue;
            }
            if($entry->isLink()||!isset($expected[$relative]))throw new RuntimeException('Unexpected HLS stage entry.');
            unset($expected[$relative]);
        }
        if($expected!==[])throw new RuntimeException('HLS stage inventory incomplete.');
        $record=['schema'=>'adult-core-private-hls-integrity-v1','bundle_key'=>$bundleKey,
            'segments_per_rendition'=>$segments,'files'=>$files];
        $record['mac']=self::mac($record,$appKey);
        $raw=self::encode($record);
        if(strlen($raw)>self::MAX_MANIFEST||$total+strlen($raw)>self::MAX_BUNDLE)
            throw new RuntimeException('HLS manifest exceeds budget.');
        $path=$stage.'/'.self::NAME;
        $mask=umask(0077);
        try{$fp=@fopen($path,'x+b');}finally{umask($mask);}
        if(!is_resource($fp))throw new RuntimeException('Cannot create private HLS manifest.');
        try{
            $s=fstat($fp);
            if(!is_array($s)||!self::sameFile($path,$s)||fwrite($fp,$raw)!==strlen($raw)
                ||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                throw new RuntimeException('Cannot persist HLS integrity manifest.');
        }finally{fclose($fp);}
    }

    /**
     * Authenticate one requested file and return exactly the verified bytes,
     * never a path for a subsequent unchecked read. Only the bounded
     * manifest and requested file are read; other files are verified on use.
     *
     * @return array{bytes:string,mime_type:string}
     */
    public static function read(string $root,string $bundleKey,string $relative,string $appKey):array
    {
        self::validateKeys($bundleKey,$appKey);
        if(!self::validPath($relative))throw new RuntimeException('Invalid HLS file request.');
        $site=realpath($root);
        if($site===false||$site==='/'||is_link($root))throw new RuntimeException('Unsafe HLS site.');
        $storage=$site.'/storage';$workspace=$storage.'/pro-video-work';$bundle=$workspace.'/'.$bundleKey.'.hls';
        foreach([$storage,$workspace,$bundle] as $d)self::directory($d);
        $raw=self::readPrivate($bundle,self::NAME,self::MAX_MANIFEST);
        $record=self::verifyManifest($raw,$bundleKey,$appKey);
        $expected=$record['files'][$relative]??null;
        if(!is_array($expected))throw new RuntimeException('Requested HLS file is not registered in the signed bundle.');
        $bytes=self::readPrivate($bundle,$relative,$expected['bytes']);
        if(strlen($bytes)!==$expected['bytes']||!hash_equals($expected['sha256'],hash('sha256',$bytes)))
            throw new RuntimeException('Private HLS file integrity mismatch.');
        return ['bytes'=>$bytes,'mime_type'=>str_ends_with($relative,'.m3u8')?'application/vnd.apple.mpegurl':'video/mp2t'];
    }

    /** Authenticate a bounded manifest received from an already configured private provider. */
    public static function verifyManifest(string $raw,string $bundleKey,string $appKey):array
    {
        self::validateKeys($bundleKey,$appKey);
        if(strlen($raw)<1||strlen($raw)>self::MAX_MANIFEST)
            throw new RuntimeException('Invalid HLS manifest size.');
        try{$record=json_decode($raw,true,12,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid HLS manifest JSON.');}
        if(!is_array($record)||array_keys($record)!==['schema','bundle_key','segments_per_rendition','files','mac']
            ||$record['schema']!=='adult-core-private-hls-integrity-v1'||$record['bundle_key']!==$bundleKey
            ||!is_int($record['segments_per_rendition'])||!is_array($record['files'])
            ||!is_string($record['mac'])||preg_match('/^[a-f0-9]{64}$/D',$record['mac'])!==1
            ||!hash_equals(self::mac(array_slice($record,0,4,true),$appKey),$record['mac']))
            throw new RuntimeException('HLS manifest authentication failed.');
        $paths=self::paths($record['segments_per_rendition']);
        if(array_keys($record['files'])!==$paths)throw new RuntimeException('Invalid signed HLS inventory.');
        $total=strlen($raw);
        foreach($record['files'] as $path=>$file){
            if(!is_array($file)||array_keys($file)!==['bytes','sha256']
                ||!is_int($file['bytes'])||$file['bytes']<1||$file['bytes']>self::limit($path)
                ||!is_string($file['sha256'])||preg_match('/^[a-f0-9]{64}$/D',$file['sha256'])!==1)
                throw new RuntimeException('Invalid signed HLS file descriptor.');
            $total+=$file['bytes'];
            if($total>self::MAX_BUNDLE)throw new RuntimeException('Signed HLS bundle exceeds byte budget.');
        }
        return $record;
    }

    private static function validateKeys(string $bundleKey,string $appKey):void
    {
        if(preg_match('/^[a-f0-9]{40}$/D',$bundleKey)!==1||preg_match('/^[a-f0-9]{64}$/D',$appKey)!==1)
            throw new RuntimeException('Invalid HLS bundle identity or site key.');
    }

    private static function validPath(string $path):bool
    {
        return preg_match('#^(master\.m3u8|(?:low|high)/(?:index\.m3u8|seg-000(?:[0-5][0-9]|6[0-3])\.ts))$#D',$path)===1;
    }

    private static function paths(int $segments):array
    {
        if($segments<1||$segments>64)throw new RuntimeException('Invalid HLS segment count.');
        $paths=['master.m3u8'];
        foreach(['low','high'] as $variant){
            $paths[]=$variant.'/index.m3u8';
            for($i=0;$i<$segments;$i++)$paths[]=$variant.'/'.sprintf('seg-%05d.ts',$i);
        }
        return $paths;
    }

    private static function limit(string $path):int
    {
        return str_ends_with($path,'.ts')?self::MAX_SEGMENT:16384;
    }

    private static function directory(string $path):void
    {
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0040000||($s['mode']&0077)!==0)
            throw new RuntimeException('Unsafe private HLS directory.');
    }

    private static function sameFile(string $path,array $opened):bool
    {
        clearstatcache(true,$path);$s=@lstat($path);
        return is_array($s)&&($s['mode']&0170000)===0100000&&($opened['mode']&0170000)===0100000
            &&($s['mode']&0077)===0&&($opened['mode']&0077)===0
            &&$s['ino']===$opened['ino']&&$s['dev']===$opened['dev'];
    }

    private static function readPrivate(string $base,string $relative,int $limit):string
    {
        self::directory($base);
        if(str_contains($relative,'/'))self::directory($base.'/'.dirname($relative));
        $path=$base.'/'.$relative;
        clearstatcache(true,$path);$named=@lstat($path);
        if(!is_array($named)||($named['mode']&0170000)!==0100000||($named['mode']&0077)!==0
            ||$named['size']<1||$named['size']>$limit)
            throw new RuntimeException('Unsafe or oversized private HLS file.');
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Cannot open private HLS file.');
        try{
            $opened=fstat($fp);
            if(!is_array($opened)||!self::sameFile($path,$opened)||$opened['ino']!==$named['ino']
                ||$opened['dev']!==$named['dev']||$opened['size']!==$named['size'])
                throw new RuntimeException('Private HLS file changed before read.');
            $bytes=stream_get_contents($fp,$limit+1);$after=fstat($fp);
            if(!is_string($bytes)||strlen($bytes)!==$opened['size']||!is_array($after)
                ||!self::sameFile($path,$opened))
                throw new RuntimeException('Private HLS file changed during read.');
            foreach(['size','mtime','ctime'] as $field)
                if($opened[$field]!==$after[$field])throw new RuntimeException('Private HLS file changed during read.');
            return $bytes;
        }finally{fclose($fp);}
    }

    private static function encode(array $record):string
    {
        return json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    }

    private static function mac(array $record,string $appKey):string
    {
        return hash_hmac('sha256',"adult-core-private-hls-integrity-v1\n".self::encode($record),hex2bin($appKey));
    }
}
