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

    public static function validateBytes(string $bytes):void
    {
        if(strlen($bytes)<8||strlen($bytes)>self::MAX_BYTES
            ||substr($bytes,0,8)!=="\0asm\x01\0\0\0"){
            throw new RuntimeException('Invalid bounded WebAssembly binary envelope.');
        }
    }
}
