# Incident response runbook — pre-production operator procedure

This runbook is shipped so an Adult Core owner can prepare, contain, investigate and recover from a suspected security, privacy, content-safety, payment, licensing or availability incident. It is **not** evidence that a real team, host, provider or regulator has accepted or exercised the procedure. Gate 10 remains open until the site-specific plan is completed and independently witnessed exercises and audits succeed on the release candidate and real Lite/Pro environments.

Adult Core is self-hosted. The site owner—not this repository—must identify the incident commander, hosting contacts, approved verification/scanner/payment/licensing contacts, legal counsel, insurer, forensic support, notification decision-maker and alternate communications channel. Do not put credentials, private evidence, license keys, backup keys, MFA seeds or personal contact data in this repository or an ordinary ticket.

## 1. Prepare before any incident

Complete and protect an operator-only contact sheet outside the web root:

- primary and alternate incident commander, evidence custodian and operations lead;
- hosting/VPS escalation and abuse contacts, DNS/TLS registrar contacts and a trusted out-of-band channel;
- contracted age/identity, performer-consent, malware-scanner, payment and Cajun Web Pro escalation paths;
- jurisdiction-specific legal/privacy/content-safety notification decision-maker and approved law-enforcement process;
- separately controlled signing keys, backup keys, secret-manager recovery, MFA recovery and clean-host access;
- the inventory of Lite sites, Pro nodes, schedulers, object stores, databases, vaults, domains and provider accounts;
- approved evidence retention, legal hold, notification, communications and service-restoration authorities.

Keep a tested clock source and UTC everywhere. Configure provider-side logging, retention, alerts and immutable or write-restricted copies before launch. A local Adult Core audit record is useful application evidence but is not a complete host, network, provider or administrator audit trail.

## 2. Declare and classify

Open an incident record using a random incident identifier. Record the UTC detection time, reporter, affected sites/accounts/data, observed indicators, current public exposure and every action with actor and timestamp. Do not paste private media, identity documents, raw webhook bodies or secrets into the record; reference protected evidence by digest and custody location.

Treat any of these as **SEV-1** until an authorized investigator narrows the scope:

- private media, identity/consent evidence, member data, MFA material, database credentials, app keys, backup keys or license credentials may have been exposed;
- adult or unverified content may have become public or reachable without all age, consent, moderation and entitlement checks;
- a signing key, owner/admin account, host control plane, payment account, provider adapter or Pro worker may be compromised;
- destructive malware, unauthorized source/database changes, broad privilege escalation or active exfiltration is suspected;
- records needed for performer safety, consent withdrawal, takedown, appeal, chargeback or legal hold may have been altered or destroyed.

Use **SEV-2** for contained integrity or availability failures with no current evidence of sensitive disclosure, and **SEV-3** for low-risk attempted abuse or isolated operational faults. Classification can only increase containment urgency; it never authorizes publication, erasure, restoration or notification by itself.

If a person may be in immediate danger, or content may involve exploitation or a person who is not a consenting adult, prioritize human safety and the site owner's approved emergency/legal process. Do not investigate by redistributing material.

## 3. First-response containment

1. Establish a trusted out-of-band channel and assign one incident commander and one evidence scribe. Assume site-hosted email, chat and dashboards are untrusted if the host or an administrator account may be compromised.
2. Preserve volatile host/provider state before routine cleanup: instance identifiers, process and connection listings, scheduler/service state, provider audit exports, firewall/load-balancer state and UTC time. Use approved forensic capture; do not improvise commands that alter the suspected system.
3. Remove public reachability at the hosting edge when unauthorized disclosure or source compromise is possible. The Adult Core source-maintenance marker blocks cooperating **dynamic PHP routes only**; it does not block static files, a copied private tree, direct object-store URLs, remote nodes or independent services. Provider/load-balancer/firewall containment is required for full isolation.
4. On Pro, stop every supervisor trigger, request the shipped creator-video drain and wait for both the real service to be inactive and `local_worker_quiesced` to be true. That status covers only the cooperating local creator-video lock. Independently stop and verify every other worker, scheduler and remote node. Follow [Creator video worker lifecycle](CREATOR_VIDEO_WORKER.md); do not kill an active FFmpeg process and then treat partial output as trusted.
5. Disable affected provider callbacks, checkout, object delivery, signing, licensing or administrative access at the provider/edge when authorized. Record the exact provider action. Do not rotate a secret only inside a host that may still be controlled by an attacker.
6. Keep fail-closed recovery, backup, upgrade, source-maintenance and worker-drain markers in place. A damaged or unexplained marker is evidence and a safety interlock; never delete it merely to restore availability.
7. Quarantine affected content and accounts through existing guarded application/provider operations only when the database and application are still trusted. A report closure, scan callback, favorable appeal, payment event or license result never restores publication.

Containment must not destroy evidence or silently break consent, takedown, retention, refund, chargeback or notification duties. Obtain the site owner's authorized legal/privacy decision before physical erasure or external statements.

## 4. Preserve and scope evidence

Work from a protected forensic copy or clean administrative workstation whenever compromise is plausible. Record tool versions, inputs, exit status, UTC time and SHA-256 for every exported artifact. Preserve original provider exports and media; analyze copies. Restrict evidence by role and record each custody transfer.

The following shipped commands are bounded evidence sources, not incident-cleanup or production-certification tools:

```sh
php scripts/release-check.php
php scripts/audit-private-media.php --json --metadata
php scripts/check-installed-migrations.php /private/installed/Adult_Core
php scripts/creator-video-worker-lifecycle.php --status
```

For Pro receipt evidence, supply the installed secret only on standard input as documented in [Pro job receipt audit](PRO_JOB_RECEIPT_AUDIT.md). For signed source/package comparisons and encrypted backup verification, follow [Signed source releases](SIGNED_SOURCE_RELEASES.md), [Signed runtime transition](SIGNED_RUNTIME_TRANSITION.md), [Backup operations](BACKUP_OPERATIONS.md) and [Portable backup recovery](PORTABLE_BACKUP_RECOVERY.md). A passing local audit cannot rule out host, network, provider, database, object-store or log compromise.

Do not create a new backup from a live suspected system until real traffic, database writers, uploads, schedulers and Pro workers are independently quiesced. A newly encrypted archive can faithfully preserve compromised data. Never overwrite the last known-good archive or rotate away possible evidence.

Scope at least:

- first known malicious activity and last known-good state, using more than one independent clock/log source;
- affected identities, sessions, roles, MFA/recovery material and administrator actions;
- source, package, configuration, database migration and signed installed-state changes;
- exact private media objects, scanner receipts, performer/consent scope, moderation/publication/restoration transitions and delivery logs;
- payment/provider event identities, conflicting replays, purchases, subscriptions, refunds, chargebacks, settlements and entitlements;
- Pro jobs, receipts, worker output manifests, HLS/MP4 access, object-store access and remote nodes;
- backup/vault access, retention changes, restore attempts, license/domain changes and provider-control-plane activity.

## 5. Category-specific actions

### Private media, age/identity or consent

Take affected delivery paths offline and preserve exact object identities and access evidence. Quarantine conservatively. Confirm the complete performer roster, exact-media consent scope, withdrawal history, human review and every publication/restoration event. Do not copy raw identity evidence into Adult Core notes or general support systems. The contracted provider, approved counsel and privacy/content-safety lead decide provider escalation, preservation, notification and lawful erasure.

### Payments or entitlements

Disable affected checkout/webhooks at the processor edge and retain signed event/settlement exports. Do not grant or restore access from an email, dashboard label or unverified callback. Reconcile each provider event, purchase, subscription, refund and chargeback before changing entitlement state. Payment-account compromise and cardholder-data questions require the approved processor/acquirer process; Adult Core's provider-neutral ledger is not a substitute.

### Source, signing key, administrator or host compromise

Fully isolate the host. Revoke affected sessions/provider credentials from a trusted environment, preserve signed baselines and control-plane logs, and treat every secret readable by the affected identity as exposed. Do not “repair in place” and call it clean. Build a fresh restricted environment from an independently authenticated release, reissue secrets and restore only separately verified data after the investigator defines the trusted point.

### Pro worker, codec or media-store compromise

Stop triggers, request drain, isolate the worker and object store, and preserve raw inputs, exact manifests, receipts and service logs. Do not register, approve, publish or restore derived output from an untrusted worker. Reprocess from retained trusted input only after the new worker, FFmpeg provenance, permissions and provider storage policy are independently accepted.

### Destructive failure or ransomware

Do not merge a restore into the damaged installation. Provision a clean same-version source and dedicated empty database, then use the strict authenticated recovery procedure. Preserve the failed environment and original archives. Restore success does not prove the intrusion is removed or the recovered data is legally current.

## 6. Eradication and clean recovery

Recovery is a new trust decision, not the end of an outage. Require a written scope and recovery plan approved by the incident commander, operations lead and independent reviewer.

1. Provision a clean host/account boundary; patch the OS/runtime and independently verify DNS, TLS, document root, permissions, firewall and service identities.
2. Install the exact independently authenticated Adult Core candidate. Never copy executable PHP, JavaScript, configuration or worker binaries from the suspected host.
3. Rotate every affected application, database, provider, signing, webhook, worker, object-store, backup and administrator credential from a trusted environment. Invalidate sessions and exercise MFA recovery safely.
4. Restore only an authenticated archive or separately reviewed data into a fresh empty target. Reconcile post-backup consent withdrawals, takedowns, refunds, chargebacks and legal holds before allowing delivery.
5. Re-run signed source/package, installed migration, private media, license, provider, backup and host checks. Confirm Lite/Pro edition and capabilities without bypassing the installer or license gates.
6. Re-enable one bounded service at a time under monitoring. Keep publication, payments and Pro delivery disabled until their category-specific owner and independent reviewer sign off.

## 7. Reopening criteria

Do not reopen merely because the homepage loads. The incident record must contain:

- confirmed containment and root-cause statement, or an explicit residual-risk decision by the authorized owner and independent reviewer;
- complete affected-system/data/time scope and evidence-custody record;
- clean-host and independently authenticated release identity;
- credential/session rotation inventory and provider acknowledgments;
- verified database/media/consent/moderation/payment/license/worker reconciliation applicable to the incident;
- tested rollback and fresh-environment recovery evidence;
- monitoring/alert thresholds, named observers and a defined heightened-monitoring period;
- legal/privacy/content-safety notification decisions with decision-maker and UTC time;
- separate approval for public traffic, member access, publishing, payments and Pro workers.

Any failed, unavailable or ambiguous check remains fail-closed. `release-check.php` must still report all commercial blockers; incident recovery cannot close a release gate.

## 8. Communications and notification

Use factual, time-bounded statements approved by the authorized legal/privacy lead. Distinguish confirmed facts, reasonable hypotheses and unknowns. Never promise that no data was accessed merely because local logs are quiet. Do not identify performers, members or reporters unnecessarily, and never attach private media or raw identity evidence.

The owner and approved counsel must determine contractual, processor, insurer, hosting, law-enforcement and jurisdictional notification duties and deadlines. Record both the decision to notify and a decision not to notify, with the supporting authority and evidence available at that time. Repository documentation cannot decide those duties.

## 9. Post-incident and required exercises

Within the owner-approved review window, record root cause, control failures, detection gaps, timeline, customer/safety impact, corrective owners and deadlines. Preserve a non-sensitive lessons-learned summary and update this runbook without erasing the incident record.

Before Gate 10 can close, independently witness at least the owner-approved scenarios on disposable environments representative of both applicable editions:

- public/private media exposure and exact-content quarantine;
- compromised administrator/session/MFA recovery;
- provider webhook replay or payment/entitlement inconsistency;
- Pro worker/object-store compromise and drain/isolation;
- signed source or package tampering;
- encrypted backup loss/corruption and clean-host restore;
- provider outage plus out-of-band communications and notification decision.

Each exercise record must identify the exact candidate/version, real environment class, participants and roles, UTC timeline, injected conditions, evidence digests, observed controls, failed assumptions, corrective actions, retest result and independent witness signature. Tabletop discussion alone does not prove technical recovery; a technical drill alone does not prove legal, communications or human-safety readiness.

## Incident record minimum fields

```text
incident_id:
severity:
detected_at_utc:
commander / scribe / evidence_custodian:
affected_sites_nodes_providers:
suspected_data_and_safety_scope:
containment_actions_with_actor_and_utc:
evidence_artifact_digests_and_custody:
first_known_bad / last_known_good:
root_cause_and_residual_unknowns:
credential_session_provider_rotations:
consent_moderation_payment_license_reconciliation:
legal_privacy_safety_notification_decisions:
clean_recovery_candidate_and_environment:
validation_and_monitoring_results:
reopen_approvers_and_utc:
corrective_actions_owners_deadlines_retest:
independent_witness:
```

This template contains metadata only. Store sensitive evidence in the approved restricted evidence system, never in Git, ordinary issue comments or the public application.
