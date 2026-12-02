<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Pro\HlsBrowserRuntime;
use AdultCore\UI\Layout;
use AdultCore\Membership\MemberLibrary;

if(PHP_SAPI!=='cli'||count($argv)!==2)throw new RuntimeException('Supply verified upstream runtime file.');
$bytes=file_get_contents($argv[1]);
if(!is_string($bytes)||strlen($bytes)!==HlsBrowserRuntime::SIZE
    ||hash('sha256',$bytes)!==HlsBrowserRuntime::SHA256)throw new RuntimeException('Unexpected fixture runtime.');
$root=sys_get_temp_dir().'/ac-hls-custody-'.bin2hex(random_bytes(12));
mkdir($root,0700);
mkdir($root.'/storage',0700);
$dir=$root.'/storage/hls-runtime';$path=$dir.'/hls.light.min.js';
mkdir($dir,0700);
$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{
    if(!$ok)throw new RuntimeException($message);
    ++$checks;
};
try{
    $check(HlsBrowserRuntime::read($root)===null,'Missing file fails closed');
    file_put_contents($path,$bytes);chmod($path,0600);
    $check(HlsBrowserRuntime::read($root)===$bytes,'Exact independently verified runtime is returned');
    chmod($path,0644);
    $check(HlsBrowserRuntime::read($root)===null,'Public file permissions denied');
    chmod($path,0600);chmod($dir,0755);
    $check(HlsBrowserRuntime::read($root)===null,'Public directory permissions denied');
    chmod($dir,0700);
    $alias=$dir.'/alias';
    link($path,$alias);
    $check(HlsBrowserRuntime::read($root)===null,'Hardlinked runtime denied');
    unlink($alias);
    rename($path,$alias);symlink($alias,$path);
    $check(HlsBrowserRuntime::read($root)===null,'Symlink runtime denied');
    unlink($path);rename($alias,$path);
    $modified=$bytes;$modified[100]=chr(ord($modified[100])^1);
    file_put_contents($path,$modified);
    $check(HlsBrowserRuntime::read($root)===null,'Same-length tampering denied');
    file_put_contents($path,$bytes.'x');
    $check(HlsBrowserRuntime::read($root)===null,'Oversized runtime denied');
    file_put_contents($path,$bytes);
    $check(HlsBrowserRuntime::read($root)===$bytes,'Restored exact runtime accepted');
    $gallery=['id'=>42,'title'=>'Synthetic video','media'=>[['id'=>17,'mime_type'=>'application/vnd.apple.mpegurl']]];
    $native=Layout::member('Private gallery',MemberLibrary::renderDetail($gallery));
    $local=Layout::member('Private gallery',MemberLibrary::renderDetail($gallery,true),true);
    $check(str_contains($native,'<source src="/video/17/master.m3u8"')&&!str_contains($native,'hls-runtime.js'),'Native presentation remains unchanged');
    $check(str_contains($local,'integrity="sha256-'.base64_encode(hash('sha256',$bytes,true)).'"')
        &&str_contains($local,'data-private-hls="/video/17/master.m3u8"')
        &&str_contains($local,'role="status"')&&!str_contains($local,'<source')
        &&!str_contains($local,' autoplay'),'Local renderer pins SRI and waits for interaction');
    $check(!str_contains(Layout::member('Member account','Account'),'hls-runtime.js'),'Ordinary member pages do not load runtime');
    echo "Passed {$checks} HLS runtime custody and rendering checks.\n";
}finally{
    foreach([$path,$dir.'/alias'] as $file)if(is_file($file)||is_link($file))unlink($file);
    rmdir($dir);rmdir($root.'/storage');rmdir($root);
}
