<?php

declare(strict_types=1);

namespace AdultCore\Backup;

interface S3BackupTransport
{
    /**
     * @param array{method:string,url:string,host:string,headers:array<string,string>} $request
     * @param array{path:string,offset:int,length:int}|null $upload
     * @param resource|null $download
     * @return array{status:int,headers:array<string,string>,body:string,bytes:int}
     */
    public function send(array $request,?string $body=null,?array $upload=null,mixed $download=null,int $maxResponse=1048576):array;
}
