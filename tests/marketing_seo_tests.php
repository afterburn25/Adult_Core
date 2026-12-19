<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\UI\Layout;
use AdultCore\Website\PageSeo;
use AdultCore\Website\PageSeoSchema;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $okay,string $message)use(&$checks):void{
    if(!$okay)throw new RuntimeException('Marketing SEO: '.$message);++$checks;
};
$reject=static function(callable $operation,string $message)use($check):void{
    try{$operation();$okay=false;}catch(Throwable){$okay=true;}$check($okay,$message);
};

$draft=PageSeo::normalize([
    'meta_title'=>'Private screening updates','meta_description'=>'A deliberately public description for this published page.',
    'social_title'=>'Private screening updates','social_description'=>'A bounded social summary for public visitors.',
    'indexable'=>'1',
]);
$check($draft['indexable']===true&&$draft['meta_title']==='Private screening updates','bounded metadata canonicalizes');
$reject(static fn()=>PageSeo::normalize($draft+['url'=>'https://evil.example']),'unknown URL field rejected');
foreach(['<script>alert(1)</script>',"bad\nheader"] as $unsafe){
    $reject(static fn()=>PageSeo::normalize(array_replace($draft,['meta_title'=>$unsafe])),'markup/control title rejected');
}
$reject(static fn()=>PageSeo::normalize(array_replace($draft,['meta_description'=>'short'])),'short nonempty description rejected');

$presentation=PageSeo::presentation('Creator.Example','about','About the creator',$draft);
$check($presentation['canonical']==='https://creator.example/p/about'
    &&$presentation['og_url']===$presentation['canonical']&&$presentation['robots']==='index,follow',
    'canonical public URL derives only from normalized licensed hostname');
$home=PageSeo::presentation('creator.example','home','Welcome',null);
$check($home['canonical']==='https://creator.example/'&&$home['title']==='Welcome'&&$home['description']==='',
    'unconfigured published homepage retains compatible safe defaults');
$literal=PageSeo::presentation('creator.example','home','Hello <studio>',null);
$literalHtml=Layout::site('Hello <studio>','Public body',[],'Creator Site',false,['seo_metadata'=>$literal],true,'home');
$check($literal['robots']==='index,follow'
    &&str_contains($literalHtml,'<title>Hello &lt;studio&gt;</title>')
    &&str_contains($literalHtml,'<meta name="robots" content="index,follow">')
    &&str_contains($literalHtml,'<meta property="og:title" content="Hello &lt;studio&gt;">'),
    'legal literal CMS title characters are escaped without contradicting indexing metadata');
$closed=PageSeo::presentation('creator.example','about','About',null,true);
$check($closed['robots']==='noindex,nofollow','corrupt optional SEO state can fail closed without changing content');
$reject(static fn()=>PageSeo::presentation('evil.example/path','home','Welcome',null),'licensed hostname path rejected');

$html=Layout::site('CMS title','Public body',[],'Creator Site',false,['seo_metadata'=>$presentation],false,'about');
$check(str_contains($html,'<title>Private screening updates</title>')
    &&str_contains($html,'<meta name="description" content="A deliberately public description for this published page.">')
    &&str_contains($html,'<link rel="canonical" href="https://creator.example/p/about">')
    &&str_contains($html,'<meta property="og:type" content="website">')
    &&str_contains($html,'<meta name="twitter:card" content="summary">')
    &&str_contains($html,'<meta name="twitter:title" content="Private screening updates">')
    &&str_contains($html,'<meta name="twitter:description" content="A bounded social summary for public visitors.">'),
    'public shell renders bounded search and social metadata');
$invalid=$presentation;$invalid['canonical']='https://evil.example/<script>';
$safe=Layout::site('CMS title','Public body',[],'Creator Site',false,['seo_metadata'=>$invalid],false,'about');
$check(str_contains($safe,'<meta name="robots" content="noindex,nofollow">')
    &&!str_contains($safe,'evil.example'),'layout rejects malformed metadata as a complete unit');

$controller=(string)file_get_contents($root.'/src/Http/PageSeoController.php');
$discovery=(string)file_get_contents($root.'/src/Http/PublicDiscoveryController.php');
$front=(string)file_get_contents($root.'/public/index.php');
$public=(string)file_get_contents($root.'/src/Website/PublicSite.php');
$layout=(string)file_get_contents($root.'/src/UI/Layout.php');
$check(str_contains($controller,"RolePolicy::allows(\$admin['role'],'site.settings.manage')")
    &&str_contains($controller,'AdminSession::csrfValid')&&str_contains($controller,'PageSeo::PUBLISH_CONFIRMATION'),
    'manager permission CSRF and typed publication remain explicit');
$check(str_contains($discovery,'Disallow: /admin/')&&str_contains($discovery,'Disallow: /members/')
    &&str_contains($discovery,'Disallow: /media/')&&str_contains($discovery,'Disallow: /video/')
    &&str_contains($discovery,'Disallow: /downloads/')&&str_contains($discovery,'Disallow: /webhooks/')
    &&!str_contains($discovery,'HTTP_HOST')&&!str_contains($discovery,'HTTP_X_FORWARDED'),
    'discovery routes exclude protected families and never trust request host headers');
$check(str_contains($front,"['/sitemap.xml','/robots.txt']")
    &&str_contains($public,'publishedForPage')&&str_contains($public,"header('X-Robots-Tag: '")
    &&str_contains($layout,"['group'=>'MARKETING','url'=>'/admin/marketing/seo'"),
    'public and administrator route topology is wired');

$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=null;foreach($registry['migrations']??[] as $candidate)if(($candidate['id']??null)===PageSeoSchema::VERSION)$entry=$candidate;
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations'],-2)===[PageSeoSchema::VERSION,'m47_design_image_retirement_journal_v1'],
    'signed database contract retains m46 before m47');
$check(($entry['path']??null)==='src/Website/PageSeoSchema.php'
    &&($entry['sha256']??null)===hash_file('sha256',$root.'/src/Website/PageSeoSchema.php')
    &&($entry['verify_forward']??null)==='verifyForward'&&($entry['rollback']??null)==='rollback',
    'signed migration registry binds exact m46 lifecycle source');

echo "Passed {$checks} marketing SEO checks.\n";
