<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;

/** Pure AWS Signature Version 4 construction for path-style S3 requests. */
final class S3RequestSigner
{
    public function __construct(
        private readonly string $host,
        private readonly string $region,
        private readonly string $bucket,
        #[\SensitiveParameter] private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey
    ) {
        RemoteBackupConfig::validateEndpoint($host,$region,$bucket,$accessKey,$secretKey);
    }

    public function __debugInfo():array
    {
        return ['host'=>$this->host,'region'=>$this->region,'bucket'=>$this->bucket,
            'accessKey'=>'[redacted]','secretKey'=>'[redacted]'];
    }

    public function __serialize():array
    {
        throw new RuntimeException('Remote backup credentials cannot be serialized.');
    }

    public function __unserialize(array $data):void
    {
        throw new RuntimeException('Remote backup credentials cannot be unserialized.');
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $headers
     * @return array{method:string,url:string,host:string,headers:array<string,string>}
     */
    public function sign(
        string $method,string $key,array $query,array $headers,string $payloadSha256,\DateTimeImmutable $now
    ):array {
        if(!in_array($method,['GET','PUT','POST','DELETE'],true)
            ||($key!==''&&!self::validKey($key))||preg_match('/^[a-f0-9]{64}$/D',$payloadSha256)!==1){
            throw new RuntimeException('Invalid remote backup request.');
        }
        $canonicalQuery=[];
        foreach($query as $name=>$value){
            if(!is_string($name)||!is_string($value)||preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/D',$name)!==1
                ||strlen($value)>1024||preg_match('/[\x00-\x20\x7f]/',$value)){
                throw new RuntimeException('Invalid remote backup request query.');
            }
            $canonicalQuery[rawurlencode($name)]=rawurlencode($value);
        }
        ksort($canonicalQuery,SORT_STRING);
        $queryString=implode('&',array_map(
            static fn(string $name,string $value):string=>$name.'='.$value,
            array_keys($canonicalQuery),array_values($canonicalQuery)
        ));
        $uri='/'.rawurlencode($this->bucket).'/'.($key===''?'':implode('/',array_map('rawurlencode',explode('/',$key))));
        $utc=$now->setTimezone(new \DateTimeZone('UTC'));
        $stamp=$utc->format('Ymd\THis\Z');$date=$utc->format('Ymd');
        $signedHeaders=['host'=>$this->host,'x-amz-content-sha256'=>$payloadSha256,'x-amz-date'=>$stamp];
        foreach($headers as $name=>$value){
            $lower=strtolower($name);
            if(!is_string($name)||!is_string($value)||preg_match('/^[a-z0-9-]{1,63}$/D',$lower)!==1
                ||in_array($lower,['authorization','host','x-amz-content-sha256','x-amz-date'],true)
                ||trim($value)!==$value||preg_match('/[\r\n\0]/',$value)){
                throw new RuntimeException('Invalid remote backup request header.');
            }
            $signedHeaders[$lower]=preg_replace('/[ \t]+/',' ',$value)??$value;
        }
        ksort($signedHeaders,SORT_STRING);
        $canonical='';
        foreach($signedHeaders as $name=>$value)$canonical.=$name.':'.$value."\n";
        $names=implode(';',array_keys($signedHeaders));
        $request=$method."\n".$uri."\n".$queryString."\n".$canonical."\n".$names."\n".$payloadSha256;
        $scope=$date.'/'.$this->region.'/s3/aws4_request';
        $toSign="AWS4-HMAC-SHA256\n".$stamp."\n".$scope."\n".hash('sha256',$request);
        $keyMaterial=hash_hmac('sha256',$date,'AWS4'.$this->secretKey,true);
        foreach([$this->region,'s3','aws4_request'] as $step)$keyMaterial=hash_hmac('sha256',$step,$keyMaterial,true);
        $signedHeaders['authorization']='AWS4-HMAC-SHA256 Credential='.$this->accessKey.'/'.$scope
            .', SignedHeaders='.$names.', Signature='.hash_hmac('sha256',$toSign,$keyMaterial);
        return ['method'=>$method,'url'=>'https://'.$this->host.$uri.($queryString===''?'':'?'.$queryString),
            'host'=>$this->host,'headers'=>$signedHeaders];
    }

    public static function validKey(string $key):bool
    {
        return strlen($key)>=1&&strlen($key)<=1024
            &&preg_match('~^(?!/)(?!.*//)(?!.*(?:^|/)\.\.?(?:/|$))[A-Za-z0-9._/-]+$~D',$key)===1;
    }
}
