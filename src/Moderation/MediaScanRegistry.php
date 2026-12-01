<?php

declare(strict_types=1);

namespace AdultCore\Moderation;

use AdultCore\Media\PrivateMedia;
use PDO;
use RuntimeException;
use Throwable;

/** Stores scanner decisions only after matching them to the exact local bytes. */
final class MediaScanRegistry
{
    public const MAX_RECEIPT_AGE_SECONDS=7*86400;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PrivateMedia $storage,
    ) {}

    /** @param array{event_id:string,media_id:int,decision:string,object_sha256:string,reference:string,engine:string,engine_version:string,definitions_at:int,occurred_at:int} $claim */
    public function apply(string $provider,array $claim): bool
    {
        if (preg_match('/^[a-z][a-z0-9_-]{2,39}$/D',$provider)!==1) {
            throw new RuntimeException('Media scanner provider ID not valid.');
        }
        self::validateClaim($claim);
        $this->pdo->beginTransaction();
        try {
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_media WHERE id=?');
            $lookup->execute([$claim['media_id']]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Unknown private media record.');
            $q=$this->pdo->prepare('SELECT status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $contentStatus=$q->fetchColumn();
            $q=$this->pdo->prepare('SELECT private_storage_key,review_status FROM ac_media WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$claim['media_id'],$contentId]);
            $media=$q->fetch(PDO::FETCH_ASSOC);
            if ($contentStatus===false || !is_array($media)) {
                throw new RuntimeException('Unknown private media record.');
            }
            $file=$this->storage->locate((string)$media['private_storage_key']);
            if ($file===null) throw new RuntimeException('Private media bytes unavailable.');
            $actual=hash_file('sha256',$file['path']);
            if (!is_string($actual) || !hash_equals($claim['object_sha256'],$actual)) {
                throw new RuntimeException('Media scan does not match current private bytes.');
            }
            $eventTime=gmdate('Y-m-d H:i:s',$claim['occurred_at']);
            $definitionsTime=gmdate('Y-m-d H:i:s',$claim['definitions_at']);
            $dupe=$this->pdo->prepare('SELECT media_id,decision,object_sha256,reference_sha256,
                engine,engine_version,definitions_at,occurred_at
                FROM ac_media_scan_receipts WHERE provider=? AND event_id=? LIMIT 1');
            $dupe->execute([$provider,$claim['event_id']]);
            $existing=$dupe->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if ((int)$existing['media_id']!==$claim['media_id']
                    || $existing['decision']!==$claim['decision']
                    || !hash_equals((string)$existing['object_sha256'],$claim['object_sha256'])
                    || !hash_equals((string)$existing['reference_sha256'],hash('sha256',$claim['reference']))
                    || $existing['engine']!==$claim['engine']
                    || $existing['engine_version']!==$claim['engine_version']
                    || $existing['definitions_at']!==$definitionsTime
                    || $existing['occurred_at']!==$eventTime) {
                    throw new RuntimeException('Conflicting media scanner event ID.');
                }
                $this->pdo->commit();
                return false;
            }
            $latest=$this->pdo->prepare('SELECT occurred_at FROM ac_media_scan_receipts
                WHERE media_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1');
            $latest->execute([$claim['media_id']]);
            $previous=$latest->fetchColumn();
            if (is_string($previous) && $previous>=$eventTime) {
                throw new RuntimeException('Stale media scanner decision.');
            }
            $q=$this->pdo->prepare('INSERT INTO ac_media_scan_receipts
                (media_id,provider,event_id,decision,object_sha256,reference_sha256,
                 engine,engine_version,definitions_at,occurred_at,received_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([$claim['media_id'],$provider,$claim['event_id'],$claim['decision'],
                $claim['object_sha256'],hash('sha256',$claim['reference']),$claim['engine'],
                $claim['engine_version'],$definitionsTime,$eventTime]);

            if ($claim['decision']==='infected') {
                $this->pdo->prepare("UPDATE ac_media SET review_status='rejected' WHERE id=?")
                    ->execute([$claim['media_id']]);
            } elseif ($media['review_status']!=='rejected') {
                // A new clean/error decision is evidence for another human
                // review, never an automatic media approval.
                $this->pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE id=?")
                    ->execute([$claim['media_id']]);
            }
            if ($contentStatus!=='rejected') {
                $nextStatus=$contentStatus==='published' || $claim['decision']==='infected'
                    ? 'quarantined':$contentStatus;
                $this->pdo->prepare("UPDATE ac_content SET status=?,review_status='pending' WHERE id=?")
                    ->execute([$nextStatus,$contentId]);
            }
            $this->pdo->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return array{decision:string,engine:string,engine_version:string,occurred_at:string}|null */
    public function latest(int $mediaId): ?array
    {
        if ($mediaId<1) return null;
        $q=$this->pdo->prepare('SELECT decision,engine,engine_version,occurred_at
            FROM ac_media_scan_receipts WHERE media_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1');
        $q->execute([$mediaId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    public function currentlyClean(int $mediaId,string $storageKey,?string $mimeType=null): bool
    {
        if ($mediaId<1) return false;
        $file=$this->storage->locate($storageKey);
        if ($file===null) return false;
        if ($mimeType!==null && !PrivateMedia::safeToServe($file['path'],$mimeType,$file['bytes'])) {
            return false;
        }
        $actual=hash_file('sha256',$file['path']);
        if (!is_string($actual)) return false;
        $q=$this->pdo->prepare('SELECT decision,object_sha256,definitions_at,occurred_at
            FROM ac_media_scan_receipts
            WHERE media_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1');
        $q->execute([$mediaId]);
        $latest=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($latest) && self::receiptFresh($latest)
            && is_string($latest['object_sha256']??null)
            && hash_equals($latest['object_sha256'],$actual);
    }

    /** @param array<string,mixed> $receipt */
    public static function receiptFresh(array $receipt,?int $now=null): bool
    {
        $now??=time();
        if (($receipt['decision']??null)!=='clean') return false;
        $definitions=self::utcTimestamp($receipt['definitions_at']??null);
        $occurred=self::utcTimestamp($receipt['occurred_at']??null);
        return $definitions!==null && $occurred!==null
            && $definitions<=$occurred+300 && $occurred<=$now+300
            && $definitions>=$now-self::MAX_RECEIPT_AGE_SECONDS
            && $occurred>=$now-self::MAX_RECEIPT_AGE_SECONDS;
    }

    private static function validateClaim(array $claim): void
    {
        $required=['event_id','media_id','decision','object_sha256','reference','engine',
            'engine_version','definitions_at','occurred_at'];
        if (array_diff($required,array_keys($claim))!==[] || count($claim)!==count($required)
            || !is_string($claim['event_id']??null)
            || preg_match('/^[A-Za-z0-9_-]{8,120}$/D',$claim['event_id'])!==1
            || !is_int($claim['media_id']??null) || $claim['media_id']<1
            || !in_array($claim['decision']??null,['clean','infected','error'],true)
            || !is_string($claim['object_sha256']??null)
            || preg_match('/^[a-f0-9]{64}$/D',$claim['object_sha256'])!==1
            || !is_string($claim['reference']??null)
            || preg_match('/^[A-Za-z0-9_.:-]{8,190}$/D',$claim['reference'])!==1
            || !is_string($claim['engine']??null)
            || preg_match('/^[A-Za-z0-9_. -]{2,64}$/D',$claim['engine'])!==1
            || !is_string($claim['engine_version']??null)
            || preg_match('/^[A-Za-z0-9_.+-]{1,64}$/D',$claim['engine_version'])!==1
            || !is_int($claim['definitions_at']??null)
            || !is_int($claim['occurred_at']??null)
            || $claim['occurred_at']>time()+300 || $claim['occurred_at']<time()-86400
            || $claim['definitions_at']>$claim['occurred_at']+300
            || $claim['definitions_at']<time()-7*86400) {
            throw new RuntimeException('Media scan claim is invalid.');
        }
    }

    private static function utcTimestamp(mixed $value): ?int
    {
        if (!is_string($value)
            || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)!==1) {
            return null;
        }
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new \DateTimeZone('UTC'));
        $errors=\DateTimeImmutable::getLastErrors();
        if ($date===false || ($errors!==false
            && ($errors['warning_count']!==0 || $errors['error_count']!==0))) {
            return null;
        }
        return $date->getTimestamp();
    }
}
