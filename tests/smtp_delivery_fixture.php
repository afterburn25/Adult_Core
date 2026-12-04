<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Member\EmailDelivery;
use AdultCore\Member\SmtpTransport;

$port=filter_var(getenv('AC_TEST_SMTP_PORT'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
$mode=$argv[1]??'good';
if ($port===false || !in_array($mode,['good','bad-auth','starttls-required','starttls-good'],true)) {
    fwrite(STDERR,"Invalid disposable SMTP fixture invocation.\n");exit(2);
}
$config=[
    'enabled'=>true,
    'base_url'=>'https://members.example.test',
    'from'=>'accounts@example.test',
    'transport'=>'smtp',
    'smtp'=>[
        'host'=>'127.0.0.1','port'=>(int)$port,
        'encryption'=>in_array($mode,['starttls-required','starttls-good'],true)?'starttls':'none',
        'username'=>'fixture-user',
        'password'=>$mode==='bad-auth'?'wrong-password':'fixture-password',
        'timeout'=>3,
    ],
];
try {
    if (in_array($mode,['bad-auth','starttls-required'],true)) {
        EmailDelivery::sendDiagnostic('owner@example.test',$config);
        fwrite(STDERR,"SMTP refusal fixture unexpectedly delivered.\n");exit(3);
    }
    if ($mode==='starttls-good') {
        if (!EmailDelivery::sendDiagnostic('owner@example.test',$config)) {
            throw new RuntimeException('STARTTLS fixture did not accept the message.');
        }
        echo "STARTTLS fixture message accepted.\n";exit(0);
    }
    $token=str_repeat('a',64);
    if (!EmailDelivery::send('member@example.test',$token,$config)
        || !EmailDelivery::sendPasswordReset('member@example.test',str_repeat('b',64),$config)
        || !EmailDelivery::sendAdminPasswordReset('owner@example.test',str_repeat('c',64),$config)
        || !(new SmtpTransport($config))->send('owner@example.test','Dot stuffing fixture',
            ".first line\nnormal line\n..already dotted\n")) {
        throw new RuntimeException('SMTP fixture did not accept all messages.');
    }
    echo "SMTP fixture messages accepted.\n";
} catch (Throwable $exception) {
    if (in_array($mode,['bad-auth','starttls-required'],true)) {
        echo "SMTP refusal observed without exposing credentials.\n";exit(0);
    }
    fwrite(STDERR,"SMTP fixture failed: ".$exception->getMessage()."\n");exit(1);
}
