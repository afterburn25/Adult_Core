<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use RuntimeException;

/** Serializes profile publication with video-binding registration. */
final class ProMediaProfileLock
{
    /** @return resource */
    public static function shared(string $root)
    {
        return self::acquire($root,LOCK_SH);
    }

    /** @return resource */
    public static function exclusive(string $root)
    {
        return self::acquire($root,LOCK_EX);
    }

    /** @param resource $lock */
    public static function assertOwned(string $root,$lock):void
    {
        if(!is_resource($lock))throw new RuntimeException('Storage profile mutex unavailable.');
        $opened=fstat($lock);
        if(!is_array($opened)||$opened['size']!==0
            ||!self::same($root.'/storage/.pro-media-profile.lock',$opened))
            throw new RuntimeException('Storage profile mutex changed during operation.');
    }

    /** @return resource */
    private static function acquire(string $root,int $kind)
    {
        $storage=$root.'/storage';
        clearstatcache(true,$storage);$directory=@lstat($storage);
        if(!is_array($directory)||($directory['mode']&0170000)!==0040000
            ||($directory['mode']&0022)!==0)
            throw new RuntimeException('Unsafe storage profile mutex directory.');
        $path=$storage.'/.pro-media-profile.lock';
        if(is_link($path)||(file_exists($path)&&!is_file($path)))
            throw new RuntimeException('Unsafe storage profile mutex.');
        $mask=umask(0077);
        try{$lock=@fopen($path,'c+b');}finally{umask($mask);}
        if(!is_resource($lock))throw new RuntimeException('Cannot open storage profile mutex.');
        try{
            $opened=fstat($lock);
            if(!is_array($opened)||$opened['size']!==0||!self::same($path,$opened)
                ||!flock($lock,$kind|LOCK_NB))
                throw new RuntimeException('Storage profile mutex unavailable.');
            self::assertOwned($root,$lock);
            return $lock;
        }catch(\Throwable $e){fclose($lock);throw $e;}
    }

    private static function same(string $path,array $opened):bool
    {
        clearstatcache(true,$path);$named=@lstat($path);
        return is_array($named)&&($named['mode']&0170000)===0100000
            &&($named['mode']&0077)===0&&$named['nlink']===1
            &&($opened['mode']&0170000)===0100000&&($opened['mode']&0077)===0
            &&$opened['nlink']===1&&$named['ino']===$opened['ino']
            &&$named['dev']===$opened['dev'];
    }
}
