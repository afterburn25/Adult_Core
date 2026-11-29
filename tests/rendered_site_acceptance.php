<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\UI\Layout;
use AdultCore\Design\ThemeCatalog;
if(PHP_SAPI!=='cli'||count($argv)!==2)exit(64);
$theme=$argv[1];
if(!isset(ThemeCatalog::THEMES[$theme]))exit(64);
$menu=[['slug'=>'about','title'=>'About','children'=>[['slug'=>'contact','title'=>'Contact']]],
       ['slug'=>'information','title'=>'Information']];
echo Layout::site('Welcome to the fixture','Synthetic informational text.',$menu,'Example Studio',false,
    ['theme_key'=>$theme],false, 'contact');
