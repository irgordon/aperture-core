# Security review and release gates

Use this procedure locally for a saved source snapshot. See [the automated checks](../adr/0012-development-ci.md) for the subset covered on GitHub. A reviewer must be able to connect each decision to the exact bytes examined.

## 1. Scope the change

1. Record the source archive digest or commit, runtime digest, schema, dependency lock digests, target, reviewer and date. Identify the changed actions, data, effective users and external services.
2. Map each affected [security invariant](../governance/SECURITY.md#mandatory-security-invariants) to its enforcement point and observable outcome. Distinguish shipped behavior, approved design and later work. Record each public route and its reason, method, data returned, authentication, authorization and rate limits. An empty register means no custom public routes.
3. Use synthetic records on disposable sites. Keep credentials, client identifiers, signed URLs, raw submissions and private paths out of evidence. Retain sanitized results and tool versions with the candidate.
4. For documentation alone, compare the changed paths, headings, links, IDs and decisions. Check the coding rules against the runtime metadata. If the source is repackaged, compare every unchanged member and rerun the package verifier. A documentation pass never renews runtime evidence.

## 2. Decide which checks apply

| Check | When required | Minimum retained evidence |
| --- | --- | --- |
| D1 · Document integrity | Each change | Scope, decision references, working links and unchanged historical evidence. Record any contradiction and its disposition. |
| B1 · Reproducibility | Each candidate or repackaged source | [Source checks](../wiki/readme.md#check-the-build), candidate digest, two clean builds, exact member list and metadata. Verify the published digest independently before installation. |
| B2 · Supply chain | Each release, weekly and after dependency changes | Locked direct and transitive inventory, approved sources, license review, Composer audit of the lock including development tools, npm audit if applicable, secret scan, runtime and build inventories. |
| C1 · Code | Runtime changes and releases | Composer strict validation, syntax, PHPCS with WPCS, maximum PHPStan and PHPUnit. Include test counts and skips. Run JS and style lint and a clean build when those assets exist. |
| C2 · Security review | Sensitive changes and releases | Trace untrusted data through storage, output, database and file or network operations. Retain a taint analysis report for changed data flows, a secret scan, negative tests and separate owner review. Check all code origins equally. |
| W1 · WordPress | Runtime changes and releases | Real single-site tests at project minimums and maintained studio versions. Record both database engines, browser journeys, role changes, unsupported host refusal and preservation on upgrade. Follow the [verification plan](IMPLEMENTATION.md#6-verification). |
| U1 · Uploads | Staged by the design prerequisites below | Host findings, transfer and rejection evidence, revocation during work, race outcomes, recovery and an explicit result for each of UP-1, UP-2 and OP-2. |
| O1 · Operational readiness | Before production and after relevant changes | Actual host settings, monitoring, isolation, privacy handling, incident and restore evidence, recovery time, recoverable data age and outstanding actions. |

Use only approved, pinned tools. For example, use Psalm for taint analysis and Gitleaks for secret scanning when approved. Record equivalent coverage if another approved tool is used. Missing mandatory coverage is UNKNOWN. Do not install new project dependencies to complete a checklist. The commands in Composer do not run this entire review.

For B2, compare the locked packages with the files actually shipped. Maintain a software bill of materials (SBOM) for distributed components and a separate list of build tools. Include names, supplier or source, versions, relationships, licenses and available integrity identifiers. Inventory WordPress, PHP, active plugins, themes, image libraries and system codecs on the host. Track vendor and WordPress advisories. Treat unreviewed lock or installer changes as blockers.

## 3. Record the result

| Result | Decision |
| --- | --- |
| PASS | The expected outcome was observed on the identified target. Other gates still apply. |
| FAIL | Stop the affected release. Repair and repeat the failed and dependent checks. |
| UNKNOWN | Stop. Evidence is missing, stale, incomplete or inconclusive. |
| SKIPPED | Stop if required. A skipped mandatory test cannot count toward a pass. |
| N/A | Record why the operation or toolchain is absent, who checked and what change makes it applicable. A missing tool for an existing operation is UNKNOWN. |

P0 blocks the affected release. P1 blocks production. A later milestone does not defer a safeguard for an operation that already ships. A blocking result cannot be averaged away. The owner may approve a temporary alternative for an eligible nonmandatory requirement only. Record scope, reason, exposure, compensating control and its test, owner, expiry, correction date and retest. Mark the decision **conditional**. An expired exception blocks. Never waive a mandatory check, a P0 control or the need for explicit publication and deployment decisions.

Use this row per check. Keep the result when a replacement run is added.

| Candidate and environment | Gate and SEC IDs | Actor and object | Expected and observed outcome | Evidence and date | Result | Reviewer and next action |
| --- | --- | --- | --- | --- | --- | --- |
| Enter immutable identifiers | Enter scope | Use fixture IDs | Include unchanged state after denial | Link redacted record | UNKNOWN | Assign owner and due date |

## 4. Review the current admin boundary

For Studio, check [ADR 0019](../adr/0019-studio-authorization.md), [ADR 0020](../adr/0020-studio-transactions.md) and the [disposable regressions](../wiki/UNIT-TESTS.md#studio-transaction-races). Review owner and assignment denials, approved-proof membership, replayed payments, the latest ledger review, allowance contention and file recovery. Check the pending marker before accepting any schema version. [MIG-01 through MIG-14](../adr/SCHEMA_EVOLUTION_SPEC.md) apply to the proposed migration.

### Historical admin checks for the root plugin

| Operation | Expected behavior to verify | Relevant controls |
| --- | --- | --- |
| Initial claim and recovery | Require the native capabilities, eligible persisted state, correct account, POST and action nonce. A second administrator cannot take over. Recovery records one event and grants no rights. | SEC-002 to SEC-005, SEC-011, SEC-013 |
| Owner changes | Confirm the exact operation, request ID, parent and version. Reject padded, signed, fractional, empty, non-scalar, out-of-range and noncanonical IDs before text cleanup. Valid text must retain its meaning and render safely. Confirm unchanged data and no success receipt on rejection. | SEC-001, SEC-002, SEC-005, SEC-013 |
| Lists and assignment | Owner sees permitted clients. Two helpers see only their assigned drafts. Check paging and the absence of contact data from staff results. An unrelated admin gains no studio rights. Verify removal on the next request and after a retry. | SEC-002 to SEC-004, SEC-015, SEC-016, SEC-018, SEC-019 |
| Change receipts | Same actor, request and data return the existing result after a fresh permission check. Changed input conflicts. A stale edit, failed receipt or lock loss cannot commit a partial change. | SEC-005, SEC-011, SEC-013, SEC-018 |
| Studio details | Check owner and settings grant on read and save, dedicated nonce on POST, validation on read, contextual output, preserved prior data on failure and a redacted event for each effective change. | SEC-001 to SEC-005, SEC-011, SEC-012 |
| Installation and retry | Distinguish activation, authorized lifecycle recovery and explicit POST retry. Check the supported minimum, a refused environment, interrupted state, concurrency and unchanged permissions. Never run a migration on a public request. | SEC-002, SEC-005, SEC-013, SEC-020 |

## 5. Before and during 0.3.0

These historical checks apply to the root plugin’s upload lab. Studio uses the separate gates above.

Follow the [roadmap](../product/ROADMAP.md) for status, the [schema 2 decision](../adr/0006-schema-2-addendum.md) for migration and recovery, and [ADR 0015](../adr/0015-storage-upload-protocol.md) for authorized development. Use disposable sites and non-client samples only. Validate structured input and resolve the current membership on the server. Refuse unsafe storage at runtime.

**Before closing 0.3.0.** Verify the actual service identity, trusted writers, file identity, private mappings and [TIFF exports](../adr/0014-reference-evidence-addendum.md). A successful sample open cannot establish containment. Keep the single-image rule.

**Before upload release.** Apply the [full acceptance plan](../adr/0006-private-uploads.md#7-acceptance-plan). The following cross-checks supplement it.

| Evidence | What the reviewer must see |
| --- | --- |
| UP-1 · Ownership and retries | Check create, status, chunk, completion and cancellation with owner, initiating helper, another assigned helper, removed helper and anonymous user. Only the initiator sends bytes or completes. Preserve the owner’s limited oversight. Reassignment does not revive a session. Revocation during validation prevents commitment. Lost replies, simultaneous requests and interrupted steps yield one original and one completion event. |
| UP-2 · Content and limits | Compare independent type, signature, extension, dimension, budget and bounded decode results. Test exact boundary and over-limit behavior for file, request, manifest, pixels, project slots and quotas. The effective host limit may be lower. Measure site concurrency and request rates. A failed check produces no usable asset. |
| OP-2 · Isolation | Verify web roots, aliases, mounts, private buffering, effective decoder restrictions, scratch space, denied script execution and root identity across reopen. Verify inaccessible test objects and no public fallback. No original, URL or download is returned by 0.3.0. |
| Expiry and reconciliation | Separate the receiving deadline from the fixed validation deadline. Status and duplicate requests cannot extend either. Run the bounded scheduled sweep on a quiet site. Verify safe retention of unknown objects, confirmed reclamation, charged pending bytes and uninterrupted committed originals. |
| Migration and restore | Exercise all four version and marker combinations in ADR 0006 on populated copies. After a version write with the marker still present, verify all seven tables before clearing it. Restore a coordinated snapshot and compare owner, grants, rows, files, digests and events. |

No upload criterion closes by checklist alone. Retain results and explicit owner review. Keep the later client, proof, payment and recovery criteria on their [scheduled milestones](../product/ROADMAP.md).

## 6. Production evidence

- **Identity and patching.** Require unique privileged users, MFA with phishing-resistant methods where available, rate controls, recovery checks, session limits and revocation. Record application passwords and remove unused ones. Apply maintained patches. Disable dashboard file editing. Restrict file modifications only where an independent update process has been demonstrated. Preserve the current owner-installed ZIP workflow.
- **Host and storage.** Separate deployment and runtime identities, production and test secrets, and operational and migration privileges where supported. Verify effective access as each identity. Prefer read-only application code, owner-only private files and directories, and tightly restricted configuration. Protect backups, logs and exports from public access. Disable error display and execution in writable upload areas. Plan salt rotation with session invalidation.
- **Network and caches.** Require HTTPS including administration, a tested firewall policy, appropriate HSTS, MIME protection, frame restrictions, a restrictive referrer policy and permissions policy. Stage CSP in report-only mode before enforcement. Restrict cross-origin access to approved origins. Verify proxy, CDN and browser behavior across two identities, errors and revocation. If XML-RPC is unused, block the endpoint at the server and verify it. Keep required REST routes functional.
- **Audit and response.** Collect protected logs centrally. Alert on repeated denials, changed storage configuration, exhausted resources, overdue cleanup and uncertain writes. Record who triages, isolates the affected service, preserves redacted evidence, revokes access, restores and approves reopening. For active exploitation or suspected private exposure, contain immediately. Assign a dated remediation and retest deadline at triage based on exploitation, reachability and impact. Review open items weekly and escalate overdue work to the owner. Apply the [private reporting policy](../governance/SECURITY.md#maintenance-and-private-reporting).
- **Continuity and privacy.** Encrypt independently protected backups. Rehearse on an isolated host before release, after relevant storage or key changes and on a documented recurring schedule. Disable outbound effects. Reconcile revocations and payments since the backup. Record measured recovery time and data loss against owner targets. Verify erasure, holds, pseudonymization and retention expiry. Never reopen on an uncertain result.
