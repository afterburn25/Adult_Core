<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoJobSchema;

$checks=0;
$ok=static function(bool $value,string $message)use(&$checks):void{
    if(!$value)throw new RuntimeException('Creator video job boundary: '.$message);
    ++$checks;
};
$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Creator/CreatorVideoJobSchema.php');
$queue=(string)file_get_contents($root.'/src/Creator/CreatorVideoJobQueue.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$ok(CreatorVideoJobSchema::VERSION==='m27_creator_video_job_claims_v1'
    &&str_contains($schema,'CreatorVideoSchema::VERSION')
    &&str_contains($schema,"status IN ('queued','processing','failed')")
    &&str_contains($schema,'attempts BETWEEN 0 AND 3')
    &&str_contains($schema,'FOREIGN KEY (video_input_id)')
    &&str_contains($schema,'FOREIGN KEY (queued_by)'),
    'm27 is additive, ordered, bounded and foreign-key constrained');
$ok(str_contains($queue,"RolePolicy::allows(\$role,'content.publish')")
    &&str_contains($queue,"v.status='authorized'")
    &&str_contains($queue,"d.status AS plan_status")
    &&str_contains($queue,"\$row['plan_status']!=='submitted'")
    &&str_contains($queue,"c.visibility")
    &&str_contains($queue,'JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id'),
    'owner queueing rechecks authorization, submission and exact ownership bridge');
$ok(str_contains($queue,'public function queueablePage')
    &&str_contains($moderation,'name="action" value="queue_creator_video"')
    &&str_contains($moderation,'Queue exact private input')
    &&str_contains($moderation,'CreatorVideoJobSchema::installed($pdo)')
    &&str_contains($moderation,"RolePolicy::allows(\$this->currentRole,'content.publish')"),
    'protected moderation UI exposes queueing only to a current publisher after m27');
$ok(str_contains($queue,'$storage->matches(')
    &&str_contains($queue,"edition='pro'")
    &&str_contains($queue,"status='queued'")
    &&str_contains($queue,"status='processing'")
    &&str_contains($queue,'bin2hex(random_bytes(32))')
    &&str_contains($queue,"hash('sha256',\$token)"),
    'queue and claim rehash exact Pro bytes and persist only a random claim-token digest');
$ok(str_contains($queue,"PHP_SAPI!=='cli'")
    &&str_contains($queue,'ORDER BY id ASC LIMIT 1 FOR UPDATE')
    &&str_contains($queue,'attempts=attempts+1')
    &&str_contains($queue,'attempts<3'),
    'claim is console-only, serialized, deterministic and bounded');
$ok(str_contains($queue,"status='failed'")
    &&str_contains($queue,'hash_equals($expected,hash(')
    &&str_contains($queue,'Creator video retry limit reached.')
    &&str_contains($queue,"claim_token_sha256=NULL")
    &&!str_contains($queue,"status='done'")
    &&!str_contains($queue,'INSERT INTO ac_media')
    &&!str_contains($queue,"status='published'"),
    'failure recovery is token-bound and bounded with no success, media or publication shortcut');
$ok(str_contains($queue,"'creator_video_job_queued'")
    &&str_contains($queue,'no processing, asset, approval or publication occurred.'),
    'queue audit truthfully records only private claim eligibility');
$ok(str_contains($setup,'CreatorVideoJobSchema::migrate($pdo)')
    &&str_contains($health,'CreatorVideoJobSchema::VERSION')
    &&($contract['revision']??null)===12
    &&($contract['declared_migrations'][4]??null)===CreatorVideoJobSchema::VERSION,
    'setup, health and signed append-only database contract include m27');

echo "Passed {$checks} private creator video job claim checks.\n";
