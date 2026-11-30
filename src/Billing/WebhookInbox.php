<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Provider-neutral incoming event storage. Never grants entitlements on an unverified callback. */
final class WebhookInbox
{
    public function __construct(private readonly PDO $pdo) {}

    public static function verifyHmac(string $body, string $header, string $secret): bool
    {
        if (strlen($body)>262144 || strlen($secret)<32 || !preg_match('/^[a-f0-9]{64}$/D', $header)) return false;
        return hash_equals(hash_hmac('sha256', $body, $secret), $header);
    }

    /** Caller must verify the provider's official signature, timestamp and event semantics first. */
    public function recordVerified(string $provider, string $eventId, string $eventType, string $payloadHash): bool
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{1,39}$/D', $provider)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D', $eventId)
            || !preg_match('/^[a-zA-Z][a-zA-Z0-9._:-]{0,119}$/D', $eventType)
            || !preg_match('/^[a-f0-9]{64}$/D', $payloadHash)) {
            throw new RuntimeException('Invalid verified event metadata.');
        }
        $s=$this->pdo->prepare('INSERT INTO ac_billing_events (provider, event_id, event_type, payload_sha256, received_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
        try {
            $s->execute([$provider,$eventId,$eventType,$payloadHash]);
            if ($s->rowCount() !== 1) throw new RuntimeException('Verified billing event was not persisted.');
            return true;
        } catch (PDOException $error) {
            // Only a MySQL/MariaDB duplicate-key error can be a replay.
            // Do not silently suppress truncation, constraint or other failures.
            if (($error->errorInfo[0] ?? null) !== '23000'
                || (int)($error->errorInfo[1] ?? 0) !== 1062) throw $error;
        }

        // A retry is idempotent ONLY if it is byte-for-byte the same
        // verified event. Reusing the same provider event ID for different
        // semantics or content is an integrity conflict, never a duplicate.
        // MySQL's default collation can also equate distinct case-sensitive
        // provider IDs. Reject those collisions rather than acknowledging a
        // different event as a successfully processed retry.
        $q = $this->pdo->prepare('SELECT provider,event_id,event_type,payload_sha256 FROM ac_billing_events WHERE provider=? AND event_id=? LIMIT 1 FOR UPDATE');
        $q->execute([$provider,$eventId]);
        $prior = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!is_array($prior) || !is_string($prior['provider'] ?? null)
            || !is_string($prior['event_id'] ?? null)
            || !hash_equals($prior['provider'], $provider)
            || !hash_equals($prior['event_id'], $eventId)
            || !is_string($prior['event_type'] ?? null)
            || !is_string($prior['payload_sha256'] ?? null)
            || !hash_equals($prior['event_type'], $eventType)
            || !hash_equals($prior['payload_sha256'], $payloadHash)) {
            throw new RuntimeException('Conflicting verified billing event replay.');
        }
        return false;
    }

    /**
     * Trusted internal adapter boundary for NEW verified events only.
     * The caller must independently validate the provider signature, freshness,
     * product/customer identity, amount/currency and lifecycle semantics.
     * The projection is application-owned transactional DML on this same PDO;
     * never pass request callbacks, run DDL, control transactions or call a
     * payment provider from it. Existing receipt-only rows are not backfilled.
     *
     * False means an exact existing receipt, not a new entitlement grant.
     * No payment processing or provider verification is performed here.
     * @param callable(PDO):void $apply
     */
    public function recordAndApplyVerified(string $provider, string $eventId, string $eventType,
        string $payloadHash, callable $apply): bool
    {
        if ($this->pdo->inTransaction() || $this->pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Verified billing projection requires an idle exception-mode connection.');
        }
        $this->pdo->beginTransaction();
        try {
            $created=$this->recordVerified($provider,$eventId,$eventType,$payloadHash);
            if ($created) {
                $apply($this->pdo);
                if (!$this->pdo->inTransaction()) {
                    throw new RuntimeException('Trusted billing projection violated transaction ownership.');
                }
            }
            $this->pdo->commit();
            return $created;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS ac_billing_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(40) NOT NULL, event_id VARCHAR(190) NOT NULL, event_type VARCHAR(120) NOT NULL, payload_sha256 CHAR(64) NOT NULL, received_at DATETIME NOT NULL, UNIQUE KEY provider_event (provider, event_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
}
