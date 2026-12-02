<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use AdultCore\Billing\PurchaseLifecycle;
use AdultCore\Billing\SubscriptionLifecycle;
use AdultCore\Verification\PerformerConsentScope;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Default-deny private content authorization; never trust member-supplied tier IDs. */
final class Entitlements
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases = false,
        private readonly bool $requireVerifiedSubscriptions = false,
        private readonly ?string $verifiedPurchaseProvider = null
    ) {}

    public function canView(int $userId, int $contentId, ?DateTimeImmutable $now = null): bool
    {
        if ($userId < 1 || $contentId < 1 || ($this->requireVerifiedSubscriptions && $this->pdo->inTransaction())) return false;
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $when = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('SELECT c.status,c.visibility,c.tier_id,c.review_status,c.requires_consent,c.expected_performers,u.role,u.status AS user_status '
            . 'FROM ac_content c JOIN ac_users u ON u.id = :user_id WHERE c.id = :content_id LIMIT 1');
        $stmt->execute(['user_id'=>$userId, 'content_id'=>$contentId]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($record) || $record['status'] !== 'published' || $record['review_status'] !== 'approved'
            || $record['user_status'] !== 'active') return false;

        // An open complaint blocks all private delivery, including administrators.
        $open=$this->pdo->prepare("SELECT 1 FROM ac_content_reports WHERE content_id=? AND status='open' LIMIT 1");
        $open->execute([$contentId]);
        if ($open->fetchColumn()) return false;

        if ((int)$record['requires_consent'] === 1) {
            // Unspecified expected performer count cannot prove all performers are covered.
            $expected = (int) $record['expected_performers'];
            if ($expected < 1 || $expected > 100) return false;
            $q=$this->pdo->prepare("SELECT COUNT(*) AS total,
                SUM(CASE WHEN review_status='approved' AND verified_at IS NOT NULL AND consent_at IS NOT NULL THEN 1 ELSE 0 END) AS approved
                FROM ac_performer_records WHERE content_id=?");
            $q->execute([$contentId]);
            $coverage=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($coverage) || (int)$coverage['total'] !== $expected || (int)$coverage['approved'] !== $expected) return false;
            if(!PerformerConsentScope::contentCovered($this->pdo,$contentId))return false;
        }
        // Purchase fulfillment is strictly member-scoped, even for staff.
        if (($record['visibility']==='purchase' || ($this->requireVerifiedSubscriptions && $record['visibility']==='paid')) && $record['role']!=='member') return false;
        if (in_array($record['role'], ['owner', 'admin'], true)) return true;
        if ($record['role'] !== 'member') return false;
        // Email ownership is an additional independent prerequisite, not age verification.
        $email=$this->pdo->prepare('SELECT 1 FROM ac_member_email_confirmations WHERE user_id=? AND confirmed_at IS NOT NULL LIMIT 1');
        $email->execute([$userId]);
        if (!$email->fetchColumn()) return false;
        $q = $this->pdo->prepare('SELECT 1 FROM ac_age_verifications WHERE user_id=? AND verified_at <= ? '
            . 'AND (expires_at IS NULL OR expires_at > ?) LIMIT 1');
        $q->execute([$userId,$when,$when]);
        if (!$q->fetchColumn()) return false;
        // Explicit provider-scoped opt-in only. The production caller remains
        // default-off until a private approval record selects the independently
        // reviewed provider namespace. One-time purchase visibility is separate
        // from paid membership tiers.
        if ($record['visibility'] === 'purchase') {
            return $this->allowVerifiedPurchases && $record['tier_id'] === null
                && (int)$record['requires_consent'] === 1
                && (new PurchaseLifecycle($this->pdo))->hasPaidPurchase(
                    $userId,$contentId,$this->verifiedPurchaseProvider
                );
        }
        if ($record['visibility'] === 'members' && $record['tier_id'] === null) return true;
        if ($record['visibility'] !== 'paid' || $record['tier_id'] === null) return false;
        // Explicit verified billing policy replaces, rather than augments,
        // the legacy local membership grant. Missing billing tables deny.
        if ($this->requireVerifiedSubscriptions) {
            if ((int)$record['requires_consent'] !== 1) return false;
            $tierId=(int)$record['tier_id'];
            $q=$this->pdo->prepare('SELECT 1 FROM ac_membership_tiers WHERE id=? AND is_active=1 LIMIT 1');
            $q->execute([$tierId]);$active=(bool)$q->fetchColumn();$q->closeCursor();
            return $active && (new SubscriptionLifecycle($this->pdo))->hasPaidPeriod($userId,$tierId,$now);
        }
        $q = $this->pdo->prepare('SELECT 1 FROM ac_memberships m JOIN ac_membership_tiers t ON t.id=m.tier_id '
            . 'WHERE m.user_id=? AND m.tier_id=? AND t.is_active=1 '
            . "AND m.status='active' AND m.starts_at<=? AND m.expires_at>? LIMIT 1");
        $q->execute([$userId,$record['tier_id'],$when,$when]);
        return (bool)$q->fetchColumn();
    }
}
