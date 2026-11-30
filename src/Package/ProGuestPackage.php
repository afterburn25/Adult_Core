<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/** Signed executable guest envelope, not executable authorization. */
final class ProGuestPackage
{
    public const API='pro-wasm-boolean-v1';
    public const PATH='guest.wasm';
    public const CAPABILITY='pro_guest_wasm';
    public const MAX_BYTES=32768;

    public static function declared(array $manifest):bool
    {
        $guest=false;
        foreach($manifest['files'] as $file){
            if($file['path']===self::PATH)$guest=true;
        }
        if(!array_key_exists('pro_guest_api',$manifest)){
            if($guest)throw new RuntimeException('Executable guest requires a signed API declaration.');
            return false;
        }
        if(!$guest||$manifest['pro_guest_api']!==self::API
            ||$manifest['type']!=='module'||$manifest['editions']!==['pro']
            ||!in_array(self::CAPABILITY,$manifest['required_capabilities'],true)
            ||array_key_exists('extension_api',$manifest)){
            throw new RuntimeException('Guest requires a dedicated Pro-only signed module and worker capability.');
        }
        return true;
    }

    /** Read exact private signed guest bytes without changing the shared 4 KiB capture limit. */
    public static function read(string $directory,array $manifest):string
    {
        if(!self::declared($manifest)||is_link($directory.'/payload')){
            throw new RuntimeException('Guest payload unavailable.');
        }
        $path=$directory.'/payload/'.self::PATH;
        $safe=static fn($s):bool=>is_array($s)&&($s['mode']&0170000)===0100000
            &&($s['mode']&0077)===0&&$s['nlink']===1&&$s['size']>=8&&$s['size']<=self::MAX_BYTES;
        clearstatcache(true,$path);
        $before=@lstat($path);
        if(!$safe($before))throw new RuntimeException('Unsafe guest file.');
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Cannot open guest file.');
        try {
            $opened=fstat($fp);
            if(!$safe($opened))throw new RuntimeException('Unsafe opened guest.');
            $bytes=stream_get_contents($fp,self::MAX_BYTES+1);
            $after=fstat($fp);
            clearstatcache(true,$path);$named=@lstat($path);
            foreach([$opened,$after,$named] as $stat){
                if(!$safe($stat))throw new RuntimeException('Guest file changed.');
                foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
                    if($stat[$field]!==$before[$field])throw new RuntimeException('Guest identity changed.');
                }
            }
            if(!is_string($bytes)||strlen($bytes)!==$before['size'])throw new RuntimeException('Guest read incomplete.');
            self::validateBytes($bytes);
            foreach($manifest['files'] as $file){
                if($file['path']===self::PATH&&hash_equals($file['sha256'],hash('sha256',$bytes)))return $bytes;
            }
            throw new RuntimeException('Signed guest hash mismatch.');
        } finally {fclose($fp);}
    }

    public static function validateBytes(string $bytes):void
    {
        if(strlen($bytes)<8||strlen($bytes)>self::MAX_BYTES
            ||substr($bytes,0,8)!=="\0asm\x01\0\0\0"){
            throw new RuntimeException('Invalid bounded WebAssembly binary envelope.');
        }
    }
}
