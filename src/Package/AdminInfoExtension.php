<?php

declare(strict_types=1);

namespace AdultCore\Package;

use AdultCore\Release\SourceStageVerifier;
use RuntimeException;

/** A narrow, versioned, read-only administrative hook. No uploaded code runs. */
final class AdminInfoExtension
{
    public const API='admin-info-v1';
    public const PATH='extension.json';
    // Match the shared bounded capture reader; never expand its security limit.
    public const MAX_BYTES=4096;

    public static function declared(array $manifest): bool
    {
        if(!array_key_exists('extension_api',$manifest))return false;
        if($manifest['type']!=='module'||$manifest['extension_api']!==self::API){
            throw new RuntimeException('Unsupported signed extension API.');
        }
        self::digest($manifest);
        return true;
    }

    private static function digest(array $manifest): string
    {
        foreach($manifest['files'] as $entry){
            if($entry['path']===self::PATH)return $entry['sha256'];
        }
        throw new RuntimeException('Signed extension descriptor is missing.');
    }

    public static function decode(string $raw): array
    {
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('Extension descriptor too large.');
        try{$data=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid extension descriptor JSON.');}
        if(!is_array($data)||count($data)!==3||($data['schema']??null)!==self::API
            ||!is_array($data['items']??null)||!array_is_list($data['items'])
            ||count($data['items'])<1||count($data['items'])>6){
            throw new RuntimeException('Invalid extension descriptor schema.');
        }
        $title=self::text($data['title']??null,120);
        $items=[];
        foreach($data['items'] as $item){
            if(!is_array($item)||count($item)!==2)throw new RuntimeException('Invalid extension information row.');
            $items[]=['label'=>self::text($item['label']??null,80),'value'=>self::text($item['value']??null,400)];
        }
        return ['title'=>$title,'items'=>$items];
    }

    private static function text(mixed $value,int $max): string
    {
        if(!is_string($value)||strlen($value)>$max||trim($value)===''
            ||preg_match('/[\x00-\x1f\x7f]|\p{Cf}/u',$value)!==0){
            throw new RuntimeException('Invalid extension information text.');
        }
        return $value;
    }

    public static function read(string $directory,array $manifest): array
    {
        if(!self::declared($manifest)||is_link($directory.'/payload'))throw new RuntimeException('Extension descriptor unavailable.');
        $file=SourceStageVerifier::inspectPrivateFile($directory.'/payload/'.self::PATH,self::MAX_BYTES,true);
        if(!hash_equals(self::digest($manifest),$file['sha256']))throw new RuntimeException('Extension descriptor changed.');
        return self::decode($file['bytes']);
    }
}
