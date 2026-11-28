<?php
declare(strict_types=1);

namespace AdultCore\Pro\Storage;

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
