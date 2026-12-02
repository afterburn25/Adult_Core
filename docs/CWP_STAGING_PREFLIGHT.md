# Cajun Web Pro: read-only staging acceptance probe

**Adult_Core 0.8.13-annual-license-dev — development only.** This opt-in operational diagnostic does **not** register a Cajun Web Pro product, issue a license, enroll a subscription, process payments, verify renewals in Authorize.Net, or certify deployment. [Cajun_Web #399](https://github.com/afterburn25/Cajun_Web/issues/399) still tracks the actual catalog and merchant staging work.

## Purpose and ownership

The authoritative issuer is the existing Cajun Web Pro POST /api/validate.php. It returns a product- and domain-bound Boolean authorized, not a subscription transaction, customer identity, plan price or next billing date. The installed Lite/Pro edition is decided by the verified license SKU. No new payment or license-issuing logic belongs in Adult_Core. Keep this tool outside the public document root and run it only with a **synthetic or owner-approved staging key** for an already-registered test domain.

## Private setup

Create the six software-family catalog products **through Cajun Web Pro's owner UI** using the exact SKUs in docs/CWP_CATALOG_SETUP.md, with actual reviewed price/term metadata. Prepare a staging license registered for a test hostname. Use a non-master customer grant; a master key authorizes unrelated domains and is expected to fail the negative-domain control. Never put a license key in Git, CI variables, web requests, command-line arguments, public HTML or screenshots.

Put the one staging key into a **private file outside the Adult_Core checkout and any public webroot**, owned by the operator and chmod 600 on Unix. Its immediate parent directory must be operator-only (chmod 700), not a symlink:

    chmod 700 /private
    chmod 600 /private/staging-adult-core-license.txt
    php scripts/audit-cwp-staging.php \
      --endpoint=https://staging.cajunwebpro.com/api/validate.php \
      --domain=staging-customer.example \
      --sku=SOFTWARE-ADULT-CORE-LITE-MONTH \
      --key-file=/private/staging-adult-core-license.txt \
      --confirm-readonly

Replace the sample hostname, endpoint and SKU with the **real, explicitly approved staging values**. The staging host shown is a placeholder, **not a claim that it exists**. HTTPS TLS peer and hostname validation are mandatory; redirects, queries, credentials, non-Cajun-Web-Pro hosts, nonstandard ports and arbitrary paths are refused. The production https://cajunwebpro.com/api/validate.php host additionally needs --allow-primary-host when a qualified operator has approved that read-only endpoint. There is no fallback to HTTP or arbitrary IPs.

## What one run does

Exactly **seven** HTTP POST validation requests, no retry loop:

1. The supplied key/hostname with its specified Lite/Pro one-time/monthly/annual SKU must return HTTP 200 authorized:true.
2. The same key/domain must be denied with HTTP 200 authorized:false against **each of the other five Adult_Core SKUs**. All other product grants must be checked; one negative check is insufficient.
3. The same key/SKU and the fixed `unregistered-audit-domain.invalid` hostname must be denied.

The audit must use a non-master license and the negative hostname must **never be registered** to the grant. Seven requests stay within Cajun Web Pro's default ten-requests-per-minute per-IP limiter when no other validation calls are in flight; nevertheless, concurrent probes or a repeated audit within one minute may hit that limit. Any HTTP 429, malformed response, redirect, HTTP error or network failure is classified **inconclusive**, never an authoritative license denial. Output contains the SKU, edition, term, pass/fail/inconclusive checks and call count, but not the key or domain. Keys are not accepted on argv or via HTTP uploads.

**Exit codes:** 0 expected answers, 1 unexpected authorization/denial, 2 any transient/inconclusive answer, 64 invalid or missing invocation. Do not interpret a successful check as evidence of paid-through renewal or financial processing: Cajun Web Pro's software-commerce billing/entitlement data and actual gateway sandbox must be tested separately, with readback and cancellation. API validation may update successful-use telemetry/rate-limit state on the issuer; it does not intentionally mutate invoices, payments or subscription status.

## Repeatable offline checks

    php tests/cwp_staging_audit_tests.php
    python3 tests/cwp_subscription_contract.py

These use synthetic keys and injected responses, with **no network to Cajun Web Pro**. The suite checks key-file confinement/permissions, trusted endpoint policy, exact seven-call negative controls across all six product SKUs, cross-SKU overauthorization, product and domain mismatch, malformed vendor replies, rate-limit/outage classification and CLI opt-in. Real HTTPS acceptance requires an authorized staging host and license, and is not executed in public GitHub Actions CI. No actual live subscription/payment should be claimed on the basis of these fixtures.


### Mixed staging verdicts

A confirmed denial of the expected product/domain, authorization of a competing SKU, or authorization of the unregistered control domain is a **failed** audit (exit 1), even if another control returns an outage or transient verdict. A transient response is inconclusive (exit 2) only when no definitive failure has been observed. All seven control results remain visible. A passing probe is read-only license binding evidence, not a purchase, subscription, installation or commercial-release acceptance.

License and request-body arguments on the licensing client and staging audit carry PHP sensitive-parameter annotations to reduce accidental exception-trace disclosure. The key reader validates a regular private file both before and after opening and caps the read at 1,025 bytes. These checks do not replace trusted private directory permissions or a secure operator workstation. Never use production keys in CI.

## Offline six-product report review

Save each separately authorized probe's redacted JSON report to a private operator directory (**chmod 700**); set each report file to **chmod 600**. Run `php scripts/review-cwp-staging-reports.php /private/staging-reports/lite-once.json /private/staging-reports/lite-month.json /private/staging-reports/lite-year.json /private/staging-reports/pro-once.json /private/staging-reports/pro-month.json /private/staging-reports/pro-year.json` from the source checkout. The report lists missing, failed, inconclusive and passed products, recomputes the verdict from all seven controls, and rejects duplicates, inconsistent SKU metadata and contradictory outcomes. No network requests are made.

**Freshness boundary:** Each new report includes a canonical local UTC `checked_at` timestamp. The offline reviewer rejects legacy or malformed timestamps, reports older than 24 hours, and timestamps more than 60 seconds in the future. It also refuses non-private report files/directories and checks that each file remains the same inode and size throughout reading. This only limits accidental reuse of stale local records; it does **not** authenticate the issuer, the operator's clock, a customer key, or a paid subscription. A zero exit status means all six supplied v3 reports are internally consistent, recent and passed; it does **not** certify production readiness. Older four-SKU/v2 report sets cannot qualify this candidate. The operator must retain and independently verify actual staging issuer evidence. Do not store keys or customer details in report files.

The source-release inventory now requires both licensing diagnostic scripts and their shared class. CLI regression tests cover complete, missing, inconclusive, duplicate, oversized, malformed, symlinked and missing-file inputs without contacting the issuer. The review command continues to report production readiness as false even when every supplied report passes.

## Staging licensing evidence custody (development)

The private key reader and offline report reviewer reject multiply linked files, including aliases in otherwise private directories. The key reader compares file identity, size, permissions and timestamps before and after reading and checks the path again. Synthetic CLI and unit regressions cover both original and hard-link aliases and acceptance after removal. This improves local custody only; it does not authenticate issuer evidence or complete the six-SKU live staging and billing acceptance. All ten launch gates remain open.
