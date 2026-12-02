<?php
declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Narrow operator-only forward and inverse for an authenticated static-asset transition.
 * Called by SourceTransitionJournal under the exclusive local source guard.
 * The signed prepared receipt remains until the baseline is reverified for
 * cancellation or a complete static candidate is independently finalized.
 * No PHP, JavaScript, database, config, installer or customer data mutation.
 */
final class StaticSourceRollback
{
    private static function validatedMaps(array $oldFiles,array $newFiles):array {
        $map=static function(array $files):array{
            $out=[];
            foreach($files as $file)if(SourceUpdatePreflight::runtimePath($file['path']))
                $out[$file['path']]=$file['sha256'];
            return $out;
        };
        $old=$map($oldFiles);$new=$map($newFiles);
        if(array_diff_key($old,$new)!==[])throw new RuntimeException('Static transition refuses removed source paths.');
        foreach($new as $path=>$digest){
            if(isset($old[$path])&&hash_equals($old[$path],$digest))continue;
            if($path!=='VERSION'&&!preg_match('#^public/assets/[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:css|png|webp|jpe?g|ico)$#D',$path))
                throw new RuntimeException('Static transition cannot change executable or nonstatic transitions.');
            if(!isset($old[$path])){
                // No new directory cleanup or arbitrary path ownership.
                $parent=dirname($path).'/';$exists=false;
                foreach($old as $name=>$_)if(str_starts_with($name,$parent)){$exists=true;break;}
                if(!$exists)throw new RuntimeException('Static transition requires a baseline-owned asset directory.');
            }
        }
        return [$old,$new];
    }

    /** Apply exactly the next signed operation; never reopen the site. */
    public static function forwardOne(
        string $root,string $candidateStage,array $oldFiles,array $newFiles,array $observed
    ):string {
        [$old,$new]=self::validatedMaps($oldFiles,$newFiles);
        $ordered=[];
        foreach($new as $path=>$digest)
            if(!isset($old[$path])||!hash_equals($old[$path],$digest))$ordered[]=$path;
        sort($ordered,SORT_STRING);
        $ordered=array_values(array_filter($ordered,static fn(string $path):bool=>$path!=='VERSION'));
        $ordered[]='VERSION';
        $count=$observed['applied_operations_observed']??null;
        if(!is_int($count)||$count<0||!isset($ordered[$count])
            ||array_reverse(array_slice($ordered,0,$count))!==$observed['inverse_review_order'])
            throw new RuntimeException('No next exact signed static operation.');
        $path=$ordered[$count];
        $destination=$root.'/'.$path;
        $parent=dirname($destination);
        if(realpath($root)!==$root||realpath($parent)!==$parent||!is_dir($parent))
            throw new RuntimeException('Unsafe static forward destination.');
        $source=$candidateStage.'/'.$path;
        if(!hash_equals($new[$path],SourceStageVerifier::inspectPrivateFile($source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
            throw new RuntimeException('Candidate asset differs from signed stage.');
        $metadata=null;
        clearstatcache(true,$destination);
        if(isset($old[$path])){
            $metadata=@lstat($destination);
            if(!is_array($metadata)||($metadata['mode']&0170000)!==0100000
                ||$metadata['nlink']!==1||!in_array($metadata['mode']&07777,[0600,0644],true))
                throw new RuntimeException('Static replacement requires an unlinked ordinary source file.');
            SourceUpdatePreflight::verifyInstalledFile($destination,$old[$path]);
        }elseif(file_exists($destination)||is_link($destination)){
            throw new RuntimeException('Static addition destination is occupied.');
        }
        $storage=$root.'/storage';
        if(realpath($storage)!==$storage||(fileperms($storage)&0777)!==0700
            ||stat($storage)['dev']!==stat($parent)['dev'])
            throw new RuntimeException('Static update requires private same-filesystem temporary storage.');
        SourceFilesystemDurability::syncDirectories([$storage,$parent]);
        $temp=$storage.'/.static-forward-'.bin2hex(random_bytes(16));
        $mask=umask(0077);
        try{$output=@fopen($temp,'x+b');}finally{umask($mask);}
        if(!is_resource($output))throw new RuntimeException('Cannot reserve forward temporary file.');
        try{
            try{
                $input=@fopen($source,'rb');
                if(!is_resource($input))throw new RuntimeException('Cannot open signed candidate asset.');
                try{
                    $bytes=stream_copy_to_stream($input,$output,SourceArchive::MAX_ENTRY_BYTES+1);
                    if($bytes===false||$bytes>SourceArchive::MAX_ENTRY_BYTES||!fflush($output)
                        ||(function_exists('fsync')&&!fsync($output)))
                        throw new RuntimeException('Cannot persist candidate asset.');
                }finally{fclose($input);}
            }finally{fclose($output);}
            SourceUpdatePreflight::verifyInstalledFile($temp,$new[$path]);
            if(!hash_equals($new[$path],SourceStageVerifier::inspectPrivateFile($source,SourceArchive::MAX_ENTRY_BYTES)['sha256'])
                ||realpath($parent)!==$parent)
                throw new RuntimeException('Candidate source or destination changed during copy.');
            if($metadata!==null){
                SourceUpdatePreflight::verifyInstalledFile($destination,$old[$path]);
                clearstatcache(true,$destination);
                $current=@lstat($destination);
                foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field)
                    if(!is_array($current)||$metadata[$field]!==$current[$field])
                        throw new RuntimeException('Destination changed during static replacement.');
                if(!chmod($temp,$metadata['mode']&0777))
                    throw new RuntimeException('Cannot preserve static asset mode.');
                SourceFilesystemDurability::syncFile($temp);
                if(!rename($temp,$destination))
                    throw new RuntimeException('Cannot atomically replace static asset.');
                SourceFilesystemDurability::syncDirectories([$parent,$storage]);
            }else{
                if(!chmod($temp,0644))
                    throw new RuntimeException('Cannot set static addition mode.');
                SourceFilesystemDurability::syncFile($temp);
                if(!link($temp,$destination))
                    throw new RuntimeException('Cannot publish exclusive static addition; retain maintenance.');
                SourceFilesystemDurability::syncDirectory($parent);
                if(!unlink($temp))
                    throw new RuntimeException('Cannot publish exclusive static addition; retain maintenance.');
                SourceFilesystemDurability::syncDirectory($storage);
            }
            SourceUpdatePreflight::verifyInstalledFile($destination,$new[$path]);
            return $path;
        }finally{if(is_file($temp)||is_link($temp))unlink($temp);}
    }

    public static function reverseOne(
        string $root,string $previousStage,array $oldFiles,array $newFiles,array $observed
    ):string {
        [$old,$new]=self::validatedMaps($oldFiles,$newFiles);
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
            SourceFilesystemDurability::syncDirectory($parent);
            if(!unlink($destination))throw new RuntimeException('Cannot remove exact signed static addition.');
            SourceFilesystemDurability::syncDirectory($parent);
            return $path;
        }
        $source=$previousStage.'/'.$path;
        if(!hash_equals($old[$path],SourceStageVerifier::inspectPrivateFile($source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
            throw new RuntimeException('Baseline static source differs from signed stage.');
        $storage=$root.'/storage';
        if(realpath($storage)!==$storage||(fileperms($storage)&0777)!==0700
            ||stat($storage)['dev']!==stat($parent)['dev'])
            throw new RuntimeException('Static rollback requires private same-filesystem temporary storage.');
        SourceFilesystemDurability::syncDirectories([$storage,$parent]);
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
            if(realpath($parent)!==$parent||!chmod($temp,$metadata['mode']&0777))
                throw new RuntimeException('Cannot preserve baseline static asset mode.');
            SourceFilesystemDurability::syncFile($temp);
            if(!rename($temp,$destination))
                throw new RuntimeException('Cannot atomically restore signed baseline asset.');
            SourceFilesystemDurability::syncDirectories([$parent,$storage]);
            SourceUpdatePreflight::verifyInstalledFile($destination,$old[$path]);
            return $path;
        }finally{if(is_file($temp)||is_link($temp))unlink($temp);}
    }
}
