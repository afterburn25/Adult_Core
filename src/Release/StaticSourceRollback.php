<?php
declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Narrow operator-only inverse for an authenticated static-asset transition.
 * Called by SourceTransitionJournal under the exclusive local source guard.
 * The signed prepared receipt remains until the baseline is reverified.
 * No PHP, JavaScript, database, config, installer or customer data mutation.
 */
final class StaticSourceRollback
{
    public static function reverseOne(
        string $root,string $previousStage,array $oldFiles,array $newFiles,array $observed
    ):string {
        $map=static function(array $files):array{
            $out=[];
            foreach($files as $file)if(SourceUpdatePreflight::runtimePath($file['path']))
                $out[$file['path']]=$file['sha256'];
            return $out;
        };
        $old=$map($oldFiles);$new=$map($newFiles);
        if(array_diff_key($old,$new)!==[])throw new RuntimeException('Static rollback refuses removed source paths.');
        foreach($new as $path=>$digest){
            if(isset($old[$path])&&hash_equals($old[$path],$digest))continue;
            if($path!=='VERSION'&&!preg_match('#^public/assets/[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:css|png|webp|jpe?g|ico)$#D',$path))
                throw new RuntimeException('Static rollback cannot reverse executable or nonstatic transitions.');
            if(!isset($old[$path])){
                // No new directory cleanup or arbitrary path ownership.
                $parent=dirname($path).'/';$exists=false;
                foreach($old as $name=>$_)if(str_starts_with($name,$parent)){$exists=true;break;}
                if(!$exists)throw new RuntimeException('Static rollback requires a baseline-owned asset directory.');
            }
        }
        $path=$observed['inverse_review_order'][0]??null;
        if(!is_string($path)||!isset($new[$path]))throw new RuntimeException('No applied static operation to reverse.');
        $destination=$root.'/'.$path;
        $parent=dirname($destination);
        if(realpath($root)!==$root||realpath($parent)!==$parent||!is_dir($parent))
            throw new RuntimeException('Unsafe static rollback destination.');
        clearstatcache(true,$destination);
        $metadata=@lstat($destination);
        if(!is_array($metadata)||($metadata['mode']&0170000)!==0100000
            ||$metadata['nlink']!==1||!in_array($metadata['mode']&07777,[0600,0644],true))
            throw new RuntimeException('Static rollback requires an unlinked ordinary source file.');
        SourceUpdatePreflight::verifyInstalledFile($destination,$new[$path]);
        if(!isset($old[$path])){
            if(!unlink($destination))throw new RuntimeException('Cannot remove exact signed static addition.');
            return $path;
        }
        $source=$previousStage.'/'.$path;
        if(!hash_equals($old[$path],SourceStageVerifier::inspectPrivateFile($source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
            throw new RuntimeException('Baseline static source differs from signed stage.');
        $storage=$root.'/storage';
        if(realpath($storage)!==$storage||(fileperms($storage)&0777)!==0700
            ||stat($storage)['dev']!==stat($parent)['dev'])
            throw new RuntimeException('Static rollback requires private same-filesystem temporary storage.');
        $temp=$storage.'/.static-rollback-'.bin2hex(random_bytes(16));
        $mask=umask(0077);
        try{$output=@fopen($temp,'x+b');}finally{umask($mask);}
        if(!is_resource($output))throw new RuntimeException('Cannot reserve rollback temporary file.');
        try{
            try{
                $input=@fopen($source,'rb');
                if(!is_resource($input))throw new RuntimeException('Cannot open signed baseline asset.');
                try{
                    $bytes=stream_copy_to_stream($input,$output,SourceArchive::MAX_ENTRY_BYTES+1);
                    if($bytes===false||$bytes>SourceArchive::MAX_ENTRY_BYTES||!fflush($output)
                        ||(function_exists('fsync')&&!fsync($output)))
                        throw new RuntimeException('Cannot persist rollback asset.');
                }finally{fclose($input);}
            }finally{fclose($output);}
            SourceUpdatePreflight::verifyInstalledFile($temp,$old[$path]);
            if(!hash_equals($old[$path],SourceStageVerifier::inspectPrivateFile($source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
                throw new RuntimeException('Signed baseline asset changed during copy.');
            SourceUpdatePreflight::verifyInstalledFile($destination,$new[$path]);
            clearstatcache(true,$destination);
            $current=@lstat($destination);
            foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field)
                if(!is_array($current)||$metadata[$field]!==$current[$field])
                    throw new RuntimeException('Destination changed during rollback.');
            if(realpath($parent)!==$parent||!chmod($temp,$metadata['mode']&0777)||!rename($temp,$destination))
                throw new RuntimeException('Cannot atomically restore signed baseline asset.');
            SourceUpdatePreflight::verifyInstalledFile($destination,$old[$path]);
            return $path;
        }finally{if(is_file($temp)||is_link($temp))unlink($temp);}
    }
}
