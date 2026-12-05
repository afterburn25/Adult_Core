<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Membership\PromotionDrafts;
use AdultCore\Membership\PublicMembership;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Membership\TierCatalog;
use AdultCore\Membership\TierPlanDrafts;
use AdultCore\UI\Layout;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Membership tier labels and listing. Provider-approved checkout and
 * entitlement lifecycle must be implemented independently before sales.
 */
final class TierController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method, array $admin): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {
            $this->render(403,'Access denied','<p>Tier management requires site settings permission.</p>');
            return;
        }
        if (!in_array($method,['GET','POST'],true)) {
            header('Allow: GET, POST');
            $this->render(405,'Method not allowed','<p>Unsupported request.</p>');
            return;
        }
        if ($method==='POST' && !AdminSession::csrfValid($_POST['csrf']??null)) {
            $this->render(403,'Invalid token','<p>Reload the tier catalog before making changes.</p>');
            return;
        }
        try {
            $pdo=Connection::open($this->root);
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([MembershipSchema::VERSION]);
            if ((int)$q->fetchColumn()!==1) {
                $this->render(503,'Setup required',
                    '<p>Apply the additive membership schema under <a href="/admin/setup">Site setup</a> first.</p>');
                return;
            }
            $catalog=new TierCatalog($pdo);
            $plans=new TierPlanDrafts($pdo);
            $promotions=new PromotionDrafts($pdo);
            $public=PublicMembershipSchema::installed($pdo)?new PublicMembership($pdo):null;
            if ($method==='POST') {
                $action=$_POST['action']??null;
                if ($action==='create') {
                    $catalog->create(self::string($_POST['name']??null),$admin['id']);
                } elseif ($action==='create_plan') {
                    $plans->create($_POST,$admin['id']);
                } elseif ($action==='create_promotion') {
                    $promotions->create($_POST,$admin['id']);
                } elseif ($action==='rename') {
                    $id=filter_var($_POST['tier_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if ($id===false || $id===null) throw new RuntimeException('Invalid tier ID.');
                    $catalog->rename((int)$id,$admin['id'],
                        self::string($_POST['expected_name']??null),self::string($_POST['name']??null));
                } elseif ($action==='public_save') {
                    if($public===null)throw new RuntimeException('Apply public membership setup first.');
                    $revision=self::positiveOrZero($_POST['revision']??null,'Invalid public membership revision.');
                    $public->saveDraft((int)$admin['id'],$revision,
                        self::orderedTierIds($_POST['tier_ids']??[],$_POST['position']??[]));
                } elseif ($action==='public_publish') {
                    if($public===null)throw new RuntimeException('Apply public membership setup first.');
                    $revision=self::positiveOrZero($_POST['revision']??null,'Invalid public membership revision.');
                    $public->publish((int)$admin['id'],$revision,self::string($_POST['confirmation']??null));
                } elseif ($action==='public_unpublish') {
                    if($public===null)throw new RuntimeException('Apply public membership setup first.');
                    $revision=self::positive($_POST['published_revision']??null,'Invalid published membership revision.');
                    $public->unpublish((int)$admin['id'],$revision,self::string($_POST['confirmation']??null));
                } else {
                    throw new RuntimeException('Unsupported tier action.');
                }
                $result=match($action){
                    'create_plan'=>'plan-saved','create_promotion'=>'promotion-saved',
                    'public_save'=>'public-draft','public_publish'=>'public-published',
                    'public_unpublish'=>'public-unpublished',default=>'saved',
                };
                header('Location: /admin/tiers?result='.$result,true,303);
                return;
            }
            if(($_GET['view']??'')==='wizard'){
                $this->render(200,'Create membership plan',$this->wizardHtml());
                return;
            }
            if(($_GET['view']??'')==='promotion'){
                $this->render(200,'Create promotion draft',$this->promotionHtml($plans));
                return;
            }
            $this->render(200,'Membership tiers',$this->listHtml(
                $catalog,$plans,$promotions,$public?->state((int)$admin['id']),$public!==null
            ));
        } catch (RuntimeException $e) {
            $allow=[
                'Enter a valid tier name of 2–120 bytes without control characters.',
                'Tier catalog limit reached.','A tier with this name already exists.',
                'Tier name is unchanged.','Tier label changed; reload the catalog before editing.',
                'Tier not found.','Invalid tier ID.','Unsupported tier action.',
                'Tier management permission required.','Invalid tier fields.',
                'Invalid membership plan fields.',
                'Enter a plan description of 10–300 bytes without control characters.',
                'Enter 1–12 benefits of 2–120 bytes each.','Choose a supported plan duration.',
                'Enter a three-letter currency code.','Paid plan price must be greater than zero.',
                'Fixed-duration plans require 1–3650 days.','Choose a supported renewal behavior.',
                'Free and fixed-duration plans cannot use recurring renewal.',
                'Monthly and annual plans require manual or customer-authorized renewal.',
                'Enter a valid price with no more than two decimal places.',
                'Invalid promotion draft fields.',
                'Use a promotion code of 3–24 letters, numbers or hyphens.',
                'Enter a promotion name of 2–120 bytes without control characters.',
                'Enter a promotion description of 10–300 bytes without control characters.',
                'Choose a configured paid membership plan.',
                'Choose percentage or fixed-amount discount planning.',
                'Percentage discount drafts require 1–90 percent.',
                'Fixed discount drafts require an amount greater than zero.',
                'Enter a three-letter promotion currency code.',
                'Enter valid promotion start and end dates.',
                'Promotion dates must be ordered and span no more than 367 calendar days.',
                'Promotion redemption planning requires a limit from 1–100000.',
                'Fixed discount must use the plan currency and remain below its configured price.',
                'A promotion draft with this code already exists.',
                'Promotion draft catalog limit reached.',
                'Enter a valid fixed discount with no more than two decimal places.',
                'Apply public membership setup first.','Invalid public membership revision.',
                'Invalid published membership revision.','Invalid public membership tier order.',
                'Choose 1–12 active tier names.','Choose only currently active tier names for public membership.',
                'Public membership draft changed; reload before saving.',
                'Public membership draft changed; reload before publishing.',
                'Published membership snapshot changed; reload before removing it.',
                'Type the public membership publication confirmation exactly.',
                'Type the public membership removal confirmation exactly.',
                'Save at least one active tier name before publishing.',
                'Public membership management permission required.',
            ];
            $message=in_array($e->getMessage(),$allow,true)
                ? $e->getMessage():'Could not save membership tier.';
            $this->render(422,'Tier change refused','<p role="alert">'.self::e($message).'</p>');
        } catch (Throwable) {
            $this->render(503,'Tier catalog unavailable','<p>Membership tier data is temporarily unavailable.</p>');
        }
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value)) throw new RuntimeException('Invalid tier fields.');
        return $value;
    }

    private static function positiveOrZero(mixed $value,string $message):int
    {
        if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1)throw new RuntimeException($message);
        return (int)$value;
    }

    private static function positive(mixed $value,string $message):int
    {
        $number=self::positiveOrZero($value,$message);
        if($number<1)throw new RuntimeException($message);
        return $number;
    }

    /** @return list<int> */
    private static function orderedTierIds(mixed $ids,mixed $positions):array
    {
        if(!is_array($ids)||!is_array($positions)||count($ids)>PublicMembership::MAX_TIERS) {
            throw new RuntimeException('Invalid public membership tier order.');
        }
        $ordered=[];$seen=[];$usedPositions=[];
        foreach($ids as $raw){
            if(!is_string($raw)||preg_match('/^[1-9][0-9]{0,18}$/D',$raw)!==1||isset($seen[$raw])) {
                throw new RuntimeException('Invalid public membership tier order.');
            }
            $position=$positions[$raw]??null;
            if(!is_string($position)||preg_match('/^(?:[1-9]|1[0-2])$/D',$position)!==1||isset($usedPositions[$position])) {
                throw new RuntimeException('Invalid public membership tier order.');
            }
            $id=(int)$raw;if($id<1)throw new RuntimeException('Invalid public membership tier order.');
            $seen[$raw]=true;$usedPositions[$position]=true;$ordered[]=['id'=>$id,'position'=>(int)$position];
        }
        usort($ordered,static fn(array $a,array $b):int=>$a['position']<=>$b['position']);
        return array_column($ordered,'id');
    }

    /** @param null|array<string,mixed> $publicState */
    private function listHtml(TierCatalog $catalog,TierPlanDrafts $plans,PromotionDrafts $promotions,
                              ?array $publicState,bool $publicReady): string
    {
        $csrf=self::e(AdminSession::csrf());
        $html='<p class="intro">Define labels for membership tiers without creating subscriptions or processing payments. '
            .'A tier label is not proof of payment or permission to view adult media. '
            .'New tiers begin disabled for access until a verified merchant integration is implemented. '
            .'Existing subscription states, prices and entitlements are not changed here.</p>';
        if (($_GET['result']??'')==='saved') {
            $html.='<p role="status">Tier label saved. No membership was granted.</p>';
        } elseif(($_GET['result']??'')==='plan-saved') {
            $html.='<p role="status">Membership plan draft saved with access disabled. No checkout or membership was created.</p>';
        } elseif(($_GET['result']??'')==='promotion-saved') {
            $html.='<p role="status">Promotion planning draft saved disabled. It cannot be redeemed or change a member price.</p>';
        } elseif(($_GET['result']??'')==='public-draft') {
            $html.='<p role="status">Private public-membership draft saved. The website was not changed.</p>';
        } elseif(($_GET['result']??'')==='public-published') {
            $html.='<p role="status">Tier names published. No price, benefit, membership or entitlement was created.</p>';
        } elseif(($_GET['result']??'')==='public-unpublished') {
            $html.='<p role="status">Public tier-name snapshot removed. Private draft and tier records remain.</p>';
        }
        $html.='<section class="panel"><p class="eyebrow">GUIDED SETUP</p><h2>Build a membership plan</h2>'
            .'<p>Describe benefits, duration, pricing and renewal behavior without handling database relationships. '
            .'New plans remain disabled until a separately approved provider and verified billing lifecycle authorize access.</p>'
            .'<p><a class="install-button" href="/admin/tiers?view=wizard">Start membership wizard</a></p></section>';
        $html.='<section class="panel"><p class="eyebrow">PROMOTION PLANNING</p><h2>Draft a bounded campaign</h2>'
            .'<p>Plan a code, discount, schedule and redemption cap for a configured paid plan. '
            .'Drafts remain private and disabled; no checkout or redemption endpoint consumes them.</p>'
            .'<p><a class="button-secondary" href="/admin/tiers?view=promotion">Create promotion draft</a></p></section>';
        $html.='<section class="panel"><h2>Create tier label</h2>'
            .'<form method="post" action="/admin/tiers" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="action" value="create">'
            .'<label for="new-tier-name">Tier name</label>'
            .'<input id="new-tier-name" name="name" minlength="2" maxlength="120" required>'
            .'<button class="install-button" type="submit">Create tier label</button></form></section>'
            .'<section class="panel"><h2>Configured tiers</h2><table class="page-table">'
            .'<thead><tr><th>ID</th><th>Label</th><th>Entitlement status</th><th>Rename label</th></tr></thead><tbody>';
        foreach ($catalog->all() as $tier) {
            $id=(int)$tier['id'];
            $name=self::e($tier['name']);
            $html.='<tr><td>'.$id.'</td><td>'.$name.'</td>'
                .'<td>'.($tier['is_active']===1?'Enabled (existing data only)':'Disabled (staging only)').'</td><td>'
                .'<form method="post" action="/admin/tiers" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="rename">'
                .'<input type="hidden" name="tier_id" value="'.$id.'">'
                .'<input type="hidden" name="expected_name" value="'.$name.'">'
                .'<label>New name<input name="name" required minlength="2" maxlength="120" value="'.$name.'"></label>'
                .'<button class="button-secondary" type="submit">Save name</button></form></td></tr>';
        }
        $html.='</tbody></table></section>'
            .'<p class="muted">For safety, tiers cannot be deleted, deactivated, priced or assigned to members on this page. '
            .'Those operations need a contracted adult-content payment processor, lifecycle safeguards and independent deployment acceptance.</p>';
        $html.=$this->publicSnapshotHtml($publicState,$publicReady,$csrf);
        $configured=array_values(array_filter($plans->all(),static fn(array $row):bool=>is_array($row['plan']??null)));
        if($configured!==[]){
            $html.='<section class="panel"><h2>Plan drafts</h2><div class="card-grid">';
            foreach($configured as $row){
                $plan=$row['plan'];
                if(!is_array($plan))continue;
                $benefits=is_array($plan['benefits']??null)?$plan['benefits']:[];
                $state=(int)$row['is_active']===1?'ENABLED TIER RECORD':'DISABLED DRAFT';
                $html.='<article class="feature-card"><p class="eyebrow">'.$state.'</p><h3>'.self::e((string)$row['name']).'</h3>'
                    .'<p>'.self::e((string)($plan['description']??'')).'</p><p><strong>'.self::e(TierPlanDrafts::priceLabel($plan)).'</strong></p>'
                    .'<ul>';
                foreach(array_slice($benefits,0,12) as $benefit)if(is_string($benefit))$html.='<li>'.self::e($benefit).'</li>';
                $html.='</ul><p class="muted">Access rule: only content explicitly assigned to this tier. '
                    .'Checkout and entitlement activation are unavailable from this workspace.</p></article>';
            }
            $html.='</div></section>';
        }
        $promotionRows=$promotions->all();
        if($promotionRows!==[]){
            $html.='<section class="panel"><h2>Promotion planning drafts</h2><div class="card-grid">';
            foreach($promotionRows as $row){
                $promotion=$row['promotion'];
                $html.='<article class="feature-card"><p class="eyebrow">DISABLED PLANNING DRAFT</p>'
                    .'<h3>'.self::e((string)$promotion['name']).'</h3>'
                    .'<p><strong>Code:</strong> <code>'.self::e((string)$promotion['code']).'</code></p>'
                    .'<p>'.self::e((string)$promotion['description']).'</p>'
                    .'<p><strong>'.self::e(PromotionDrafts::discountLabel($promotion)).'</strong> · '
                    .self::e((string)$row['tier_name']).'</p>'
                    .'<p>'.self::e((string)$promotion['starts_on']).' through '
                    .self::e((string)$promotion['ends_on']).' (UTC dates) · cap '
                    .(int)$promotion['max_redemptions'].' · one planned use per member</p>'
                    .'<p class="muted">No activation, redemption, checkout, payment confirmation or entitlement path exists for this draft.</p></article>';
            }
            $html.='</div></section>';
        }
        return $html;
    }

    /** @param null|array<string,mixed> $state */
    private function publicSnapshotHtml(?array $state,bool $ready,string $csrf):string
    {
        if(!$ready||$state===null){
            return '<section class="panel" id="public-membership"><p class="eyebrow">PUBLIC MEMBERSHIP</p>'
                .'<h2>Publish tier names</h2><p>Apply the additive public membership schema under '
                .'<a href="/admin/setup">Site setup</a> before preparing a public tier-name snapshot.</p></section>';
        }
        $draft=is_array($state['draft_ids']??null)?$state['draft_ids']:[];
        $positions=[];foreach($draft as $index=>$id)if(is_int($id))$positions[$id]=$index+1;
        $usedPositions=array_fill_keys(array_values($positions),true);$nextPosition=1;
        $tiers=is_array($state['tiers']??null)?$state['tiers']:[];
        $html='<section class="panel public-membership-admin" id="public-membership">'
            .'<p class="eyebrow">EXPLICIT PUBLIC SNAPSHOT</p><h2>Publish tier names only</h2>'
            .'<p>Select and order currently active tier labels. Saving remains private. Publishing copies only the names '
            .'and order into an immutable public snapshot—never prices, benefits, member/content counts, checkout state or access promises.</p>'
            .'<form method="post" action="/admin/tiers#public-membership" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="public_save">'
            .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<table class="page-table"><thead><tr><th>Publish</th><th>Tier name</th><th>Eligibility</th><th>Order</th></tr></thead><tbody>';
        foreach($tiers as $tier){
            if(!is_array($tier))continue;
            $id=(int)($tier['id']??0);$name=(string)($tier['name']??'');$active=(int)($tier['is_active']??0)===1;
            if($id<1)continue;
            $selected=isset($positions[$id]);
            if($selected){$position=$positions[$id];}
            else{
                while(isset($usedPositions[$nextPosition])&&$nextPosition<PublicMembership::MAX_TIERS)$nextPosition++;
                $position=$nextPosition;if($active)$usedPositions[$position]=true;
            }
            $html.='<tr><td><input type="checkbox" name="tier_ids[]" value="'.$id.'"'
                .($selected?' checked':'').($active?'':' disabled')
                .' aria-label="Include '.self::e($name).' in the public membership snapshot"></td><td>'.self::e($name).'</td><td>'
                .($active?'Active label; eligible for explicit publication':'Inactive; cannot be saved or published')
                .'</td><td><input type="number" name="position['.$id.']" min="1" max="'.PublicMembership::MAX_TIERS
                .'" value="'.$position.'"'.($active?'':' disabled').' aria-label="Public order for '.self::e($name).'"></td></tr>';
        }
        if($tiers===[])$html.='<tr><td colspan="4">No tier labels are configured.</td></tr>';
        $html.='</tbody></table><button class="button-secondary" type="submit">Save private tier-name draft</button></form>';
        $published=is_array($state['published']??null)?$state['published']:[];
        if($published===[]){
            $html.='<div class="notice"><strong>No public snapshot.</strong> The public membership page shows a truthful empty state.</div>';
        }else{
            $html.='<h3>Currently published snapshot</h3><ol class="public-membership-admin-list">';
            foreach($published as $item){
                if(!is_array($item))continue;
                $name=self::e((string)($item['name']??''));$active=($item['active']??false)===true;
                $current=(string)($item['current_name']??'');
                $detail=$active?'Visible while the tier remains active.':'Hidden publicly because the tier is inactive or missing.';
                if($active&&$current!==''&&$current!==(string)($item['name']??''))$detail.=' Current private label is “'.self::e($current).'”; republish to change public text.';
                $html.='<li><strong>'.$name.'</strong><small>'.$detail.'</small></li>';
            }
            $html.='</ol>';
        }
        $html.='<div class="public-membership-publication-grid"><form method="post" action="/admin/tiers#public-membership" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="public_publish">'
            .'<input type="hidden" name="revision" value="'.(int)$state['revision'].'">'
            .'<label>Type <code>'.PublicMembership::PUBLISH_CONFIRMATION.'</code> to publish the saved names and order'
            .'<input name="confirmation" autocomplete="off" required></label>'
            .'<button class="install-button" type="submit"'.($draft===[]?' disabled':'').'>Publish saved tier names</button></form>';
        $publishedRevision=$state['published_revision']??null;
        if(is_int($publishedRevision)){
            $html.='<form method="post" action="/admin/tiers#public-membership" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="public_unpublish">'
                .'<input type="hidden" name="published_revision" value="'.$publishedRevision.'">'
                .'<label>Type <code>'.PublicMembership::UNPUBLISH_CONFIRMATION.'</code> to remove the public snapshot'
                .'<input name="confirmation" autocomplete="off" required></label>'
                .'<button class="button-secondary" type="submit">Remove public tier names</button></form>';
        }
        return $html.'</div><p class="muted">Registration and sign-in remain separate core routes. This snapshot cannot activate checkout, '
            .'grant membership or authorize private content.</p></section>';
    }

    private function promotionHtml(TierPlanDrafts $plans):string
    {
        $configured=[];
        foreach($plans->all() as $row){
            $plan=$row['plan']??null;
            if(is_array($plan)&&is_int($plan['amount_minor']??null)&&$plan['amount_minor']>0){
                $configured[]=['id'=>(int)$row['id'],'name'=>(string)$row['name'],'plan'=>$plan];
            }
        }
        if($configured===[]){
            return '<p class="intro">Promotion drafts require a configured paid membership plan.</p>'
                .'<section class="panel"><h2>No eligible plan</h2><p>Create a disabled monthly, annual or fixed-duration paid plan first. '
                .'No checkout or payment provider is enabled by either workflow.</p>'
                .'<p><a class="install-button" href="/admin/tiers?view=wizard">Create membership plan</a></p></section>';
        }
        $csrf=self::e(AdminSession::csrf());
        $start=gmdate('Y-m-d');
        $end=gmdate('Y-m-d',time()+30*86400);
        $options='';
        foreach($configured as $row){
            $options.='<option value="'.$row['id'].'">'.self::e($row['name'].' — '.TierPlanDrafts::priceLabel($row['plan'])).'</option>';
        }
        return '<p class="intro">Create a private provider-neutral promotion planning draft. Saving cannot activate a code, '
            .'change a configured price, charge a member or grant content access.</p>'
            .'<section class="panel"><p class="eyebrow">DISABLED BY DESIGN</p><h2>Campaign details</h2>'
            .'<form method="post" action="/admin/tiers" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="create_promotion">'
            .'<label for="promotion-code">Promotion code</label><input id="promotion-code" name="code" minlength="3" maxlength="24" pattern="[A-Za-z0-9][A-Za-z0-9-]{2,23}" required autocomplete="off">'
            .'<label for="promotion-name">Internal campaign name</label><input id="promotion-name" name="name" minlength="2" maxlength="120" required autocomplete="off">'
            .'<label for="promotion-description">Internal description</label><textarea id="promotion-description" name="description" minlength="10" maxlength="300" required></textarea>'
            .'<label for="promotion-tier">Configured paid plan</label><select id="promotion-tier" name="tier_id" required>'.$options.'</select>'
            .'<label for="promotion-kind">Discount planning</label><select id="promotion-kind" name="discount_type" required>'
            .'<option value="percent">Percentage</option><option value="fixed">Fixed amount</option></select>'
            .'<label for="promotion-percent">Percentage (1–90)</label><input id="promotion-percent" name="discount_percent" value="10" inputmode="numeric" min="1" max="90">'
            .'<label for="promotion-amount">Fixed amount</label><input id="promotion-amount" name="discount_amount" value="5.00" inputmode="decimal" pattern="[0-9]+(?:\.[0-9]{1,2})?">'
            .'<label for="promotion-currency">Fixed amount currency</label><input id="promotion-currency" name="currency" value="USD" minlength="3" maxlength="3" pattern="[A-Za-z]{3}">'
            .'<label for="promotion-start">Start date (UTC)</label><input id="promotion-start" name="starts_on" type="date" value="'.$start.'" required>'
            .'<label for="promotion-end">End date (UTC)</label><input id="promotion-end" name="ends_on" type="date" value="'.$end.'" required>'
            .'<label for="promotion-cap">Maximum planned redemptions</label><input id="promotion-cap" name="max_redemptions" value="100" inputmode="numeric" min="1" max="100000" required>'
            .'<div class="notice"><strong>Planning only.</strong> The draft is private, disabled and limited to one planned use per member. '
            .'A future approved provider adapter must independently validate schedule, price, payment and entitlement state.</div>'
            .'<button class="install-button" type="submit">Save disabled promotion draft</button></form></section>'
            .'<p><a href="/admin/tiers">Return to membership tiers</a></p>';
    }

    private function wizardHtml():string
    {
        $csrf=self::e(AdminSession::csrf());
        return '<p class="intro">Create a provider-neutral membership plan draft in four guided steps. '
            .'Saving does not activate checkout, charge a member or grant content access.</p>'
            .'<nav aria-label="Membership wizard progress"><ol class="wizard-progress" data-wizard-progress>'
            .'<li aria-current="step">1. Basics</li><li>2. Benefits</li><li>3. Price &amp; duration</li><li>4. Review</li></ol></nav>'
            .'<form method="post" action="/admin/tiers" class="install-form" data-membership-wizard>'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="create_plan">'
            .'<section class="panel" data-wizard-step="1"><p class="eyebrow">STEP 1 OF 4</p><h2>Plan basics</h2>'
            .'<label for="plan-name">Plan name</label><input id="plan-name" name="name" minlength="2" maxlength="120" required autocomplete="off">'
            .'<label for="plan-description">Short description</label><textarea id="plan-description" name="description" minlength="10" maxlength="300" required></textarea>'
            .'<p class="form-help">Explain the value members receive. This text never proves payment or access.</p>'
            .'<button class="install-button" type="button" data-wizard-next>Continue to benefits</button></section>'
            .'<section class="panel" data-wizard-step="2"><p class="eyebrow">STEP 2 OF 4</p><h2>Benefits and access</h2>'
            .'<label for="plan-benefits">Benefits <span class="muted">(one per line)</span></label>'
            .'<textarea id="plan-benefits" name="benefits" maxlength="1800" required></textarea>'
            .'<p><strong>Access rule:</strong> Only content explicitly assigned to this tier. Existing moderation, consent, age, billing and authorization checks still apply.</p>'
            .'<div class="button-row"><button class="button-secondary" type="button" data-wizard-back>Back</button>'
            .'<button class="install-button" type="button" data-wizard-next>Continue to pricing</button></div></section>'
            .'<section class="panel" data-wizard-step="3"><p class="eyebrow">STEP 3 OF 4</p><h2>Price and duration</h2>'
            .'<label for="billing-mode">Plan duration</label><select id="billing-mode" name="billing_mode" required data-billing-mode>'
            .'<option value="free">Free membership</option><option value="monthly">Monthly membership</option>'
            .'<option value="annual">Annual membership</option><option value="fixed">Fixed-duration membership</option></select>'
            .'<label for="plan-amount">Display price</label><input id="plan-amount" name="amount" inputmode="decimal" value="0.00" pattern="[0-9]+(?:\.[0-9]{1,2})?" required>'
            .'<label for="plan-currency">Currency</label><input id="plan-currency" name="currency" value="USD" minlength="3" maxlength="3" pattern="[A-Za-z]{3}" required>'
            .'<label for="duration-days">Fixed duration in days</label><input id="duration-days" name="duration_days" inputmode="numeric" value="30" min="1" max="3650">'
            .'<label for="renewal">Renewal behavior</label><select id="renewal" name="renewal" required>'
            .'<option value="none">No renewal</option><option value="manual">Member renews manually</option>'
            .'<option value="customer_authorized_recurring">Customer-authorized recurring billing</option></select>'
            .'<p class="form-help">Prices are configuration only. No payment provider or checkout is enabled by this wizard.</p>'
            .'<div class="button-row"><button class="button-secondary" type="button" data-wizard-back>Back</button>'
            .'<button class="install-button" type="button" data-wizard-next>Review plan</button></div></section>'
            .'<section class="panel" data-wizard-step="4"><p class="eyebrow">STEP 4 OF 4</p><h2>Review safe defaults</h2>'
            .'<div data-wizard-review aria-live="polite"></div>'
            .'<div class="notice"><strong>Saved as a disabled draft.</strong> This action cannot activate the tier, create a subscription, '
            .'confirm payment or grant private content access.</div>'
            .'<div class="button-row"><button class="button-secondary" type="button" data-wizard-back>Back</button>'
            .'<button class="install-button" type="submit">Save disabled plan draft</button></div></section></form>'
            .'<p><a href="/admin/tiers">Return to membership tiers</a></p>'
            .'<script src="/assets/membership-wizard.js" defer></script>';
    }

    private function render(int $code,string $title,string $body): void
    {
        http_response_code($code);
        $edition=(new LicenseManager($this->root))->config()['edition']??'unknown';
        $tag=in_array($title,['Create membership plan','Create promotion draft'],true)?'Disabled draft':'Labels only';
        echo Layout::admin($title,
            '<div class="admin-heading"><div><p class="eyebrow">MEMBERSHIP CATALOG</p><h1>'
            .self::e($title).'</h1></div><span class="page-heading-tag">'.$tag.'</span></div>'.$body,
            '/admin/tiers',AdminSession::csrf(),(string)$edition);
    }

    private static function e(string $v):string
    {
        return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
