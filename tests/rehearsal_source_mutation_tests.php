<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Release\RehearsalSourceMutation as Mutation;
$base=sys_get_temp_dir().'/ac-mutation-test-'.bin2hex(random_bytes(12));
mkdir($base,0700);mkdir($base.'/target',0700);
$root=$base.'/target';
$write=static function($path,$data){file_put_contents($path,$data);chmod($path,0600);};
$write($base.'/old','baseline');$write($base.'/new','candidate');
$old=hash('sha256','baseline');$new=hash('sha256','candidate');
$checks=0;
$check=static function($ok,$label)use(&$checks){if(!$ok)throw new RuntimeException($label);++$checks;};
$reject=static function($fn,$label)use($check){try{$fn();}catch(RuntimeException){$check(true,$label);return;}$check(false,$label);};
try{
    Mutation::write($base.'/old',$root,'public/example.js',$old,null);
    $path=$root.'/public/example.js';
    $check(file_get_contents($path)==='baseline','Exclusive addition');
    $reject(fn()=>Mutation::write($base.'/new',$root,'public/example.js',$new,null),'Existing addition refused');
    $reject(fn()=>Mutation::write($base.'/new',$root,'public/example.js',$new,$new),'Wrong predecessor refused');
    $reject(fn()=>Mutation::write($base.'/old',$root,'public/example.js',$new,$old),'Wrong source refused');
    $reject(fn()=>Mutation::write($base.'/new',$root,'src/../VERSION',$new,null),'Traversal refused');
    $reject(fn()=>Mutation::write($base.'/new',$root,'config/license.php',$new,null),'Private config refused');
    $check(file_get_contents($path)==='baseline','Failed writes leave baseline unchanged');
    Mutation::write($base.'/new',$root,'public/example.js',$new,$old);
    $check(file_get_contents($path)==='candidate','Exact predecessor replaced');
    $reject(fn()=>Mutation::remove($root,'public/example.js',$old),'Wrong inverse digest refused');
    Mutation::write($base.'/old',$root,'public/example.js',$old,$new);
    $check(file_get_contents($path)==='baseline','Exact reverse replacement');
    link($path,$root.'/public/alias.js');
    $reject(fn()=>Mutation::remove($root,'public/example.js',$old),'Hardlinked inverse refused');
    unlink($root.'/public/alias.js');
    mkdir($root.'/storage',0700);
    $reject(fn()=>Mutation::remove($root,'public/example.js',$old),'Installed-like root refused');
    rmdir($root.'/storage');
    Mutation::remove($root,'public/example.js',$old);
    $check(!file_exists($path)&&glob($root.'/public/.ac-mutation-*')===[],'Exact inverse and temporary cleanup');
    echo "Passed {$checks} rehearsal source mutation checks.\n";
}finally{
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($base);
}
