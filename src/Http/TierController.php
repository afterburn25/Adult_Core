<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Membership\MembershipSchema;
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
            if ($method==='POST') {
                $action=$_POST['action']??null;
                if ($action==='create') {
                    $catalog->create(self::string($_POST['name']??null),$admin['id']);
                } elseif ($action==='create_plan') {
                    $plans->create($_POST,$admin['id']);
                } elseif ($action==='rename') {
                    $id=filter_var($_POST['tier_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if ($id===false || $id===null) throw new RuntimeException('Invalid tier ID.');
                    $catalog->rename((int)$id,$admin['id'],
                        self::string($_POST['expected_name']??null),self::string($_POST['name']??null));
                } else {
                    throw new RuntimeException('Unsupported tier action.');
                }
                header('Location: /admin/tiers?result='.($action==='create_plan'?'plan-saved':'saved'),true,303);
                return;
            }
            if(($_GET['view']??'')==='wizard'){
                $this->render(200,'Create membership plan',$this->wizardHtml());
                return;
            }
            $this->render(200,'Membership tiers',$this->listHtml($catalog,$plans));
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

    private function listHtml(TierCatalog $catalog,TierPlanDrafts $plans): string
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
        }
        $html.='<section class="panel"><p class="eyebrow">GUIDED SETUP</p><h2>Build a membership plan</h2>'
            .'<p>Describe benefits, duration, pricing and renewal behavior without handling database relationships. '
            .'New plans remain disabled until a separately approved provider and verified billing lifecycle authorize access.</p>'
            .'<p><a class="install-button" href="/admin/tiers?view=wizard">Start membership wizard</a></p></section>';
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
        return $html;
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
        $tag=$title==='Create membership plan'?'Disabled draft':'Labels only';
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
