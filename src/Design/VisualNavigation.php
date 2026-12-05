<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Custom labels/order never override CMS publication or menu visibility. */
final class VisualNavigation
{
    public const VERSION='m_visual_navigation_v1';
    public const HISTORY_RETAIN=30;
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,mixed> */
    public static function defaultSettings():array
    {
        return [
            'format'=>'adult-core-global-navigation-v1',
            'signin'=>['visible'=>true,'label'=>'Sign in'],
            'membership'=>['visible'=>true,'label'=>'Get access'],
            'member'=>['visible'=>true,'label'=>'Member account'],
            'desktop'=>['layout'=>'balanced','density'=>'comfortable'],
            'mobile'=>['layout'=>'scroll','actions'=>'inline'],
            'position'=>'standard',
            'sticky'=>false,
            'transparent'=>false,
        ];
    }

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!\AdultCore\Website\PageNavigationSchema::installed($pdo)) throw new RuntimeException('Apply page navigation migration first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_navigation (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            menu_json MEDIUMTEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json MEDIUMTEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT IGNORE INTO ac_visual_navigation(id,revision,menu_json) VALUES (1,1,'[]')");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public static function decode(string $json): array
    {
        if (strlen($json)>8192) throw new RuntimeException('Navigation exceeds size limit.');
        try {$items=json_decode($json,true,8,JSON_THROW_ON_ERROR);}
        catch (\JsonException) {throw new RuntimeException('Invalid navigation JSON.');}
        if (!is_array($items)||!array_is_list($items)||count($items)>30) throw new RuntimeException('Choose up to 30 menu links.');
        $seen=[];$result=[];
        foreach ($items as $item) {
            if (!is_array($item)) throw new RuntimeException('Invalid or duplicate navigation link.');
            $type=$item['type']??'internal';
            if ($type==='external') {
                if (array_diff(array_keys($item),['type','url','label'])!==[]||!isset($item['url'],$item['label'])
                    ||!is_string($item['label'])||!self::validLabel($item['label'],false)) {
                    throw new RuntimeException('Invalid external navigation link.');
                }
                $url=self::externalUrl($item['url']);
                $key='external:'.strtolower($url);
                if (isset($seen[$key])) throw new RuntimeException('Invalid or duplicate navigation link.');
                $seen[$key]=true;
                $result[]=['type'=>'external','url'=>$url,'label'=>trim($item['label'])];
                continue;
            }
            if ($type!=='internal'||array_diff(array_keys($item),['type','page_id','label','parent_id'])!==[]
                ||!isset($item['page_id'],$item['label'])||!is_int($item['page_id'])||$item['page_id']<1
                ||$item['page_id']>9007199254740991||isset($seen['page:'.$item['page_id']])
                ||!is_string($item['label'])||!self::validLabel($item['label'],true)) {
                throw new RuntimeException('Invalid or duplicate navigation link.');
            }
            $seen['page:'.$item['page_id']]=true;
            $entry=['page_id'=>$item['page_id'],'label'=>trim($item['label'])];
            if (array_key_exists('parent_id',$item)) {
                if (!is_int($item['parent_id'])||$item['parent_id']<1||$item['parent_id']===$item['page_id']) throw new RuntimeException('Invalid menu parent.');
                $entry['parent_id']=$item['parent_id'];
            }
            $result[]=$entry;
        }
        $roots=[];
        foreach ($result as $entry) if (($entry['type']??'internal')==='internal'&&!isset($entry['parent_id'])) $roots[$entry['page_id']]=true;
        foreach ($result as $entry) if (($entry['type']??'internal')==='internal'&&isset($entry['parent_id'])&&!isset($roots[$entry['parent_id']])) {
            throw new RuntimeException('Dropdown links require a top-level parent in the same menu.');
        }
        return $result;
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    public static function settings(array $settings):array
    {
        if (array_diff(array_keys($settings),['format','signin','membership','member','desktop','mobile','position','sticky','transparent'])!==[]
            ||($settings['format']??null)!=='adult-core-global-navigation-v1') {
            throw new RuntimeException('Invalid navigation presentation settings.');
        }
        foreach (['signin','membership','member'] as $action) {
            $value=$settings[$action]??null;
            if (!is_array($value)||array_diff(array_keys($value),['visible','label'])!==[]
                ||!is_bool($value['visible']??null)||!is_string($value['label']??null)
                ||!self::validActionLabel($value['label'])) throw new RuntimeException('Invalid navigation action settings.');
        }
        $desktop=$settings['desktop']??null;$mobile=$settings['mobile']??null;
        if (!is_array($desktop)||array_diff(array_keys($desktop),['layout','density'])!==[]
            ||!in_array($desktop['layout']??null,['balanced','left','centered'],true)
            ||!in_array($desktop['density']??null,['comfortable','compact'],true)
            ||!is_array($mobile)||array_diff(array_keys($mobile),['layout','actions'])!==[]
            ||!in_array($mobile['layout']??null,['scroll','wrap'],true)
            ||!in_array($mobile['actions']??null,['inline','stacked'],true)
            ||!in_array($settings['position']??null,['standard','overlay'],true)
            ||!is_bool($settings['sticky']??null)||!is_bool($settings['transparent']??null)) {
            throw new RuntimeException('Invalid responsive navigation settings.');
        }
        return [
            'format'=>'adult-core-global-navigation-v1',
            'signin'=>['visible'=>$settings['signin']['visible'],'label'=>trim($settings['signin']['label'])],
            'membership'=>['visible'=>$settings['membership']['visible'],'label'=>trim($settings['membership']['label'])],
            'member'=>['visible'=>$settings['member']['visible'],'label'=>trim($settings['member']['label'])],
            'desktop'=>['layout'=>$desktop['layout'],'density'=>$desktop['density']],
            'mobile'=>['layout'=>$mobile['layout'],'actions'=>$mobile['actions']],
            'position'=>$settings['position'],
            'sticky'=>$settings['sticky'],'transparent'=>$settings['transparent'],
        ];
    }

    public static function externalUrl(mixed $value):string
    {
        if (!is_string($value)) throw new RuntimeException('Enter a valid HTTPS external URL.');
        $url=trim($value);
        if ($url===''||strlen($url)>500||preg_match('/[\x00-\x20\x7f]/',$url)===1
            ||filter_var($url,FILTER_VALIDATE_URL)===false) throw new RuntimeException('Enter a valid HTTPS external URL.');
        $parts=parse_url($url);
        $host=is_array($parts)?strtolower((string)($parts['host']??'')):'';
        if (!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||$host===''||!str_contains($host,'.')
            ||$host==='localhost'||filter_var($host,FILTER_VALIDATE_IP)!==false
            ||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])
            ||(isset($parts['port'])&&(int)$parts['port']!==443)) {
            throw new RuntimeException('External navigation requires a public HTTPS URL without credentials or fragments.');
        }
        return $url;
    }

    public function candidates(): array
    {
        return $this->pdo->query("SELECT id,slug,title FROM ac_pages WHERE slug<>'home' AND status='published' AND show_in_menu=1 ORDER BY nav_position,title,id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function load(): array
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply visual navigation migration first.');
        $extended=GlobalNavigationSchema::installed($this->pdo);
        $row=$this->pdo->query('SELECT revision,menu_json,published_revision,published_json'.($extended?',settings_json,published_settings_json':'').' FROM ac_visual_navigation WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Navigation draft unavailable.');
        return ['revision'=>(int)$row['revision'],'items'=>self::decode((string)$row['menu_json']),
            'settings'=>$extended?self::decodeSettings((string)$row['settings_json']):self::defaultSettings(),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision']];
    }

    /** @param array<string,mixed>|null $settings */
    public function save(string $json,int $revision,?array $settings=null): void
    {
        if ($revision<1||$revision>=4294967295||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $items=self::decode($json);
        $q=$this->pdo->prepare("SELECT id FROM ac_pages WHERE id=? AND slug<>'home'");
        foreach ($items as $item) {
            if (($item['type']??'internal')==='external') continue;
            $q->execute([$item['page_id']]);
            if (!$q->fetchColumn()) throw new RuntimeException('Choose an existing non-home page.');
        }
        $canonical=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if (!GlobalNavigationSchema::installed($this->pdo)) {
            if ($settings!==null||array_filter($items,static fn(array $item):bool=>($item['type']??'internal')==='external')) {
                throw new RuntimeException('Apply the global navigation builder migration first.');
            }
            $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET menu_json=?,revision=revision+1 WHERE id=1 AND revision=?');
            $q->execute([$canonical,$revision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Navigation changed in another session.');
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT revision,settings_json FROM ac_visual_navigation WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Navigation changed in another session.');
            $normalized=$settings===null?self::decodeSettings((string)$row['settings_json']):self::settings($settings);
            $settingsJson=json_encode($normalized,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET menu_json=?,settings_json=?,revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE id=1 AND revision=?');
            $q->execute([$canonical,$settingsJson,$revision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Navigation changed in another session.');
            $newRevision=$revision+1;
            $q=$this->pdo->prepare('INSERT INTO ac_visual_navigation_history(revision,menu_json,settings_json,saved_at) VALUES (?,?,?,UTC_TIMESTAMP())');
            $q->execute([$newRevision,$canonical,$settingsJson]);
            $q=$this->pdo->prepare('DELETE FROM ac_visual_navigation_history WHERE revision<=?');
            $q->execute([max(0,$newRevision-self::HISTORY_RETAIN)]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function publish(int $revision): void
    {
        if ($revision<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $this->pdo->beginTransaction();
        try {
            $extended=GlobalNavigationSchema::installed($this->pdo);
            $row=$this->pdo->query('SELECT revision,menu_json'.($extended?',settings_json':'').' FROM ac_visual_navigation WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Navigation changed in another session.');
            self::decode((string)$row['menu_json']);
            if ($extended) {
                self::decodeSettings((string)$row['settings_json']);
                $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET published_revision=?,published_json=?,published_settings_json=? WHERE id=1');
                $q->execute([$revision,$row['menu_json'],$row['settings_json']]);
            } else {
                $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET published_revision=?,published_json=? WHERE id=1');
                $q->execute([$revision,$row['menu_json']]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function reset(int $revision): void
    {
        if ($revision<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET published_revision=NULL,published_json=NULL'
            .(GlobalNavigationSchema::installed($this->pdo)?',published_settings_json=NULL':'').' WHERE id=1 AND published_revision=?');
        $q->execute([$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published navigation changed.');
    }

    /** Null means use default menu. An empty published menu means Home only. */
    public function publishedMenu(): ?array
    {
        $published=$this->published();
        return $published===null?null:$published['items'];
    }

    /** @return array{items:array,settings:array<string,mixed>}|null */
    public function published():?array
    {
        if (!self::installed($this->pdo)) return null;
        $extended=GlobalNavigationSchema::installed($this->pdo);
        $row=$this->pdo->query('SELECT published_json'.($extended?',published_settings_json':'').' FROM ac_visual_navigation WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)||!is_string($row['published_json']??null)) return null;
        $items=self::decode((string)$row['published_json']);
        $settings=$extended&&is_string($row['published_settings_json']??null)
            ?self::decodeSettings((string)$row['published_settings_json']):self::defaultSettings();
        return ['items'=>$this->resolve($items),'settings'=>$settings];
    }

    /** @return array{items:array,settings:array<string,mixed>} */
    public function preview():array
    {
        $draft=$this->load();
        return ['items'=>$this->resolve($draft['items']),'settings'=>$draft['settings']];
    }

    /** @return list<array<string,mixed>> */
    public function history():array
    {
        if (!GlobalNavigationSchema::installed($this->pdo)) return [];
        return $this->pdo->query('SELECT revision,saved_at FROM ac_visual_navigation_history ORDER BY revision DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restore(int $expectedRevision,int $sourceRevision):void
    {
        if (!GlobalNavigationSchema::installed($this->pdo)||$sourceRevision<1||$sourceRevision>=$expectedRevision) {
            throw new RuntimeException('Choose an earlier navigation revision.');
        }
        $q=$this->pdo->prepare('SELECT menu_json,settings_json FROM ac_visual_navigation_history WHERE revision=?');
        $q->execute([$sourceRevision]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Saved navigation revision not found.');
        $this->save((string)$row['menu_json'],$expectedRevision,self::decodeSettings((string)$row['settings_json']));
    }

    /** @param list<array<string,mixed>> $items @return list<array<string,mixed>> */
    private function resolve(array $items):array
    {
        $q=$this->pdo->prepare("SELECT slug,title FROM ac_pages WHERE id=? AND slug<>'home' AND status='published' AND show_in_menu=1");
        $visible=[];
        foreach ($items as $item) {
            if (($item['type']??'internal')==='external') continue;
            $q->execute([$item['page_id']]);
            $page=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($page)) continue;
            $visible[$item['page_id']]=['slug'=>$page['slug'],'title'=>$item['label']===''?$page['title']:$item['label']];
        }
        $menu=[];$children=[];
        foreach ($items as $item) {
            if (($item['type']??'internal')==='external') continue;
            if (!isset($visible[$item['page_id']])) continue;
            if (isset($item['parent_id'])) {
                // A hidden, deleted or draft parent hides its complete dropdown.
                if (isset($visible[$item['parent_id']])) $children[$item['parent_id']][]=$visible[$item['page_id']];
            }
        }
        foreach ($items as $item) {
            if (($item['type']??'internal')==='external') {
                $menu[]=['external_url'=>$item['url'],'title'=>$item['label']];
                continue;
            }
            $id=$item['page_id'];
            if (isset($item['parent_id'])||!isset($visible[$id])) continue;
            $entry=$visible[$id];
            if (isset($children[$id])) $entry['children']=$children[$id];
            $menu[]=$entry;
        }
        return $menu;
    }

    /** @return array<string,mixed> */
    private static function decodeSettings(string $json):array
    {
        if (strlen($json)>4096) throw new RuntimeException('Navigation settings exceed size limit.');
        try {$settings=json_decode($json,true,8,JSON_THROW_ON_ERROR);} catch (\JsonException) {throw new RuntimeException('Invalid navigation settings JSON.');}
        if (!is_array($settings)) throw new RuntimeException('Invalid navigation settings JSON.');
        return self::settings($settings);
    }

    private static function validLabel(string $label,bool $allowEmpty):bool
    {
        $trimmed=trim($label);
        return strlen($label)<=80&&preg_match('//u',$label)===1&&preg_match('/[\x00-\x1f\x7f]/',$label)!==1
            &&($allowEmpty||$trimmed!=='');
    }

    private static function validActionLabel(string $label):bool
    {
        $trimmed=trim($label);
        return $trimmed!==''&&strlen($label)<=40&&preg_match('//u',$label)===1&&preg_match('/[\x00-\x1f\x7f]/',$label)!==1;
    }
}
