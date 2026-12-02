<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use RuntimeException;

/** Owner-only raw MP4 custody. Files have no HTTP delivery route. */
final class PrivateVideoIntakeStorage
{
    public const MAX_BYTES=268435456;

    public function __construct(private readonly string $root) {}

    /** @return array{key:string,sha256:string,bytes:int} */
    public function storeUploadedMp4(string $temporaryPath,bool $uploaded): array
    {
        if (!$uploaded || !is_uploaded_file($temporaryPath) || is_link($temporaryPath)
            || !is_file($temporaryPath)) {
            throw new RuntimeException('Invalid private creator video upload.');
        }
        clearstatcache(true,$temporaryPath);
        $size=filesize($temporaryPath);
        if (!is_int($size) || $size<12 || $size>self::MAX_BYTES
            || (new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath)!=='video/mp4') {
            throw new RuntimeException('Choose an MP4 video within the 256 MiB intake limit.');
        }
        $storage=$this->root.'/storage';
        $directory=$storage.'/pro-video-work';
        if (is_link($storage) || !is_dir($storage)) {
            throw new RuntimeException('Private Pro video storage unavailable.');
        }
        if (!file_exists($directory) && !is_link($directory)) {
            $mask=umask(0077);
            try { $created=@mkdir($directory,0700); } finally { umask($mask); }
            if (!$created) throw new RuntimeException('Private Pro video storage unavailable.');
        }
        clearstatcache(true,$directory);
        $mode=@fileperms($directory);
        if (is_link($directory) || !is_dir($directory) || !is_int($mode)
            || ($mode&0077)!==0 || !@chmod($directory,0700)) {
            throw new RuntimeException('Private Pro video storage unavailable.');
        }
        $source=@fopen($temporaryPath,'rb');
        if (!is_resource($source)) throw new RuntimeException('Private video upload could not be read.');
        $destination=null;$path=null;
        try {
            $before=fstat($source);
            if (!is_array($before) || ($before['mode']&0170000)!==0100000
                || $before['size']!==$size || !is_uploaded_file($temporaryPath)) {
                throw new RuntimeException('Private video upload changed before intake.');
            }
            for ($attempt=0;$attempt<3;$attempt++) {
                $key=bin2hex(random_bytes(20));
                $path=$directory.'/'.$key.'.mp4';
                $mask=umask(0077);
                try { $destination=@fopen($path,'x+b'); } finally { umask($mask); }
                if (is_resource($destination)) break;
            }
            if (!is_resource($destination) || !is_string($path)) {
                throw new RuntimeException('Private video key generation failed.');
            }
            $hash=hash_init('sha256');$copied=0;$prefix='';
            while (!feof($source)) {
                $chunk=fread($source,1048576);
                if (!is_string($chunk)) throw new RuntimeException('Private video upload read failed.');
                if ($chunk==='') {
                    if (feof($source)) break;
                    throw new RuntimeException('Private video upload read failed.');
                }
                if (strlen($prefix)<12) $prefix.=substr($chunk,0,12-strlen($prefix));
                $copied+=strlen($chunk);
                if ($copied>self::MAX_BYTES || fwrite($destination,$chunk)!==strlen($chunk)) {
                    throw new RuntimeException('Private video upload write failed.');
                }
                hash_update($hash,$chunk);
            }
            $after=fstat($source);$stored=fstat($destination);
            clearstatcache(true,$temporaryPath);$current=@lstat($temporaryPath);
            if ($copied!==$size || strlen($prefix)<12 || substr($prefix,4,4)!=='ftyp'
                || !is_array($after) || !is_array($stored) || !is_array($current)
                || $after['dev']!==$before['dev'] || $after['ino']!==$before['ino']
                || $after['size']!==$before['size'] || $after['mtime']!==$before['mtime']
                || $after['ctime']!==$before['ctime'] || $current['dev']!==$before['dev']
                || $current['ino']!==$before['ino'] || $current['size']!==$before['size']
                || $current['mtime']!==$before['mtime'] || $current['ctime']!==$before['ctime']
                || $stored['size']!==$copied || ($stored['mode']&0170000)!==0100000
                || ($stored['mode']&0077)!==0 || !is_uploaded_file($temporaryPath)
                || !fflush($destination) || (function_exists('fsync')&&!fsync($destination))) {
                throw new RuntimeException('Private video upload failed stable-file verification.');
            }
            return ['key'=>$key,'sha256'=>hash_final($hash),'bytes'=>$copied];
        } catch (\Throwable $error) {
            if (is_resource($destination)) fclose($destination);
            $destination=null;
            if (is_string($path) && is_file($path) && !is_link($path)) @unlink($path);
            throw $error;
        } finally {
            fclose($source);
            if (is_resource($destination)) fclose($destination);
        }
    }

    public function removeUncommitted(string $key): void
    {
        if (preg_match('/^[a-f0-9]{40}$/D',$key)!==1) return;
        $path=$this->root.'/storage/pro-video-work/'.$key.'.mp4';
        if (is_file($path) && !is_link($path)) @unlink($path);
    }

    public function matches(string $key,int $expectedBytes,string $expectedSha256): bool
    {
        if (preg_match('/^[a-f0-9]{40}$/D',$key)!==1 || $expectedBytes<12
            || $expectedBytes>self::MAX_BYTES
            || preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)!==1) return false;
        $directory=$this->root.'/storage/pro-video-work';
        $path=$directory.'/'.$key.'.mp4';
        clearstatcache(true,$directory);$dir=@lstat($directory);
        clearstatcache(true,$path);$named=@lstat($path);
        if (!is_array($dir) || ($dir['mode']&0170000)!==0040000 || ($dir['mode']&0077)!==0
            || !is_array($named) || ($named['mode']&0170000)!==0100000 || ($named['mode']&0077)!==0
            || $named['nlink']!==1 || $named['size']!==$expectedBytes) return false;
        $fp=@fopen($path,'rb');
        if (!is_resource($fp)) return false;
        try {
            $opened=fstat($fp);$hash=hash_init('sha256');$read=0;$prefix='';
            if (!is_array($opened) || $opened['dev']!==$named['dev'] || $opened['ino']!==$named['ino']
                || $opened['size']!==$named['size'] || $opened['nlink']!==1
                || ($opened['mode']&0077)!==0) return false;
            while (!feof($fp)) {
                $chunk=fread($fp,1048576);
                if (!is_string($chunk) || ($chunk===''&&!feof($fp))) return false;
                if ($chunk==='') break;
                if (strlen($prefix)<12) $prefix.=substr($chunk,0,12-strlen($prefix));
                $read+=strlen($chunk);hash_update($hash,$chunk);
            }
            $after=fstat($fp);clearstatcache(true,$path);$current=@lstat($path);
            if (!is_array($after) || !is_array($current) || $read!==$expectedBytes
                || strlen($prefix)<12 || substr($prefix,4,4)!=='ftyp') return false;
            foreach (['dev','ino','size','mtime','ctime','mode','nlink'] as $field) {
                if ($after[$field]!==$opened[$field] || $current[$field]!==$opened[$field]) return false;
            }
            return hash_equals($expectedSha256,hash_final($hash));
        } finally { fclose($fp); }
    }
}
