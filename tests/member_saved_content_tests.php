<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Member\MemberCollectionsSchema;
use AdultCore\Membership\MemberLibrary;
use AdultCore\Membership\MemberSavedContent;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{
    if(!$ok)throw new RuntimeException($message);++$checks;
};

$schema=(string)file_get_contents($root.'/src/Member/MemberCollectionsSchema.php');
$service=(string)file_get_contents($root.'/src/Membership/MemberSavedContent.php');
$controller=(string)file_get_contents($root.'/src/Http/MemberController.php');
$routes=(string)file_get_contents($root.'/public/index.php');
$registry=json_decode((string)file_get_contents(
    $root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=null;
foreach (($registry['migrations']??[]) as $candidate) {
    if (($candidate['id']??null)===MemberCollectionsSchema::VERSION) {$entry=$candidate;break;}
}

$check(MemberCollectionsSchema::VERSION==='m37_member_favorites_collections_v1',
    'stable member saved-content migration identity');
$check(is_array($entry)&&$entry['id']===MemberCollectionsSchema::VERSION
    &&$entry['path']==='src/Member/MemberCollectionsSchema.php'
    &&hash_equals($entry['sha256'],hash('sha256',str_replace("\r\n","\n",$schema)))
    &&$entry['verify_forward']==='verifyForward'&&$entry['rollback']==='rollback'
    &&$entry['verify_rollback']==='verifyRollback',
    'signed migration registry binds exact reversible schema source');
$check(str_contains($schema,'ON DELETE CASCADE')
    &&!str_contains($schema,'title VARCHAR')&&!str_contains($schema,'private_storage_key'),
    'saved schema stores references without private content metadata');
$check(str_contains($service,'WHERE id=? AND user_id=?')
    &&str_contains($service,'c.user_id=?')
    &&substr_count($service,'$this->authorized($memberId,$id)')>=2,
    'collection ownership and pre/post output entitlement checks remain server-side');
$check(str_contains($controller,'MemberSession::csrfValid')
    &&str_contains($controller,"'favorite'")
    &&str_contains($controller,"'remove_collection'")
    &&str_contains($routes,"'/members/saved'"),
    'authenticated CSRF-bound saved-content route is installed');

$controls=MemberSavedContent::renderControls(41,true,[
    ['id'=>7,'name'=>'Trips <private>'],
],'csrf<&','library');
$check(str_contains($controls,'action="/members/saved"')
    &&str_contains($controls,'aria-pressed="true"')
    &&str_contains($controls,'Trips &lt;private&gt;')
    &&!str_contains($controls,'csrf<&'),
    'keyboard-native save controls escape member labels and CSRF values');

$library=MemberLibrary::render([
    ['id'=>41,'title'=>'Authorized <story>','visibility'=>'members'],
],false,null,false,null,'all',[
    'favorites'=>[41=>true],
    'collections'=>[['id'=>7,'name'=>'Trips <private>']],
    'csrf'=>'test-token',
]);
$check(str_contains($library,'Authorized &lt;story&gt;')
    &&str_contains($library,'Remove favorite')
    &&str_contains($library,'Choose a saved collection'),
    'authorized library cards expose labeled save controls');

$page=MemberSavedContent::renderPage([
    'favorites'=>[['id'=>41,'title'=>'Authorized <story>','visibility'=>'members']],
    'collections'=>[['id'=>7,'name'=>'Trips <private>','items'=>[]]],
],'test-token','Updated <now>');
$check(str_contains($page,'role="status">Updated &lt;now&gt;')
    &&str_contains($page,'Trips &lt;private&gt;')
    &&str_contains($page,'No currently authorized content is saved here.')
    &&str_contains($page,'aria-label="New name for Trips &lt;private&gt;"'),
    'responsive saved page has escaped status, labels and empty state');

echo "Passed {$checks} member favorites and collections boundary checks.\n";
