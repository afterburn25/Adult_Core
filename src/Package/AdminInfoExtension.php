<?php

declare(strict_types=1);

namespace AdultCore\Package;

use AdultCore\Release\SourceStageVerifier;
use RuntimeException;

/** A narrow, versioned, read-only administrative hook. No uploaded code runs. */
final class AdminInfoExtension
{
    public const API='admin-info-v1';
    public const RULE_API='admin-info-v2';
    public const PREDICATE_API='admin-info-v3';
    public const PATH='extension.json';
    // Match the shared bounded capture reader; never expand its security limit.
    public const MAX_BYTES=4096;

    public static function declared(array $manifest): bool
    {
        if(!array_key_exists('extension_api',$manifest)){
            if(array_key_exists('admin_info_settings',$manifest)||array_key_exists('admin_info_migration',$manifest))throw new RuntimeException('Settings require a signed extension API.');
            return false;
        }
        if($manifest['type']!=='module'||!in_array($manifest['extension_api'],[self::API,self::RULE_API,self::PREDICATE_API],true)){
            throw new RuntimeException('Unsupported signed extension API.');
        }
        self::digest($manifest);
        self::settingsSchema($manifest);
        self::migrationSchema($manifest);
        return true;
    }

    /** Optional signed enum-only settings, deliberately not a credential store. */
    public static function settingsSchema(array $manifest): array
    {
        if(!array_key_exists('admin_info_settings',$manifest))return [];
        $schema=$manifest['admin_info_settings'];
        if(!is_array($schema)||!array_is_list($schema)||count($schema)<1||count($schema)>4){
            throw new RuntimeException('Invalid extension settings schema.');
        }
        $fields=[];
        foreach($schema as $field){
            if(!is_array($field)||count($field)!==4||!is_string($field['key']??null)
                ||!preg_match('/^[a-z][a-z0-9_]{1,31}$/D',$field['key'])||isset($fields[$field['key']])
                ||!is_array($field['choices']??null)||!array_is_list($field['choices'])
                ||count($field['choices'])<2||count($field['choices'])>8){
                throw new RuntimeException('Invalid extension settings field.');
            }
            $label=self::text($field['label']??null,80);
            $choices=[];
            foreach($field['choices'] as $choice){
                $choice=self::text($choice,80);
                if(in_array($choice,$choices,true))throw new RuntimeException('Duplicate extension setting choice.');
                $choices[]=$choice;
            }
            if(!in_array($field['default']??null,$choices,true))throw new RuntimeException('Invalid extension setting default.');
            $fields[$field['key']]=['label'=>$label,'choices'=>$choices,'default'=>$field['default']];
        }
        return $fields;
    }

    public static function settingsValues(array $schema,array $values):array
    {
        if(count($schema)!==count($values))throw new RuntimeException('Submit all and only declared extension settings.');
        $result=[];
        foreach($schema as $key=>$field){
            if(!in_array($values[$key]??null,$field['choices'],true))throw new RuntimeException('Invalid extension setting value.');
            $result[$key]=$values[$key];
        }
        return $result;
    }

    public static function settingsState(array $manifest,string $digest,array $entry):array
    {
        $schema=self::settingsSchema($manifest);
        $stored=$entry['admin_info_settings']??null;
        $values=array_map(static fn(array $field):string=>$field['default'],$schema);
        if($stored!==null){
            if(!is_array($stored)||($stored['manifest_sha256']??null)!==$digest||!is_array($stored['values']??null)
                ||!is_string($stored['revision']??null)||!preg_match('/^[a-f0-9]{32}$/D',$stored['revision'])){
                throw new RuntimeException('Extension settings generation mismatch.');
            }
            $values=self::settingsValues($schema,$stored['values']);
        }
        return ['schema'=>$schema,'values'=>$values,'revision'=>$stored['revision']??str_repeat('0',32)];
    }

    /** Signed opt-in to preserving specific unchanged nonsecret enum choices. */
    public static function migrationSchema(array $manifest):array
    {
        if(!array_key_exists('admin_info_migration',$manifest))return [];
        $m=$manifest['admin_info_migration'];$schema=self::settingsSchema($manifest);
        if(!is_array($m)||!in_array(count($m),[2,3],true)||!is_string($m['from_version']??null)
            ||!preg_match('/^\d+\.\d+\.\d+$/D',$m['from_version'])
            ||!version_compare($m['from_version'],$manifest['version'],'<')
            ||!is_array($m['preserve']??null)||!array_is_list($m['preserve'])
            ||count($m['preserve'])>4
            ||(count($m)===2&&count($m['preserve'])<1)){
            throw new RuntimeException('Invalid signed settings migration.');
        }
        $keys=[];
        foreach($m['preserve'] as $key){
            if(!is_string($key)||!isset($schema[$key])||in_array($key,$keys,true))
                throw new RuntimeException('Invalid settings migration key.');
            $keys[]=$key;
        }
        $maps=[];
        if(count($m)===3){
            if(!is_array($m['map_choices']??null)||!array_is_list($m['map_choices'])
                ||count($m['map_choices'])<1||count($m['map_choices'])>4){
                throw new RuntimeException('Invalid bounded choice migration.');
            }
            foreach($m['map_choices'] as $rule){
                if(!is_array($rule)||count($rule)!==4||!is_string($rule['key']??null)
                    ||!isset($schema[$rule['key']])||isset($maps[$rule['key']])
                    ||in_array($rule['key'],$keys,true)){
                    throw new RuntimeException('Invalid or overlapping choice migration target.');
                }
                $from=self::text($rule['from']??null,80);
                $to=self::text($rule['to']??null,80);
                $oldLabel=self::text($rule['label']??null,80);
                if($from===$to||$oldLabel!==$schema[$rule['key']]['label']
                    ||!in_array($to,$schema[$rule['key']]['choices'],true)){
                    throw new RuntimeException('Choice migration must match a declared label and destination.');
                }
                $maps[$rule['key']]=['from'=>$from,'to'=>$to,'label'=>$oldLabel];
            }
        }
        return ['from_version'=>$m['from_version'],'preserve'=>$keys,'map_choices'=>$maps];
    }

    /** Pure bounded migration; no permission, script, SQL or secret is copied. */
    public static function migrateSettings(array $old,array $new,string $oldDigest,string $newDigest,array $entry):?array
    {
        $migration=self::migrationSchema($new);
        if($migration===[]||$migration['from_version']!==$old['version']
            ||!self::declared($old)||!isset($entry['admin_info_settings']))return null;
        $prior=self::settingsState($old,$oldDigest,$entry);
        $schema=self::settingsSchema($new);
        $values=array_map(static fn(array $field):string=>$field['default'],$schema);
        foreach($migration['preserve'] as $key){
            // Changed labels or removed values cannot silently change meaning.
            if(isset($prior['schema'][$key])&&$prior['schema'][$key]['label']===$schema[$key]['label']
                &&in_array($prior['values'][$key],$schema[$key]['choices'],true)){
                $values[$key]=$prior['values'][$key];
            }
        }
        // A fixed enum mapping is the only additional executable migration
        // operation. It can read one old value and set that same local key,
        // never permissions, other modules, SQL, files or external state.
        foreach($migration['map_choices'] as $key=>$rule){
            if(isset($prior['schema'][$key])
                &&$prior['schema'][$key]['label']===$rule['label']
                &&in_array($rule['from'],$prior['schema'][$key]['choices'],true)
                &&$prior['values'][$key]===$rule['from']){
                $values[$key]=$rule['to'];
            }
        }
        return ['manifest_sha256'=>$newDigest,'values'=>self::settingsValues($schema,$values),
            'revision'=>bin2hex(random_bytes(16))];
    }

    private static function digest(array $manifest): string
    {
        foreach($manifest['files'] as $entry){
            if($entry['path']===self::PATH)return $entry['sha256'];
        }
        throw new RuntimeException('Signed extension descriptor is missing.');
    }

    public static function decode(string $raw,array $manifest=[]): array
    {
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('Extension descriptor too large.');
        try{$data=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid extension descriptor JSON.');}
        $api=$manifest['extension_api']??self::API;
        if(!is_array($data)||count($data)!==3||($data['schema']??null)!==$api
            ||!in_array($api,[self::API,self::RULE_API,self::PREDICATE_API],true)
            ||!is_array($data['items']??null)||!array_is_list($data['items'])
            ||count($data['items'])<1||count($data['items'])>6){
            throw new RuntimeException('Invalid extension descriptor schema.');
        }
        $title=self::text($data['title']??null,120);
        $items=[];
        $settings=self::settingsSchema($manifest);
        foreach($data['items'] as $item){
            if(!is_array($item)||!in_array(count($item),$api===self::API?[2]:[2,3],true))
                throw new RuntimeException('Invalid extension information row.');
            $row=['label'=>self::text($item['label']??null,80),'value'=>self::text($item['value']??null,400)];
            if(count($item)===3&&$api===self::PREDICATE_API){
                $row['predicate']=ExtensionPredicate::validate($item['predicate']??null,$settings);
            }elseif(count($item)===3){
                $condition=$item['when']??null;
                if(!is_array($condition)||count($condition)!==2
                    ||!is_string($condition['setting']??null)
                    ||!isset($settings[$condition['setting']])
                    ||!in_array($condition['equals']??null,$settings[$condition['setting']]['choices'],true)){
                    throw new RuntimeException('Unsupported extension rule; use a declared setting and exact signed choice.');
                }
                $row['when']=['setting'=>$condition['setting'],'equals'=>$condition['equals']];
            }
            $items[]=$row;
        }
        return ['title'=>$title,'items'=>$items];
    }

    /**
     * Execute only fixed equality tests over validated, owner-selected enums.
     * No expression interpreter, loops supplied by a package, arbitrary input,
     * system calls, database access, or side effects. Conditions are not output.
     */
    public static function evaluate(array $panel,array $manifest,array $values):array
    {
        $schema=self::settingsSchema($manifest);
        $values=self::settingsValues($schema,$values);
        $items=[];
        foreach($panel['items'] as $item){
            if(isset($item['predicate'])&&!ExtensionPredicate::run($item['predicate'],$schema,$values))continue;
            $condition=$item['when']??null;
            if($condition!==null&&($values[$condition['setting']]??null)!==$condition['equals'])continue;
            $items[]=['label'=>$item['label'],'value'=>$item['value']];
        }
        return ['title'=>$panel['title'],'items'=>$items];
    }

    private static function text(mixed $value,int $max): string
    {
        if(!is_string($value)||strlen($value)>$max||trim($value)===''
            ||preg_match('/[\x00-\x1f\x7f]|\p{Cf}/u',$value)!==0){
            throw new RuntimeException('Invalid extension information text.');
        }
        return $value;
    }

    public static function read(string $directory,array $manifest): array
    {
        if(!self::declared($manifest)||is_link($directory.'/payload'))throw new RuntimeException('Extension descriptor unavailable.');
        $file=SourceStageVerifier::inspectPrivateFile($directory.'/payload/'.self::PATH,self::MAX_BYTES,true);
        if(!hash_equals(self::digest($manifest),$file['sha256']))throw new RuntimeException('Extension descriptor changed.');
        return self::decode($file['bytes'],$manifest);
    }
}
