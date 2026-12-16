<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/**
 * Read-only retirement preflight, never an authorization or a deletion ticket.
 * A future mutator must recheck inside its own transaction and retain its lock
 * through the state change. No filesystem access or mutation is performed here.
 */
final class DesignImageRetirementPreflight
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array{asset_id:int,status:string,complete:bool,counts:array<string,int>} */
    public function inspect(int $id): array
    {
        if ($id<1) throw new RuntimeException('Invalid design image.');
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION
            ||$this->pdo->inTransaction()) {
            throw new RuntimeException('Image retirement preflight requires an idle installed database connection.');
        }

        // Scope the isolation level to the next transaction, not the session.
        // The first non-locking read must occur AFTER acquisition of the asset
        // row lock, so a pre-existing consistent snapshot cannot hide a writer
        // that committed while the lock was being acquired.
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
        try {
            DesignImageReferenceLocks::require($this->pdo,[$id]);
            $report=(new DesignImageUsage($this->pdo))->inspect($id);
            $status=!$report['complete']?'incomplete'
                :(array_sum($report['counts'])>0?'referenced':'no_saved_references_observed');
            return ['asset_id'=>$id,'status'=>$status,'complete'=>$report['complete'],'counts'=>$report['counts']];
        } finally {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }
}
