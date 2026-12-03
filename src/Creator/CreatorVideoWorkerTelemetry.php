<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use RuntimeException;

/** Authenticated local heartbeat/outcome record for the cooperating Pro worker. */
final class CreatorVideoWorkerTelemetry
{
    private const FILE='.creator-video-worker-status.json';
    private const SCHEMA='adult-core-creator-video-worker-telemetry-v1';
    private const MAX_BYTES=4096;

    /** @return array<string,mixed> */
    public static function start(string $installedRoot):array
    {
        $previous=self::inspect($installedRoot);
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $sequence=(int)($previous['sequence']??0)+1;
        if($sequence<1||$sequence>2147483647)
            throw new RuntimeException('Creator video worker telemetry sequence is exhausted.');

        $interrupted=is_array($previous)&&($previous['state']??null)==='running';
        $record=[
            'schema'=>self::SCHEMA,
            'site_sha256'=>hash('sha256',self::root($installedRoot)),
            'sequence'=>$sequence,
            'state'=>'running',
            'last_outcome'=>$interrupted?'interrupted':($previous['last_outcome']??'none'),
            'last_started_at'=>$now,
            'last_finished_at'=>$interrupted?$now:($previous['last_finished_at']??null),
            'last_success_at'=>$previous['last_success_at']??null,
            'last_failure_at'=>$interrupted?$now:($previous['last_failure_at']??null),
            'consecutive_failures'=>(int)($previous['consecutive_failures']??0)+($interrupted?1:0),
        ];
        return self::publish($installedRoot,$record);
    }

    /** @return array<string,mixed> */
    public static function finish(string $installedRoot,string $outcome):array
    {
        if(!in_array($outcome,['idle','processed','failed'],true))
            throw new RuntimeException('Invalid creator video worker telemetry outcome.');
        $previous=self::inspect($installedRoot);
        if(!is_array($previous)||$previous['state']!=='running')
            throw new RuntimeException('Creator video worker telemetry has no active invocation.');
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $success=$outcome!=='failed';
        $record=[
            'schema'=>self::SCHEMA,
            'site_sha256'=>$previous['site_sha256'],
            'sequence'=>$previous['sequence']+1,
            'state'=>$success?'idle':'failed',
            'last_outcome'=>$outcome,
            'last_started_at'=>$previous['last_started_at'],
            'last_finished_at'=>$now,
            'last_success_at'=>$success?$now:$previous['last_success_at'],
            'last_failure_at'=>$success?$previous['last_failure_at']:$now,
            'consecutive_failures'=>$success?0:$previous['consecutive_failures']+1,
        ];
        if($record['sequence']>2147483647||$record['consecutive_failures']>1000000)
            throw new RuntimeException('Creator video worker telemetry counter is exhausted.');
        return self::publish($installedRoot,$record);
    }

    /** @return null|array<string,mixed> */
    public static function inspect(string $installedRoot):?array
    {
        $root=self::root($installedRoot);
        $path=$root.'/storage/'.self::FILE;
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return null;
        if(is_link($path)||!is_file($path)||!is_readable($path))
            throw new RuntimeException('Creator video worker telemetry path is unsafe.');
        $before=@lstat($path);
        if(!is_array($before)||($before['mode']&0170000)!==0100000||$before['nlink']!==1
            ||!self::privateMode($before['mode'])||$before['size']<1||$before['size']>self::MAX_BYTES)
            throw new RuntimeException('Creator video worker telemetry file is unsafe.');
        $handle=@fopen($path,'rb');
        if(!is_resource($handle))throw new RuntimeException('Creator video worker telemetry cannot be read.');
        try{
            $opened=fstat($handle);
            $raw=stream_get_contents($handle,self::MAX_BYTES+1);
            $after=fstat($handle);
        }finally{fclose($handle);}
        clearstatcache(true,$path);$named=@lstat($path);
        if(!is_array($opened)||!is_array($after)||!is_array($named)||!is_string($raw)
            ||strlen($raw)!==$opened['size'])
            throw new RuntimeException('Creator video worker telemetry read is incomplete.');
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
            if($before[$field]!==$opened[$field]||$opened[$field]!==$after[$field]
                ||$after[$field]!==$named[$field])
                throw new RuntimeException('Creator video worker telemetry changed during read.');
        }
        try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException $error){throw new RuntimeException('Creator video worker telemetry is malformed.',0,$error);}
        if(!is_array($record)||array_is_list($record)||array_keys($record)!==[
            'schema','site_sha256','sequence','state','last_outcome','last_started_at',
            'last_finished_at','last_success_at','last_failure_at','consecutive_failures','mac'
        ])throw new RuntimeException('Creator video worker telemetry schema is invalid.');
        $unsigned=array_slice($record,0,-1,true);
        $mac=$record['mac'];
        if($record['schema']!==self::SCHEMA
            ||!is_string($record['site_sha256'])||!hash_equals($record['site_sha256'],hash('sha256',$root))
            ||!is_int($record['sequence'])||$record['sequence']<1||$record['sequence']>2147483647
            ||!in_array($record['state'],['running','idle','failed'],true)
            ||!in_array($record['last_outcome'],['none','idle','processed','failed','interrupted'],true)
            ||!self::timestamp($record['last_started_at'],false)
            ||!self::timestamp($record['last_finished_at'],true)
            ||!self::timestamp($record['last_success_at'],true)
            ||!self::timestamp($record['last_failure_at'],true)
            ||!is_int($record['consecutive_failures'])||$record['consecutive_failures']<0
            ||$record['consecutive_failures']>1000000||!is_string($mac)
            ||preg_match('/^[a-f0-9]{64}$/D',$mac)!==1
            ||!hash_equals($mac,self::mac($root,$unsigned)))
            throw new RuntimeException('Creator video worker telemetry authentication failed.');
        if($record['state']!=='running'&&$record['last_finished_at']===null)
            throw new RuntimeException('Creator video worker telemetry lifecycle is inconsistent.');
        return $record;
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    private static function publish(string $installedRoot,array $record):array
    {
        $root=self::root($installedRoot);$storage=$root.'/storage';
        self::privateStorage($storage);
        $record['mac']=self::mac($root,$record);
        $raw=json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('Creator video worker telemetry exceeds its size limit.');
        $path=$storage.'/'.self::FILE;$temp=$storage.'/.creator-video-worker-status.tmp-'.bin2hex(random_bytes(12));
        $old=umask(0077);
        try{$handle=@fopen($temp,'x+b');}finally{umask($old);}
        if(!is_resource($handle))throw new RuntimeException('Cannot create creator video worker telemetry update.');
        try{
            if(!chmod($temp,0600)||fwrite($handle,$raw)!==strlen($raw)||!fflush($handle)
                ||(function_exists('fsync')&&!fsync($handle)))
                throw new RuntimeException('Cannot persist creator video worker telemetry update.');
            $opened=fstat($handle);$named=@lstat($temp);
            if(!is_array($opened)||!is_array($named)||is_link($temp)
                ||($opened['mode']&0170000)!==0100000||$opened['dev']!==$named['dev']
                ||$opened['ino']!==$named['ino']||$opened['nlink']!==1||$named['nlink']!==1
                ||!self::privateMode($opened['mode'])||$opened['size']!==strlen($raw))
                throw new RuntimeException('Creator video worker telemetry update is unsafe.');
        }catch(\Throwable $error){fclose($handle);@unlink($temp);throw $error;}
        fclose($handle);
        try{
            clearstatcache(true,$path);
            if(is_link($path)||(file_exists($path)&&!is_file($path)))
                throw new RuntimeException('Creator video worker telemetry target is unsafe.');
            // Pro deployment is Linux, where rename atomically replaces the old
            // record. Windows is supported only for local development tests.
            if(DIRECTORY_SEPARATOR!=='/'&&file_exists($path)&&!unlink($path))
                throw new RuntimeException('Cannot replace creator video worker telemetry on this development host.');
            if(!rename($temp,$path)||!chmod($path,0600))
                throw new RuntimeException('Cannot publish creator video worker telemetry.');
            if(DIRECTORY_SEPARATOR==='/'&&function_exists('fsync')){
                $directory=@fopen($storage,'rb');
                if(!is_resource($directory))throw new RuntimeException('Cannot open telemetry directory for synchronization.');
                try{if(!fsync($directory))throw new RuntimeException('Cannot synchronize telemetry directory.');}
                finally{fclose($directory);}
            }
            $verified=self::inspect($root);
            if(!is_array($verified)||$verified!==$record)
                throw new RuntimeException('Creator video worker telemetry did not verify after publication.');
            return $verified;
        }finally{if(file_exists($temp)||is_link($temp))@unlink($temp);}
    }

    private static function root(string $installedRoot):string
    {
        $root=realpath($installedRoot);
        if($root===false||$root==='/'||!is_dir($root)||is_link($installedRoot))
            throw new RuntimeException('Creator video worker telemetry has an unsafe application root.');
        return str_replace('\\','/',$root);
    }

    private static function privateStorage(string $storage):void
    {
        clearstatcache(true,$storage);$mode=@fileperms($storage);
        if(is_link($storage)||!is_dir($storage)||!is_writable($storage)||!is_int($mode)
            ||!self::privateMode($mode))
            throw new RuntimeException('Creator video worker telemetry requires private writable storage.');
    }

    /** @param array<string,mixed> $record */
    private static function mac(string $root,array $record):string
    {
        $key=require $root.'/config/app-key.php';
        if(!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1)
            throw new RuntimeException('Creator video worker telemetry key is unavailable.');
        $binary=hex2bin($key);
        if(!is_string($binary))throw new RuntimeException('Creator video worker telemetry key is invalid.');
        return hash_hmac('sha256',self::SCHEMA."\n".json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$binary);
    }

    private static function timestamp(mixed $value,bool $nullable):bool
    {
        return $value===null?$nullable:is_string($value)
            &&preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9]Z$/D',$value)===1
            &&strtotime($value)!==false;
    }

    private static function privateMode(int $mode):bool
    {
        return DIRECTORY_SEPARATOR!=='/'||($mode&0077)===0;
    }
}
