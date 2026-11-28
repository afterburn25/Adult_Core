<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use RuntimeException;

final class LocalMediaObjectStore implements MediaObjectStore
{
    public function __construct(private readonly string $root){}

    public function read(string $key,int $offset,int $length):string
    {
        MediaObjectKey::assertValid($key,$offset,$length);
        $root=realpath($this->root);
        if($root===false||$root==='/'||is_link($this->root))throw new RuntimeException('Unsafe private media root.');
        $directory=$root;
        foreach(array_merge(['storage','pro-video-work'],array_slice(explode('/',$key),0,-1)) as $part){
            $directory.='/'.$part;
            clearstatcache(true,$directory);$s=@lstat($directory);
            if(!is_array($s)||($s['mode']&0170000)!==0040000||($s['mode']&0077)!==0)
                throw new RuntimeException('Unsafe private media directory.');
        }
        $path=$root.'/storage/pro-video-work/'.$key;
        clearstatcache(true,$path);$named=@lstat($path);
        if(!is_array($named)||($named['mode']&0170000)!==0100000||($named['mode']&0077)!==0
            ||$offset+$length>$named['size'])throw new RuntimeException('Private object range unavailable.');
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Cannot open private media object.');
        try{
            $opened=fstat($fp);
            if(!is_array($opened)||!self::same($named,$opened)||fseek($fp,$offset)!==0)
                throw new RuntimeException('Private object changed before read.');
            $bytes=stream_get_contents($fp,$length);
            clearstatcache(true,$path);$current=@lstat($path);$after=fstat($fp);
            if(!is_string($bytes)||strlen($bytes)!==$length||!is_array($current)||!is_array($after)
                ||!self::same($opened,$after)||!self::same($opened,$current))
                throw new RuntimeException('Private object changed or range incomplete.');
            return $bytes;
        }finally{fclose($fp);}
    }

    private static function same(array $a,array $b):bool
    {
        foreach(['mode','ino','dev','size','mtime','ctime'] as $field)
            if($a[$field]!==$b[$field])return false;
        return ($b['mode']&0170000)===0100000&&($b['mode']&0077)===0;
    }
}
