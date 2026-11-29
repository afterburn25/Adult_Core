<?php

declare(strict_types=1);

namespace AdultCore\Support;

/**
 * The ten launch workstreams. Development evidence never certifies production.
 * Update this matrix only alongside real implementation + an acceptance record.
 */
final class ReleaseMilestones
{
    /**
     * @return list<array{id:int,name:string,status:string,implemented:string,remaining:string,needs_external:bool}>
     */
    public static function all(): array
    {
        return [
            [
                'id'=>1, 'name'=>'Cajun Web Pro software licensing',
                'status'=>'external_acceptance_pending',
                'implemented'=>'Unified Lite/Pro key-selected installer, four SKU contracts, signed caches and independent paid add-on licensing. Four synthetic grants install from the same ZIP on disposable MySQL/MariaDB; fresh private four-SKU staging audit reports reject missing/old/future evidence (PRs #69, #86).',
                'remaining'=>'Owner-provisioned four-product catalog and approved prices/terms, one real staging key per SKU, positive/negative product and domain controls, real sandbox purchase/renewal/cancellation/failure and entitlement lifecycle; Cajun_Web issue #399.',
                'needs_external'=>true,
            ],
            [
                'id'=>2, 'name'=>'Lite shared hosting and Pro VPS',
                'status'=>'external_acceptance_pending',
                'implemented'=>'Host capability inspection, strict HTTPS installer credentials (including proxy-loopback refusal), Apache hidden-metadata/script denials, private installed-secret permission checks, staging-host HTTPS audit and single-ZIP Lite/Pro installs on disposable MySQL/MariaDB (PRs #69, #83, #85, #87, #88, #94).',
                'remaining'=>'Real Apache/cPanel Lite installation and real configured Pro VPS/agent acceptance with TLS and deployment evidence.',
                'needs_external'=>true,
            ],
            [
                'id'=>3, 'name'=>'Age verification and performer consent',
                'status'=>'incomplete',
                'implemented'=>'Signed verification event format, replay-resistant receipt storage, default-deny performer roster and consent predicates.',
                'remaining'=>'Contracted real provider, verified age/identity flows, jurisdiction policies, independent consent/record retention audit.',
                'needs_external'=>true,
            ],
            [
                'id'=>4, 'name'=>'Member payments and subscription access',
                'status'=>'incomplete',
                'implemented'=>'Provider-neutral verified-event inbox with conflicting-replay rejection, payment-required entitlement predicates.',
                'remaining'=>'Approved adult-friendly processor, signed provider adapter, checkout, refunds/chargebacks, settlement and billing lifecycle.',
                'needs_external'=>true,
            ],
            [
                'id'=>5, 'name'=>'Private creator content and moderation',
                'status'=>'incomplete',
                'implemented'=>'Private media authorization, pending-only administrator draft image uploads, draft/quarantine/report/review foundations and entitled member gallery details.',
                'remaining'=>'Controlled creator upload/approval, verified-performer media lifecycle, video/gallery management and tested takedowns.',
                'needs_external'=>true,
            ],
            [
                'id'=>6, 'name'=>'Production Pro video and streaming',
                'status'=>'incomplete',
                'implemented'=>'Signed Pro job envelope, strict payload allowlist, receipt replay/conflict denial, owner-private pinned receipt file audits, local worker lifetime guards and single-inode operator maintenance barrier; bounded receipt/outstanding-work and interrupted-receipt recovery tests (PRs #97-98).',
                'remaining'=>'Hardened FFmpeg service, durable worker queue, authorized segments, streaming, monitoring and real VPS load testing.',
                'needs_external'=>true,
            ],
            [
                'id'=>7, 'name'=>'Executable add-on lifecycle and updates',
                'status'=>'incomplete',
                'implemented'=>'Signed data-only packages with edition/host/dependency constraints and separate add-on licenses; confirmed administrator update/rollback, interrupted-transition recovery, previous-generation retirement, dependency-checked removal, real multipart HTTP acceptance, and signed opt-in information-extension settings migration (PRs #71–80).',
                'remaining'=>'Arbitrary executable extension isolation/API, executable migration sandbox and independent trust review remain unsupported by design; archived-generation retention policy and production compatibility/security certification remain open. Data-only removal, dependency version contracts and extension settings migration already have CI acceptance.',
                'needs_external'=>false,
            ],
            [
                'id'=>8, 'name'=>'Design and member experience',
                'status'=>'incomplete',
                'implemented'=>'Responsive admin, integrated Lite/Pro visual website builder, responsive canvas, draft history, explicit publication, navigation, global styles, reusable sections and templates, portable layout exchange, built-in themes, member accounts and private member library; rendered Chromium site shell acceptance across 16 theme/viewport combinations (PR #70).',
                'remaining'=>'Creator dashboard and member tier UX, combined integration acceptance, real-host mobile/accessibility and cross-browser testing; optional canvas polish is deferred until commercial blockers are resolved.',
                'needs_external'=>false,
            ],
            [
                'id'=>9, 'name'=>'Maintenance, backups and deployment',
                'status'=>'external_acceptance_pending',
                'implemented'=>'Encrypted private backups plus disposable fresh-database recovery, single-link archive/vault custody, signed installed-site identity checks, source ZIP authenticity and private stage verification; exact signed runtime inventory, reversible source transition plan, offline full/partial-change-and-inverse rehearsal, token-owned local HTTP/Pro-receipt drain barrier, source lease/journal, signed candidate database contract, read-only installed migration ledger and CI recovery tests (PRs #81–98).',
                'remaining'=>'Actual atomic live source activation and crash-safe database rollback, independent writer/Pro worker quiescence, real cPanel/VPS disaster restore drills, offsite retention, monitoring and signed operational rollback certification.',
                'needs_external'=>true,
            ],
            [
                'id'=>10, 'name'=>'Independent security and production release',
                'status'=>'blocked',
                'implemented'=>'Default-deny release gate, security regressions, disposable MySQL and HTTP workflow.',
                'remaining'=>'Independent security/privacy/compliance/accessibility audit, incident runbooks and all prior launch gates signed off.',
                'needs_external'=>true,
            ],
        ];
    }

    /** @return array{schema:string,production_ready:bool,open_count:int,workstreams:list<array<string,mixed>>} */
    public static function report(): array
    {
        $items = self::all();
        return [
            'schema'=>'adult-core-release-workstreams-v1',
            'production_ready'=>false,
            'open_count'=>count($items),
            'workstreams'=>$items,
        ];
    }
}
