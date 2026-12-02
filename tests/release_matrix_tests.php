<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Support\ReleaseMilestones;
use AdultCore\Support\ReleaseReadiness;

$report=ReleaseMilestones::report();
if ($report['schema']!=='adult-core-release-workstreams-v1'
    || $report['production_ready']!==false
    || $report['open_count']!==10
    || count($report['workstreams'])!==10
    || ReleaseReadiness::productionReady()) {
    throw new RuntimeException('Release matrix incorrectly certifies development as production.');
}
$ids=[];
foreach($report['workstreams'] as $item){
    if (!is_int($item['id']) || $item['id']<1 || $item['id']>10
        || !is_string($item['name']) || trim($item['name'])===''
        || !in_array($item['status'],['external_acceptance_pending','incomplete','blocked'],true)
        || !is_bool($item['needs_external'])
        || !is_string($item['implemented']) || trim($item['implemented'])===''
        || !is_string($item['remaining']) || trim($item['remaining'])==='') {
        throw new RuntimeException('Release matrix has incomplete or misleading workstream metadata.');
    }
    $ids[]=$item['id'];
}
if ($ids!==range(1,10)) {
    throw new RuntimeException('Release matrix must enumerate exactly the ten ordered workstreams.');
}
if ($report['workstreams'][0]['status']!=='external_acceptance_pending'
    || !str_contains($report['workstreams'][0]['remaining'],'one real staging key per SKU')
    || $report['workstreams'][7]['status']!=='incomplete'
    || !str_contains($report['workstreams'][7]['implemented'],'integrated Lite/Pro visual website builder')) {
    throw new RuntimeException('Integrated development must not erase external licensing or design acceptance.');
}
// Current implementation reports must not hide merged CI evidence or
// confuse local safety checks with external commercial signoff.
if (!str_contains($report['workstreams'][0]['implemented'],'private six-SKU staging audit')
    || !str_contains($report['workstreams'][1]['implemented'],'proxy-loopback refusal')
    || !str_contains($report['workstreams'][2]['implemented'],'exact retained-media consent scopes')
    || !str_contains($report['workstreams'][2]['remaining'],'official adapter')
    || !str_contains($report['workstreams'][5]['implemented'],'signed receipt audit')
    || !str_contains($report['workstreams'][5]['implemented'],'native authorized Pro member-gallery player')
    || !str_contains($report['workstreams'][5]['implemented'],'fail-closed drain marker')
    || !str_contains($report['workstreams'][5]['implemented'],'provider-scoped purchased-MP4 route')
    || !str_contains($report['workstreams'][5]['implemented'],'every bounded verified byte range')
    || !str_contains($report['workstreams'][5]['remaining'],'approved payment/refund provider adapter activation')
    || str_contains($report['workstreams'][5]['remaining'],'production registration of the protected MP4 range route')
    || !str_contains($report['workstreams'][5]['remaining'],'policy-incompatible Google Drive')
    || !str_contains($report['workstreams'][5]['remaining'],'real VPS streaming/download/load acceptance')
    || !str_contains($report['workstreams'][7]['implemented'],'native Pro-only HLS gallery controls')
    || !str_contains($report['workstreams'][7]['remaining'],'audited cross-browser HLS playback')
    || !str_contains($report['workstreams'][7]['implemented'],'installed Chromium/Firefox HLS playback')
    || !str_contains($report['workstreams'][7]['implemented'],'synthetic paid-tier access lifecycle')
    || !str_contains($report['workstreams'][7]['implemented'],'purchased-MP4 gallery controls')
    || !str_contains($report['workstreams'][7]['remaining'],'provider-authenticated purchase/refund/chargeback')
    || $report['workstreams'][7]['needs_external']!==true
    || !str_contains($report['workstreams'][3]['implemented'],'synthetic memberships')
    || !str_contains($report['workstreams'][4]['implemented'],'immediate quarantine')
    || !str_contains($report['workstreams'][4]['implemented'],'signed exact-byte scanner receipt ledger')
    || !str_contains($report['workstreams'][4]['implemented'],'fail-closed first publication')
    || !str_contains($report['workstreams'][4]['implemented'],'renewed video review')
    || !str_contains($report['workstreams'][4]['implemented'],'site-local creator notice/appeal operations')
    || !str_contains($report['workstreams'][4]['remaining'],'independently approved malware scanner')
    || !str_contains($report['workstreams'][4]['remaining'],'approved jurisdictional retention/notice/appeal/erasure')
    || !str_contains($report['workstreams'][5]['implemented'],'quarantine/re-review/restoration')
    || $report['workstreams'][5]['status']!=='incomplete'
    || $report['workstreams'][7]['status']!=='incomplete'
    || !str_contains($report['workstreams'][6]['implemented'],'extension settings migration')
    || !str_contains($report['workstreams'][6]['implemented'],'two fresh authenticated fixed runtime challenges')
    || !str_contains($report['workstreams'][6]['remaining'],'independently verified VPS deployment')
    || $report['workstreams'][6]['needs_external']!==true
    || !str_contains($report['workstreams'][8]['implemented'],'offline full/partial-change-and-inverse rehearsal')
    || !str_contains($report['workstreams'][8]['implemented'],'file additions/replacements/removals')
    || !str_contains($report['workstreams'][8]['implemented'],'directory creation/retirement')
    || !str_contains($report['workstreams'][8]['implemented'],'signed append-only migration registry')
    || !str_contains($report['workstreams'][8]['implemented'],'atomic fsynced intent')
    || !str_contains($report['workstreams'][8]['implemented'],'Candidate dependencies load only in bounded Linux child processes')
    || !str_contains($report['workstreams'][8]['implemented'],'fresh-verifier states')
    || !str_contains($report['workstreams'][8]['implemented'],'durable migration receipt')
    || !str_contains($report['workstreams'][8]['implemented'],'only the independently verified baseline-stage coordinator')
    || !str_contains($report['workstreams'][8]['implemented'],'exact baseline source restoration precedes database rollback')
    || !str_contains($report['workstreams'][8]['implemented'],'MAC-bound completion handoff')
    || !str_contains($report['workstreams'][8]['implemented'],'marker-first maintenance exit can resume')
    || !str_contains($report['workstreams'][8]['implemented'],'no-new-privileges')
    || !str_contains($report['workstreams'][8]['implemented'],'empty inheritable/permitted/effective/ambient capability sets')
    || !str_contains($report['workstreams'][8]['implemented'],'child-owned MySQL mutex')
    || !str_contains($report['workstreams'][8]['implemented'],'authenticates the retained request')
    || !str_contains($report['workstreams'][8]['remaining'],'separate-identity/network confinement')
    || !str_contains($report['workstreams'][8]['remaining'],'storage power-loss and production crash-safe database rollback')
    || !str_contains($report['workstreams'][8]['remaining'],'independently witnessed maintenance exit and production cutover acceptance')
    || !str_contains($report['workstreams'][8]['implemented'],'no-mutation quarantine')
    || !str_contains($report['workstreams'][8]['remaining'],'partial-DDL quarantine/repair policy')
    || !str_contains($report['workstreams'][8]['implemented'],'independently verified signed baseline stage')
    || !str_contains($report['workstreams'][8]['remaining'],'writer/Pro worker quiescence')
    || $report['workstreams'][8]['status']!=='external_acceptance_pending'
    || !str_contains($report['workstreams'][9]['implemented'],'operator incident-response runbook')
    || !str_contains($report['workstreams'][9]['implemented'],'private ten-gate acceptance-set verifier')
    || !str_contains($report['workstreams'][9]['implemented'],'owner/publication authorization false')
    || !str_contains($report['workstreams'][9]['remaining'],'Genuine policy-pinned receipts')
    || !str_contains($report['workstreams'][9]['remaining'],'independently witnessed incident-response')
    || !str_contains($report['workstreams'][9]['remaining'],'real Lite/Pro environments')
    || $report['workstreams'][9]['status']!=='blocked'
    || $report['workstreams'][9]['needs_external']!==true
    || $report['open_count']!==10) {
    throw new RuntimeException('Release workstreams must distinguish merged local coverage from the open production acceptance gap.');
}
$blockers=ReleaseReadiness::blockers();
if (count($blockers)!==10 || !str_contains($blockers[0], 'Cajun Web Pro')
    || !str_contains($blockers[9], 'Independent security')) {
    throw new RuntimeException('The production release checker must block all ten workstreams.');
}
$script=dirname(__DIR__).'/scripts/release-matrix.php';
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' --json';
$lines=[];$exit=0;
exec($cmd.' 2>&1',$lines,$exit);
$parsed=json_decode(implode("\n",$lines),true,16,JSON_THROW_ON_ERROR);
if($exit!==1 || $parsed!==$report){
    throw new RuntimeException('Release-matrix JSON CLI failed to preserve a blocked launch.');
}
$lines=[];exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1',$lines,$exit);
if($exit!==1 || !str_contains(implode("\n",$lines),'PRODUCTION BLOCKED')){
    throw new RuntimeException('Human-readable launch status must remain blocked.');
}

$check = dirname(__DIR__).'/scripts/release-check.php';
$lines=[];
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($check).' 2>&1', $lines, $exit);
$expected = array_map(static fn(string $item): string => 'BLOCKED: '.$item, $blockers);
if ($exit !== 1 || count($lines) !== 11
    || !str_contains($lines[0], '10 production release gates remain OPEN')
    || array_slice($lines, 1) !== $expected) {
    throw new RuntimeException('Release-check CLI must list the canonical blockers and refuse release.');
}
$lines=[];
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($check).' --approve 2>&1', $lines, $exit);
if ($exit !== 64 || !str_contains(implode("\n", $lines), 'Usage:')) {
    throw new RuntimeException('Release-check CLI must reject unsupported arguments.');
}
$lines=[];
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' --approve 2>&1', $lines, $exit);
if ($exit !== 64 || !str_contains(implode("\n", $lines), 'Usage:')) {
    throw new RuntimeException('Release-matrix CLI must reject unsupported arguments.');
}
// A deliberately empty stand-in for the checklist must not imply external
// approval. Test in a separate process to avoid replacing the real class.
$readinessFile = dirname(__DIR__).'/src/Support/ReleaseReadiness.php';
$fixture = 'namespace AdultCore\\Support; final class ReleaseMilestones { public static function all(): array { return []; } } '
    .'require '.var_export($readinessFile, true).'; '
    .'exit(ReleaseReadiness::blockers() === [] && ReleaseReadiness::productionReady() === false ? 0 : 1);';
$lines=[];
exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($fixture).' 2>&1', $lines, $exit);
if ($exit !== 0) {
    throw new RuntimeException('Empty release checklist must never become production approval.');
}

echo "Passed 10 workstream readiness checks and fail-closed JSON/CLI regression.\n";
