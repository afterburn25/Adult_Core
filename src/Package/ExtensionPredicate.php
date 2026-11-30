<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/**
 * Capability-free, bounded boolean instruction machine. No package-selected
 * function calls, jumps, dynamic dispatch, I/O, globals, or persistent state.
 * Every instruction is validated and the result must be exactly one boolean.
 */
final class ExtensionPredicate
{
    public const MAX_INSTRUCTIONS=24;
    public const MAX_STACK=8;

    public static function validate(mixed $program,array $schema):array
    {
        if(!is_array($program)||!array_is_list($program)
            ||count($program)<1||count($program)>self::MAX_INSTRUCTIONS){
            throw new RuntimeException('Invalid extension instruction count.');
        }
        $depth=0;$normalized=[];
        foreach($program as $instruction){
            if(!is_array($instruction)||!is_string($instruction['op']??null)){
                throw new RuntimeException('Invalid extension instruction.');
            }
            switch($instruction['op']){
                case 'equals':
                    if(count($instruction)!==3||!is_string($instruction['setting']??null)
                        ||!isset($schema[$instruction['setting']])
                        ||!in_array($instruction['value']??null,$schema[$instruction['setting']]['choices'],true)){
                        throw new RuntimeException('Predicate may compare only declared enum choices.');
                    }
                    $normalized[]=['op'=>'equals','setting'=>$instruction['setting'],'value'=>$instruction['value']];
                    ++$depth;
                    break;
                case 'not':
                    if(count($instruction)!==1||$depth<1)throw new RuntimeException('Invalid unary instruction.');
                    $normalized[]=['op'=>'not'];
                    break;
                case 'and':
                case 'or':
                    if(count($instruction)!==1||$depth<2)throw new RuntimeException('Invalid binary instruction.');
                    $normalized[]=['op'=>$instruction['op']];
                    --$depth;
                    break;
                default:
                    throw new RuntimeException('Unknown extension opcode.');
            }
            if($depth>self::MAX_STACK)throw new RuntimeException('Extension stack limit exceeded.');
        }
        if($depth!==1)throw new RuntimeException('Extension predicate must return one boolean.');
        return $normalized;
    }

    public static function run(array $program,array $schema,array $values):bool
    {
        $program=self::validate($program,$schema);
        $values=AdminInfoExtension::settingsValues($schema,$values);
        $stack=[];
        foreach($program as $instruction){
            switch($instruction['op']){
                case 'equals':
                    $stack[]=$values[$instruction['setting']]===$instruction['value'];
                    break;
                case 'not':
                    $stack[]=!array_pop($stack);
                    break;
                case 'and':
                    $right=array_pop($stack);$left=array_pop($stack);
                    $stack[]=$left&&$right;
                    break;
                case 'or':
                    $right=array_pop($stack);$left=array_pop($stack);
                    $stack[]=$left||$right;
                    break;
            }
        }
        return $stack[0];
    }
}
