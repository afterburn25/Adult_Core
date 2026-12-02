<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Database\Connection;
use AdultCore\Release\SourceBackupEvidence;

if(PHP_SAPI!=='cli'||count($argv)!==5){
    fwrite(STDERR,"Usage: php scripts/check-maintenance-backup.php installed-root coordination-root recovery.acfull max-age-seconds < /private/two-line-keys\n");
    exit(64);
}
try{
    if(!preg_match('/^[1-9][0-9]{0,5}$/D',$argv[4]))throw new RuntimeException('Invalid age limit.');
    // Exactly two independent 64-hex secrets, lease then backup key.
    $raw=stream_get_contents(STDIN,131);
    if(!is_string($raw)||!feof(STDIN)||!preg_match('/^([a-f0-9]{64})\n([a-f0-9]{64})\n?$/D',$raw,$match))
        throw new RuntimeException('Invalid secret input.');
    $report=SourceBackupEvidence::inspectDuringMaintenance(
        $argv[1],$argv[2],$match[1],$argv[3],$match[2],(int)$argv[4],Connection::open($argv[1])
    );
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable){
    // Neither private filesystem locations nor secret input are printed.
    fwrite(STDERR,"Coordinated maintenance backup evidence refused.\n");
    exit(1);
}
