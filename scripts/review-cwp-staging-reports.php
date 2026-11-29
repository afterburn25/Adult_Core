<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Licensing\CwpStagingAudit;

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
try {
    $paths=array_slice($argv,1);
    if (count($paths)>4) throw new InvalidArgumentException('Supply at most four report files.');
    $reports=[];
    foreach ($paths as $path) {
        if (is_link($path)||!is_file($path)||!is_readable($path)) throw new InvalidArgumentException('Invalid report file.');
        $handle=@fopen($path,'rb');
        if (!is_resource($handle)) throw new InvalidArgumentException('Invalid report file.');
        try {
            $info=fstat($handle);
            if (!is_array($info)||($info['mode']&0170000)!==0100000||$info['size']>16384) throw new InvalidArgumentException('Invalid report file size.');
            $bytes=stream_get_contents($handle,16385);
            if (!is_string($bytes)||strlen($bytes)>16384) throw new InvalidArgumentException('Invalid report file size.');
        } finally { fclose($handle); }
        $reports[]=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
    }
    $summary=CwpStagingAudit::summarizeReports($reports);
    echo json_encode($summary,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
    // Even four passing records do not certify a release. Exit 0 means
    // only that supplied report structure and control verdicts passed.
    exit($summary['all_reported_checks_passed']?0:1);
} catch (Throwable) {
    fwrite(STDERR,"Report review failed: supply distinct, bounded audit JSON files.\n");
    exit(64);
}
