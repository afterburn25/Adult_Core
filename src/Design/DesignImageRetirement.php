<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Candidate logical retirement. Retains the original private bytes in the
 * existing backup namespace; no rename, unlink or public endpoint.
 * Not wired into installation or runtime until the authority audit,
 * migration, recovery and backup acceptance are complete.
 */
final class DesignImageRetirement
{
    public function __construct(private readonly PDO $pdo,private readonly string $root) {}

    /** Atomically retain immutable recovery evidence and remove the active row. */
    public function retire(int $id):array
    {
        $this->begin($id);
        try {
            // Lock before the first consistent read; all cooperating reference
            // writers must hold this same row through their commit.
            DesignImageReferenceLocks::require($this->pdo,[$id]);
            $usage=(new DesignImageUsage($this->pdo))->inspect($id);
            if (!$usage['complete']||array_sum($usage['counts'])!==0) {
                throw new RuntimeException('Retirement requires a complete inventory with no saved references.');
            }
            $record=(new DesignImageRetirementJournal($this->pdo,$this->root))->recordObservation($id);
            // No ON DELETE SET NULL of a legacy hero is acceptable. Explicit
            // current-read guard is additional to the locked snapshot.
            $q=$this->pdo->prepare('SELECT id FROM ac_design_settings WHERE hero_asset_id=? FOR UPDATE');
            $q->execute([$id]);$hero=$q->fetchColumn();$q->closeCursor();
            if ($hero!==false) throw new RuntimeException('Design Image is selected as a legacy hero.');
            $q=$this->pdo->prepare('DELETE FROM ac_design_assets WHERE id=?');
            $q->execute([$id]);
            if ($q->rowCount()!==1) throw new RuntimeException('Design Image retirement did not remove exactly one active row.');
            $this->pdo->commit();
            return $record;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Restore the exact original identity and retained bytes as a private image.
     * Historical public approval remains in the immutable journal, but is not
     * automatically reinstated. Never overwrite an active row or consume the
     * journal. Restoration closes precisely the requested unresolved cycle.
     */
    public function restore(int $id,int $expectedCycle):array
    {
        if ($expectedCycle<1) throw new RuntimeException('Invalid retirement cycle.');
        $this->begin($id);
        try {
            // Same lock order as retirement: asset identity before journal.
            // InnoDB locks the missing key range; unique constraints are an
            // additional guard against a concurrent identity claimant.
            $q=$this->pdo->prepare('SELECT id FROM ac_design_assets WHERE id=? FOR UPDATE');
            $q->execute([$id]);$existing=$q->fetchColumn();$q->closeCursor();
            if ($existing!==false) throw new RuntimeException('Restore refuses an existing active asset identity.');
            $journal=new DesignImageRetirementJournal($this->pdo,$this->root);
            $latest=$journal->latest($id,true);
            if ($latest===null||$latest['cycle']!==$expectedCycle||$latest['restored_at']!==null) {
                throw new RuntimeException('Restore refuses a missing, stale or already restored retirement cycle.');
            }
            $journal->requireOpenCycle($id,$expectedCycle);
            $record=$latest['record'];
            $q=$this->pdo->prepare('SELECT id FROM ac_design_assets WHERE filename=? FOR UPDATE');
            $q->execute([$record['filename']]);$existing=$q->fetchColumn();$q->closeCursor();
            if ($existing!==false) throw new RuntimeException('Restore refuses an existing active filename.');
            $custody=new DesignImageFileCustody($this->root);
            $bytes=$custody->inspect($record);
            if (!hash_equals($record['sha256'],$bytes['sha256'])) {
                throw new RuntimeException('Retained Design Image bytes do not match the retirement record.');
            }
            // Reinsert only within this transaction; the inventory requires
            // an existing asset row. No other connection sees it yet.
            $q=$this->pdo->prepare('INSERT INTO ac_design_assets(id,filename,mime,byte_size,public_ok,created_at)
                VALUES (?,?,?,?,0,?)');
            $q->execute([$id,$record['filename'],$record['mime'],$record['byte_size'],$record['created_at']]);
            if ($q->rowCount()!==1) throw new RuntimeException('Restore did not create exactly one active row.');
            // A stale or damaged retained document must not silently become
            // live again when its formerly absent image ID is restored.
            $usage=(new DesignImageUsage($this->pdo))->inspect($id);
            if (!$usage['complete']||array_sum($usage['counts'])!==0) {
                throw new RuntimeException('Restore requires a complete inventory with no saved references.');
            }
            $verified=$custody->inspect($record);
            if (!hash_equals($record['sha256'],$verified['sha256'])) {
                throw new RuntimeException('Retained Design Image bytes changed during restoration.');
            }
            $journal->markRestored($id,$expectedCycle);
            $this->pdo->commit();
            return ['asset_id'=>$id,'status'=>'restored_private','public_ok'=>false];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Read-only recovery inspection. Status is evidence of current state,
     * not permission to restore or delete; an unreadable record throws.
     * @return array{asset_id:int,status:string}
     */
    public function inspectRecovery(int $id):array
    {
        $this->begin($id);
        try {
            $latest=(new DesignImageRetirementJournal($this->pdo,$this->root))->latest($id);
            if ($latest===null) return ['asset_id'=>$id,'status'=>'no_record'];
            $record=$latest['record'];
            $q=$this->pdo->prepare('SELECT id,filename,mime,byte_size,public_ok,created_at FROM ac_design_assets WHERE id=? OR filename=?');
            $q->execute([$id,$record['filename']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            if (count($rows)>1||(count($rows)===1&&(string)$rows[0]['id']!==(string)$id)) {
                return ['asset_id'=>$id,'status'=>'identity_conflict'];
            }
            try {
                $bytes=(new DesignImageFileCustody($this->root))->inspect($record);
            } catch (RuntimeException) {
                return ['asset_id'=>$id,'status'=>'bytes_unverified'];
            }
            if (!hash_equals($record['sha256'],$bytes['sha256'])) return ['asset_id'=>$id,'status'=>'bytes_unverified'];
            if ($rows===[]) return ['asset_id'=>$id,'status'=>$latest['restored_at']===null?'retired_bytes_retained':'identity_conflict'];
            $active=DesignImageRetirementRecord::fromCustody($id,$rows[0],$bytes);
            if ($active===$record) return ['asset_id'=>$id,'status'=>'active_matches_record'];
            // A restored private row can deliberately differ from an
            // originally approved asset by the public approval flag only.
            $privateRecord=$record;$privateRecord['public_ok']=false;
            return ['asset_id'=>$id,'status'=>$active===$privateRecord?'active_matches_private_record':'identity_conflict'];
        } finally {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }

    private function begin(int $id):void
    {
        if ($id<1) throw new RuntimeException('Invalid Design Image identity.');
        DesignImageRetirementJournalSchema::verify($this->pdo);
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
    }
}
