<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Private provider-neutral promotion planning.
 *
 * A promotion draft cannot be activated, redeemed or presented to a member.
 * It never changes a plan, price, checkout, payment, membership or entitlement.
 */
final class PromotionDrafts
{
    private const KEY_PREFIX='membership_promotion.';

    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param array<string,mixed> $input
     * @return array{format:string,code:string,name:string,description:string,tier_id:int,
     *   discount_type:string,discount_percent:?int,discount_amount_minor:?int,currency:?string,
     *   starts_on:string,ends_on:string,max_redemptions:int,per_member_limit:int,
     *   state:string,checkout_effect:string}
     */
    public static function normalize(array $input):array
    {
        $code=strtoupper(trim(self::text($input,'code',24)));
        if(preg_match('/^[A-Z0-9][A-Z0-9-]{2,23}$/D',$code)!==1)
            throw new RuntimeException('Use a promotion code of 3–24 letters, numbers or hyphens.');
        $name=self::boundedText($input,'name',2,120,
            'Enter a promotion name of 2–120 bytes without control characters.');
        $description=self::boundedText($input,'description',10,300,
            'Enter a promotion description of 10–300 bytes without control characters.');
        $tierId=self::integer($input,'tier_id',1,PHP_INT_MAX,'Choose a configured paid membership plan.');
        $discountType=self::choice($input,'discount_type',['percent','fixed'],
            'Choose percentage or fixed-amount discount planning.');
        $discountPercent=null;
        $discountAmount=null;
        $currency=null;
        if($discountType==='percent'){
            $discountPercent=self::integer($input,'discount_percent',1,90,
                'Percentage discount drafts require 1–90 percent.');
        }else{
            $discountAmount=self::amountMinor(self::text($input,'discount_amount',20));
            if($discountAmount<1)throw new RuntimeException('Fixed discount drafts require an amount greater than zero.');
            $currency=strtoupper(self::text($input,'currency',3));
            if(preg_match('/^[A-Z]{3}$/D',$currency)!==1)
                throw new RuntimeException('Enter a three-letter promotion currency code.');
        }
        $starts=self::date($input,'starts_on');
        $ends=self::date($input,'ends_on');
        $startDate=new DateTimeImmutable($starts.'T00:00:00+00:00');
        $endDate=new DateTimeImmutable($ends.'T00:00:00+00:00');
        $days=(int)$startDate->diff($endDate)->format('%r%a');
        if($days<0||$days>366)
            throw new RuntimeException('Promotion dates must be ordered and span no more than 367 calendar days.');
        $maxRedemptions=self::integer($input,'max_redemptions',1,100000,
            'Promotion redemption planning requires a limit from 1–100000.');

        return [
            'format'=>'adult-core-promotion-draft-v1',
            'code'=>$code,
            'name'=>$name,
            'description'=>$description,
            'tier_id'=>$tierId,
            'discount_type'=>$discountType,
            'discount_percent'=>$discountPercent,
            'discount_amount_minor'=>$discountAmount,
            'currency'=>$currency,
            'starts_on'=>$starts,
            'ends_on'=>$ends,
            'max_redemptions'=>$maxRedemptions,
            'per_member_limit'=>1,
            'state'=>'disabled',
            'checkout_effect'=>'none',
        ];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input,int $actorId):void
    {
        $draft=self::normalize($input);
        $this->requireManager($actorId);
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->query('SELECT id FROM ac_installations WHERE id=1 FOR UPDATE');
            if($lock->fetchColumn()===false)
                throw new RuntimeException('Local promotion catalog installation is missing.');
            $prefixLength=strlen(self::KEY_PREFIX);
            $count=$this->pdo->prepare('SELECT COUNT(*) FROM ac_settings WHERE LEFT(setting_key,?)=?');
            $count->execute([$prefixLength,self::KEY_PREFIX]);
            if((int)$count->fetchColumn()>=100)throw new RuntimeException('Promotion draft catalog limit reached.');

            $tier=$this->pdo->prepare("SELECT t.name,t.is_active,s.setting_value
                FROM ac_membership_tiers t LEFT JOIN ac_settings s
                  ON s.setting_key=CONCAT('membership_tier_plan.',t.id)
                WHERE t.id=? LIMIT 1 FOR UPDATE");
            $tier->execute([$draft['tier_id']]);
            $target=$tier->fetch(PDO::FETCH_ASSOC);
            if(!is_array($target)||!is_string($target['setting_value']??null))
                throw new RuntimeException('Choose a configured paid membership plan.');
            try{
                $plan=json_decode((string)$target['setting_value'],true,32,JSON_THROW_ON_ERROR);
            }catch(Throwable){$plan=null;}
            if(!is_array($plan)||($plan['format']??null)!=='adult-core-tier-plan-draft-v1'
                ||!in_array($plan['billing_mode']??null,['monthly','annual','fixed'],true)
                ||!is_int($plan['amount_minor']??null)||$plan['amount_minor']<1
                ||!is_string($plan['currency']??null)||preg_match('/^[A-Z]{3}$/D',$plan['currency'])!==1){
                throw new RuntimeException('Choose a configured paid membership plan.');
            }
            if($draft['discount_type']==='fixed'
                &&($draft['currency']!==$plan['currency']
                    ||!is_int($draft['discount_amount_minor'])
                    ||$draft['discount_amount_minor']>=$plan['amount_minor'])){
                throw new RuntimeException('Fixed discount must use the plan currency and remain below its configured price.');
            }

            $key=self::KEY_PREFIX.hash('sha256',strtolower($draft['code']));
            $duplicate=$this->pdo->prepare('SELECT 1 FROM ac_settings WHERE setting_key=? LIMIT 1');
            $duplicate->execute([$key]);
            if($duplicate->fetchColumn()!==false)throw new RuntimeException('A promotion draft with this code already exists.');
            $created=$this->pdo->query("SELECT DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-%dT%H:%i:%sZ')")->fetchColumn();
            if(!is_string($created))throw new RuntimeException('Could not timestamp promotion draft.');
            $stored=$draft+['created_at'=>$created,'created_by'=>$actorId];
            $json=json_encode($stored,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            $insert=$this->pdo->prepare('INSERT INTO ac_settings(setting_key,setting_value) VALUES (?,?)');
            $insert->execute([$key,$json]);
            $this->pdo->commit();
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return list<array{promotion:array<string,mixed>,tier_name:string,tier_active:int}>
     */
    public function all():array
    {
        $tiers=[];
        $tierRows=$this->pdo->query('SELECT id,name,is_active FROM ac_membership_tiers')->fetchAll(PDO::FETCH_ASSOC);
        foreach($tierRows as $row){
            $tiers[(int)$row['id']]=['name'=>(string)$row['name'],'is_active'=>(int)$row['is_active']];
        }
        $prefixLength=strlen(self::KEY_PREFIX);
        $q=$this->pdo->prepare('SELECT setting_value FROM ac_settings WHERE LEFT(setting_key,?)=? LIMIT 100');
        $q->execute([$prefixLength,self::KEY_PREFIX]);
        $rows=[];
        while(($json=$q->fetchColumn())!==false){
            if(!is_string($json))continue;
            try{$promotion=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){continue;}
            if(!self::validStored($promotion))continue;
            $tier=$tiers[$promotion['tier_id']]??['name'=>'Unavailable tier','is_active'=>0];
            $rows[]=['promotion'=>$promotion,'tier_name'=>$tier['name'],'tier_active'=>$tier['is_active']];
        }
        usort($rows,static fn(array $a,array $b):int=>strcmp(
            (string)($b['promotion']['created_at']??''),(string)($a['promotion']['created_at']??'')));
        return $rows;
    }

    /** @param array<string,mixed> $promotion */
    public static function discountLabel(array $promotion):string
    {
        if(($promotion['discount_type']??null)==='percent'&&is_int($promotion['discount_percent']??null))
            return $promotion['discount_percent'].'% off';
        if(($promotion['discount_type']??null)==='fixed'
            &&is_int($promotion['discount_amount_minor']??null)
            &&is_string($promotion['currency']??null)
            &&preg_match('/^[A-Z]{3}$/D',$promotion['currency'])===1){
            return number_format($promotion['discount_amount_minor']/100,2,'.',',').' '.$promotion['currency'].' off';
        }
        return 'Discount unavailable';
    }

    private static function validStored(mixed $promotion):bool
    {
        if(!is_array($promotion)||($promotion['format']??null)!=='adult-core-promotion-draft-v1'
            ||($promotion['state']??null)!=='disabled'||($promotion['checkout_effect']??null)!=='none'
            ||($promotion['per_member_limit']??null)!==1){
            return false;
        }
        try{
            $canonical=self::normalize([
                'code'=>$promotion['code']??null,'name'=>$promotion['name']??null,
                'description'=>$promotion['description']??null,'tier_id'=>$promotion['tier_id']??null,
                'discount_type'=>$promotion['discount_type']??null,
                'discount_percent'=>$promotion['discount_percent']??null,
                'discount_amount'=>is_int($promotion['discount_amount_minor']??null)
                    ?number_format($promotion['discount_amount_minor']/100,2,'.',''):'0',
                'currency'=>$promotion['currency']??'USD','starts_on'=>$promotion['starts_on']??null,
                'ends_on'=>$promotion['ends_on']??null,'max_redemptions'=>$promotion['max_redemptions']??null,
            ]);
        }catch(Throwable){return false;}
        foreach(['code','name','description','tier_id','discount_type','discount_percent',
            'discount_amount_minor','currency','starts_on','ends_on','max_redemptions'] as $key){
            if(($canonical[$key]??null)!==($promotion[$key]??null))return false;
        }
        return true;
    }

    private static function amountMinor(string $amount):int
    {
        if(preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D',$amount,$m)!==1)
            throw new RuntimeException('Enter a valid fixed discount with no more than two decimal places.');
        $minor=((int)$m[1])*100+(int)str_pad($m[2]??'',2,'0');
        if($minor>100000000)throw new RuntimeException('Enter a valid fixed discount with no more than two decimal places.');
        return $minor;
    }

    /** @param array<string,mixed> $input */
    private static function text(array $input,string $key,int $max):string
    {
        $value=$input[$key]??null;
        if(!is_string($value)||strlen($value)>$max||preg_match('//u',$value)!==1)
            throw new RuntimeException('Invalid promotion draft fields.');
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

    /** @param array<string,mixed> $input */
    private static function integer(array $input,string $key,int $min,int $max,string $message):int
    {
        $raw=$input[$key]??null;
        if(is_int($raw))$value=$raw;
        elseif(is_string($raw)&&preg_match('/^(0|[1-9][0-9]*)$/D',$raw)===1){
            $maxString=(string)$max;
            if(strlen($raw)>strlen($maxString)||(strlen($raw)===strlen($maxString)&&strcmp($raw,$maxString)>0))
                throw new RuntimeException($message);
            $value=(int)$raw;
        }
        else throw new RuntimeException($message);
        if($value<$min||$value>$max)throw new RuntimeException($message);
        return $value;
    }

    /** @param array<string,mixed> $input */
    private static function date(array $input,string $key):string
    {
        $value=self::text($input,$key,10);
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        $errors=DateTimeImmutable::getLastErrors();
        if($parsed===false||($errors!==false&&($errors['warning_count']>0||$errors['error_count']>0))
            ||$parsed->format('Y-m-d')!==$value){
            throw new RuntimeException('Enter valid promotion start and end dates.');
        }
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
