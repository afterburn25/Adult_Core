<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * One-operation executable source file lifecycle under an authenticated journal.
 *
 * Runtime directory topology must be identical between signed releases. Each
 * file addition, replacement or removal is therefore observable after process
 * interruption as an exact baseline or candidate state without inventing
 * directory ownership/mode metadata.
 */
final class ExecutableSourceRollback
{
    /** @return list<string> */
    public static function replacementPlan(array $oldFiles, array $newFiles): array
    {
        $plan=self::filePlan($oldFiles,$newFiles);
        foreach($plan as $operation)if($operation['operation']!=='replace')
            throw new RuntimeException('Executable replacement plan contains a file lifecycle change.');
        return array_column($plan,'path');
    }

    /** @return list<array{path:string,operation:string,before_sha256:?string,after_sha256:?string}> */
    public static function filePlan(array $oldFiles,array $newFiles):array
    {
        $map = static function (array $files): array {
            $out = [];
            foreach ($files as $file) {
                if (SourceUpdatePreflight::runtimePath($file['path'])) {
                    $out[$file['path']] = $file['sha256'];
                }
            }
            return $out;
        };
        $old = $map($oldFiles);
        $new = $map($newFiles);
        $directories=static function(array $files):array{
            $out=[];
            foreach(array_keys($files) as $path){
                $parts=explode('/',$path);array_pop($parts);$prefix=[];
                foreach($parts as $part){$prefix[]=$part;$out[implode('/',$prefix)]=true;}
            }
            $names=array_keys($out);sort($names,SORT_STRING);return $names;
        };
        if($directories($old)!==$directories($new)){
            throw new RuntimeException('Executable transition cannot change runtime directory topology.');
        }
        $first=[];$removed=[];
        foreach ($new as $path => $digest) {
            if(!isset($old[$path])||!hash_equals($old[$path],$digest))$first[]=$path;
        }
        foreach($old as $path=>$_)if(!isset($new[$path]))$removed[]=$path;
        sort($first,SORT_STRING);sort($removed,SORT_STRING);
        $first=array_values(array_filter(
            $first,static fn(string $path):bool=>$path!=='VERSION'
        ));
        if (!isset($old['VERSION']) || !isset($new['VERSION'])
            || hash_equals($old['VERSION'], $new['VERSION'])) {
            throw new RuntimeException('Executable transition requires a changed VERSION commit marker.');
        }
        $ordered=array_merge($first,$removed,['VERSION']);
        $plan=[];
        foreach($ordered as $path){
            $before=$old[$path]??null;$after=$new[$path]??null;
            $plan[]=[
                'path'=>$path,
                'operation'=>$before===null?'add':($after===null?'remove':'replace'),
                'before_sha256'=>$before,
                'after_sha256'=>$after,
            ];
        }
        return $plan;
    }

    /** Apply exactly the next signed file operation; never reopen the site. */
    public static function forwardOne(
        string $root, string $candidateStage, array $oldFiles, array $newFiles, array $observed
    ): string {
        $plan=self::filePlan($oldFiles,$newFiles);
        $count = $observed['applied_operations_observed'] ?? null;
        $ordered=array_column($plan,'path');
        if (!is_int($count) || $count < 0 || !isset($plan[$count])
            || array_reverse(array_slice($ordered,0,$count))!==($observed['inverse_review_order']??null)) {
            throw new RuntimeException('No next exact signed executable file operation.');
        }
        $operation=$plan[$count];$path=$operation['path'];
        if($operation['operation']==='replace'){
            self::replace($root,$candidateStage,$path,$operation['before_sha256'],$operation['after_sha256'],'forward');
        }elseif($operation['operation']==='add'){
            self::publish($root,$candidateStage,$path,$operation['after_sha256'],'forward-add');
        }elseif($operation['operation']==='remove'){
            self::remove($root,$path,$operation['before_sha256']);
        }else throw new RuntimeException('Unsupported signed executable file operation.');
        return $path;
    }

    /** Reverse exactly the newest observed signed file operation. */
    public static function reverseOne(
        string $root, string $previousStage, array $oldFiles, array $newFiles, array $observed
    ): string {
        $plan=self::filePlan($oldFiles,$newFiles);
        $path = $observed['inverse_review_order'][0] ?? null;
        $operations=array_column($plan,null,'path');
        $operation=is_string($path)?($operations[$path]??null):null;
        if(!is_array($operation)){
            throw new RuntimeException('No applied executable file operation to reverse.');
        }
        if($operation['operation']==='replace'){
            self::replace($root,$previousStage,$path,$operation['after_sha256'],$operation['before_sha256'],'rollback');
        }elseif($operation['operation']==='add'){
            self::remove($root,$path,$operation['after_sha256']);
        }elseif($operation['operation']==='remove'){
            self::publish($root,$previousStage,$path,$operation['before_sha256'],'rollback-remove');
        }else throw new RuntimeException('Unsupported signed executable inverse operation.');
        return $path;
    }

    private static function publish(
        string $root,string $stage,string $path,string $expected,string $direction
    ):void {
        $destination=$root.'/'.$path;$parent=dirname($destination);
        clearstatcache(true,$destination);
        $parentBefore=@lstat($parent);
        if(realpath($root)!==$root||realpath($parent)!==$parent||!is_array($parentBefore)
            ||($parentBefore['mode']&0170000)!==0040000||($parentBefore['mode']&0022)!==0
            ||file_exists($destination)||is_link($destination))
            throw new RuntimeException('Unsafe or occupied executable addition destination.');
        $source=$stage.'/'.$path;
        if(!hash_equals($expected,SourceStageVerifier::inspectPrivateFile(
            $source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
            throw new RuntimeException('Signed executable addition differs from its verified stage.');
        $temp=self::copyToTemporary($root,$parent,$source,$expected,$direction);
        try{
            if(!chmod($temp,0644))throw new RuntimeException('Cannot set executable addition mode.');
            clearstatcache(true,$temp);$prepared=@lstat($temp);
            clearstatcache(true,$destination);$parentNow=@lstat($parent);
            foreach(['dev','ino','mode','uid','gid'] as $field)
                if(!is_array($parentNow)||$parentBefore[$field]!==$parentNow[$field])
                    throw new RuntimeException('Executable addition parent changed before publication.');
            if(!is_array($prepared)||($prepared['mode']&0170000)!==0100000
                ||$prepared['nlink']!==1||($prepared['mode']&07777)!==0644
                ||$prepared['uid']!==$parentBefore['uid']||$prepared['gid']!==$parentBefore['gid']
                ||file_exists($destination)||is_link($destination))
                throw new RuntimeException('Executable addition cannot preserve source ownership and mode.');
            // Same-filesystem rename is one observable absent-or-candidate
            // transition. Operator-owned source custody is still required;
            // this does not claim independent filesystem-writer quiescence.
            if(!rename($temp,$destination))throw new RuntimeException('Cannot atomically publish executable addition.');
            SourceUpdatePreflight::verifyInstalledFile($destination,$expected);
            clearstatcache(true,$destination);$published=@lstat($destination);
            if(!is_array($published)||$published['nlink']!==1
                ||$published['uid']!==$parentBefore['uid']||$published['gid']!==$parentBefore['gid']
                ||($published['mode']&07777)!==0644)
                throw new RuntimeException('Published executable addition metadata changed unexpectedly.');
        }finally{if(is_file($temp)||is_link($temp))unlink($temp);}
    }

    private static function remove(string $root,string $path,string $expected):void
    {
        $destination=$root.'/'.$path;$parent=dirname($destination);
        if(realpath($root)!==$root||realpath($parent)!==$parent)
            throw new RuntimeException('Unsafe executable removal destination.');
        clearstatcache(true,$destination);$before=@lstat($destination);
        if(!is_array($before)||($before['mode']&0170000)!==0100000
            ||$before['nlink']!==1||($before['mode']&07777)!==0644)
            throw new RuntimeException('Executable removal requires an ordinary mode-0644 source file.');
        SourceUpdatePreflight::verifyInstalledFile($destination,$expected);
        clearstatcache(true,$destination);$current=@lstat($destination);
        foreach(['dev','ino','mode','nlink','uid','gid','size','mtime','ctime'] as $field)
            if(!is_array($current)||$before[$field]!==$current[$field])
                throw new RuntimeException('Executable removal target changed before unlink.');
        if(!unlink($destination))throw new RuntimeException('Cannot remove exact signed executable source.');
        clearstatcache(true,$destination);
        if(file_exists($destination)||is_link($destination))
            throw new RuntimeException('Removed executable source remains present.');
    }

    private static function copyToTemporary(
        string $root,string $parent,string $source,string $expected,string $direction
    ):string {
        $storage=$root.'/storage';$storageStat=@stat($storage);$parentStat=@stat($parent);
        if(realpath($storage)!==$storage||!is_array($storageStat)||!is_array($parentStat)
            ||(fileperms($storage)&0777)!==0700||$storageStat['dev']!==$parentStat['dev'])
            throw new RuntimeException('Executable file lifecycle requires private same-filesystem temporary storage.');
        $temp=$storage.'/.source-'.$direction.'-'.bin2hex(random_bytes(16));
        $mask=umask(0077);
        try{$output=@fopen($temp,'x+b');}finally{umask($mask);}
        if(!is_resource($output))throw new RuntimeException('Cannot reserve executable lifecycle file.');
        try{
            try{
                $input=@fopen($source,'rb');
                if(!is_resource($input))throw new RuntimeException('Cannot open signed executable stage file.');
                try{
                    $bytes=stream_copy_to_stream($input,$output,SourceArchive::MAX_ENTRY_BYTES+1);
                    if($bytes===false||$bytes>SourceArchive::MAX_ENTRY_BYTES||!fflush($output)
                        ||(function_exists('fsync')&&!fsync($output)))
                        throw new RuntimeException('Cannot persist executable lifecycle file.');
                }finally{fclose($input);}
            }finally{fclose($output);}
            SourceUpdatePreflight::verifyInstalledFile($temp,$expected);
            if(!hash_equals($expected,SourceStageVerifier::inspectPrivateFile(
                $source,SourceArchive::MAX_ENTRY_BYTES)['sha256']))
                throw new RuntimeException('Signed executable stage changed during copy.');
            return $temp;
        }catch(\Throwable $error){
            if(is_file($temp)||is_link($temp))unlink($temp);
            throw $error;
        }
    }

    private static function replace(
        string $root, string $stage, string $path,
        string $expectedCurrent, string $expectedNext, string $direction
    ): void {
        $destination = $root.'/'.$path;
        $parent = dirname($destination);
        if (realpath($root) !== $root || realpath($parent) !== $parent || !is_dir($parent)) {
            throw new RuntimeException('Unsafe executable '.$direction.' destination.');
        }
        $source = $stage.'/'.$path;
        if (!hash_equals(
            $expectedNext,
            SourceStageVerifier::inspectPrivateFile($source, SourceArchive::MAX_ENTRY_BYTES)['sha256']
        )) {
            throw new RuntimeException('Signed executable source differs from its verified stage.');
        }

        clearstatcache(true, $destination);
        $metadata = @lstat($destination);
        if (!is_array($metadata) || ($metadata['mode'] & 0170000) !== 0100000
            || $metadata['nlink'] !== 1 || !in_array($metadata['mode'] & 07777, [0600, 0644], true)) {
            throw new RuntimeException('Executable replacement requires an unlinked ordinary source file.');
        }
        SourceUpdatePreflight::verifyInstalledFile($destination, $expectedCurrent);

        $storage = $root.'/storage';
        $storageStat = @stat($storage);
        $parentStat = @stat($parent);
        if (realpath($storage) !== $storage || !is_array($storageStat) || !is_array($parentStat)
            || (fileperms($storage) & 0777) !== 0700 || $storageStat['dev'] !== $parentStat['dev']) {
            throw new RuntimeException('Executable update requires private same-filesystem temporary storage.');
        }
        $temp = $storage.'/.source-'.$direction.'-'.bin2hex(random_bytes(16));
        $mask = umask(0077);
        try { $output = @fopen($temp, 'x+b'); } finally { umask($mask); }
        if (!is_resource($output)) throw new RuntimeException('Cannot reserve executable transition file.');
        try {
            try {
                $input = @fopen($source, 'rb');
                if (!is_resource($input)) throw new RuntimeException('Cannot open signed executable stage file.');
                try {
                    $bytes = stream_copy_to_stream($input, $output, SourceArchive::MAX_ENTRY_BYTES + 1);
                    if ($bytes === false || $bytes > SourceArchive::MAX_ENTRY_BYTES || !fflush($output)
                        || (function_exists('fsync') && !fsync($output))) {
                        throw new RuntimeException('Cannot persist executable transition file.');
                    }
                } finally { fclose($input); }
            } finally { fclose($output); }

            SourceUpdatePreflight::verifyInstalledFile($temp, $expectedNext);
            if (!hash_equals(
                $expectedNext,
                SourceStageVerifier::inspectPrivateFile($source, SourceArchive::MAX_ENTRY_BYTES)['sha256']
            ) || realpath($parent) !== $parent) {
                throw new RuntimeException('Executable stage or destination changed during copy.');
            }
            SourceUpdatePreflight::verifyInstalledFile($destination, $expectedCurrent);
            clearstatcache(true, $destination);
            $current = @lstat($destination);
            foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $field) {
                if (!is_array($current) || $metadata[$field] !== $current[$field]) {
                    throw new RuntimeException('Executable destination changed before atomic replacement.');
                }
            }
            if (!chmod($temp, $metadata['mode'] & 0777)) {
                throw new RuntimeException('Cannot preserve executable source permissions.');
            }
            clearstatcache(true, $temp);
            $prepared = @lstat($temp);
            if (!is_array($prepared) || ($prepared['mode'] & 0170000) !== 0100000
                || $prepared['nlink'] !== 1 || $prepared['uid'] !== $metadata['uid']
                || $prepared['gid'] !== $metadata['gid']
                || ($prepared['mode'] & 07777) !== ($metadata['mode'] & 07777)) {
                throw new RuntimeException('Executable replacement cannot preserve source ownership and mode.');
            }
            if (!rename($temp, $destination)) {
                throw new RuntimeException('Cannot atomically replace executable source.');
            }
            SourceUpdatePreflight::verifyInstalledFile($destination, $expectedNext);
            clearstatcache(true, $destination);
            $published = @lstat($destination);
            if (!is_array($published) || $published['nlink'] !== 1
                || $published['uid'] !== $metadata['uid'] || $published['gid'] !== $metadata['gid']
                || ($published['mode'] & 07777) !== ($metadata['mode'] & 07777)) {
                throw new RuntimeException('Published executable source metadata changed unexpectedly.');
            }
        } finally {
            if (is_file($temp) || is_link($temp)) unlink($temp);
        }
    }
}
