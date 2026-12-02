<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use AdultCore\Member\PasswordRecovery;
use AdultCore\Membership\Entitlements;
use PDO;
use RuntimeException;

/**
 * Internal authorization for a future registered private HLS asset.
 * Caller must establish a signed Pro installation, a valid member session
 * and licensed route independently, and validate the actual bundle.
 * No registration, media publication, token issuance or HTTP serving.
 */
final class PrivateVideoAccess
{
    public const MIME='application/vnd.apple.mpegurl';

    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases = false,
        private readonly bool $requireVerifiedSubscriptions = false,
        private readonly ?string $verifiedPurchaseProvider = null
    ) {}

    /**
     * Resolve only an explicitly approved HLS asset attached to a currently
     * entitled, consent-reviewed private gallery. Never return a storage key
     * to a browser. The member ID and generation must come from the session.
     *
     * @return array{content_id:int,bundle_key:string}|null
     */
    public function authorize(int $memberId,int $generation,int $assetId,bool $requirePurchase = false):?array
    {
        if($memberId<1||$generation<0||$assetId<1||($requirePurchase&&!$this->allowVerifiedPurchases))return null;
        // Require an idle connection so that a caller's stale transaction
        // snapshot cannot preserve a revoked membership or session.
        if($this->pdo->inTransaction())throw new RuntimeException('Video authorization requires current database state.');
        if(!$this->activeSession($memberId,$generation))return null;
        $q=$this->pdo->prepare("SELECT m.content_id,m.private_storage_key,c.visibility
            FROM ac_media m JOIN ac_content c ON c.id=m.content_id
            WHERE m.id=? AND m.mime_type=? AND m.review_status='approved'
              AND c.status='published' AND c.review_status='approved'
              AND (c.visibility IN ('members','paid') OR (c.visibility='purchase' AND ?=1))
              AND (?=0 OR c.visibility='purchase') AND c.requires_consent=1 LIMIT 1");
        $q->execute([$assetId,self::MIME,$this->allowVerifiedPurchases ? 1 : 0,$requirePurchase ? 1 : 0]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!is_array($row)||!is_string($row['private_storage_key']??null)
            ||preg_match('/^[a-f0-9]{40}$/D',$row['private_storage_key'])!==1
            ||(int)$row['content_id']<1)return null;
        $contentId=(int)$row['content_id'];
        if(!(new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider))->canView($memberId,$contentId))return null;
        // Recheck the same asset mapping and consent requirement, then
        // current session and entitlement before exposing private metadata.
        $q->execute([$assetId,self::MIME,$this->allowVerifiedPurchases ? 1 : 0,$requirePurchase ? 1 : 0]);
        $current=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if($current!==$row||!$this->activeSession($memberId,$generation)
            ||!(new Entitlements($this->pdo,$this->allowVerifiedPurchases,
                $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider))->canView($memberId,$contentId))return null;
        return ['content_id'=>$contentId,'bundle_key'=>$row['private_storage_key']];
    }

    private function activeSession(int $memberId,int $generation):bool
    {
        $q=$this->pdo->prepare("SELECT 1 FROM ac_users WHERE id=? AND role='member' AND status='active' LIMIT 1");
        $q->execute([$memberId]);
        $active=(bool)$q->fetchColumn();
        $q->closeCursor();
        return $active&&(new PasswordRecovery($this->pdo))->generation($memberId)===$generation;
    }

    /** Strict path grammar for future authenticated relative HLS requests.
     * No query parameters, percent decoding, arbitrary filenames or URLs.
     * @return array{asset_id:int,relative_path:string,mime_type:string}|null
     */
    public static function parsePath(string $path):?array
    {
        if(preg_match('#^/video/([1-9][0-9]{0,17})/(master\.m3u8|(?:low|high)/(?:index\.m3u8|seg-000(?:[0-5][0-9]|6[0-3])\.ts))$#D',$path,$m)!==1)
            return null;
        return ['asset_id'=>(int)$m[1],'relative_path'=>$m[2],
            'mime_type'=>str_ends_with($m[2],'.m3u8')?self::MIME:'video/mp2t'];
    }
}
