<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/** Offline authenticated one-shot protocol. Does not grant package execution. */
final class ProGuestProtocol
{
    public static function request(string $guest,array $args,#[\SensitiveParameter] string $key,?int $now=null):array
    {
        ProGuestPackage::validateBytes($guest);
        self::key($key);
        if(!array_is_list($args)||count($args)!==4)throw new RuntimeException('Invalid guest arguments.');
        foreach($args as $arg)if(!is_int($arg)||$arg<0||$arg>7)throw new RuntimeException('Invalid guest enum index.');
        $request=['schema'=>'adult-core-pro-extension-wasm-v1','id'=>bin2hex(random_bytes(16)),
            'issued_at'=>$now??time(),'module'=>base64_encode($guest),'args'=>$args];
        $request['mac']=hash_hmac('sha256',self::message($request),hex2bin($key));
        return $request;
    }

    public static function verifyResult(array $request,string $json,#[\SensitiveParameter] string $key):bool
    {
        self::key($key);
        if(strlen($json)>512)throw new RuntimeException('Guest result exceeds protocol bounds.');
        $result=json_decode($json,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($result)||array_keys($result)!==['schema','id','request_mac','result','mac']
            ||$result['schema']!=='adult-core-pro-extension-wasm-result-v1'
            ||$result['id']!==$request['id']||$result['request_mac']!==$request['mac']
            ||!is_bool($result['result'])||!is_string($result['mac'])){
            throw new RuntimeException('Invalid or mismatched guest result.');
        }
        $expected=hash_hmac('sha256',"adult-core-pro-guest-result-v1\n".$result['id']."\n"
            .$result['request_mac']."\n".($result['result']?'1':'0'),hex2bin($key));
        if(!hash_equals($expected,$result['mac']))throw new RuntimeException('Unauthenticated guest result.');
        return $result['result'];
    }

    private static function message(array $r):string
    {
        return "adult-core-pro-guest-request-v1\n".$r['id']."\n".$r['issued_at']."\n"
            .$r['module']."\n".implode(',',$r['args']);
    }

    private static function key(#[\SensitiveParameter] string $key):void
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('Invalid worker protocol key.');
    }
}
