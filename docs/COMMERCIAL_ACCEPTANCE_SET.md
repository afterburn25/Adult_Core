# Commercial acceptance set

Adult Core's ten commercial gates require external facts that repository tests
cannot create: real provider and merchant accounts, real Lite and Pro hosts,
independent witnesses, legal and security review, and production-like recovery
exercises. `scripts/verify-commercial-acceptance.php` is the lower-level
offline verifier for those private receipts. The authoritative end-to-end
command is `scripts/verify-commercial-release-candidate.php`, which also
authenticates the exact release artifacts and signed zero-open matrix. Neither
command generates evidence or decides that a reviewer is trustworthy.

The verifier can report that one exact artifact candidate has ten valid signed
receipts. It can never set `owner_authorized`, `publication_authorized`, or
`production_ready` to true. Explicit release-owner authorization remains a
separate action after the verified report is reviewed.

## Trust and candidate identity

Establish the acceptance-policy public-key fingerprint through an independent,
recorded trust ceremony. The policy key must differ from the release publisher
key. Each of the ten commercial gates requires a distinct RSA reviewer key,
and every reviewer key must differ from both the policy and publisher keys.
The Gate 10 key is therefore independent of every prior reviewer as well as the
publisher and policy authority.

The exact, order-sensitive `candidate.json` object is:

```json
{
  "schema": "adult-core-candidate-identity-v1",
  "version": "1.0.0-rc.1",
  "source_commit": "40 lowercase hexadecimal characters",
  "source_zip_sha256": "64 lowercase hexadecimal characters",
  "upgrade_zip_sha256": "64 lowercase hexadecimal characters",
  "source_manifest_sha256": "64 lowercase hexadecimal characters",
  "upgrade_manifest_sha256": "64 lowercase hexadecimal characters",
  "publisher_public_key_sha256": "64 lowercase hexadecimal characters"
}
```

Do not hand-assemble these fields. Derive the exact bytes from the authenticated
top-level release set described in `RELEASE_DISTRIBUTION.md`:

```sh
umask 077
php scripts/derive-commercial-candidate.php \
  /private/releases/source.zip \
  /private/releases/source.zip.sha256 \
  /private/releases/source.manifest.json \
  /private/releases/source.manifest.sig \
  /private/releases/upgrade.zip \
  /private/releases/upgrade.zip.sha256 \
  /private/releases/upgrade.manifest.json \
  /private/releases/upgrade.manifest.sig \
  /private/releases/release-matrix.json \
  /trusted/release-publisher.pem \
  /private/releases/release-set.json \
  /private/releases/release-set.sig \
  > /private/review/candidate.json
```

The derivation command verifies both artifact quartets, their exact subset
relationship, the publisher key, the signed top-level manifest and the raw
matrix before emitting a canonical ordered JSON document. It may be used while
the matrix is still open so reviewers can evaluate stable artifact bytes. The
candidate identity intentionally depends on artifacts, manifests, commit,
version and publisher key—not the evolving review-status matrix—so the final
matrix can later record the same candidate's genuine accepted receipts without
invalidating them. Reviewers sign the SHA-256 of the exact derived JSON bytes.
Changing an artifact, manifest, commit, version or publisher key creates a
different candidate and invalidates every receipt.

## Signed policy

`policy.json` has the exact ordered fields `schema`, `candidate_sha256`,
`issued_at_utc`, `expires_at_utc`, and `gates`. Its schema is
`adult-core-commercial-acceptance-policy-v1`. The validity interval may not
exceed 366 days and must include the current verification time.

`gates` is an ordered array of exactly ten objects with `gate`,
`reviewer_role`, and `reviewer_key_sha256`. Roles are fixed:

1. `licensing_reviewer`
2. `deployment_reviewer`
3. `identity_consent_reviewer`
4. `payments_reviewer`
5. `content_safety_legal_reviewer`
6. `video_infrastructure_reviewer`
7. `extension_security_reviewer`
8. `ux_accessibility_reviewer`
9. `recovery_operations_reviewer`
10. `independent_release_certifier`

Sign the exact policy bytes with RSA/SHA-256 and store the base64 signature in
`policy.sig`. Policy and reviewer RSA keys must be at least 2048 bits.

## Private acceptance directory

Use a local owner-only POSIX directory. Directories must deny group/other
access; files must be single-link regular files that deny group/other access.
Symlinks, hardlinks, missing entries, and unexplained extra entries are refused.
Windows ACLs are not represented by POSIX mode bits, so custody verification is
supported only on a POSIX review host.

```text
acceptance/
  gate-01/
    acceptance.json
    acceptance.sig
    reviewer.pem
    evidence/
      <criterion>.json
  ...
  gate-10/
    acceptance.json
    acceptance.sig
    reviewer.pem
    evidence/
      <criterion>.json
```

Each gate record uses the exact schema
`adult-core-commercial-gate-acceptance-v1` and fields `schema`, `gate`,
`candidate_sha256`, `reviewed_at_utc`, `reviewer_role`, and `checks`. `checks`
must contain every criterion for that gate in the verifier's canonical order.
Each check is exactly `{"result":"pass","sha256":"..."}` and names the
digest of its evidence JSON. The record is signed as exact bytes by the policy-
pinned reviewer key. Reviews older than 30 days are refused.

Each evidence object has these exact ordered fields:

```json
{
  "schema": "adult-core-commercial-evidence-v1",
  "gate": 1,
  "criterion": "cwp_six_product_catalog_terms",
  "candidate_sha256": "...",
  "performed_at_utc": "2026-12-02T00:00:00Z",
  "environment": "Redacted real-host/provider environment identifier",
  "outcome": "pass",
  "independently_witnessed": true,
  "synthetic": false,
  "secrets_included": false,
  "artifacts": [
    {"label": "private-evidence-bundle", "sha256": "..."}
  ],
  "findings": "Concise independently reviewed finding."
}
```

Evidence must be no older than 90 days, must fall inside the policy interval,
and cannot postdate its signed review. Artifact hashes identify separately
retained private screenshots, exports, audit reports, recordings, logs, and
other reviewer materials. Do not put credentials, personal data, identity
documents, payment details, private media, or signing keys into this bundle.

The canonical criterion names are public constants in
`src/Support/CommercialAcceptance.php`. They cover the concrete missing work in
`WORKSTREAM_ACCEPTANCE.md`, including six-SKU commercial licensing; real Lite
and Pro deployment; age, consent, payment, moderation, streaming, extension,
experience and recovery acceptance; and the final independent audits and prior
nine receipts.

## Receipt-set verification

```sh
php scripts/verify-commercial-acceptance.php \
  /private/review/candidate.json \
  /private/review/policy.json \
  /private/review/policy.sig \
  /trusted/acceptance-policy-authority.pem \
  <independently-pinned-policy-key-sha256> \
  /private/review/acceptance
```

A successful report has `accepted_gate_count: 10`,
`all_gate_receipts_verified: true`, and
`candidate_ready_for_owner_authorization: true`. It still has
`owner_authorized: false`, `publication_authorized: false`, and
`production_ready: false`.

The verifier proves exact-byte signatures, trust-pin relationships, freshness,
candidate binding, directory custody, complete criteria, and digest integrity.
It cannot prove that a claim is truthful, that an artifact was captured from a
real system, that a reviewer is competent or authorized, or that the supplied
policy fingerprint was obtained independently. Preserve those facts in the
owner's external change-control and evidence-custody system.

To check a receipt as it arrives, append `--gate=1` through `--gate=9` to the
same command using the private parent directory containing that gate's files.
The command authenticates the complete policy and verifies the selected
receipt using the same reviewer, criteria, freshness, custody and evidence
digest rules. It reports the selected receipt with candidate identity and keeps
complete-set verification and all authorization flags false. Follow the
complete-set procedure for Gate 10 and release qualification.

## End-to-end candidate verification

After genuine receipts are reviewed, deliberately update the repository gate
record, generate a matrix with exactly zero open gates and technical readiness
true, and sign a final top-level release set over that matrix and the unchanged
candidate artifacts. Then run the authoritative combined verifier:

```sh
php scripts/verify-commercial-release-candidate.php \
  /private/releases/source.zip \
  /private/releases/source.zip.sha256 \
  /private/releases/source.manifest.json \
  /private/releases/source.manifest.sig \
  /private/releases/upgrade.zip \
  /private/releases/upgrade.zip.sha256 \
  /private/releases/upgrade.manifest.json \
  /private/releases/upgrade.manifest.sig \
  /private/releases/release-matrix.json \
  /trusted/release-publisher.pem \
  /private/releases/release-set.json \
  /private/releases/release-set.sig \
  /private/review/policy.json \
  /private/review/policy.sig \
  /trusted/acceptance-policy-authority.pem \
  <independently-pinned-policy-key-sha256> \
  /private/review/acceptance
```

This command derives the candidate internally; it does not accept a caller-
supplied `candidate.json`. It refuses an altered artifact or matrix, a signed
matrix with any open gate, a matrix that is not technically ready, a candidate
mismatch, or any incomplete receipt. Success reports both
`release_set_verified: true` and
`commercial_acceptance_set_verified: true`, with 10 accepted and zero open,
while still retaining `owner_authorized: false`,
`publication_authorized: false`, and `production_ready: false`. The final
owner decision remains outside this command.

## Current status

No real acceptance bundle is committed. Test fixtures exercise only the parser,
cryptography, custody rules, and authorization boundary; their text explicitly
does not constitute commercial evidence. The canonical release matrix remains
0/10 accepted, 10 open, and `production_ready: false` until genuine externally
retained evidence is reviewed and the repository's gate record is deliberately
updated through a separate change-control step.
