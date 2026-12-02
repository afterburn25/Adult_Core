<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';
use AdultCore\Billing\WebhookInbox;
use AdultCore\Pro\JobEnvelope;
use AdultCore\Pro\DownloadRangeRequest;
use AdultCore\Theme\ThemeAssets;
$checks=0;
function ensure(bool $condition,string $msg):void{global $checks;if(!$condition)throw new RuntimeException($msg);$checks++;}
$secret=str_repeat('k',32);
$body='{"event":"paid"}';$signature=hash_hmac('sha256',$body,$secret);
ensure(WebhookInbox::verifyHmac($body,$signature,$secret),'Valid HMAC');
ensure(!WebhookInbox::verifyHmac($body.' ', $signature,$secret),'Modified HMAC body');
ensure(!WebhookInbox::verifyHmac($body,$signature,'short'),'Weak secret');
$env=JobEnvelope::create('job-0000001','video.transcode',['asset_id'=>4],$secret);
ensure(JobEnvelope::verify($env,$secret),'Valid Pro job');
$env['data']['payload']['asset_id']=999;
ensure(!JobEnvelope::verify($env,$secret),'Tampered Pro job');
$env=JobEnvelope::create('job-0000002','video.thumbnail',[],$secret);
ensure(!JobEnvelope::verify($env,$secret,time()+999),'Expired Pro job');
try{JobEnvelope::create('job-0000003','shell.exec',[],$secret);throw new RuntimeException('Unsupported job accepted');}catch(RuntimeException $e){ensure($e->getMessage()==='Unsupported job envelope.','Rejected unsupported job type');}
ensure((new ThemeAssets(dirname(__DIR__)))->css('lite',[])===null,'No theme enabled');
$path='/downloads/42/video.mp4';
ensure(DownloadRangeRequest::parse($path,'GET','bytes=0-0')===['asset_id'=>42,'start'=>0,'end'=>0],'Single byte range');
ensure(DownloadRangeRequest::parse($path,'GET','bytes=4194300-4194307')===['asset_id'=>42,'start'=>4194300,'end'=>4194307],'Cross-chunk range');
ensure(DownloadRangeRequest::parse($path,'GET','bytes=0-4194303')!==null,'Maximum bounded range');
ensure(DownloadRangeRequest::parse($path,'GET','bytes=67108863-67108863')!==null,'Last possible object byte');
foreach([null,'','bytes=0-','bytes=-10','bytes=0-1,4-5','bytes=0-4194304',
    'bytes=10-9','bytes=00-1','bytes=0-01','bytes=0-99999999999999999999999',
    'bytes=67108864-67108864','Bytes=0-1','bytes=+0-1',"bytes=0-1\n",
    'bytes =0-1','bytes=0-1 ','items=0-1'] as $range){
    ensure(DownloadRangeRequest::parse($path,'GET',$range)===null,'Invalid or unbounded range refused');
}
foreach(['/downloads/0/video.mp4','/downloads/042/video.mp4','/downloads/42/../video.mp4',
    '/downloads/42/video.mp4?key=test','/downloads/42/video%2emp4','/downloads/9999999999999999999/video.mp4'] as $badPath){
    ensure(DownloadRangeRequest::parse($badPath,'GET','bytes=0-1')===null,'Noncanonical download path refused');
}
ensure(DownloadRangeRequest::parse($path,'HEAD','bytes=0-1')===null,'HEAD refused');
ensure(DownloadRangeRequest::parse($path,'POST','bytes=0-1')===null,'POST refused');
ensure(DownloadRangeRequest::parse($path,'GET','bytes=0-1',true)===null,'Conditional request refused');
ensure(\AdultCore\Membership\PurchasedDownloadControls::render(42)==='','Purchase download controls default off');
ensure(\AdultCore\Membership\PurchasedDownloadControls::render(0,true)==='','Invalid asset has no control');
$controls=\AdultCore\Membership\PurchasedDownloadControls::render(42,true);
ensure(str_contains($controls,'data-private-download="/downloads/42/video.mp4"')
    &&str_contains($controls,'role="status"')&&str_contains($controls,'aria-live="polite"')
    &&substr_count($controls,' disabled')===3,'Accessible controls initially disabled');
echo "Passed $checks advanced foundation tests.\n";
