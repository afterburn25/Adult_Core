<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;

/** Minimal private S3 API client used only by the encrypted backup vault. */
final class S3BackupClient
{
    private const MAX_OBJECT_BYTES=5497558138880;
    private readonly S3RequestSigner $signer;
    private readonly S3BackupTransport $transport;

    /** @param array<string,mixed> $config */
    public function __construct(private readonly array $config,?S3BackupTransport $transport=null)
    {
        RemoteBackupConfig::validate($config);
        $this->signer=new S3RequestSigner($config['host'],$config['region'],$config['bucket'],
            $config['access_key'],$config['secret_key']);
        $this->transport=$transport??new PinnedHttpsS3Transport($config['timeout_seconds']);
    }

    public function __debugInfo():array
    {
        return ['host'=>$this->config['host'],'region'=>$this->config['region'],'bucket'=>$this->config['bucket'],
            'prefix'=>$this->config['prefix'],'access_key'=>'[redacted]','secret_key'=>'[redacted]'];
    }

    public function __serialize():array{throw new RuntimeException('Remote backup clients cannot be serialized.');}
    public function __unserialize(array $data):void{throw new RuntimeException('Remote backup clients cannot be unserialized.');}

    public function putIfAbsent(string $key,string $value):bool
    {
        $response=$this->request('PUT',$key,[],['content-length'=>(string)strlen($value),'content-type'=>'application/octet-stream',
            'if-none-match'=>'*'],hash('sha256',$value),$value,null,null,1048576);
        if(in_array($response['status'],[409,412],true))return false;
        $this->expect($response,[200],'Remote vault lock could not be acquired.');return true;
    }

    public function getString(string $key,int $maximum=4096):string
    {
        $response=$this->request('GET',$key,[],[],hash('sha256',''),null,null,null,$maximum);
        $this->expect($response,[200],'Remote vault object could not be read.');return $response['body'];
    }

    public function delete(string $key):void
    {
        $response=$this->request('DELETE',$key,[],[],hash('sha256',''),null,null,null,1048576);
        $this->expect($response,[204,200],'Remote vault object could not be deleted.');
    }

    public function uploadMultipart(string $key,string $source,int $partSize=67108864):void
    {
        $size=@filesize($source);
        if(is_link($source)||!is_file($source)||!is_int($size)||$size<1||$size>self::MAX_OBJECT_BYTES
            ||$partSize<5242880||$partSize>5368709120)throw new RuntimeException('Remote backup upload source is invalid.');
        $partSize=max($partSize,(int)ceil($size/10000));
        if($partSize>5368709120||(int)ceil($size/$partSize)>10000)
            throw new RuntimeException('Remote backup upload exceeds multipart limits.');
        $created=$this->request('POST',$key,['uploads'=>''],['content-length'=>'0'],hash('sha256',''),'',null,null,1048576);
        $this->expect($created,[200],'Remote multipart upload could not start.');
        $uploadId=self::xmlValue($created['body'],'UploadId',1024);
        if($uploadId==='')throw new RuntimeException('Remote multipart upload returned no valid identifier.');
        $parts=[];
        try{
            for($offset=0,$number=1;$offset<$size;$offset+=$length,$number++){
                $length=min($partSize,$size-$offset);$digest=self::segmentHash($source,$offset,$length);
                $part=$this->request('PUT',$key,['partNumber'=>(string)$number,'uploadId'=>$uploadId],
                    ['content-length'=>(string)$length],$digest,null,
                    ['path'=>$source,'offset'=>$offset,'length'=>$length],null,1048576);
                $this->expect($part,[200],'Remote multipart upload part failed.');
                $etag=$part['headers']['etag']??null;
                if(!is_string($etag)||preg_match('/^"[A-Za-z0-9+\/=_.:-]{1,128}"$/D',$etag)!==1)
                    throw new RuntimeException('Remote multipart upload returned an invalid part receipt.');
                $parts[]=['number'=>$number,'etag'=>$etag];
            }
            $xml='<CompleteMultipartUpload>';
            foreach($parts as $part)$xml.='<Part><PartNumber>'.$part['number'].'</PartNumber><ETag>'.htmlspecialchars($part['etag'],ENT_XML1|ENT_QUOTES,'UTF-8').'</ETag></Part>';
            $xml.='</CompleteMultipartUpload>';
            $complete=$this->request('POST',$key,['uploadId'=>$uploadId],
                ['content-length'=>(string)strlen($xml),'content-type'=>'application/xml'],hash('sha256',$xml),$xml,null,null,1048576);
            $this->expect($complete,[200],'Remote multipart upload could not be completed.');
            if(str_contains($complete['body'],'<Error>'))throw new RuntimeException('Remote multipart completion returned an error.');
            $uploadId='';
        }finally{
            if($uploadId!==''){
                try{$this->request('DELETE',$key,['uploadId'=>$uploadId],[],hash('sha256',''),null,null,null,1048576);}
                catch(\Throwable){}
            }
        }
    }

    /** @param resource $destination */
    public function download(string $key,mixed $destination,int $maximum):int
    {
        if(!is_resource($destination)||$maximum<1||$maximum>self::MAX_OBJECT_BYTES)throw new RuntimeException('Remote backup download target is invalid.');
        $response=$this->request('GET',$key,[],[],hash('sha256',''),null,null,$destination,$maximum);
        $this->expect($response,[200],'Remote backup archive could not be downloaded.');
        $length=$response['headers']['content-length']??null;
        if(!is_string($length)||preg_match('/^(?:0|[1-9][0-9]{0,19})$/D',$length)!==1||(int)$length!==$response['bytes'])
            throw new RuntimeException('Remote backup download length could not be verified.');
        return $response['bytes'];
    }

    /** @return list<array{key:string,size:int}> */
    public function list(string $prefix):array
    {
        if(!S3RequestSigner::validKey($prefix.'x'))throw new RuntimeException('Remote backup prefix is invalid.');
        $objects=[];$token=null;
        for($page=0;$page<100;$page++){
            $query=['list-type'=>'2','max-keys'=>'1000','prefix'=>$prefix];
            if($token!==null)$query['continuation-token']=$token;
            $response=$this->request('GET','', $query,[],hash('sha256',''),null,null,null,4194304);
            $this->expect($response,[200],'Remote backup inventory could not be listed.');
            if(!preg_match_all('~<Contents>\s*<Key>(.*?)</Key>.*?<Size>([0-9]+)</Size>.*?</Contents>~s',$response['body'],$matches,PREG_SET_ORDER))$matches=[];
            foreach($matches as $match){
                $key=self::decodeXml($match[1],1024);$size=$match[2];
                if(!S3RequestSigner::validKey($key)||!str_starts_with($key,$prefix)
                    ||strlen($size)>13||(int)$size<1||(int)$size>self::MAX_OBJECT_BYTES||count($objects)>=5000)
                    throw new RuntimeException('Remote backup inventory response is invalid.');
                $objects[]=['key'=>$key,'size'=>(int)$size];
            }
            $truncated=self::xmlValue($response['body'],'IsTruncated',5);
            if($truncated==='false')return $objects;
            if($truncated!=='true')throw new RuntimeException('Remote backup inventory response is invalid.');
            $next=self::xmlValue($response['body'],'NextContinuationToken',1024);
            if($next===''||$next===$token)throw new RuntimeException('Remote backup inventory pagination is invalid.');
            $token=$next;
        }
        throw new RuntimeException('Remote backup inventory exceeds the safe page limit.');
    }

    private function request(string $method,string $key,array $query,array $headers,string $hash,?string $body,?array $upload,mixed $download,int $maximum):array
    {
        $signed=$this->signer->sign($method,$key,$query,$headers,$hash,new \DateTimeImmutable('now'));
        return $this->transport->send($signed,$body,$upload,$download,$maximum);
    }

    private function expect(array $response,array $statuses,string $message):void
    {
        if(!in_array($response['status']??null,$statuses,true))throw new RuntimeException($message);
    }

    private static function segmentHash(string $path,int $offset,int $length):string
    {
        $stream=@fopen($path,'rb');if(!is_resource($stream)||fseek($stream,$offset)!==0){if(is_resource($stream))fclose($stream);throw new RuntimeException('Cannot hash remote backup upload part.');}
        $hash=hash_init('sha256');$remaining=$length;
        try{while($remaining>0){$chunk=fread($stream,min(1048576,$remaining));if(!is_string($chunk)||$chunk==='')throw new RuntimeException('Cannot hash remote backup upload part.');hash_update($hash,$chunk);$remaining-=strlen($chunk);}}
        finally{fclose($stream);}return hash_final($hash);
    }

    private static function xmlValue(string $xml,string $name,int $maximum):string
    {
        if(strlen($xml)>4194304||preg_match('~<'.preg_quote($name,'~').'>((?:(?!</'.preg_quote($name,'~').'>).)*)</'.preg_quote($name,'~').'>~s',$xml,$m)!==1)return '';
        return self::decodeXml($m[1],$maximum);
    }

    private static function decodeXml(string $value,int $maximum):string
    {
        $decoded=html_entity_decode($value,ENT_QUOTES|ENT_XML1,'UTF-8');
        return strlen($decoded)<=$maximum&&!preg_match('/[\x00-\x1f\x7f]/',$decoded)?$decoded:'';
    }
}
