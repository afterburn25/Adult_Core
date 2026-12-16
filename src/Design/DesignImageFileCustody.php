<?php
declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\Backup\SiteBackup;
use RuntimeException;

/**
 * Internal, read-only evidence of the exact private file held by a Design Image
 * row. Never a permission grant or a reusable authorization to move/unlink.
 */
final class DesignImageFileCustody
{
    public function __construct(private readonly string $root) {}

    /** @return array{relative_path:string,bytes:int,sha256:string} */
    public function inspect(array $asset): array
    {
        $name=$asset['filename']??null;
        $mime=$asset['mime']??null;
        $size=filter_var($asset['byte_size']??null,FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>32,'max_range'=>DesignImages::MAX_BYTES]]);
        $extensions=['image/png'=>'png','image/webp'=>'webp','image/jpeg'=>'jpg'];
        if (!is_string($name)||!is_string($mime)||!isset($extensions[$mime])
            ||preg_match('/^[a-f0-9]{40}\\.'. $extensions[$mime].'$/D',$name)!==1||!is_int($size)) {
            throw new RuntimeException('Invalid stored Design Image metadata.');
        }
        $relative='storage/design-assets/'.$name;
        if (!SiteBackup::safePath($relative)) throw new RuntimeException('Design Image is outside backup custody.');
        $root=realpath($this->root);
        if ($root===false||!is_dir($root)) throw new RuntimeException('Private image root unavailable.');
        $storage=$root.'/storage';$dir=$storage.'/design-assets';$path=$dir.'/'.$name;
        $storageBefore=self::privateDirectory($storage);
        $dirBefore=self::privateDirectory($dir);
        clearstatcache(true,$path);
        $before=@lstat($path);
        if (!self::privateFile($before,$size)) throw new RuntimeException('Design Image file custody unavailable.');
        $fp=@fopen($path,'rb');
        if (!is_resource($fp)) throw new RuntimeException('Cannot inspect private Design Image.');
        try {
            $opened=fstat($fp);
            if (!self::privateFile($opened,$size)||!self::same($before,$opened)) {
                throw new RuntimeException('Design Image changed before inspection.');
            }
            $hash=hash_init('sha256');
            // Read one byte beyond the known length so a growing file is refused.
            $read=hash_update_stream($hash,$fp,$size+1);
            $after=fstat($fp);
            clearstatcache(true,$path);
            $current=@lstat($path);
            if ($read!==$size||!self::privateFile($after,$size)||!self::privateFile($current,$size)
                ||!self::same($before,$after)||!self::same($before,$current)
                ||!self::sameDirectory($storageBefore,self::privateDirectory($storage))
                ||!self::sameDirectory($dirBefore,self::privateDirectory($dir))) {
                throw new RuntimeException('Design Image changed during inspection.');
            }
            return ['relative_path'=>$relative,'bytes'=>$size,'sha256'=>hash_final($hash)];
        } finally {fclose($fp);}
    }

    private static function privateDirectory(string $path): array
    {
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if (!is_array($stat)||($stat['mode']&0170000)!==0040000||($stat['mode']&0077)!==0) {
            throw new RuntimeException('Unsafe private Design Image directory.');
        }
        return $stat;
    }

    private static function privateFile(array|false $stat,int $size): bool
    {
        return is_array($stat)&&($stat['mode']&0170000)===0100000&&($stat['mode']&0077)===0
            &&$stat['nlink']===1&&$stat['size']===$size;
    }

    private static function same(array $a,array $b): bool
    {
        foreach (['dev','ino','size','mode','nlink','mtime','ctime'] as $key) {
            if ($a[$key]!==$b[$key]) return false;
        }
        return true;
    }

    private static function sameDirectory(array $a,array $b): bool
    {
        return $a['dev']===$b['dev']&&$a['ino']===$b['ino']&&$a['mode']===$b['mode'];
    }
}
