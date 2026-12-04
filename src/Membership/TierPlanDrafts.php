<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Provider-neutral membership plan drafts stored in the installed database.
 *
 * A draft is descriptive configuration only. It never activates a tier,
 * creates a checkout, records payment, grants entitlement or changes an
 * existing membership. The separately verified billing lifecycle remains the
 * only authority for paid access.
 */
final class TierPlanDrafts
{
    private const KEY_PREFIX='membership_tier_plan.';

    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param array<string,mixed> $input
     * @return array{name:string,description:string,benefits:list<string>,billing_mode:string,
     *   amount_minor:int,currency:string,duration_days:?int,renewal:string,
     *   access_rule:string,format:string}
     */
    public static function normalize(array $input):array
    {
        $name=TierCatalog::validateName(self::text($input,'name',300));
        $description=self::boundedText($input,'description',10,300,
            'Enter a plan description of 10–300 bytes without control characters.');
        $benefitsRaw=self::text($input,'benefits',1800);
        $benefits=[];
        foreach(preg_split('/\r\n|\r|\n/',$benefitsRaw)?:[] as $benefit){
            $benefit=trim($benefit);
            if($benefit==='')continue;
            if(count($benefits)>=12||strlen($benefit)<2||strlen($benefit)>120
                ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$benefit)===1
                ||preg_match('//u',$benefit)!==1){
                throw new RuntimeException('Enter 1–12 benefits of 2–120 bytes each.');
            }
            $benefits[]=$benefit;
        }
        if($benefits===[])throw new RuntimeException('Enter 1–12 benefits of 2–120 bytes each.');

        $mode=self::choice($input,'billing_mode',['free','monthly','annual','fixed'],
            'Choose a supported plan duration.');
        $currency=strtoupper(self::text($input,'currency',3));
        if(preg_match('/^[A-Z]{3}$/D',$currency)!==1)
            throw new RuntimeException('Enter a three-letter currency code.');
        $amount=self::amountMinor(self::text($input,'amount',20));
        if($mode==='free')$amount=0;
        elseif($amount<1)throw new RuntimeException('Paid plan price must be greater than zero.');

        $durationDays=null;
        if($mode==='fixed'){
            $raw=self::text($input,'duration_days',4);
            if(preg_match('/^[1-9][0-9]{0,3}$/D',$raw)!==1
                ||($durationDays=(int)$raw)<1||$durationDays>3650){
                throw new RuntimeException('Fixed-duration plans require 1–3650 days.');
            }
        }
        $renewal=self::choice($input,'renewal',['none','manual','customer_authorized_recurring'],
            'Choose a supported renewal behavior.');
        if(in_array($mode,['free','fixed'],true)&&$renewal!=='none')
            throw new RuntimeException('Free and fixed-duration plans cannot use recurring renewal.');
        if(in_array($mode,['monthly','annual'],true)&&$renewal==='none')
            throw new RuntimeException('Monthly and annual plans require manual or customer-authorized renewal.');

        return [
            'name'=>$name,
            'description'=>$description,
            'benefits'=>$benefits,
            'billing_mode'=>$mode,
            'amount_minor'=>$amount,
            'currency'=>$currency,
            'duration_days'=>$durationDays,
            'renewal'=>$renewal,
            'access_rule'=>'explicit_tier_assignment',
            'format'=>'adult-core-tier-plan-draft-v1',
        ];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input,int $actorId):int
    {
        $draft=self::normalize($input);
        $this->requireManager($actorId);
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->query('SELECT id FROM ac_installations WHERE id=1 FOR UPDATE');
            if($lock->fetchColumn()===false)
                throw new RuntimeException('Local tier catalog installation is missing.');
            if((int)$this->pdo->query('SELECT COUNT(*) FROM ac_membership_tiers')->fetchColumn()>=50)
                throw new RuntimeException('Tier catalog limit reached.');
            $unique=$this->pdo->prepare('SELECT id FROM ac_membership_tiers WHERE name=? LIMIT 1');
            $unique->execute([$draft['name']]);
            if($unique->fetchColumn()!==false)
                throw new RuntimeException('A tier with this name already exists.');

            // A configured plan always starts disabled. Only verified external
            // billing and the existing entitlement checks may authorize access.
            $insert=$this->pdo->prepare('INSERT INTO ac_membership_tiers(name,is_active) VALUES (?,0)');
            $insert->execute([$draft['name']]);
            $tierId=(int)$this->pdo->lastInsertId();
            $json=json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            $setting=$this->pdo->prepare('INSERT INTO ac_settings(setting_key,setting_value) VALUES (?,?)');
            $setting->execute([self::KEY_PREFIX.$tierId,$json]);
            $this->pdo->commit();
            return $tierId;
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return list<array{id:int,name:string,is_active:int,plan:?array<string,mixed>}>
     */
    public function all():array
    {
        $q=$this->pdo->query("SELECT t.id,t.name,t.is_active,s.setting_value
            FROM ac_membership_tiers t LEFT JOIN ac_settings s
              ON s.setting_key=CONCAT('".self::KEY_PREFIX."',t.id)
            ORDER BY t.id DESC LIMIT 50");
        $rows=[];
        while(($row=$q->fetch(PDO::FETCH_ASSOC))!==false){
            $plan=null;
            if(is_string($row['setting_value']??null)){
                try{
                    $decoded=json_decode((string)$row['setting_value'],true,32,JSON_THROW_ON_ERROR);
                    if(is_array($decoded)&&($decoded['format']??null)==='adult-core-tier-plan-draft-v1')$plan=$decoded;
                }catch(Throwable){}
            }
            $rows[]=['id'=>(int)$row['id'],'name'=>(string)$row['name'],
                'is_active'=>(int)$row['is_active'],'plan'=>$plan];
        }
        return $rows;
    }

    public static function priceLabel(array $plan):string
    {
        $mode=(string)($plan['billing_mode']??'');
        if($mode==='free')return 'Free';
        $minor=$plan['amount_minor']??null;
        $currency=$plan['currency']??null;
        if(!is_int($minor)||$minor<0||!is_string($currency)||preg_match('/^[A-Z]{3}$/D',$currency)!==1)
            return 'Price unavailable';
        $price=number_format($minor/100,2,'.',',').' '.$currency;
        return match($mode){
            'monthly'=>$price.' / month',
            'annual'=>$price.' / year',
            'fixed'=>$price.' / '.(int)($plan['duration_days']??0).' days',
            default=>'Price unavailable',
        };
    }

    private static function amountMinor(string $amount):int
    {
        if(preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D',$amount,$m)!==1)
            throw new RuntimeException('Enter a valid price with no more than two decimal places.');
        $minor=((int)$m[1])*100+(int)str_pad($m[2]??'',2,'0');
        if($minor>100000000)throw new RuntimeException('Enter a valid price with no more than two decimal places.');
        return $minor;
    }

    /** @param array<string,mixed> $input */
    private static function text(array $input,string $key,int $max):string
    {
        $value=$input[$key]??null;
        if(!is_string($value)||strlen($value)>$max||preg_match('//u',$value)!==1)
            throw new RuntimeException('Invalid membership plan fields.');
        return $value;
    }

    /** @param array<string,mixed> $input */
    private static function boundedText(array $input,string $key,int $min,int $max,string $message):string
    {
        $value=trim(self::text($input,$key,$max));
        if(strlen($value)<$min||strlen($value)>$max
            ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)===1)throw new RuntimeException($message);
        return $value;
    }

    /** @param array<string,mixed> $input @param list<string> $allowed */
    private static function choice(array $input,string $key,array $allowed,string $message):string
    {
        $value=$input[$key]??null;
        if(!is_string($value)||!in_array($value,$allowed,true))throw new RuntimeException($message);
        return $value;
    }

    private function requireManager(int $actorId):void
    {
        if($actorId<1)throw new RuntimeException('Tier management permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1");
        $q->execute([$actorId]);
        if(!in_array($q->fetchColumn(),['owner','admin'],true))
            throw new RuntimeException('Tier management permission required.');
    }
}
