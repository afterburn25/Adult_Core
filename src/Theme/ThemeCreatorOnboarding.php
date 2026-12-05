<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/** Read-only creator-image onboarding derived from a verified blueprint and canonical draft. */
final class ThemeCreatorOnboarding
{
    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $customization
     * @return array{slots:list<array{role:string,index:int,label:string,status:string}>,total:int,replaced:int,demo:int}
     */
    public static function progress(array $blueprint,array $customization=[]):array
    {
        $demoPaths=[];$demoRoles=[];
        foreach (ThemePackageBlueprint::assetCatalog($blueprint,true) as $key=>$asset) {
            if (($asset['demo']??false)===true&&is_string($asset['path']??null)) {
                $demoPaths[$asset['path']]=true;
                foreach (ThemePackageBlueprint::slotDefinitions($blueprint['schema']??null) as $candidate=>$definition) {
                    if ($definition['type']==='creator_cutout'&&($key==='demo-'.$candidate||str_starts_with($key,'demo-'.$candidate.'-'))) $demoRoles[$candidate]=true;
                }
            }
        }
        $result=[];$replaced=0;$demo=0;
        $publicRoles=array_fill_keys(ThemePublicPresentation::creatorRoles(),true);
        foreach (($blueprint['slots']??[]) as $slot) {
            if (!is_array($slot)||!is_string($slot['role']??null)) continue;
            $role=$slot['role'];$required=ThemePackageBlueprint::slotDefinition($role);
            if (!is_array($required)||$required['type']!=='creator_cutout'||!isset($publicRoles[$role])) continue;
            $assignments=$customization['slots'][$role]??[];
            if (!is_array($assignments)||$assignments===[]) $assignments=[['source'=>['kind'=>'none']]];
            foreach (array_values($assignments) as $index=>$assignment) {
                $source=is_array($assignment)?($assignment['source']??[]):[];
                $kind=is_array($source)&&is_string($source['kind']??null)?$source['kind']:'none';
                $status=isset($demoRoles[$role])?'demo-preview':'ready';
                if ($status==='demo-preview') ++$demo;
                if ($kind==='design') {$status='replaced';++$replaced;if (isset($demoRoles[$role])) --$demo;}
                elseif ($kind==='package'&&is_string($source['asset']??null)) {
                    if (isset($demoPaths[$source['asset']])) $status='demo-preview';
                    else {$status='signed-package';if (isset($demoRoles[$role])) --$demo;}
                }
                $result[]=['role'=>$role,'index'=>$index,'label'=>self::label($role,$index,$required['cardinality']),'status'=>$status];
            }
        }
        return ['slots'=>$result,'total'=>count($result),'replaced'=>$replaced,'demo'=>$demo];
    }

    private static function label(string $role,int $index,string $cardinality):string
    {
        $label=ucwords(str_replace('_',' ',$role));
        return $cardinality==='list'?$label.' #'.($index+1):$label;
    }
}
