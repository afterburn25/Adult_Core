<?php

declare(strict_types=1);

/** CLI-only prepared source transaction journal and authenticated one-step recovery executor. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceTransitionJournal;

$rollback=($argv[1]??null)==='rollback-static-step';
$forward=($argv[1]??null)==='forward-static-step';
$finalize=($argv[1]??null)==='finalize-static-transition';
$executableRollback=($argv[1]??null)==='rollback-executable-step';
$executableForward=($argv[1]??null)==='forward-executable-step';
$executableFinalize=($argv[1]??null)==='finalize-executable-transition';
$executable=$executableRollback||$executableForward||$executableFinalize;
$mutation=$rollback||$forward||$finalize||$executable;
$confirmed=$executable
    ?count($argv)===15&&$argv[13]==='--confirm-source-serving-stopped'
        &&$argv[14]==='--confirm-manual-database-compatibility-review'
    :$mutation&&count($argv)===14&&$argv[13]==='--confirm-static-serving-stopped';
if (PHP_SAPI !== 'cli' || ($mutation?!$confirmed:count($argv)!==13)) {
    fwrite(STDERR, "Usage: php scripts/source-transition-journal.php prepare|inspect|cancel|inspect-interruption|rehearse-interruption|rollback-static-step|forward-static-step|finalize-static-transition|rollback-executable-step|forward-executable-step|finalize-executable-transition installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem [--confirm-static-serving-stopped | --confirm-source-serving-stopped --confirm-manual-database-compatibility-review] < /private/lease-token\n");
    exit(64);
}
[, $action, $root, $coord, $oldStage, $newStage, $oldZip, $oldManifestPath, $oldSigPath,
    $newZip, $newManifestPath, $newSigPath, $keyPath] = $argv;
try {
    // Read each detached input with its own limit; repeated path names must
    // not collapse distinct limits into an associative array entry.
    $readBounded = static function (string $path, int $maxSize): string {
        $safe = static fn($s): bool => is_array($s)
            && ($s['mode'] & 0170000) === 0100000 && $s['nlink'] === 1
            && $s['size'] >= 1 && $s['size'] <= $maxSize;
        $same = static function (array $a, array $b): bool {
            foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $field) {
                if ($a[$field] !== $b[$field]) return false;
            }
            return true;
        };
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$safe($before)) throw new RuntimeException('Signed journal input is missing, linked or oversized.');
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) throw new RuntimeException('Cannot open signed journal input.');
        try {
            $opened = fstat($handle);
            if (!$safe($opened) || !$same($before, $opened)) {
                throw new RuntimeException('Signed journal input changed before reading.');
            }
            $bytes = stream_get_contents($handle, $maxSize + 1);
            $after = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            if (!$safe($after) || !$safe($named) || !$same($opened, $after)
                || !$same($opened, $named) || !is_string($bytes)
                || strlen($bytes) !== $opened['size']) {
                throw new RuntimeException('Signed journal input changed during reading.');
            }
            return $bytes;
        } finally { fclose($handle); }
    };
    $oldJson = $readBounded($oldManifestPath, 262144);
    $oldSig = $readBounded($oldSigPath, 8192);
    $newJson = $readBounded($newManifestPath, 262144);
    $newSig = $readBounded($newSigPath, 8192);
    $key = $readBounded($keyPath, 8192);
    $raw=stream_get_contents(STDIN,66);
    if (!is_string($raw)||!feof(STDIN)||!preg_match('/^([a-f0-9]{64})\n?$/D',$raw,$match)) throw new RuntimeException('Lease token required via STDIN.');
    $token=$match[1];
    $report = SourceTransitionJournal::review(
        $action, $root, $coord, $token, $oldStage, $newStage,
        $oldZip, $oldJson, $oldSig,
        $newZip, $newJson, $newSig, $key, $confirmed, $executable&&$confirmed
    );
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    fwrite(STDERR, $executableForward?"One executable source file operation executed; maintenance and prepared receipt retained.\n":
        ($executableRollback?"One executable source file operation reversed; maintenance and prepared receipt retained.\n":
        ($executableFinalize?"Exact executable candidate finalized; maintenance remains active until the operator ends it.\n":
        ($forward?"One static source forward step executed; maintenance and prepared receipt retained.\n":
        ($rollback?"One static source inverse executed; maintenance and prepared receipt retained.\n":
        ($finalize?"Exact static candidate finalized; maintenance remains active until the operator ends it.\n":
        "Prepared journal operation only; no source execution or rollback performed.\n"))))));
} catch (Throwable $error) {
    fwrite(STDERR, "Source transaction journal REFUSED: " . $error->getMessage() . "\n");
    exit(1);
}
