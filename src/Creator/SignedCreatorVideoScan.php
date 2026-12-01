<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use RuntimeException;

/** Narrow HMAC callback assertion for a contracted creator-video scanner. */
final class SignedCreatorVideoScan
{
    /** @return array{event_id:string,job_id:int,attempt:int,decision:string,manifest_sha256:string,reference:string,engine:string,engine_version:string,definitions_at:int,occurred_at:int} */
    public static function verify(string $body,string $unixTimestamp,string $signature,string $hexSecret,?int $now=null):array
    {
        $now??=time();
        if(strlen($body)<2||strlen($body)>8192
            ||preg_match('/^[1-9][0-9]{9}$/D',$unixTimestamp)!==1
            ||abs($now-(int)$unixTimestamp)>300
            ||preg_match('/^sha256=[a-f0-9]{64}$/D',$signature)!==1
            ||preg_match('/^[a-f0-9]{64,128}$/D',$hexSecret)!==1)
            throw new RuntimeException('Invalid creator video scan assertion.');
        $key=hex2bin($hexSecret);
        if(!is_string($key)||!hash_equals('sha256='.hash_hmac('sha256',$unixTimestamp.'.'.$body,$key),$signature))
            throw new RuntimeException('Invalid creator video scan assertion.');
        try{$claim=json_decode($body,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid creator video scan assertion.');}
        $keys=['event_id','job_id','attempt','decision','manifest_sha256','reference','engine',
            'engine_version','definitions_at','occurred_at'];
        if(!is_array($claim)||array_is_list($claim)||count($claim)!==count($keys)
            ||array_diff(array_keys($claim),$keys)!==[]
            ||!is_string($claim['event_id'])||preg_match('/^[A-Za-z0-9_-]{8,120}$/D',$claim['event_id'])!==1
            ||!is_int($claim['job_id'])||$claim['job_id']<1
            ||!is_int($claim['attempt'])||$claim['attempt']<1||$claim['attempt']>3
            ||!in_array($claim['decision'],['clean','infected','error'],true)
            ||!is_string($claim['manifest_sha256'])||preg_match('/^[a-f0-9]{64}$/D',$claim['manifest_sha256'])!==1
            ||!is_string($claim['reference'])||preg_match('/^[A-Za-z0-9_.:-]{8,190}$/D',$claim['reference'])!==1
            ||!is_string($claim['engine'])||preg_match('/^[A-Za-z0-9_. -]{2,64}$/D',$claim['engine'])!==1
            ||!is_string($claim['engine_version'])||preg_match('/^[A-Za-z0-9_.+-]{1,64}$/D',$claim['engine_version'])!==1
            ||!is_int($claim['definitions_at'])||!is_int($claim['occurred_at'])
            ||$claim['definitions_at']>$claim['occurred_at']+300
            ||$claim['definitions_at']<$now-7*86400
            ||$claim['occurred_at']>$now+300||$claim['occurred_at']<$now-86400)
            throw new RuntimeException('Invalid creator video scan assertion.');
        return $claim;
    }
}
