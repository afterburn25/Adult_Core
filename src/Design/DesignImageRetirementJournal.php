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
    private const PAGE_SIZE = 24;

    public function __construct(private readonly PDO $pdo,private readonly string $root) {}

    /** @return array{ids:list<int>,next_before:?int} */
    public function imagePage(?int $before = null): array
    {
        if ($before !== null && $before < 1) {
            throw new RuntimeException('Invalid retirement journal cursor.');
        }
        DesignImageRetirementJournalSchema::verifyForward($this->pdo);
        $query = $this->pdo->prepare('SELECT DISTINCT asset_id FROM ac_design_image_retirements'
            . ($before === null ? '' : ' WHERE asset_id < ?')
            . ' ORDER BY asset_id DESC LIMIT ' . (self::PAGE_SIZE + 1));
        $query->execute($before === null ? [] : [$before]);
        $ids = [];
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($id)) {
                throw new RuntimeException('Unreadable retirement journal identity.');
            }
            $ids[] = $id;
        }
        $nextBefore = null;
        if (count($ids) > self::PAGE_SIZE) {
            array_pop($ids);
            $nextBefore = $ids[self::PAGE_SIZE - 1];
        }
        return ['ids' => $ids, 'next_before' => $nextBefore];
    }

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
        $previous=$this->latest($id,true);
        $cycle=1;
        if ($previous!==null) {
            if ($previous['restored_at']===null||$previous['cycle']>=2147483647) {
                throw new RuntimeException('Retirement journal already has an unresolved cycle or has reached its cycle limit.');
            }
            // Original identity and bytes must persist; public approval may differ.
            $prior=$previous['record'];$prior['public_ok']=$record['public_ok'];
            if ($prior!==$record) throw new RuntimeException('Active image no longer matches its retirement history.');
            $this->requireOpenCycle($id,null);
            $cycle=$previous['cycle']+1;
        }
        $q=$this->pdo->prepare('INSERT INTO ac_design_image_retirements(asset_id,cycle,record_json,created_at) VALUES (?,?,?,UTC_TIMESTAMP())');
        $q->execute([$id,$cycle,json_encode($record,JSON_THROW_ON_ERROR)]);
        if ($q->rowCount()!==1) throw new RuntimeException('Retirement observation was not recorded.');
        return $record;
    }

    public function load(int $id,bool $lock=false):?array
    {
        return $this->latest($id,$lock)['record']??null;
    }

    /** @return array{cycle:int,restored_at:?string,record:array}|null */
    public function latest(int $id,bool $lock=false):?array
    {
        if ($id<1) throw new RuntimeException('Invalid retirement record identity.');
        if ($lock&&!$this->pdo->inTransaction()) throw new RuntimeException('Retirement record lock requires an owning transaction.');
        $q=$this->pdo->prepare('SELECT cycle,restored_at,CASE WHEN OCTET_LENGTH(record_json)<=2048 THEN record_json ELSE NULL END AS record_json
            FROM ac_design_image_retirements WHERE asset_id=? ORDER BY cycle DESC LIMIT 1'.($lock?' FOR UPDATE':''));
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if ($row===false) return null;
        $cycle=filter_var($row['cycle'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        if (!is_int($cycle)||!is_string($row['record_json'])
            ||($row['restored_at']!==null&&(!is_string($row['restored_at'])||$row['restored_at']==='0000-00-00 00:00:00'))) {
            throw new RuntimeException('Retirement record is unreadable or oversized.');
        }
        return ['cycle'=>$cycle,'restored_at'=>$row['restored_at'],
            'record'=>DesignImageRetirementRecord::decode($row['record_json'],$id)];
    }

    /** Current-read check for exactly the expected unresolved cycle, or none. */
    public function requireOpenCycle(int $id,?int $expected):void
    {
        if ($id<1||!$this->pdo->inTransaction()) throw new RuntimeException('Retirement cycle check requires an owning transaction.');
        $q=$this->pdo->prepare('SELECT cycle FROM ac_design_image_retirements
            WHERE asset_id=? AND restored_at IS NULL ORDER BY cycle LIMIT 2 FOR UPDATE');
        $q->execute([$id]);$cycles=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));$q->closeCursor();
        if ($cycles!==($expected===null?[]:[$expected])) throw new RuntimeException('Retirement history contains unexpected unresolved cycles.');
    }

    /** Close one cycle in the same transaction that restored the active row. */
    public function markRestored(int $id,int $cycle):void
    {
        if ($id<1||$cycle<1||!$this->pdo->inTransaction()) throw new RuntimeException('Retirement cycle closure requires an owning transaction.');
        $this->requireOpenCycle($id,$cycle);
        $q=$this->pdo->prepare('UPDATE ac_design_image_retirements SET restored_at=UTC_TIMESTAMP()
            WHERE asset_id=? AND cycle=? AND restored_at IS NULL');
        $q->execute([$id,$cycle]);
        if ($q->rowCount()!==1) throw new RuntimeException('Retirement cycle closure failed.');
    }
}
