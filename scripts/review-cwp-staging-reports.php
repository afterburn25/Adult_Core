<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Licensing\CwpStagingAudit;
use AdultCore\Licensing\CajunWebClient;

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
try {
    $paths=array_slice($argv,1);
    if (count($paths)>count(CajunWebClient::products())) {
        throw new InvalidArgumentException('Supply at most one report file per recognized product.');
    }
    $reports=[];
    foreach ($paths as $path) {
        if (!is_string($path) || $path===''
            || is_link($path) || !is_file($path) || !is_readable($path)
            || is_link(dirname($path)) || !is_dir(dirname($path))) {
            throw new InvalidArgumentException('Invalid report file.');
        }
        $parentMode=@fileperms(dirname($path));
        if (!is_int($parentMode) || ($parentMode & 0077)!==0) {
            throw new InvalidArgumentException('Report directory must be private.');
        }
        clearstatcache(true,$path);
        $before=@lstat($path);
        $safe=static fn($info):bool=>is_array($info)
            &&($info['mode']&0170000)===0100000&&($info['mode']&0077)===0
            &&$info['nlink']===1&&$info['size']>=2&&$info['size']<=16384;
        if (!$safe($before)) throw new InvalidArgumentException('Unsafe staging report file.');
        $handle=@fopen($path,'rb');
        if (!is_resource($handle)) throw new InvalidArgumentException('Invalid report file.');
        try {
            $opened=fstat($handle);
            if (!$safe($opened) || $opened['ino']!==$before['ino']
                || $opened['dev']!==$before['dev'] || $opened['size']!==$before['size']) {
                throw new InvalidArgumentException('Report file changed before reading.');
            }
            $bytes=stream_get_contents($handle,16385);
            $end=fstat($handle);
            clearstatcache(true,$path);
            $after=@lstat($path);
            if (!is_string($bytes)||strlen($bytes)!==$opened['size']
                || !$safe($end) || !$safe($after)) {
                throw new InvalidArgumentException('Report file changed during reading.');
            }
            foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $field) {
                if ($opened[$field]!==$end[$field]||$opened[$field]!==$after[$field]) {
                    throw new InvalidArgumentException('Report file changed during reading.');
                }
            }
        } finally { fclose($handle); }
        $reports[]=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
    }
    $summary=CwpStagingAudit::summarizeReports($reports);
    echo json_encode($summary,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
    // Even six passing records do not certify a release. Exit 0 means
    // only that supplied report structure and control verdicts passed.
    exit($summary['all_reported_checks_passed']?0:1);
} catch (Throwable) {
    fwrite(STDERR,"Report review failed: supply distinct, bounded audit JSON files.\n");
    exit(64);
}
