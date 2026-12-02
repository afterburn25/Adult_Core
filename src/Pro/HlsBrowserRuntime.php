<?php
declare(strict_types=1);

namespace AdultCore\Pro;

/** Optional operator-provisioned exact browser runtime, outside public/. */
final class HlsBrowserRuntime
{
    public const SHA256='482cccb3a224554f64d8c2cf0d335dba4a3819bdb726afbfddfe15de4c277d82';
    public const SIZE=388933;
    public static function integrity():string {return 'sha256-'.base64_encode(hex2bin(self::SHA256));}

    public static function read(string $root):?string
    {
        $dir=$root.'/storage/hls-runtime';
        $path=$dir.'/hls.light.min.js';
        if(realpath($dir)!==$dir)return null;
        clearstatcache(true,$dir);
        $directory=@lstat($dir);
        if(!is_array($directory)||($directory['mode']&0170777)!==0040700)return null;
        clearstatcache(true,$path);
        $before=@lstat($path);
        if(!is_array($before)||($before['mode']&0170777)!==0100600
            ||$before['nlink']!==1||$before['size']!==self::SIZE)return null;
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))return null;
        try{
            $same=static function($a,$b):bool{
                if(!is_array($a)||!is_array($b))return false;
                foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $key)
                    if($a[$key]!==$b[$key])return false;
                return true;
            };
            if(!$same($before,fstat($fp)))return null;
            $bytes=stream_get_contents($fp,self::SIZE+1);
            clearstatcache(true,$path);
            if(!$same($before,fstat($fp))||!$same($before,@lstat($path))
                ||!is_string($bytes)||strlen($bytes)!==self::SIZE
                ||!hash_equals(self::SHA256,hash('sha256',$bytes)))return null;
            return $bytes;
        }finally{fclose($fp);}
    }
}
