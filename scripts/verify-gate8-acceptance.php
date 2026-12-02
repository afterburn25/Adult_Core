<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Support\Gate8Acceptance;

if (PHP_SAPI!=='cli' || count($argv)!==7) {
    fwrite(STDERR,"Usage: php scripts/verify-gate8-acceptance.php record.json record.sig reviewer.pem pinned-key-sha256 expected-commit evidence-directory\n");
    exit(64);
}
try {
    $read=static function(string $path,int $limit):string {
        clearstatcache(true,$path);
        $meta=@lstat($path);
        if (!is_array($meta)||($meta['mode']&0170000)!==0100000
            ||$meta['nlink']!==1||$meta['size']<1||$meta['size']>$limit)
            throw new RuntimeException('Invalid acceptance input file.');
        $handle=@fopen($path,'rb');
        if(!is_resource($handle))throw new RuntimeException('Cannot read acceptance input.');
        try {
            $opened=fstat($handle);
            $raw=stream_get_contents($handle,$limit+1);
            $after=fstat($handle);
            clearstatcache(true,$path);
            $named=@lstat($path);
            foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field)
                if(!is_array($opened)||!is_array($after)||!is_array($named)
                    ||$meta[$field]!==$opened[$field]||$opened[$field]!==$after[$field]
                    ||$opened[$field]!==$named[$field])
                    throw new RuntimeException('Acceptance input changed during read.');
            if(!is_string($raw)||strlen($raw)!==$meta['size'])
                throw new RuntimeException('Invalid acceptance input length.');
            return $raw;
        }finally{fclose($handle);}
    };
    $report=Gate8Acceptance::verify($read($argv[1],16384),$read($argv[2],8192),
        $read($argv[3],8192),$argv[4],$argv[5],$argv[6]);
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
    fwrite(STDERR,"Signed evidence verified against supplied trust anchor. Not production release permission.\n");
}catch(Throwable){
    fwrite(STDERR,"Gate 8 acceptance evidence refused.\n");
    exit(1);
}
