<?php

declare(strict_types=1);

/**
 * Disposable MySQL integration for verified payment event identity.
 * Never configure this command against an installed/customer database.
 */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Billing\WebhookInbox;
use AdultCore\Database\Schema;

if (getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR, "Refusing billing integration test without disposable-database confirmation.\n");
    exit(2);
}
$host=getenv('AC_TEST_DB_HOST') ?: '127.0.0.1';
$port=getenv('AC_TEST_DB_PORT') ?: '3306';
$name=getenv('AC_TEST_DB_NAME');
$user=getenv('AC_TEST_DB_USER');
$pass=getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name) || !is_string($user) || !is_string($pass)
    || $name === '' || $user === '' || !ctype_digit((string)$port)
    || (int)$port < 1 || (int)$port > 65535) {
    throw new RuntimeException('Disposable billing test database credentials invalid.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
Schema::assertFresh($pdo);
$checks=0;
$check=static function(bool $ok, string $message)use(&$checks):void {
    if(!$ok)throw new RuntimeException('Billing test failed: '.$message);
    ++$checks;
};
$refuse=static function(callable $fn,string $message)use($check):void {
    try{$fn();}catch(RuntimeException){$check(true,$message);return;}
    throw new RuntimeException('Billing test failed: '.$message);
};
try{
    WebhookInbox::migrate($pdo);
    $inbox=new WebhookInbox($pdo);
    $event='sandbox_evt_123456';
    $hash=hash('sha256', 'immutable simulated payment payload');
    $different=hash('sha256', 'different payload');
    $check($inbox->recordVerified('sandbox',$event,'payment.confirmed',$hash),
        'First verified event inserted');
    $check(!$inbox->recordVerified('sandbox',$event,'payment.confirmed',$hash),
        'Exact verified retry is idempotent');
    $refuse(static fn()=> $inbox->recordVerified('sandbox',$event,'payment.refunded',$hash),
        'Conflicting event type rejected');
    $refuse(static fn()=> $inbox->recordVerified('sandbox',$event,'payment.confirmed',$different),
        'Conflicting payload digest rejected');
    $check($inbox->recordVerified('other_provider',$event,'payment.confirmed',$different),
        'Independent provider event namespace');
    // Existing schema may be case-insensitive. A distinct provider event
    // identifier must never be acknowledged as an exact retry.
    $refuse(static fn()=> $inbox->recordVerified('sandbox',strtoupper($event),'payment.confirmed',$hash),
        'Case-colliding event ID fails closed');
    $refuse(static fn()=> $inbox->recordVerified(str_repeat('p',41),$event,'payment.confirmed',$hash),
        'Provider ID exceeding database column rejected before INSERT IGNORE');
    $check((int)$pdo->query('SELECT COUNT(*) FROM ac_billing_events')->fetchColumn() === 2,
        'Only distinct verified events persisted');
    $row=$pdo->query("SELECT event_type,payload_sha256 FROM ac_billing_events WHERE provider='sandbox'")
        ->fetch(PDO::FETCH_ASSOC);
    $check(is_array($row) && $row['event_type']==='payment.confirmed'
        && $row['payload_sha256']===$hash, 'Conflicting retry never mutates stored event');
    foreach([
        ["sandbox\ninjection",$event,'payment.confirmed',$hash],
        ['sandbox',"bad\nid",'payment.confirmed',$hash],
        ['sandbox',$event,"payment\nconfirmed",$hash],
        ['sandbox',$event,'payment.confirmed','not-a-digest'],
    ] as [$provider,$eventId,$type,$digest]){
        $refuse(static fn()=> $inbox->recordVerified($provider,$eventId,$type,$digest),
            'Unsafe metadata rejected');
    }
    // A synthetic projection table is isolated from real membership and
    // payment records. Prove atomic rollback and retry before using any adapter.
    $pdo->exec("CREATE TABLE ac_billing_test_effects (id INT PRIMARY KEY, applied INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO ac_billing_test_effects VALUES (1,0)");
    $readEffects=static fn():int=>(int)$pdo->query('SELECT applied FROM ac_billing_test_effects WHERE id=1')->fetchColumn();
    $effect=static function(PDO $db):void {
        $db->exec('UPDATE ac_billing_test_effects SET applied=applied+1 WHERE id=1');
    };
    $atomicEvent='sandbox_atomic_evt_123456';
    $receiptCount=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM ac_billing_events')->fetchColumn();
    $before=$receiptCount();
    $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,
        static function(PDO $db)use($effect):void {
            $effect($db);
            throw new RuntimeException('Synthetic failure before projection completion.');
        }), 'Failed projection refused');
    $check(!$pdo->inTransaction()&&$readEffects()===0&&$receiptCount()===$before,
        'Failed projection rolls back both event and local effects');
    $check($inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,$effect),
        'Retry succeeds after rollback');
    $check(!$pdo->inTransaction()&&$readEffects()===1&&$receiptCount()===$before+1,
        'New verified event commits receipt and effect together');
    $check(!$inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,$effect),
        'Exact retry does not repeat projection');
    $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.refunded',$hash,$effect),
        'Conflicting replay does not apply projection');
    $check(!$inbox->recordAndApplyVerified('sandbox',$event,'payment.confirmed',$hash,$effect),
        'Existing receipt-only events are not re-applied');
    $pdo->beginTransaction();
    try {
        $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox','nested_evt','payment.confirmed',$hash,$effect),
            'Nested caller transaction refused');
        $check($pdo->inTransaction(),'Refusal preserves caller-owned transaction');
    } finally {
        $pdo->rollBack();
    }
    $check($readEffects()===1&&$receiptCount()===$before+1,'Duplicate/conflicting/nested requests do not mutate state');
    echo "Passed {$checks} disposable MySQL verified-event replay and atomic projection checks.\n";
}finally{
    // Only disposable fixture tables are removed, never a real site.
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_test_effects');
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_events');
}
