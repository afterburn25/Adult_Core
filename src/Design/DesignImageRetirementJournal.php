<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/**
 * Candidate internal journal store. A caller must own a transaction, which
 * it may commit or roll back. The record only attests observed file custody;
 * it does not block later references, grant retirement or mutate asset rows.
 */
final class DesignImageRetirementJournal
{
    public function __construct(private readonly PDO $pdo,private readonly string $root) {}

    public function recordObservation(int $id):array
    {
        if ($id<1||$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION
            ||!$this->pdo->inTransaction()) {
            throw new RuntimeException('Retirement journal writes require an owning installed database transaction.');
        }
        $q=$this->pdo->prepare('SELECT filename,mime,byte_size,public_ok,created_at FROM ac_design_assets WHERE id=? FOR UPDATE');
        $q->execute([$id]);$asset=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!is_array($asset)) throw new RuntimeException('Design Image not found.');
        $custody=(new DesignImageFileCustody($this->root))->inspect($asset);
        $record=DesignImageRetirementRecord::fromCustody($id,$asset,$custody);
        // A plain INSERT rejects a duplicate, never overwriting prior evidence.
        $q=$this->pdo->prepare('INSERT INTO ac_design_image_retirements(asset_id,record_json,created_at) VALUES (?,?,UTC_TIMESTAMP())');
        $q->execute([$id,json_encode($record,JSON_THROW_ON_ERROR)]);
        if ($q->rowCount()!==1) throw new RuntimeException('Retirement observation was not recorded.');
        return $record;
    }

    public function load(int $id,bool $lock=false):?array
    {
        if ($id<1) throw new RuntimeException('Invalid retirement record identity.');
        if ($lock&&!$this->pdo->inTransaction()) throw new RuntimeException('Retirement record lock requires an owning transaction.');
        $q=$this->pdo->prepare('SELECT CASE WHEN OCTET_LENGTH(record_json)<=2048 THEN record_json ELSE NULL END
            FROM ac_design_image_retirements WHERE asset_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$id]);$value=$q->fetchColumn();$q->closeCursor();
        if ($value===false) return null;
        if (!is_string($value)) throw new RuntimeException('Retirement record is unreadable or oversized.');
        return DesignImageRetirementRecord::decode($value,$id);
    }
}
