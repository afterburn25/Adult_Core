<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\UI\Dashboard;
use AdultCore\UI\Layout;

if (PHP_SAPI!=='cli' || count($argv)!==1) exit(64);

$guide=['completed'=>2,'total'=>5,'steps'=>[
    ['title'=>'Review database setup','description'=>'The latest declared local release migration is recorded.','url'=>'/admin/setup','action'=>'Review setup','complete'=>true],
    ['title'=>'Protect your administrator account','description'=>'Authenticator MFA is enrolled for this signed-in account.','url'=>'/admin/security','action'=>'Review security','complete'=>true],
    ['title'=>'Prepare the public homepage','description'=>'Edit and explicitly publish the homepage when its copy is ready.','url'=>'/admin/pages','action'=>'Open pages','complete'=>false],
    ['title'=>'Stage membership labels','description'=>'Create a local tier label without enabling sales or member access.','url'=>'/admin/tiers','action'=>'Create a tier','complete'=>false],
    ['title'=>'Configure account email','description'=>'Configure the private email transport used for confirmation and recovery.','url'=>'/admin/email','action'=>'Configure email','complete'=>false],
]];
$dashboard=Dashboard::render('Example Private Studio','lite',18,
    ['id'=>1,'email'=>'owner@example.test','role'=>'owner'],
    ['pending_members'=>4,'draft_pages'=>2,'open_reports'=>1,'submitted_plans'=>3],$guide);
echo Layout::admin('Dashboard',$dashboard,'/admin',str_repeat('a',64),'lite','owner');
