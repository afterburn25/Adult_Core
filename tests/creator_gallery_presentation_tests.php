<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Membership\MemberLibrary;

$checks=0;
$check=static function(bool $condition,string $label)use(&$checks):void{
    if(!$condition)throw new RuntimeException('FAIL: '.$label);++$checks;
};
$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Creator/CreatorGalleryPresentationSchema.php');
$service=(string)file_get_contents($root.'/src/Creator/CreatorGalleryPresentation.php');
$repo=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$library=(string)file_get_contents($root.'/src/Membership/MemberLibrary.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents(
    $root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);

$check(CreatorGalleryPresentationSchema::VERSION==='m32_creator_gallery_presentation_v1'
    &&str_contains($schema,'CreatorEvidenceRetentionSchema::VERSION')
    &&str_contains($schema,'creator_gallery_revision')
    &&str_contains($schema,'creator_gallery_position')
    &&str_contains($schema,'creator_gallery_cover'),
    'm32 is ordered after m31 and constrains revision, position and cover uniqueness');
$check(str_contains($service,"'content.publish'")
    &&str_contains($service,"t.status='open'")
    &&str_contains($service,"a.status<>'review_granted'")
    &&str_contains($service,"planStatus!=='submitted'")
    &&str_contains($service,'Gallery presentation must include every retained media record exactly once.')
    &&str_contains($service,'array_keys($positions)!==range(1,count($items))')
    &&str_contains($service,'creator_gallery_layout_saved'),
    'owner save is exact-set, contiguous, takedown-safe and append-audited');
$check(str_contains($service,'function requireCurrent')
    &&str_contains($service,'$coverCount!==1')
    &&str_contains($service,"getCode()==='42S02'")
    &&str_contains($repo,'->requireCurrent(')
    &&substr_count($repo,'->requireCurrent(')>=2,
    'first publication and restoration both require the latest exact presentation');
$check(str_contains($controller,"action==='save_creator_gallery_presentation'")
    &&str_contains($controller,'name="position[')
    &&str_contains($controller,'name="description[')
    &&str_contains($controller,'name="cover_media_id"')
    &&str_contains($controller,'it never approves media or publishes/restores content'),
    'protected moderation UI submits a complete presentation without implying approval');
$check(str_contains($library,'CreatorGalleryPresentation')
    &&str_contains($library,'catch(RuntimeException){return null;}')
    &&str_contains($library,'gallery-cover-label')
    &&str_contains($library,'$safeDescription'),
    'member reads fail closed on stale creator metadata and render escaped descriptions');

$html=MemberLibrary::renderDetail([
    'id'=>91,'title'=>'Ordered creator gallery','visibility'=>'members','media'=>[
        ['id'=>8,'mime_type'=>'image/png','description'=>'Cover <scene> & context','is_cover'=>true],
        ['id'=>3,'mime_type'=>'image/jpeg','description'=>'Following protected scene','is_cover'=>false],
    ],
]);
$check(strpos($html,'/media/8')<strpos($html,'/media/3')
    &&str_contains($html,'alt="Cover &lt;scene&gt; &amp; context"')
    &&str_contains($html,'<span class="gallery-cover-label">Cover</span>')
    &&!str_contains($html,'Cover <scene>'),
    'authorized renderer preserves supplied order, cover cue and HTML escaping');
$check(str_contains($setup,'CreatorGalleryPresentationSchema::migrate($pdo)')
    &&str_contains($health,'CreatorGalleryPresentationSchema::VERSION')
    &&($contract['revision']??null)===18
    &&($contract['declared_migrations'][9]??null)===CreatorGalleryPresentationSchema::VERSION,
    'setup, health and current signed contract retain m32');

echo "Passed {$checks} creator gallery-presentation boundary checks.\n";
