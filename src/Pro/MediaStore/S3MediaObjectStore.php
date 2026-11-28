<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use RuntimeException;

/**
 * Read-only S3-compatible private object adapter. Operator-configured public
 * HTTPS endpoint, static restricted credentials, path-style addressing.
 * No public links, bucket listing, upload, redirects or anonymous access.
 */
final class S3MediaObjectStore implements MediaObjectStore
{
    public function __construct(
        private readonly string $host,
        private readonly string $region,
        private readonly string $bucket,
        #[\SensitiveParameter] private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey
    ){
        if(strlen($host)>253||preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)!==1
            ||preg_match('/^[a-z0-9-]{1,40}$/D',$region)!==1
            ||preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D',$bucket)!==1
            ||preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$accessKey)!==1
            ||strlen($secretKey)<16||strlen($secretKey)>256||preg_match('/[\x00-\x20\x7f]/',$secretKey))
            throw new RuntimeException('Invalid private S3 storage configuration.');
    }

    /** Keep accidental object dumps from exposing static credentials. */
    public function __debugInfo():array
    {
        return ['host'=>$this->host,'region'=>$this->region,'bucket'=>$this->bucket,
            'accessKey'=>'[redacted]','secretKey'=>'[redacted]'];
    }

    /** Provider instances contain secrets and must never be serialized. */
    public function __serialize():array
    {
        throw new RuntimeException('Private storage providers cannot be serialized.');
    }

    public function __unserialize(array $data):void
    {
        throw new RuntimeException('Private storage providers cannot be unserialized.');
    }

    /** Pure Signature V4 request construction; never log the returned headers. */
    public function signedRequest(string $key,int $offset,int $length,\DateTimeImmutable $now):array
    {
        MediaObjectKey::assertValid($key,$offset,$length);
        $utc=$now->setTimezone(new \DateTimeZone('UTC'));
        $stamp=$utc->format('Ymd\THis\Z');$date=$utc->format('Ymd');
        $path='/'.$this->bucket.'/'.$key;
        $range='bytes='.$offset.'-'.($offset+$length-1);
        $empty=hash('sha256','');
        $headers=['host'=>$this->host,'range'=>$range,'x-amz-content-sha256'=>$empty,'x-amz-date'=>$stamp];
        $canonical='';
        foreach($headers as $name=>$value)$canonical.=$name.':'.$value."\n";
        $signed=implode(';',array_keys($headers));
        $request="GET\n".$path."\n\n".$canonical."\n".$signed."\n".$empty;
        $scope=$date.'/'.$this->region.'/s3/aws4_request';
        $toSign="AWS4-HMAC-SHA256\n".$stamp."\n".$scope."\n".hash('sha256',$request);
        $k=hash_hmac('sha256',$date,'AWS4'.$this->secretKey,true);
        foreach([$this->region,'s3','aws4_request'] as $step)$k=hash_hmac('sha256',$step,$k,true);
        $headers['authorization']='AWS4-HMAC-SHA256 Credential='.$this->accessKey.'/'.$scope
            .', SignedHeaders='.$signed.', Signature='.hash_hmac('sha256',$toSign,$k);
        return ['url'=>'https://'.$this->host.$path,'headers'=>$headers];
    }

    public function read(string $key,int $offset,int $length):string
    {
        $request=$this->signedRequest($key,$offset,$length,new \DateTimeImmutable('now'));
        if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL is required for remote storage.');
        // Only globally routable IPv4 endpoints in this initial adapter.
        // Pin the resolved address for TLS/HTTP to avoid DNS re-resolution.
        $ips=@gethostbynamel($this->host);
        if(!is_array($ips)||$ips===[])throw new RuntimeException('Private storage endpoint unavailable.');
        foreach($ips as $ip){
            if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)===false)
                throw new RuntimeException('Private or reserved storage endpoint refused.');
        }
        $body='';$received=[];$headerBytes=0;$invalid=false;
        $headers=[];
        foreach($request['headers'] as $name=>$value)$headers[]=$name.': '.$value;
        $ch=curl_init($request['url']);
        if($ch===false)throw new RuntimeException('Cannot initialize private storage request.');
        try{
            $ok=curl_setopt_array($ch,[
                CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',
                CURLOPT_RESOLVE=>[$this->host.':443:'.$ips[0]],CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,
                CURLOPT_HTTP_CONTENT_DECODING=>false,CURLOPT_RETURNTRANSFER=>false,
                CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$received,&$headerBytes,&$invalid):int{
                    $headerBytes+=strlen($line);
                    if($headerBytes>16384){$invalid=true;return 0;}
                    if(str_starts_with($line,'HTTP/')){$received=[];return strlen($line);}
                    if(str_contains($line,':')){
                        [$name,$value]=explode(':',$line,2);$name=strtolower(trim($name));
                        if(in_array($name,['content-range','content-length','content-encoding'],true)){
                            if(isset($received[$name])){$invalid=true;return 0;}
                            $received[$name]=trim($value);
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body,$length,&$invalid):int{
                    if(strlen($body)+strlen($chunk)>$length){$invalid=true;return 0;}
                    $body.=$chunk;return strlen($chunk);
                },
            ]);
            if(!$ok||curl_exec($ch)===false||$invalid||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==206
                ||strlen($body)!==$length||($received['content-length']??null)!==(string)$length
                ||(isset($received['content-encoding'])&&strtolower($received['content-encoding'])!=='identity')
                ||!preg_match('/^bytes ([0-9]+)-([0-9]+)\/([0-9]+)$/D',$received['content-range']??'',$m)
                ||$m[1]!==(string)$offset||$m[2]!==(string)($offset+$length-1)
                ||strlen($m[3])>18||(int)$m[3]<$offset+$length)
                throw new RuntimeException('Remote private object range could not be verified.');
            return $body;
        }finally{curl_close($ch);}
    }
}
