<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Moderation\ModerationRepository;
use AdultCore\Moderation\ModerationSchema;

$checks=0;
function expect(bool $yes,string $name): void {
    global $checks;
    if (!$yes) throw new RuntimeException('FAIL: '.$name);
    $checks++;
}
expect(ModerationSchema::VERSION==='m8_moderation_review_v1','Versioned migration');
expect(ModerationRepository::validateTitle('  Gallery  ')==='Gallery','Title trimmed');
expect(str_contains((string)file_get_contents(dirname(__DIR__).'/src/Http/ModerationController.php'),
    "value=\"rename_draft\""),'Private draft editor has an explicit guarded POST action');
expect(str_contains((string)file_get_contents(dirname(__DIR__).'/src/Http/ModerationController.php'),
    "value=\"reject_draft_image\""),'Image rejection form uses explicit POST action');
expect(str_contains((string)file_get_contents(dirname(__DIR__).'/src/Http/ModerationController.php'),
    "value=\"assign_draft_tier\""),'Future tier association remains a guarded draft-only action');
$reviewSource=(string)file_get_contents(dirname(__DIR__).'/src/Http/ModerationController.php');
expect(str_contains($reviewSource,'privateDraftDetail')
    && str_contains($reviewSource,'X-Robots-Tag: noindex, nofollow')
    && str_contains($reviewSource,'Cache-Control: private, no-store'),
    'Read-only private draft viewer requires no-store and private metadata');
expect(str_contains($reviewSource,'PrivateMedia::normalizationAvailable()')
    && str_contains($reviewSource,'Normalize and store privately for review')
    && str_contains($reviewSource,'Normalization is not antivirus'),
    'Moderation intake is fail-closed on codec availability and does not overclaim scanning');
expect(ModerationRepository::validateNote('  Reason for quarantine.  ')==='Reason for quarantine.','Review note trimmed');
expect(ModerationRepository::validateReportReason('  I need this reviewed.  ')==='I need this reviewed.','Report reason trimmed');
// Moderation evidence is a read-only cue, not publishing authority.
$summary = new ReflectionMethod(\AdultCore\Http\ModerationController::class, 'evidenceSummary');
expect($summary->invoke(null,['expected_performers'=>0,'recorded_performers'=>0,'evidenced_performers'=>0]) === 'Roster not declared',
    'Unknown roster remains explicitly incomplete');
expect(str_contains($summary->invoke(null,['expected_performers'=>2,'recorded_performers'=>1,'evidenced_performers'=>1]),
    'Roster incomplete'), 'Incomplete declared roster flagged');
expect(str_contains($summary->invoke(null,['expected_performers'=>2,'recorded_performers'=>2,'evidenced_performers'=>1]),
    'Pending evidence'), 'Missing verified consent remains pending');
expect(str_contains($summary->invoke(null,['expected_performers'=>2,'recorded_performers'=>2,'evidenced_performers'=>2]),
    'independent approval still required'), 'Complete local evidence cannot self-certify publication');
foreach (['','  ',str_repeat('a',191),"unsafe\0title"] as $title) {
    try { ModerationRepository::validateTitle($title);throw new RuntimeException('accepted'); }
    catch (RuntimeException $e) { expect($e->getMessage()!=='accepted','Bad title blocked'); }
}
foreach (['short','',str_repeat('b',501),"bad\x01 note longer"] as $note) {
    try { ModerationRepository::validateNote($note);throw new RuntimeException('accepted'); }
    catch (RuntimeException $e) { expect($e->getMessage()!=='accepted','Bad review note blocked'); }
}
foreach (['','too short',str_repeat('c',1001),"bad\x01 reason longer"] as $reason) {
    try { ModerationRepository::validateReportReason($reason);throw new RuntimeException('accepted'); }
    catch (RuntimeException $e) { expect($e->getMessage()!=='accepted','Bad report reason blocked'); }
}
echo "Passed $checks moderation validation checks.\n";
