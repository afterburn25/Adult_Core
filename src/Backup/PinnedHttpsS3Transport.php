<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;

/** cURL transport pinned to one publicly routable IPv4 address and verified TLS. */
final class PinnedHttpsS3Transport implements S3BackupTransport
{
    public function __construct(private readonly int $timeoutSeconds)
    {
        if($timeoutSeconds<300||$timeoutSeconds>86400)throw new RuntimeException('Invalid remote backup timeout.');
    }

    public function send(array $request,?string $body=null,?array $upload=null,mixed $download=null,int $maxResponse=1048576):array
    {
        if(!function_exists('curl_init')||!is_string($request['host']??null)
            ||!is_string($request['url']??null)||!str_starts_with($request['url'],'https://'.$request['host'].'/')
            ||!in_array($request['method']??null,['GET','PUT','POST','DELETE'],true)
            ||!is_array($request['headers']??null)||$maxResponse<0||$maxResponse>5497558138880
            ||($body!==null&&$upload!==null)||($download!==null&&!is_resource($download))){
            throw new RuntimeException('Remote backup transport request is invalid.');
        }
        $host=$request['host'];$ips=@gethostbynamel($host);
        if(!is_array($ips)||$ips===[])throw new RuntimeException('Remote backup endpoint unavailable.');
        foreach($ips as $ip){
            if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)===false)
                throw new RuntimeException('Private or reserved remote backup endpoint refused.');
        }
        $headerList=[];
        foreach($request['headers'] as $name=>$value){
            if(!is_string($name)||!is_string($value)||preg_match('/[\r\n\0]/',$name.$value))
                throw new RuntimeException('Remote backup transport headers are invalid.');
            $headerList[]=$name.': '.$value;
        }
        $received=[];$response='';$bytes=0;$invalid=false;$headerBytes=0;$source=null;$remaining=0;
        if($upload!==null){
            $path=$upload['path']??null;$offset=$upload['offset']??null;$length=$upload['length']??null;
            if(!is_string($path)||!is_int($offset)||$offset<0||!is_int($length)||$length<1
                ||is_link($path)||!is_file($path))throw new RuntimeException('Remote backup upload source is invalid.');
            $source=@fopen($path,'rb');
            if(!is_resource($source)||fseek($source,$offset)!==0){if(is_resource($source))fclose($source);throw new RuntimeException('Cannot open remote backup upload source.');}
            $remaining=$length;
        }
        $ch=curl_init($request['url']);
        if($ch===false){if(is_resource($source))fclose($source);throw new RuntimeException('Cannot initialize remote backup request.');}
        try{
            $options=[
                CURLOPT_CUSTOMREQUEST=>$request['method'],CURLOPT_HTTPHEADER=>$headerList,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]],
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_TIMEOUT=>$this->timeoutSeconds,CURLOPT_LOW_SPEED_LIMIT=>1024,CURLOPT_LOW_SPEED_TIME=>300,
                CURLOPT_HTTP_CONTENT_DECODING=>false,CURLOPT_RETURNTRANSFER=>false,
                CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$received,&$headerBytes,&$invalid):int{
                    $headerBytes+=strlen($line);if($headerBytes>32768){$invalid=true;return 0;}
                    if(str_starts_with($line,'HTTP/')){$received=[];return strlen($line);}
                    if(str_contains($line,':')){
                        [$name,$value]=explode(':',$line,2);$name=strtolower(trim($name));$value=trim($value);
                        if(isset($received[$name])){$received[$name].=','.$value;}else{$received[$name]=$value;}
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response,&$bytes,&$invalid,$download,$maxResponse):int{
                    $length=strlen($chunk);
                    if($bytes+$length>$maxResponse){$invalid=true;return 0;}
                    if(is_resource($download)){
                        $offset=0;
                        while($offset<$length){$wrote=fwrite($download,substr($chunk,$offset));if(!is_int($wrote)||$wrote<1){$invalid=true;return 0;}$offset+=$wrote;}
                    }else{$response.=$chunk;}
                    $bytes+=$length;return $length;
                },
            ];
            if($upload!==null){
                $options[CURLOPT_UPLOAD]=true;$options[CURLOPT_INFILESIZE]=$upload['length'];
                $options[CURLOPT_READFUNCTION]=static function($handle,$fd,int $wanted)use($source,&$remaining,&$invalid):string{
                    if($remaining<=0)return '';$take=min($wanted,$remaining);$chunk=fread($source,$take);
                    if(!is_string($chunk)||$chunk===''||strlen($chunk)>$remaining){$invalid=true;return '';}
                    $remaining-=strlen($chunk);return $chunk;
                };
            }elseif($body!==null){$options[CURLOPT_POSTFIELDS]=$body;}
            if(!curl_setopt_array($ch,$options)||curl_exec($ch)===false||$invalid||$remaining!==0)
                throw new RuntimeException('Remote backup request failed.');
            $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
            if(is_resource($download)&&(!fflush($download)||(function_exists('fsync')&&!fsync($download))))
                throw new RuntimeException('Remote backup download could not be made durable.');
            return ['status'=>$status,'headers'=>$received,'body'=>$response,'bytes'=>$bytes];
        }finally{
            curl_close($ch);if(is_resource($source))fclose($source);
        }
    }
}
