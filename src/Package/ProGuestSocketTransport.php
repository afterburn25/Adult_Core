<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/** Bounded local transport; never launches a guest under the PHP account. */
final class ProGuestSocketTransport
{
    public const SOCKET='/run/adult-core-guest/worker.sock';
    private const MAX_REQUEST=46000;
    private const MAX_RESPONSE=512;
    private const DEADLINE_NS=8_000_000_000;

    /** Custom socket path is a trusted CLI fixture/operator parameter, not web input. */
    public function __construct(private readonly string $path=self::SOCKET){}

    public function __invoke(array $request):string
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Guest transport is console-only.');
        $parent=dirname($this->path);
        if($this->path!==$parent.'/'.basename($this->path)||realpath($parent)!==$parent
            ||!str_starts_with($this->path,'/')||strlen($this->path)>100){
            throw new RuntimeException('Unsafe guest socket path.');
        }
        clearstatcache(true,$this->path);$info=@lstat($this->path);
        $dir=@lstat($parent);
        if(!is_array($info)||($info['mode']&0170000)!==0140000||($info['mode']&0007)!==0
            ||!is_array($dir)||($dir['mode']&0022)!==0
            ||($this->path===self::SOCKET&&($info['uid']!==0||$dir['uid']!==0))){
            throw new RuntimeException('Guest socket is unavailable or unsafe.');
        }
        $json=json_encode($request,JSON_THROW_ON_ERROR);
        if(strlen($json)>self::MAX_REQUEST)throw new RuntimeException('Guest request exceeds transport bounds.');
        $deadline=hrtime(true)+self::DEADLINE_NS;
        $socket=@stream_socket_client('unix://'.$this->path,$errno,$error,1,STREAM_CLIENT_CONNECT);
        if(!is_resource($socket))throw new RuntimeException('Guest worker unavailable.');
        try{
            if(!stream_set_blocking($socket,false))throw new RuntimeException('Cannot configure guest socket.');
            $offset=0;
            while($offset<strlen($json)){
                self::await($socket,false,$deadline);
                $n=@fwrite($socket,substr($json,$offset));
                if(!is_int($n)||$n<1)throw new RuntimeException('Guest request write failed.');
                $offset+=$n;
            }
            if(!stream_socket_shutdown($socket,STREAM_SHUT_WR))throw new RuntimeException('Guest request shutdown failed.');
            $response='';
            while(!feof($socket)){
                self::await($socket,true,$deadline);
                $chunk=@fread($socket,self::MAX_RESPONSE+1-strlen($response));
                if(!is_string($chunk))throw new RuntimeException('Guest response read failed.');
                $response.=$chunk;
                if(strlen($response)>self::MAX_RESPONSE)throw new RuntimeException('Guest response exceeds transport bounds.');
            }
            if($response==='')throw new RuntimeException('Guest worker refused request.');
            return $response;
        }finally{fclose($socket);}
    }

    private static function await($socket,bool $reading,int $deadline):void
    {
        $remaining=$deadline-hrtime(true);
        if($remaining<=0)throw new RuntimeException('Guest worker deadline exceeded.');
        $read=$reading?[$socket]:[];$write=$reading?[]:[$socket];$except=[];
        $ready=@stream_select($read,$write,$except,intdiv($remaining,1_000_000_000),
            intdiv($remaining%1_000_000_000,1000));
        if($ready!==1)throw new RuntimeException('Guest worker deadline or transport failure.');
    }
}
