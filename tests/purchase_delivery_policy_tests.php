<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Billing\PurchaseDeliveryPolicy;

$root=sys_get_temp_dir().'/adultcore-purchase-policy-'.bin2hex(random_bytes(8));
$config=$root.'/config';
if(!mkdir($root,0700)||!mkdir($config,0700)||!chmod($root,0700)||!chmod($config,0700)){
    throw new RuntimeException('Could not create private purchase-policy fixture.');
}
$path=$config.'/purchase-delivery.json';
$target=$root.'/linked-record.json';
$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void{
    if(!$condition)throw new RuntimeException('Purchase delivery policy: '.$message);
    ++$checks;
};
$record=static fn(bool $enabled=true,string $provider='sandbox',
    string $hash='0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
    string $when='2026-12-01T00:00:00Z'):array=>[
        'schema'=>PurchaseDeliveryPolicy::SCHEMA,
        'enabled'=>$enabled,
        'provider'=>$provider,
        'approval_record_sha256'=>$hash,
        'activated_at_utc'=>$when,
    ];
$write=static function(array|string $value,int $mode=0600)use($path):void{
    $bytes=is_string($value)?$value:json_encode($value,JSON_THROW_ON_ERROR);
    if(file_put_contents($path,$bytes,LOCK_EX)===false||!chmod($path,$mode)){
        throw new RuntimeException('Could not write purchase-policy fixture.');
    }
    clearstatcache(true,$path);
};

try{
    $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
        'missing activation record denies');

    // Windows PHP cannot represent POSIX owner-only mode bits. It therefore
    // fails closed in production and leaves the permission-sensitive cases to
    // the authoritative Linux CI job.
    if(DIRECTORY_SEPARATOR==='\\'){
        echo "Passed {$checks} purchase delivery policy check; POSIX cases run in Linux CI.\n";
    }else{
        $write($record(false,'','',''));
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'valid disabled record remains off');

        $write($record());
        $check(PurchaseDeliveryPolicy::approvedProvider($root)==='sandbox',
            'private exact activation selects its provider namespace');

        foreach([
            'uppercase provider'=>$record(true,'Sandbox'),
            'empty provider'=>$record(true,''),
            'short approval digest'=>$record(true,'sandbox','abcd'),
            'uppercase approval digest'=>$record(true,'sandbox',str_repeat('A',64)),
            'impossible activation date'=>$record(true,'sandbox',str_repeat('a',64),'2026-02-30T00:00:00Z'),
            'non-UTC activation time'=>$record(true,'sandbox',str_repeat('a',64),'2026-12-01T00:00:00+00:00'),
        ] as $name=>$invalid){
            $write($invalid);
            $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,$name.' denies');
        }

        $extra=$record();$extra['secret']='must-not-be-accepted';
        $write($extra);
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'unknown fields deny');

        $reordered=$record();
        $reordered=['enabled'=>$reordered['enabled'],'schema'=>$reordered['schema']]
            +array_slice($reordered,2,null,true);
        $write($reordered);
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'noncanonical field order denies');

        $write('{not-json');
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'malformed JSON denies');

        $write($record(),0644);
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'group/world-readable activation denies');

        @unlink($path);
        if(file_put_contents($target,json_encode($record(),JSON_THROW_ON_ERROR),LOCK_EX)===false
            ||!chmod($target,0600))throw new RuntimeException('Could not create link target.');
        if(function_exists('link')&&@link($target,$path)){
            $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
                'hard-linked activation record denies');
            unlink($path);
        }
        if(function_exists('symlink')&&@symlink($target,$path)){
            $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
                'linked activation record denies');
            unlink($path);
        }

        $write($record());
        chmod($config,0770);clearstatcache(true,$config);
        $check(PurchaseDeliveryPolicy::approvedProvider($root)===null,
            'group-writable configuration directory denies');
        chmod($config,0700);

        echo "Passed {$checks} fail-closed purchase delivery policy checks.\n";
    }
}finally{
    if(is_link($path)||is_file($path))@unlink($path);
    @unlink($target);
    @rmdir($config);
    @rmdir($root);
}
