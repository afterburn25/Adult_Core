<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Candidate logical retirement. Retains the original private bytes in the
 * existing backup namespace; no rename, unlink, restore or public endpoint.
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
     * Read-only recovery inspection. Status is evidence of current state,
     * not permission to restore or delete; an unreadable record throws.
     * @return array{asset_id:int,status:string}
     */
    public function inspectRecovery(int $id):array
    {
        $this->begin($id);
        try {
            $record=(new DesignImageRetirementJournal($this->pdo,$this->root))->load($id);
            if ($record===null) return ['asset_id'=>$id,'status'=>'no_record'];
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
            if ($rows===[]) return ['asset_id'=>$id,'status'=>'retired_bytes_retained'];
            $active=DesignImageRetirementRecord::fromCustody($id,$rows[0],$bytes);
            return ['asset_id'=>$id,'status'=>$active===$record?'active_matches_record':'identity_conflict'];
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
