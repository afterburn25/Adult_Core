<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Hold asset rows through reference commit. This is not deletion authorization. */
final class DesignImageReferenceLocks
{
    /** @param list<int> $ids */
    public static function require(PDO $pdo,array $ids,bool $public=false): void
    {
        if (!$pdo->inTransaction()) throw new RuntimeException('Design image reference checks require an active transaction.');
        $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
        if ($ids===[]) return;
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver,['mysql','sqlite'],true)) throw new RuntimeException('Unsupported design image reference database.');
        // SQLite is used by isolated tests; installed databases use InnoDB.
        $q=$pdo->prepare('SELECT public_ok FROM ac_design_assets WHERE id=?'.($driver==='mysql'?' FOR UPDATE':''));
        foreach ($ids as $id) {
            if (!is_int($id)||$id<1) throw new RuntimeException('Invalid design image reference.');
            $q->execute([$id]);$value=$q->fetchColumn();$q->closeCursor();
            if ($value===false) throw new RuntimeException('Choose an existing local design image.');
            if ($public&&(int)$value!==1) throw new RuntimeException('A layout image is not approved for public decorative use.');
        }
    }
}
