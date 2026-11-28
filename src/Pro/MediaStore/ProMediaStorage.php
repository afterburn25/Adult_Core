<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use AdultCore\Pro\ProWorkerExecutionGuard;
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
            $providers=['local'=>new LocalMediaObjectStore($root)];
            $config=$root.'/config';
            clearstatcache(true,$config);
            $dir=@lstat($config);
            if(!is_array($dir)||($dir['mode']&0170000)!==0040000||($dir['mode']&0022)!==0)
                throw new RuntimeException('Unsafe private storage configuration directory.');
            $path=$config.'/pro-media-storage.json';
            if(!file_exists($path)&&!is_link($path))return new self($root,$providers);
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
            foreach($record['providers'] as $id=>$p){
                if(!is_string($id)||$id==='local'||preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$id)!==1
                    ||!is_array($p)||array_keys($p)!==['type','host','region','bucket','access_key','secret_key']
                    ||$p['type']!=='s3'||count(array_filter($p,'is_string'))!==6)
                    throw new RuntimeException('Invalid remote storage profile.');
                $providers[$id]=new S3MediaObjectStore($p['host'],$p['region'],$p['bucket'],$p['access_key'],$p['secret_key']);
            }
            return new self($root,$providers);
        }finally{fclose($guard);}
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
