<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Package\ProGuestCapabilityProbe;
use AdultCore\Package\ProGuestSocketTransport;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Release\SourceHttpRequestLock;

if(PHP_SAPI!=='cli'||count($argv)!==2){
    fwrite(STDERR,"Usage: php scripts/probe-pro-guest.php /absolute/installed-root < protocol-key-file\n");
    exit(2);
}
try{
    $root=realpath($argv[1]);
    if($root===false||$root!==$argv[1]||$root==='/')throw new RuntimeException('Unsafe root.');
    $guard=SourceHttpRequestLock::enter($root);
    if(!is_resource($guard))throw new RuntimeException('Missing installation.');
    try{
        if((new InstallationGate($root))->status()!==InstallationGate::READY)
            throw new RuntimeException('Site not ready.');
        $license=new LicenseManager($root);
        $config=$license->config();
        if(($config['edition']??null)!=='pro'||$license->status($config['domain'])!=='valid')
            throw new RuntimeException('Current Pro license required.');
        $key=stream_get_contents(STDIN,66);
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}\n?$/D',$key)||!feof(STDIN))
            throw new RuntimeException('Invalid protocol key input.');
        $result=ProGuestCapabilityProbe::inspect(rtrim($key,"\n"),new ProGuestSocketTransport());
        echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
        exit($result['authenticated_runtime_verified']?0:1);
    }finally{fclose($guard);}
}catch(Throwable){
    fwrite(STDERR,"Pro guest probe refused or unavailable.\n");
    exit(1);
}
