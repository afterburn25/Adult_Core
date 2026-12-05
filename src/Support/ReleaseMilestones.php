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
                'implemented'=>'Unified Lite/Pro key-selected installer, six SKU contracts, signed caches and independent paid add-on licensing. Six synthetic grants install from the same ZIP on disposable MySQL/MariaDB; fresh private six-SKU staging audit reports reject missing/old/future evidence.',
                'remaining'=>'Owner-provisioned six-product catalog and approved prices/terms, one real staging key per SKU, positive/negative product and domain controls, real monthly and annual sandbox purchase/renewal/cancellation/failure and entitlement lifecycle; Cajun_Web issue #399.',
                'needs_external'=>true,
            ],
            [
                'id'=>2, 'name'=>'Lite shared hosting and Pro VPS',
                'status'=>'external_acceptance_pending',
                'implemented'=>'Host capability inspection, strict HTTPS installer credentials (including proxy-loopback refusal), Apache hidden-metadata/script denials, private installed-secret permission checks, staging-host HTTPS audit and single-ZIP Lite/Pro installs on disposable MySQL/MariaDB (PRs #69, #83, #85, #87, #88, #94). Pro storage admission now blocks unsafe permissions during deployment preflight, installation and Lite-to-Pro upgrade (PR #151).',
                'remaining'=>'Real Apache/cPanel Lite installation and real configured Pro VPS/agent acceptance with TLS and deployment evidence.',
                'needs_external'=>true,
            ],
            [
                'id'=>3, 'name'=>'Age verification and performer consent',
                'status'=>'incomplete',
                'implemented'=>'Signed verification event format, replay-resistant receipt storage, default-deny performer roster and consent predicates, plus exact retained-media consent scopes that are rechecked for human approval, publication, restoration and delivery. Owner-only Site Health reports redacted local adapter configuration/schema readiness and the exact callback contract without contacting or naming a provider.',
                'remaining'=>'Contracted independently reviewed provider and official adapter, verified member age/identity flows, approved jurisdictional consent/withdrawal/retention policy, real-host exercises and independent consent/record audit.',
                'needs_external'=>true,
            ],
            [
                'id'=>4, 'name'=>'Member payments and subscription access',
                'status'=>'incomplete',
                'implemented'=>'Provider-neutral verified-event inbox with conflicting-replay rejection, payment-required entitlement predicates, installed default-off billing lifecycle storage for purchases, subscriptions and cancellation reconciliation, and installed Pro HTTP paid-tier tests for absent/active/expired/disabled/canceled/restored synthetic memberships (PR #150). A default-off HTTPS canonical adapter ingress atomically persists authenticated checkout registrations, invoice periods, confirmations, failures, refunds, chargebacks and cancellation events; owner-only Site Health reports redacted local configuration/schema readiness.',
                'remaining'=>'Owner-selected adult-content-compatible processor, independently reviewed official provider adapter and hosted checkout/customer mapping, real sandbox one-time/recurring payment, renewal, cancellation, refund/chargeback/settlement and reconciliation exercises, real-host security acceptance and independent signoff.',
                'needs_external'=>true,
            ],
            [
                'id'=>5, 'name'=>'Private creator content and moderation',
                'status'=>'incomplete',
                'implemented'=>'Private media authorization, controlled creator/administrator image intake with mandatory normalization, signed exact-byte scanner receipt ledger, separate owner/admin image and performer review, fail-closed first publication, creator pending-image withdrawal, retained whole-content takedown cases with immediate quarantine, explicit evidence holds, complete retained gallery presentation revisions, site-local creator notice/appeal operations, report/review foundations and entitled member gallery details. Owners/administrators can retain optimistic UTC publication schedules and execute bounded due batches manually or from a shared-host-safe finite CLI; execution always returns to the existing final publication authority and leaves refused content private. Private Pro creator video proceeds from retained raw intake through exact FFmpeg manifests, signed scan plus owner terminal review, crash-recoverable pending registration, separate bound-media moderation, controlled first publication and distinct renewed video review before final post-quarantine restoration (PRs #191–195, #198, #202). Owner-only Site Health reports separate redacted image/video scanner configuration and schema readiness without provider calls or acceptance claims.',
                'remaining'=>'Contracted and independently approved malware scanner plus real adapter acceptance, provider-verified performer lifecycle, approved jurisdictional retention/notice/appeal/erasure policy and deadlines, provider-aware crash-safe disposition, real-host cPanel/VPS schedule execution and monitoring, and external acceptance.',
                'needs_external'=>true,
            ],
            [
                'id'=>6, 'name'=>'Production Pro video and streaming',
                'status'=>'incomplete',
                'implemented'=>'Signed Pro job envelopes, replay-resistant signed receipt audit, local execution locks, real FFmpeg thumbnail/MP4/HLS synthetic CI, authenticated private HLS manifest and chunk reads, signed Pro license plus session/age/performer-consent/entitlement rechecks on every HLS HTTP request, and native authorized Pro member-gallery player (PRs #97–104), pinned private runtime delivery and installed Chromium/Firefox generated-video decoding with real HTTP segment denial and active Chromium consent revocation (PRs #146–148). Creator video now reaches crash-recoverable private registration, distinct media approval, controlled first publication and fail-closed quarantine/re-review/restoration through exact signed output evidence (PRs #191–195, #198). A shipped local creator-video lifetime lock, fail-closed drain marker/status command, authenticated monotonic heartbeat/outcome record, bounded Pro administrator queue diagnostics, explicit cooldown-bound SMTP/PHP-mail warning and recovery delivery with MySQL-persisted redacted state, hardened one-job systemd service/timer templates and a root-only plan/first-install/drained-update/durable-rollback/finalization/exact-verification command provide synthetic supervisor and quiescence boundaries without claiming external VPS acceptance. Managed updates retain one authenticated, fsynced prior-unit pair under fixed root-only custody until exact drained rollback or explicit active-template finalization. The Pro storage administrator can make a manager-stepped, rate-limited one-byte authenticated Signature V4 range request over verified HTTPS while keeping keys, bytes and credentials out of the response; typed-confirmation retirement atomically removes only an unused local profile after authenticating every retained video binding. Neither operation proves provider policy, migration nor production readiness. A registered but default-off provider-scoped purchased-MP4 route and authorized member controls recheck the selected synthetic one-time-purchase/refund/chargeback ledger for every bounded verified byte range.',
                'remaining'=>'Actual production VPS supervisor/drain deployment and independent worker/DB quiescence, approved payment/refund provider adapter activation and real checkout/refund acceptance, independent provider/FFmpeg security certification, monitored live content-permitted media hosting, actual Safari and real-host cross-browser HLS compatibility, owner selection and acceptance of a content-permitted external store instead of policy-incompatible Google Drive, and real VPS streaming/download/load acceptance remain open.',
                'needs_external'=>true,
            ],
            [
                'id'=>7, 'name'=>'Executable add-on lifecycle and updates',
                'status'=>'incomplete',
                'implemented'=>'Signed data-only packages with edition/host/dependency constraints and separate add-on licenses; confirmed administrator update/rollback, interrupted-transition recovery, previous-generation retirement, dependency-checked removal, real multipart HTTP acceptance, and signed opt-in information-extension settings migration (PRs #71–80), plus explicit operator-confirmed detached archive inventory and purge, bounded signed predicate execution and settings mappings, a Pro-only WebAssembly guest ABI with authenticated replay-protected dispatch and per-generation CLI grants, local socket transport and isolated deployment templates (PRs #117–124). A READY signed-Pro CLI probe now verifies two fresh authenticated fixed runtime challenges while keeping OS isolation, capability advertisement and production readiness false (PR #125).',
                'remaining'=>'General native-code plugins remain unsupported. Pro executable guest OS confinement requires independently verified VPS deployment, worker capability activation and trust review; arbitrary executable migrations remain unsupported. Bounded declarative migration and guest runtime protocol have synthetic CI acceptance, not production approval.',
                'needs_external'=>true,
            ],
            [
                'id'=>8, 'name'=>'Design and member experience',
                'status'=>'incomplete',
                'implemented'=>'Responsive admin and integrated Lite/Pro visual website builder with draft history, publication, reusable templates and navigation, member accounts and an entitlement-filtered private library with bounded authorized-only keyset pages, plus native Pro-only HLS gallery controls without remote player scripts; rendered Chromium site shell and mobile viewport tests (PRs #70, #103–104), plus private creator workspace dashboard, plan-state counts and read-only filters; signed Gate 8 evidence verifier, authenticated browser editor persistence and native image drag/resize, license-selected Pro editor, installed Chromium/Firefox HLS playback, synthetic paid-tier access lifecycle and default-off purchased-MP4 gallery controls (PRs #142–150). Compatible installed signed CSS themes have a manager-only, GET-only preview that does not activate them; public theme CSS is excluded from administrator and member control surfaces. Private configurable member email supports backward-compatible PHP mail plus bounded authenticated SMTP with certificate-verified implicit TLS/required STARTTLS, loopback-only plaintext relay, credential-redacted administrator status and a CSRF/rate-limited owner-address diagnostic. Privileged forgotten-password recovery requires both a short-lived emailed token and pre-enrolled TOTP or one unused MFA recovery code; factor consumption, password mutation, token clearing, private audit and all-session epoch revocation are atomic, with no email-only bypass.',
                'remaining'=>'Complete same-candidate independently witnessed Lite/Pro visual editor, creator and account acceptance; owner-selected email provider policy/credential setup plus real cPanel/VPS TLS, DNS, bounce and inbox-placement acceptance; audited cross-browser HLS playback on actual Pro hosting including Safari, seek and Lite denial; real-host mobile/keyboard/contrast/screen-reader review, provider-authenticated purchase/refund/chargeback lifecycle, and signed acceptance custody. Synthetic coverage is not commercial signoff.',
                'needs_external'=>true,
            ],
            [
                'id'=>9, 'name'=>'Maintenance, backups and deployment',
                'status'=>'external_acceptance_pending',
                'implemented'=>'Encrypted private backups plus disposable fresh-database recovery, single-link archive/vault custody, signed installed-site identity checks, and a default-off S3-compatible remote vault with public-HTTPS SigV4, conditional site-scoped locking, multipart upload, mandatory full retrieval/deep verification, verified rotation, verified named recovery fetch and list/get-only freshness monitoring. A successful monitor atomically persists an installation-authenticated local receipt; Site Health reports only its current generic state and never contacts or identifies the provider. Disposable MinIO exercises the actual protocol. Source ZIP authenticity and private stage verification; exact signed runtime inventory, reversible source transition plan, offline full/partial-change-and-inverse rehearsal, token-owned local HTTP/Pro-receipt drain barrier, source lease/journal, signed candidate database contract, read-only installed migration ledger and CI recovery tests (PRs #81–98). The journal can apply/reverse/finalize restricted static changes plus executable file additions/replacements/removals and fixed-protocol runtime directory creation/retirement with VERSION last, loading recovery only from the independently verified signed baseline stage; every completed live prefix requires native file and affected-directory fsync barriers while power-loss recovery remains explicitly false. A signed append-only migration registry binds declared IDs to immutable implementation hashes and requires forward/rollback verification methods for each new migration. Candidate dependencies load only in bounded Linux child processes from a complete reverified private signed-source stage; workers prove no-new-privileges, empty inheritable/permitted/effective/ambient capability sets, disabled PHP process/write/socket/FFI/URL primitives and candidate-stage-only filesystem scope. The durable migration receipt MAC-binds the exact source journal, signed protocol, baseline ledger/table inventory and database identity, then advances one forward or rollback method through atomic fsynced intent, committed-unverified and fresh-verifier states. A fixed durably published worker request, inherited-descriptor isolation, child-owned MySQL mutex and ready/go handshake ensure candidate SQL cannot start before mutex ownership; recovery refuses a live orphan, authenticates the retained request after worker exit and classifies applied or restored state with a fresh verifier. Real MySQL/MariaDB kills the parent after forward and inverse SQL commits, then verifies exact baseline restoration before journal cancellation. Neither-verifier partial DDL enters an authenticated no-mutation quarantine; a shipped evidence/review policy requires isolated rehearsal and two-person approval, and verifier-only reclassification accepts exactly one signed postcondition after external repair. After all migrations are verified, only the independently verified baseline-stage coordinator may apply or reverse one signed source operation, and exact baseline source restoration precedes database rollback. At the exact candidate endpoint a durable finalization intent, MAC-bound completion handoff and ordered source-journal then migration-journal retirement keep maintenance fail-closed; marker-first maintenance exit can resume after process loss while the completion receipt remains.',
                'remaining'=>'Owner-approved offsite provider and restricted real credentials; real Lite/Pro scheduled transfer, independent monitoring, versioning/object-lock review, measured RPO/RTO and witnessed isolated restoration. Independent review and a real-host drill of the shipped partial-DDL quarantine/repair policy; separate-identity/network confinement and independently certified OS sandboxing; storage power-loss and production crash-safe database rollback; independently proven static/PHP serving and filesystem/DB writer/Pro worker quiescence; independently witnessed maintenance exit and production cutover acceptance; real cPanel/VPS disaster restore and migration cutover/rollback drills and signed operational rollback certification.',
                'needs_external'=>true,
            ],
            [
                'id'=>10, 'name'=>'Independent security and production release',
                'status'=>'blocked',
                'implemented'=>'Default-deny release gate, security regressions, disposable MySQL and HTTP workflow, a shipped operator incident-response runbook, and a private ten-gate acceptance-set verifier that binds distinct policy-pinned reviewer keys and structured evidence digests to one exact artifact candidate while keeping owner/publication authorization false.',
                'remaining'=>'Genuine policy-pinned receipts and retained private evidence for every prior gate; independent security/privacy/compliance/accessibility audit; completed site-specific incident contacts and authorities; independently witnessed incident-response and disaster-recovery exercises on real Lite/Pro environments; and explicit owner authorization after all prior launch gates are signed off.',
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
