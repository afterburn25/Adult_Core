<?php

declare(strict_types=1);

namespace AdultCore\Verification;

use PDO;
use Throwable;

/** Canonical provider scope over the current retained media evidence set. */
final class PerformerConsentScope
{
    public static function digestForContent(PDO $pdo,int $contentId):?string
    {
        if($contentId<1)return null;
        try{
            $q=$pdo->prepare('SELECT id FROM ac_content WHERE id=? LIMIT 1');
            $q->execute([$contentId]);
            if(!$q->fetchColumn())return null;
            $q=$pdo->prepare('SELECT id,mime_type,private_storage_key
                FROM ac_media WHERE content_id=? ORDER BY id ASC LIMIT 41');
            $q->execute([$contentId]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)>40)return null;
            $canonical="adult-core-performer-consent-media-set-v1\ncontent:".$contentId."\n";
            foreach($rows as $row){
                $mime=$row['mime_type']??null;$key=$row['private_storage_key']??null;
                if(!is_string($mime)||preg_match('/^[a-z0-9][a-z0-9.+-]{0,63}\/[a-z0-9][a-z0-9.+-]{0,63}$/D',$mime)!==1
                    ||!is_string($key)||preg_match('/^[a-f0-9]{40}$/D',$key)!==1)return null;
                $identity=hash('sha256',"adult-core-consent-asset-v1\n".(int)$row['id']."\n".$mime."\n".$key);
                $canonical.=(int)$row['id']."\t".$mime."\t".$identity."\n";
            }
            return hash('sha256',$canonical);
        }catch(Throwable){return null;}
    }

    public static function performerCovered(PDO $pdo,int $performerId,int $contentId):bool
    {
        if($performerId<1||$contentId<1)return false;
        try{
            if(!PerformerConsentScopeSchema::installed($pdo))return false;
            $q=$pdo->prepare("SELECT r.decision,s.content_id,s.media_set_sha256
                FROM ac_verification_receipts r
                JOIN ac_performer_consent_scopes s ON s.receipt_id=r.id AND s.performer_id=r.subject_id
                WHERE r.claim_type='performer_consent' AND r.subject_id=?
                ORDER BY r.occurred_at DESC,r.id DESC LIMIT 1");
            $q->execute([$performerId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            $current=self::digestForContent($pdo,$contentId);
            return is_array($row)&&$row['decision']==='verified'&&(int)$row['content_id']===$contentId
                &&is_string($current)&&is_string($row['media_set_sha256']??null)
                &&hash_equals($row['media_set_sha256'],$current);
        }catch(Throwable){return false;}
    }

    public static function contentCovered(PDO $pdo,int $contentId):bool
    {
        if($contentId<1)return false;
        try{
            $q=$pdo->prepare('SELECT id FROM ac_performer_records WHERE content_id=? ORDER BY id ASC');
            $q->execute([$contentId]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
            if($ids===[])return false;
            foreach($ids as $id)if(!self::performerCovered($pdo,(int)$id,$contentId))return false;
            return true;
        }catch(Throwable){return false;}
    }
}
