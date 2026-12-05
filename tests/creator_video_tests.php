<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoSchema;
use AdultCore\Creator\PrivateVideoIntakeStorage;

$checks=0;
$ok=static function(bool $value,string $message)use(&$checks):void{
    if(!$value)throw new RuntimeException('Creator video boundary: '.$message);
    ++$checks;
};
$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Creator/CreatorVideoSchema.php');
$storage=(string)file_get_contents($root.'/src/Creator/PrivateVideoIntakeStorage.php');
$intake=(string)file_get_contents($root.'/src/Creator/CreatorVideoIntake.php');
$member=(string)file_get_contents($root.'/src/Http/MemberController.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$ok(CreatorVideoSchema::VERSION==='m26_creator_private_video_intake_v1'
    &&str_contains($schema,'MediaScanSchema::VERSION')
    &&str_contains($schema,"status IN ('pending','withdrawn','rejected','authorized')")
    &&str_contains($schema,'FOREIGN KEY (creator_draft_id)')
    &&str_contains($schema,'FOREIGN KEY (content_id)')
    &&str_contains($schema,'FOREIGN KEY (reviewer_id)'),
    'm26 is ordered, retained and foreign-key constrained');
$ok(str_contains($storage,'is_uploaded_file($temporaryPath)')
    &&str_contains($storage,"file(\$temporaryPath)!=='video/mp4'")
    &&str_contains($storage,"substr(\$prefix,4,4)!=='ftyp'")
    &&str_contains($storage,'MAX_BYTES=268435456')
    &&str_contains($storage,"fopen(\$path,'x+b')")
    &&str_contains($storage,"\$stored['mode']&0077")
    &&str_contains($storage,'public function matches')
    &&str_contains($storage,"hash_equals(\$expectedSha256,hash_final(\$hash))")
    &&!str_contains($storage,'move_uploaded_file'),
    'raw MP4 copy is bounded, exclusive, owner-only and stable-file verified');
$ok(str_contains($intake,"edition='pro'")
    &&str_contains($intake,"status='enabled'")
    &&str_contains($intake,'FOR UPDATE')
    &&str_contains($intake,"'creator_video_staged'")
    &&str_contains($intake,'Private creator video limit reached.')
    &&!str_contains($intake,'INSERT INTO ac_media')
    &&!str_contains($intake,"status='published'"),
    'intake rechecks ownership and creates no playable or published media');
$ok(str_contains($intake,"status='withdrawn'")
    &&str_contains($intake,"'creator_video_withdrawn'")
    &&!str_contains(strstr($intake,'public function withdraw')?:'','DELETE FROM'),
    'creator withdrawal retains exact input and audit evidence');
$ok(str_contains($intake,"RolePolicy::allows(\$role,'content.publish')")
    &&str_contains($intake,"\$row['plan_status']!=='submitted'")
    &&str_contains($intake,"'creator_video_process_authorized'")
    &&str_contains($intake,"'creator_video_rejected'"),
    'processing authorization is owner/admin-only, submission-bound and distinct from rejection');
$ok(str_contains($intake,'$storage->matches(')
    &&str_contains($intake,'Exact private video input is unavailable for processing authorization.')
    &&str_contains($intake,'JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id'),
    'authorization rehashes exact private bytes and every queue read rechecks ownership mapping');
$ok(str_contains($member,'name="creator_video"')
    &&str_contains($member,'name="action" value="withdraw_video"')
    &&str_contains($member,'Pro Version Only:')
    &&str_contains($member,'has no delivery route'),
    'member UI exposes Pro intake/withdrawal and a clear Lite disabled state');
$ok(str_contains($moderation,'Pending private Pro video inputs')
    &&str_contains($moderation,'value="review_creator_video"')
    &&str_contains($moderation,'Authorize later private processing')
    &&str_contains($moderation,'it never approves performers or publishes content'),
    'no-store moderation UI separates processing authorization from publication');
$ok(str_contains($setup,'CreatorVideoSchema::migrate($pdo)')
    &&str_contains($health,'CreatorVideoSchema::VERSION')
    &&($contract['revision']??null)===19
    &&($contract['declared_migrations'][3]??null)===CreatorVideoSchema::VERSION,
    'setup, health and signed append-only database contract include m26');

$tmp=sys_get_temp_dir().'/ac-creator-video-'.bin2hex(random_bytes(8));
mkdir($tmp.'/storage/pro-video-work',0700,true);
chmod($tmp.'/storage/pro-video-work',0700);
$key=str_repeat('a',40);
$bytes="\0\0\0\x18ftypisom".str_repeat('V',1024);
$path=$tmp.'/storage/pro-video-work/'.$key.'.mp4';
file_put_contents($path,$bytes);chmod($path,0600);
$custody=new PrivateVideoIntakeStorage($tmp);
if (DIRECTORY_SEPARATOR==='/') {
    $ok($custody->matches($key,strlen($bytes),hash('sha256',$bytes)),
        'exact owner-only MP4 bytes pass processing-authorization custody check');
    file_put_contents($path,$bytes.'changed');chmod($path,0600);
    $ok(!$custody->matches($key,strlen($bytes),hash('sha256',$bytes)),
        'changed private MP4 bytes fail processing-authorization custody check');
}
unlink($path);rmdir($tmp.'/storage/pro-video-work');rmdir($tmp.'/storage');rmdir($tmp);

echo "Passed {$checks} private creator video intake boundary checks.\n";
