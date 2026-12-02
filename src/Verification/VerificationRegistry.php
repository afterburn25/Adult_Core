<?php

declare(strict_types=1);

namespace AdultCore\Verification;

use PDO;
use RuntimeException;
use Throwable;

/** Stores only hashed third-party references; no ID photographs or sensitive documents. */
final class VerificationRegistry
{
    public function __construct(private readonly PDO $pdo) {}

    /** Returns false for duplicate provider event IDs; never grants a publishing decision. */
    public function apply(string $provider, array $claim): bool
    {
        if (preg_match('/^[a-z][a-z0-9_-]{2,39}$/D', $provider) !== 1) {
            throw new RuntimeException('Provider ID not valid.');
        }
        // Even callers outside the HTTP endpoint must supply syntactically validated claims.
        $isConsent=($claim['claim_type']??null)==='performer_consent';
        $isConsentGrant=$isConsent&&($claim['decision']??null)==='verified';
        $keys=['event_id','claim_type','subject_id','decision','reference','occurred_at'];
        if($isConsent){$keys[]='content_id';if($isConsentGrant)$keys[]='media_set_sha256';}
        if (count($claim)!==count($keys)||array_diff(array_keys($claim),$keys)!==[]
            || !in_array($claim['claim_type'] ?? null, ['member_age','performer_age','performer_consent'], true)
            || !in_array($claim['decision'] ?? null, ['verified','revoked'], true)
            || !is_int($claim['subject_id'] ?? null) || $claim['subject_id'] < 1
            || !is_string($claim['event_id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{8,120}$/D', $claim['event_id'])
            || !is_string($claim['reference'] ?? null) || !preg_match('/^[A-Za-z0-9_.:-]{8,190}$/D', $claim['reference'])
            || !is_int($claim['occurred_at'] ?? null) || $claim['occurred_at'] < 1000000000
            || $claim['occurred_at'] > time() + 300 || $claim['occurred_at'] < time() - 86400
            || ($isConsent&&(!is_int($claim['content_id']??null)||$claim['content_id']<1))
            || ($isConsentGrant&&(!is_string($claim['media_set_sha256']??null)
                ||preg_match('/^[a-f0-9]{64}$/D',$claim['media_set_sha256'])!==1))) {
            throw new RuntimeException('Verification claim is invalid.');
        }
        $this->pdo->beginTransaction();
        try {
            // Lock the subject before checking the latest event, to serialize concurrent
            // retries and revoke/verify ordering for the same identity. Performer
            // events use content -> performer order, matching moderation publication.
            if ($claim['claim_type'] === 'member_age') {
                $lock=$this->pdo->prepare("SELECT id FROM ac_users WHERE id=? AND role='member' FOR UPDATE");
                $lock->execute([$claim['subject_id']]);
                if (!$lock->fetchColumn()) throw new RuntimeException('Unknown member.');
            } else {
                $lookup=$this->pdo->prepare('SELECT content_id FROM ac_performer_records WHERE id=?');
                $lookup->execute([$claim['subject_id']]);
                $contentId=(int)$lookup->fetchColumn();
                if ($contentId<1) throw new RuntimeException('Unknown performer record.');
                $contentLock=$this->pdo->prepare('SELECT id FROM ac_content WHERE id=? FOR UPDATE');
                $contentLock->execute([$contentId]);
                if (!$contentLock->fetchColumn()) throw new RuntimeException('Unknown performer record.');
                $lock=$this->pdo->prepare('SELECT id,content_id FROM ac_performer_records WHERE id=? AND content_id=? FOR UPDATE');
                $lock->execute([$claim['subject_id'],$contentId]);
                $performer=$lock->fetch(PDO::FETCH_ASSOC);
                if (!is_array($performer)) throw new RuntimeException('Unknown performer record.');
                if($isConsent&&(int)$performer['content_id']!==$claim['content_id'])
                    throw new RuntimeException('Performer consent content scope changed.');
            }
            $dupe=$this->pdo->prepare('SELECT r.id,r.claim_type,r.subject_id,r.decision,r.reference_sha256,r.occurred_at,
                    s.content_id,s.media_set_sha256
                FROM ac_verification_receipts r
                LEFT JOIN ac_performer_consent_scopes s ON s.receipt_id=r.id
                WHERE r.provider=? AND r.event_id=? LIMIT 1');
            $dupe->execute([$provider,$claim['event_id']]);
            $existing=$dupe->fetch(PDO::FETCH_ASSOC);
            $eventTime=gmdate('Y-m-d H:i:s',$claim['occurred_at']);
            if (is_array($existing)) {
                // An event ID is idempotent only if its independently signed
                // subject, decision, reference and time are identical.
                if (($existing['claim_type']??null)!==$claim['claim_type']
                    || (int)($existing['subject_id']??0)!==$claim['subject_id']
                    || ($existing['decision']??null)!==$claim['decision']
                    || !is_string($existing['reference_sha256']??null)
                    || !hash_equals($existing['reference_sha256'],hash('sha256',$claim['reference']))
                    || ($existing['occurred_at']??null)!==$eventTime
                    || ($isConsent&&((int)($existing['content_id']??0)!==$claim['content_id']
                        ||($isConsentGrant&&(!is_string($existing['media_set_sha256']??null)
                            ||!hash_equals($existing['media_set_sha256'],$claim['media_set_sha256'])))
                        ||(!$isConsentGrant&&$existing['media_set_sha256']!==null)))
                    || (!$isConsent&&$existing['content_id']!==null)) {
                    throw new RuntimeException('Conflicting verification provider event ID.');
                }
                $this->pdo->commit();
                return false;
            }
            if($isConsentGrant){
                $current=PerformerConsentScope::digestForContent($this->pdo,(int)$performer['content_id']);
                if(!is_string($current)||!hash_equals($current,$claim['media_set_sha256']))
                    throw new RuntimeException('Performer consent media scope does not match current evidence.');
            }
            // The most recent decision governs the subject across ALL
            // configured providers. Rotating an adapter cannot replay an
            // older "verified" decision over a newer revocation.
            $latest=$this->pdo->prepare('SELECT occurred_at FROM ac_verification_receipts WHERE claim_type=? AND subject_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1');
            $latest->execute([$claim['claim_type'],$claim['subject_id']]);
            $previous=$latest->fetchColumn();
            // Reject old/out-of-order decisions, including those arriving with a fresh HTTP signature.
            if (is_string($previous) && $previous >= $eventTime) {
                throw new RuntimeException('Stale provider decision.');
            }
            $q = $this->pdo->prepare('INSERT IGNORE INTO ac_verification_receipts (provider,event_id,claim_type,subject_id,decision,reference_sha256,occurred_at,received_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([$provider, $claim['event_id'], $claim['claim_type'], $claim['subject_id'], $claim['decision'], hash('sha256',$claim['reference']),$eventTime]);
            if ($q->rowCount() !== 1) { $this->pdo->commit(); return false; }
            $receiptId=(int)$this->pdo->lastInsertId();
            if($isConsent){
                $q=$this->pdo->prepare('INSERT INTO ac_performer_consent_scopes
                    (receipt_id,performer_id,content_id,media_set_sha256,created_at)
                    VALUES (?,?,?,?,UTC_TIMESTAMP())');
                $q->execute([$receiptId,$claim['subject_id'],$claim['content_id'],
                    $isConsentGrant?$claim['media_set_sha256']:null]);
            }
            $verified = $claim['decision'] === 'verified';
            if ($claim['claim_type'] === 'member_age') {
                if ($verified) {
                    $q = $this->pdo->prepare('INSERT INTO ac_age_verifications (user_id,provider,verification_ref_hash,verified_at,expires_at) VALUES (?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 365 DAY)) ON DUPLICATE KEY UPDATE provider=VALUES(provider),verification_ref_hash=VALUES(verification_ref_hash),verified_at=VALUES(verified_at),expires_at=VALUES(expires_at)');
                    $q->execute([$claim['subject_id'],$provider,hash('sha256',$claim['reference'])]);
                } else {
                    $this->pdo->prepare('DELETE FROM ac_age_verifications WHERE user_id=?')->execute([$claim['subject_id']]);
                }
                // Member remains pending until separately reviewed and email confirmed.
            } else {
                $field = $claim['claim_type'] === 'performer_age' ? 'verified_at' : 'consent_at';
                // Field name is from strict enum, not request interpolation.
                $this->pdo->prepare('UPDATE ac_performer_records SET ' . $field . '=?,review_status=? WHERE id=?')
                    ->execute([$verified ? gmdate('Y-m-d H:i:s') : null, 'pending', $claim['subject_id']]);
                // Any new evidence or revocation invalidates previous moderation approval.
                $this->pdo->prepare("UPDATE ac_content SET status='quarantined',review_status='pending' WHERE id=? AND status='published'")
                    ->execute([(int)$performer['content_id']]);
                $this->pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE content_id=?")
                    ->execute([(int)$performer['content_id']]);
            }
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
