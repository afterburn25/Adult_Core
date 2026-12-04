<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Strict canonical event authenticated by an independently reviewed payment adapter. */
final class SignedBillingEvent
{
    /** @return array<string,mixed> */
    public static function verify(string $body,string $unixTimestamp,string $signature,
        string $hexSecret,?int $now=null):array
    {
        $now??=time();
        if(strlen($body)<2||strlen($body)>16384
            ||preg_match('/^[1-9][0-9]{9}$/D',$unixTimestamp)!==1
            ||abs($now-(int)$unixTimestamp)>300
            ||preg_match('/^sha256=[a-f0-9]{64}$/D',$signature)!==1
            ||preg_match('/^[a-f0-9]{64,128}$/D',$hexSecret)!==1)
            throw new RuntimeException('Invalid billing adapter event.');
        $key=hex2bin($hexSecret);
        if(!is_string($key)||!hash_equals(
            'sha256='.hash_hmac('sha256',$unixTimestamp.'.'.$body,$key),$signature
        ))throw new RuntimeException('Invalid billing adapter event.');
        try{$event=json_decode($body,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid billing adapter event.');}
        if(!is_array($event)||array_is_list($event)
            ||!is_string($event['type']??null)||!is_string($event['event_id']??null)
            ||preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,189}$/D',$event['event_id'])!==1
            ||!is_int($event['occurred_at']??null)
            ||$event['occurred_at']>$now+300||$event['occurred_at']<$now-86400)
            throw new RuntimeException('Invalid billing adapter event.');
        $type=$event['type'];
        $keys=match($type){
            'purchase.registered','payment.confirmed','payment.failed',
            'payment.refunded','payment.chargeback'=>[
                'event_id','type','order_ref','payment_ref','member_id','content_id',
                'amount_minor','currency','occurred_at',
            ],
            'subscription.registered'=>[
                'event_id','type','subscription_ref','member_id','tier_id',
                'amount_minor','currency','occurred_at',
            ],
            'subscription.period.registered','subscription.payment.confirmed',
            'subscription.payment.failed','subscription.payment.refunded',
            'subscription.payment.chargeback'=>[
                'event_id','type','subscription_ref','payment_ref','starts_at','expires_at',
                'amount_minor','currency','occurred_at',
            ],
            'subscription.canceled'=>['event_id','type','subscription_ref','occurred_at'],
            'subscription.nonrenewing'=>[
                'event_id','type','subscription_ref','payment_ref','starts_at','expires_at','occurred_at',
            ],
            default=>throw new RuntimeException('Invalid billing adapter event.'),
        };
        if(count($event)!==count($keys)||array_diff(array_keys($event),$keys)!==[])
            throw new RuntimeException('Invalid billing adapter event.');
        foreach(['order_ref','payment_ref','subscription_ref'] as $field){
            if(array_key_exists($field,$event)
                &&(!is_string($event[$field])
                    ||preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D',$event[$field])!==1))
                throw new RuntimeException('Invalid billing adapter event.');
        }
        foreach(['member_id','content_id','tier_id'] as $field){
            if(array_key_exists($field,$event)&&(!is_int($event[$field])||$event[$field]<1))
                throw new RuntimeException('Invalid billing adapter event.');
        }
        if(array_key_exists('amount_minor',$event)
            &&(!is_int($event['amount_minor'])||$event['amount_minor']<1
                ||$event['amount_minor']>999999999999))
            throw new RuntimeException('Invalid billing adapter event.');
        if(array_key_exists('currency',$event)
            &&(!is_string($event['currency'])||preg_match('/^[A-Z]{3}$/D',$event['currency'])!==1))
            throw new RuntimeException('Invalid billing adapter event.');
        if(array_key_exists('starts_at',$event))self::period($event['starts_at'],$event['expires_at']??null);
        return $event;
    }

    private static function period(mixed $starts,mixed $expires):void
    {
        if(!is_string($starts)||!is_string($expires))
            throw new RuntimeException('Invalid billing adapter event.');
        $utc=new DateTimeZone('UTC');
        $a=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$starts,$utc);
        $b=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$expires,$utc);
        if(!$a||!$b||$a->format('Y-m-d H:i:s')!==$starts||$b->format('Y-m-d H:i:s')!==$expires
            ||$b<=$a||$b->getTimestamp()-$a->getTimestamp()>366*86400)
            throw new RuntimeException('Invalid billing adapter event.');
    }
}
