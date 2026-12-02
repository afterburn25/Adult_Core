<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';

if(PHP_SAPI!=='cli')exit(64);
$detail=['id'=>23,'title'=>'Synthetic private gallery','media'=>[
    ['id'=>42,'mime_type'=>'application/vnd.apple.mpegurl']
]];
echo \AdultCore\UI\Layout::member('Private gallery',
    \AdultCore\Membership\MemberLibrary::renderDetail($detail,true),true);
