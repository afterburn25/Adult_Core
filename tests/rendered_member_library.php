<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Membership\MemberLibrary;
use AdultCore\UI\Layout;

$items=[];
for($index=12;$index>=1;$index--){
    $items[]=[
        'id'=>100+$index,
        'title'=>sprintf('Authorized story collection %02d',$index),
        'visibility'=>$index%3===0?'paid':'members',
    ];
}

echo Layout::member('Private member library',
    '<p>Only approved content authorized for your account appears here. '
    .'Unverified or unpublished content is never listed.</p>'
.MemberLibrary::render($items,false,88,false,'story','all',[
        'favorites'=>[112=>true],
        'collections'=>[['id'=>3,'name'=>'Weekend list']],
        'csrf'=>'fixture-token',
    ])
    .'<p><a href="/members">Back to your account</a></p>',false,false,true);
