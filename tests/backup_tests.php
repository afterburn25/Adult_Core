<?php

declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Backup\StreamArchive;
use AdultCore\Backup\SiteBackup;
use AdultCore\Installer\InstallationGate;

$n=0;
function backupAssert(bool $okay,string $text):void{global $n;if(!$okay)throw new RuntimeException('FAIL: '.$text);$n++;}
function backupReject(callable $run,string $text):void{try{$run();}catch(RuntimeException|JsonException){backupAssert(true,$text);return;}throw new RuntimeException('FAIL: '.$text);}
$key=bin2hex(random_bytes(32));$tmp=sys_get_temp_dir().'/ac-backup-unit-'.bin2hex(random_bytes(7));mkdir($tmp,0700);
$path=$tmp.'/portable.acfull';$payload=random_bytes(240000);$items=[];
try {
    StreamArchive::write($path,$key,static function(callable $emit)use($payload):void{
        $emit(['type'=>'meta','source_version'=>'unit','edition'=>'lite','tables'=>5]);
        for($pos=0;$pos<strlen($payload);$pos+=65536)$emit(['type'=>'file_chunk','data'=>base64_encode(substr($payload,$pos,65536))]);
        $emit(['type'=>'end','tables'=>5,'rows'=>0,'files'=>1,'file_bytes'=>strlen($payload)]);
    });
    StreamArchive::read($path,$key,static function(array $record)use(&$items):void{$items[]=$record;});
    backupAssert(count($items)===6,'Streaming archive emits authenticated records');
    backupAssert($items[0]['edition']==='lite'&&$items[5]['type']==='end','Archive record order and final marker');
    backupAssert(!str_contains((string)file_get_contents($path),base64_encode(substr($payload,0,60))),'No plaintext file chunk in archive');
    backupReject(static fn()=>StreamArchive::read($path,bin2hex(random_bytes(32)),static fn(array $r)=>null),'Wrong encryption key denied');
    backupReject(static fn()=>StreamArchive::write($path,$key,static fn($emit)=>$emit(['type'=>'end'])),'Cannot overwrite existing archive');
    backupReject(static fn()=>StreamArchive::write($tmp.'/weak.acfull','bad-key',static fn($emit)=>$emit(['type'=>'end'])),'Weak key denied');
    backupAssert(!is_file($tmp.'/weak.acfull'),'Invalid-key attempt cleans empty output');
    $authenticated=StreamArchive::readVerified($path,$key,static fn(array $r)=>null);
    backupAssert($authenticated['records']===6
        &&$authenticated['sha256']===hash_file('sha256',$path),'Digest covers exactly the authenticated encrypted stream');
    backupAssert((fileperms($path)&0077)===0,'New archive is created owner-only');

    $archiveAlias=$tmp.'/linked-original.acfull';
    if (!link($path,$archiveAlias)) throw new RuntimeException('Cannot prepare linked archive fixture.');
    try {
        backupReject(static fn()=>StreamArchive::read($path,$key,static fn(array $r)=>null),
            'Core encrypted archive reader refuses original hard-linked inode');
        backupReject(static fn()=>StreamArchive::read($archiveAlias,$key,static fn(array $r)=>null),
            'Core encrypted archive reader refuses hard-link alias');
    } finally { unlink($archiveAlias); }
    backupAssert(StreamArchive::readVerified($path,$key,static fn(array $r)=>null)['records']===6,
        'Removing the hard-link restores private encrypted archive verification');

    chmod($path,0644);clearstatcache(true,$path);
    backupReject(static fn()=>StreamArchive::read($path,$key,static fn(array $r)=>null),
        'Core reader rejects a world-readable archive before authentication');
    chmod($path,0600);clearstatcache(true,$path);
    chmod($tmp,0755);clearstatcache(true,$tmp);
    backupReject(static fn()=>StreamArchive::read($path,$key,static fn(array $r)=>null),
        'Core reader refuses archive under a publicly traversable directory');
    backupReject(static fn()=>StreamArchive::write($tmp.'/public-output.acfull',$key,
        static fn($emit)=>$emit(['type'=>'end'])),
        'Core writer refuses archive publication under a publicly traversable directory');
    backupAssert(!file_exists($tmp.'/public-output.acfull'),
        'Refused unsafe writer did not publish an archive');
    chmod($tmp,0700);clearstatcache(true,$tmp);
    backupAssert(StreamArchive::readVerified($path,$key,static fn(array $r)=>null)['records']===6,
        'Private directory restoration restores encrypted reader acceptance');

    // Detect a new hard-link created while the reader is processing valid
    // authenticated data, not just before opening the file.
    $linkedDuringRead=false;
    $lateAlias=$tmp.'/late-linked.acfull';
    backupReject(static function()use($path,$lateAlias,$key,&$linkedDuringRead):void {
        StreamArchive::readVerified($path,$key,static function(array $r) use($path,$lateAlias,&$linkedDuringRead):void {
            if (!$linkedDuringRead) {
                $linkedDuringRead=true;
                if (!link($path,$lateAlias)) throw new RuntimeException('Cannot add late hardlink.');
            }
        });
    },'Core reader refuses new hard-link created during authenticated read');
    backupAssert($linkedDuringRead&&is_file($lateAlias),
        'Late-link rejection exercised the authenticated record callback');
    unlink($lateAlias);

    $swapped=$tmp.'/swapped.acfull';
    copy($path,$swapped);chmod($swapped,0600);
    $replacement=$tmp.'/replacement.acfull';
    StreamArchive::write($replacement,$key,static fn($emit)=>$emit(['type'=>'end']));
    $replacementHash=hash_file('sha256',$replacement);
    $swappedDuringRead=false;
    backupReject(static function()use($swapped,$replacement,$key,&$swappedDuringRead):void{
        StreamArchive::readVerified($swapped,$key,static function(array $r)use(
            $swapped,$replacement,&$swappedDuringRead
        ):void{
            if(!$swappedDuringRead){
                $swappedDuringRead=true;
                if(!rename($replacement,$swapped))throw new RuntimeException('Cannot swap test archive.');
            }
        });
    },'Replacing the path during an authenticated read fails closed');
    backupAssert($swappedDuringRead&&hash_file('sha256',$swapped)===$replacementHash,
        'Rejected read preserves the substituted file for investigation');
    $output=$tmp.'/swapped-output.acfull';
    backupReject(static function()use($output,$tmp,$key):void{
        StreamArchive::write($output,$key,static function($emit)use($output,$tmp):void{
            $emit(['type'=>'meta']);
            if(!rename($output,$tmp.'/old-output.acfull'))throw new RuntimeException('Cannot move output fixture.');
            file_put_contents($output,'unrelated replacement');
            $emit(['type'=>'end']);
        });
    },'Replacing archive output during writing refuses success');
    backupAssert(file_get_contents($output)==='unrelated replacement',
        'Failed writer does not unlink a replacement file it did not create');
    $bytes=file_get_contents($path);$rows=explode("\n",trim($bytes));
    file_put_contents($tmp.'/truncated.acfull',implode("\n",array_slice($rows,0,-1))."\n");chmod($tmp.'/truncated.acfull',0600);
    backupReject(static fn()=>StreamArchive::read($tmp.'/truncated.acfull',$key,static fn(array $r)=>null),'Truncated archive denied');
    // Change an actual encrypted byte deterministically. Replacing one
    // randomly generated base64 character with '0' was flaky: it could
    // already be '0', leaving the authenticated archive unchanged.
    $broken=$rows;
    $encrypted=json_decode($broken[2],true,8,JSON_THROW_ON_ERROR);
    $ciphertext=base64_decode($encrypted['ciphertext'],true);
    if(!is_string($ciphertext)||$ciphertext==='')throw new RuntimeException('Missing ciphertext test fixture.');
    $ciphertext[0]=chr(ord($ciphertext[0]) ^ 1);
    $encrypted['ciphertext']=base64_encode($ciphertext);
    $broken[2]=json_encode($encrypted,JSON_THROW_ON_ERROR);
    file_put_contents($tmp.'/modified.acfull',implode("\n",$broken)."\n");chmod($tmp.'/modified.acfull',0600);
    backupReject(static fn()=>StreamArchive::read($tmp.'/modified.acfull',$key,static fn(array $r)=>null),'Tampered ciphertext denied');
    // A deterministic authentication-tag mutation must also be refused.
    $tagged=$rows;
    $authentication=json_decode($tagged[2],true,8,JSON_THROW_ON_ERROR);
    $tag=base64_decode($authentication['tag'],true);
    if(!is_string($tag)||$tag==='')throw new RuntimeException('Missing tag test fixture.');
    $tag[0]=chr(ord($tag[0]) ^ 1);
    $authentication['tag']=base64_encode($tag);
    $tagged[2]=json_encode($authentication,JSON_THROW_ON_ERROR);
    file_put_contents($tmp.'/tag-modified.acfull',implode("\n",$tagged)."\n");chmod($tmp.'/tag-modified.acfull',0600);
    backupReject(static fn()=>StreamArchive::read($tmp.'/tag-modified.acfull',$key,static fn(array $r)=>null),'Tampered authentication tag denied');
    $replay=$rows;$replay[2]=$replay[1];
    file_put_contents($tmp.'/replay.acfull',implode("\n",$replay)."\n");chmod($tmp.'/replay.acfull',0600);
    backupReject(static fn()=>StreamArchive::read($tmp.'/replay.acfull',$key,static fn(array $r)=>null),'Replayed/reordered encrypted record denied');
    file_put_contents($tmp.'/trailing.acfull',$bytes.'INJECTION');chmod($tmp.'/trailing.acfull',0600);
    backupReject(static fn()=>StreamArchive::read($tmp.'/trailing.acfull',$key,static fn(array $r)=>null),'Trailing unauthenticated bytes denied');
    foreach(['storage/private-media/photo.webp','storage/pro-video-work/authorized.mp4','storage/pro-video-work/thumbnail.jpg','storage/pro-video-work/completed.hls/master.m3u8','storage/pro-video-work/completed.hls/high/seg-00000.ts','storage/design-assets/figure.png','storage/packages/registry.json',
        'storage/packages/themes/midnight-luxury/payload/assets/previews/desktop.png',
        'storage/packages/themes/midnight-luxury/payload/assets/previews/backgrounds-only.webp',
        'config/app-key.php','config/trusted-publishers/owner.pem','config/pro-agent-secret.php',
        'storage/packages/module-licenses/paid-chat.php','storage/packages/module-licenses/paid-chat.json'] as $candidate){
        backupAssert(SiteBackup::safePath($candidate),'Allowed private path: '.$candidate);
    }
    foreach(['../../public/index.php','config/database.php','config/pro-media-storage.json','config/../public/index.php','storage/sessions/secret',
        'storage/member-sessions/cookie','storage/pro-video-work/.thumbnail-interrupted.jpg','storage/pro-video-work/.transcode-interrupted.mp4','storage/pro-video-work/.hls-interrupted/high/seg-00000.ts','storage/.license-update.lock','storage/.license-update-pending','storage/.edition-upgrade-pending','storage/install-audit.jsonl',
        'storage/packages/module-licenses/.lock','storage/packages/module-licenses/.pending-paid-chat',
        'config/trusted-publishers/../app-key.php','storage//empty','storage/private-media/a\\b'] as $candidate){
        backupAssert(!SiteBackup::safePath($candidate),'Blocked path: '.$candidate);
    }
    $root=$tmp.'/gate';mkdir($root,0700);mkdir($root.'/storage',0700);
    file_put_contents($root.'/storage/.backup-restore-pending','unfinished');
    backupAssert((new InstallationGate($root))->status()===InstallationGate::BACKUP_RESTORE_PENDING,'Unfinished recovery locks all HTTP routes');
    @unlink($root.'/storage/.backup-restore-pending');@rmdir($root.'/storage');@rmdir($root);
    echo "Passed $n portable recovery security tests.\n";
} finally {
    foreach(glob($tmp.'/*')?:[] as $file)@unlink($file);
    @rmdir($tmp);
}
