<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Private repository. It does not render, expose assets or activate a theme. */
final class ThemeCustomizations
{
    public const RETAIN=30;

    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string,mixed> $blueprint @return array{revision:int,customization:array<string,mixed>,published:null|array{revision:int,customization:array<string,mixed>}} */
    public function load(string $themeId,array $blueprint):array
    {
        $empty=ThemeCustomization::empty($themeId);
        $q=$this->pdo->prepare('SELECT revision,draft_json,published_revision,published_json FROM ac_theme_customizations WHERE theme_id=?');$q->execute([$themeId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return ['revision'=>0,'customization'=>$empty,'published'=>null];
        $published=null;
        if ($row['published_revision']!==null||$row['published_json']!==null) {
            if ($row['published_revision']===null||!is_string($row['published_json'])) throw new RuntimeException('Theme publication snapshot is inconsistent.');
            $published=['revision'=>(int)$row['published_revision'],'customization'=>ThemeCustomization::decode($row['published_json'],$themeId,$blueprint)];
        }
        return ['revision'=>(int)$row['revision'],'customization'=>ThemeCustomization::decode((string)$row['draft_json'],$themeId,$blueprint),'published'=>$published];
    }

    /** Private read of the retained publication snapshot; this is not a public renderer or asset grant.
     * @param array<string,mixed> $blueprint @return null|array{revision:int,customization:array<string,mixed>}
     */
    public function snapshot(string $themeId,array $blueprint):?array
    {
        return $this->load($themeId,$blueprint)['published'];
    }

    /** @param array<string,mixed>|string $value @param array<string,mixed> $blueprint */
    public function save(string $themeId,array|string $value,int $expectedRevision,array $blueprint):int
    {
        $mutex=ThemeCustomizationMutex::acquire($this->pdo,$themeId);
        try {return $this->saveWithMutex($mutex,$themeId,$value,$expectedRevision,$blueprint);}
        finally {$mutex->release();}
    }

    /** @param array<string,mixed>|string $value @param array<string,mixed> $blueprint */
    public function saveWithMutex(ThemeCustomizationMutex $mutex,string $themeId,array|string $value,int $expectedRevision,array $blueprint):int
    {
        $mutex->assertHeld($this->pdo,$themeId);
        return $this->saveLocked($themeId,$value,$expectedRevision,$blueprint);
    }

    /** @param array<string,mixed>|string $value @param array<string,mixed> $blueprint */
    private function saveLocked(string $themeId,array|string $value,int $expectedRevision,array $blueprint):int
    {
        if ($expectedRevision<0||$expectedRevision>=4294967295) throw new RuntimeException('Invalid theme customization revision.');
        $customization=ThemeCustomization::decode($value,$themeId,$blueprint);
        $this->assertDesignAssets($customization,false);
        $json=ThemeCustomization::encode($customization);$next=$expectedRevision+1;$now=gmdate('Y-m-d H:i:s');
        $this->atomic(function () use ($themeId,$json,$expectedRevision,$next,$now):void {
            if ($expectedRevision===0) {
                try {
                    $q=$this->pdo->prepare('INSERT INTO ac_theme_customizations(theme_id,revision,draft_json,published_revision,published_json,updated_at) VALUES (?,?,?,NULL,NULL,?)');
                    $q->execute([$themeId,$next,$json,$now]);
                } catch (PDOException $e) {
                    if (($e->errorInfo[0]??$e->getCode())==='23000') throw new RuntimeException('Theme customization changed in another session. Reload before saving.');
                    throw $e;
                }
            } else {
                $q=$this->pdo->prepare('UPDATE ac_theme_customizations SET draft_json=?,revision=revision+1,updated_at=? WHERE theme_id=? AND revision=?');
                $q->execute([$json,$now,$themeId,$expectedRevision]);
            }
            if ($q->rowCount()!==1) throw new RuntimeException('Theme customization changed in another session. Reload before saving.');
            $q=$this->pdo->prepare('INSERT INTO ac_theme_customization_history(theme_id,revision,customization_json,saved_at) VALUES (?,?,?,?)');
            $q->execute([$themeId,$next,$json,$now]);
            $q=$this->pdo->prepare('DELETE FROM ac_theme_customization_history WHERE theme_id=? AND revision<=?');
            $q->execute([$themeId,max(0,$next-self::RETAIN)]);
        });
        return $next;
    }

    /** @param array<string,mixed> $blueprint */
    public function publish(string $themeId,int $expectedRevision,array $blueprint):void
    {
        $mutex=ThemeCustomizationMutex::acquire($this->pdo,$themeId);
        try {$this->publishWithMutex($mutex,$themeId,$expectedRevision,$blueprint);}
        finally {$mutex->release();}
    }

    /** @param array<string,mixed> $blueprint */
    public function publishWithMutex(ThemeCustomizationMutex $mutex,string $themeId,int $expectedRevision,array $blueprint):void
    {
        $mutex->assertHeld($this->pdo,$themeId);
        $this->publishLocked($themeId,$expectedRevision,$blueprint);
    }

    /** @param array<string,mixed> $blueprint */
    private function publishLocked(string $themeId,int $expectedRevision,array $blueprint):void
    {
        if ($expectedRevision<1) throw new RuntimeException('Invalid theme customization revision.');
        $this->atomic(function () use ($themeId,$expectedRevision,$blueprint):void {
            $sql='SELECT revision,draft_json FROM ac_theme_customizations WHERE theme_id=?'.$this->forUpdate();
            $q=$this->pdo->prepare($sql);$q->execute([$themeId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$expectedRevision) throw new RuntimeException('Theme customization changed in another session. Reload before publishing.');
            $customization=ThemeCustomization::decode((string)$row['draft_json'],$themeId,$blueprint);
            $this->assertDesignAssets($customization,true);
            $q=$this->pdo->prepare('UPDATE ac_theme_customizations SET published_revision=?,published_json=? WHERE theme_id=? AND revision=?');
            $q->execute([$expectedRevision,(string)$row['draft_json'],$themeId,$expectedRevision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Theme customization changed in another session. Reload before publishing.');
        });
    }

    public function unpublish(string $themeId,int $publishedRevision):void
    {
        $mutex=ThemeCustomizationMutex::acquire($this->pdo,$themeId);
        try {$this->unpublishWithMutex($mutex,$themeId,$publishedRevision);}
        finally {$mutex->release();}
    }

    public function unpublishWithMutex(ThemeCustomizationMutex $mutex,string $themeId,int $publishedRevision):void
    {
        $mutex->assertHeld($this->pdo,$themeId);
        $this->unpublishLocked($themeId,$publishedRevision);
    }

    private function unpublishLocked(string $themeId,int $publishedRevision):void
    {
        ThemeCustomization::empty($themeId);
        if ($publishedRevision<1) throw new RuntimeException('Invalid published theme customization revision.');
        $q=$this->pdo->prepare('UPDATE ac_theme_customizations SET published_revision=NULL,published_json=NULL WHERE theme_id=? AND published_revision=?');
        $q->execute([$themeId,$publishedRevision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published theme customization changed. Reload before removing it.');
    }

    /** @return list<array{revision:int,saved_at:string}> */
    public function history(string $themeId):array
    {
        ThemeCustomization::empty($themeId);
        $q=$this->pdo->prepare('SELECT revision,saved_at FROM ac_theme_customization_history WHERE theme_id=? ORDER BY revision DESC LIMIT 30');$q->execute([$themeId]);
        return array_map(static fn(array $row):array=>['revision'=>(int)$row['revision'],'saved_at'=>(string)$row['saved_at']],$q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $blueprint */
    public function restore(string $themeId,int $expectedRevision,int $sourceRevision,array $blueprint):int
    {
        $mutex=ThemeCustomizationMutex::acquire($this->pdo,$themeId);
        try {return $this->restoreWithMutex($mutex,$themeId,$expectedRevision,$sourceRevision,$blueprint);}
        finally {$mutex->release();}
    }

    /** @param array<string,mixed> $blueprint */
    public function restoreWithMutex(ThemeCustomizationMutex $mutex,string $themeId,int $expectedRevision,int $sourceRevision,array $blueprint):int
    {
        $mutex->assertHeld($this->pdo,$themeId);
        return $this->restoreLocked($themeId,$expectedRevision,$sourceRevision,$blueprint);
    }

    /** @param array<string,mixed> $blueprint */
    private function restoreLocked(string $themeId,int $expectedRevision,int $sourceRevision,array $blueprint):int
    {
        if ($sourceRevision<1||$sourceRevision>=$expectedRevision) throw new RuntimeException('Choose an earlier saved theme customization revision.');
        $q=$this->pdo->prepare('SELECT customization_json FROM ac_theme_customization_history WHERE theme_id=? AND revision=?');$q->execute([$themeId,$sourceRevision]);
        $json=$q->fetchColumn();
        if (!is_string($json)) throw new RuntimeException('Saved theme customization revision not found.');
        return $this->saveLocked($themeId,$json,$expectedRevision,$blueprint);
    }

    /** @param array<string,mixed> $customization */
    private function assertDesignAssets(array $customization,bool $public):void
    {
        foreach (ThemeCustomization::designAssetIds($customization) as $id) {
            $q=$this->pdo->prepare('SELECT public_ok FROM ac_design_assets WHERE id=?');$q->execute([$id]);$value=$q->fetchColumn();
            if ($value===false) throw new RuntimeException('Choose an existing local design image.');
            if ($public&&(int)$value!==1) throw new RuntimeException('A theme customization image is not approved for public decorative use.');
        }
    }

    private function forUpdate():string
    {return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}

    private function atomic(callable $operation):void
    {
        $nested=$this->pdo->inTransaction();$savepoint='ac_theme_customization_write';
        if ($nested) $this->pdo->exec('SAVEPOINT '.$savepoint); else $this->pdo->beginTransaction();
        try {$operation();if ($nested) $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint); else $this->pdo->commit();}
        catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                if ($nested) {$this->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);} else $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
