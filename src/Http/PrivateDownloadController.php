<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use AdultCore\Member\MemberSession;
use AdultCore\Pro\DownloadRangeRequest;
use AdultCore\Pro\PrivateVideoDelivery;
use Throwable;

/**
 * Default-off HTTP boundary for explicitly bounded purchased MP4 downloads.
 * The registered route remains indistinguishable from absent until a private
 * site-owned activation record selects one reviewed provider namespace.
 */
final class PrivateDownloadController
{
    public function __construct(
        private readonly string $root,
        private readonly ?string $approvedProvider = null
    ) {}

    public function handle(string $path,string $method): void
    {
        header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Referrer-Policy: no-referrer');

        // A disabled endpoint must not disclose object existence or size.
        http_response_code(404);
        if($this->approvedProvider===null
            ||preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$this->approvedProvider)!==1)return;
        if($method!=='GET'){
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        if(!InstallInput::secureRequest($_SERVER)){
            http_response_code(403);
            return;
        }
        $range=$_SERVER['HTTP_RANGE']??null;
        $conditional=false;
        foreach(['HTTP_IF_RANGE','HTTP_IF_MATCH','HTTP_IF_NONE_MATCH',
            'HTTP_IF_MODIFIED_SINCE','HTTP_IF_UNMODIFIED_SINCE'] as $name){
            if(isset($_SERVER[$name]))$conditional=true;
        }
        if(!is_string($range))return;
        $request=DownloadRangeRequest::parse($path,$method,$range,$conditional);
        if($request===null)return;
        try{
            $https=in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1'],true);
            MemberSession::start($this->root,$https);
            $member=MemberSession::id();$generation=MemberSession::generation();
            if($member===null||$generation===null)return;
            $delivery=new PrivateVideoDelivery($this->root,Connection::open($this->root),true,false,
                $this->approvedProvider);
            $delivery->deliverPurchasedRange($request['asset_id'],$member,$generation,
                $request['start'],$request['end'],
                static function(string $bytes,int $offset,int $total,string $digest)use($request):void{
                    $length=strlen($bytes);
                    if($offset!==$request['start']||$length!==$request['end']-$offset+1
                        ||$total<=$request['end']||preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)throw new \RuntimeException('Invalid verified range response.');
                    // Metadata and bytes are disclosed only after the complete
                    // range and current member authorization have been verified.
                    http_response_code(206);
                    header('Content-Type: video/mp4');
                    header('Content-Disposition: attachment; filename="protected-video.mp4"');
                    header('Accept-Ranges: bytes');
                    header('Content-Range: bytes '.$offset.'-'.$request['end'].'/'.$total);
                    header('Content-Length: '.$length);
                    header('X-AC-Download-SHA256: '.$digest);
                    echo $bytes;
                });
        }catch(Throwable){
            // No 416 with total object length, no provider URL and no error
            // details. The delivery emitter is not called on failure.
            http_response_code(404);
        }
    }
}
