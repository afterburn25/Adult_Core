<?php
declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Exact-byte source mutation primitive for private disposable rehearsal roots.
 * No installation admission, live deployment or rollback authorization.
 * Caller must exclusively own the destination tree; independent writers are
 * not serialized by pathname checks. Never invoke against an installed site.
 */
final class RehearsalSourceMutation
{
    private static function destination(string $root,string $relative,bool $create):string
    {
        if(realpath($root)!==$root||$root==='/'||is_link($root)
            ||(fileperms($root)&0777)!==0700
            ||file_exists($root.'/storage')||is_link($root.'/storage')
            ||file_exists($root.'/install')||is_link($root.'/install')
            ||file_exists($root.'/config/app-key.php')||is_link($root.'/config/app-key.php')
            ||!SourceUpdatePreflight::runtimePath($relative)
            ||!preg_match('#^(?:VERSION|(?:src|public|config/editions)/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*)$#D',$relative))
            throw new RuntimeException('Private rehearsal destination required.');
        $parts=explode('/',$relative);
        foreach($parts as $part){
            if($part==='.'||$part==='..'||str_starts_with($part,'.')&&$part!=='.htaccess')
                throw new RuntimeException('Unsafe rehearsal path.');
        }
        $name=array_pop($parts);
        $parent=$root;
        foreach($parts as $part){
            $parent.='/'.$part;
            if($create&&!file_exists($parent)&&!is_link($parent)){
                if(!mkdir($parent,0700))throw new RuntimeException('Cannot create rehearsal directory.');
            }
            clearstatcache(true,$parent);
            if(realpath($parent)!==$parent||!is_dir($parent)||is_link($parent)
                ||(fileperms($parent)&0777)!==0700)
                throw new RuntimeException('Unsafe rehearsal directory.');
        }
        return $parent.'/'.$name;
    }

    private static function exact(string $path,string $digest):void
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$digest)
            ||!hash_equals($digest,SourceStageVerifier::inspectPrivateFile($path,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
            throw new RuntimeException('Rehearsal predecessor or source digest differs.');
    }

    public static function write(string $source,string $root,string $relative,string $after,?string $before):void
    {
        self::exact($source,$after);
        $dest=self::destination($root,$relative,$before===null);
        if($before!==null)self::exact($dest,$before);
        elseif(file_exists($dest)||is_link($dest))throw new RuntimeException('Rehearsal addition conflicts with existing file.');
        $temp=dirname($dest).'/.ac-mutation-'.bin2hex(random_bytes(16));
        $mask=umask(0077);
        try{$output=@fopen($temp,'x+b');}finally{umask($mask);}
        if(!is_resource($output))throw new RuntimeException('Cannot create exclusive rehearsal file.');
        try{
            try{
                $input=@fopen($source,'rb');
                if(!is_resource($input))throw new RuntimeException('Cannot open rehearsal source.');
                try{
                    $copied=stream_copy_to_stream($input,$output,SourceArchive::MAX_ENTRY_BYTES+1);
                    if($copied===false||$copied>SourceArchive::MAX_ENTRY_BYTES
                        ||!fflush($output)||(function_exists('fsync')&&!fsync($output)))
                        throw new RuntimeException('Cannot persist bounded rehearsal file.');
                }finally{fclose($input);}
            }finally{fclose($output);}
            self::exact($temp,$after);
            self::exact($source,$after);
            if(self::destination($root,$relative,false)!==$dest)
                throw new RuntimeException('Rehearsal directory changed.');
            if($before===null){
                // Exclusive publication never overwrites a preexisting name.
                if(!link($temp,$dest)||!unlink($temp))
                    throw new RuntimeException('Cannot exclusively publish rehearsal addition.');
            }else{
                self::exact($dest,$before);
                if(!rename($temp,$dest))throw new RuntimeException('Cannot atomically replace rehearsal file.');
            }
            self::exact($dest,$after);
        }finally{
            if(is_file($temp)||is_link($temp))unlink($temp);
        }
    }

    public static function remove(string $root,string $relative,string $before):void
    {
        $dest=self::destination($root,$relative,false);
        self::exact($dest,$before);
        if(!unlink($dest))throw new RuntimeException('Cannot remove exact rehearsal addition.');
        clearstatcache(true,$dest);
        if(file_exists($dest)||is_link($dest))throw new RuntimeException('Rehearsal addition remains present.');
    }
}
