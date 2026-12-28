# Aperture Core security assessment

Historical assessment of the input snapshot. See [the hardening decision](0009-security-hardening.md) and [release results](0009-release-addendum.md) for subsequent work.

**December 27, 2026 · Before 0.3.0 · Reviewed build 0.2.1 · Schema 1**

**Keep 0.2.1 in development. Hold upload implementation and production use.** The owner and staff rules provide a foundation for private uploads. First resolve how Core rejects malformed structured fields. Then prove that a staff member still has access to the same project and client when a transfer finishes, and that the server can open only the private file it approved.

The review covers the saved source, the installable plugin, the full bundle, tests, build scripts, project decisions and recorded results. It does not certify a running site, hosting configuration, Aperture Pro or a photography theme. No live Git repository or CI history was assumed. References below are relative to the source root.

## Decision register

Priority describes when a control must be met. It does not rate exploitability. P0 blocks release of the affected operation. P1 blocks production readiness. Some controls also have an earlier decision point.

| Priority and timing | Evidence and effect | Closure evidence |
| --- | --- | --- |
| P0 · Structured fields, before reuse in uploads | In `src/WordPress/Workspace.php`, `save()` applies text cleanup to every recognized string before `src/Projects/Change.php` checks its structure. The parser checks positive integer round trips after trimming. `tests/Unit/ChangeTest.php` explicitly treats a padded user ID as equivalent. The requested strict contract differs from that test. This review found no basis to claim negative IDs are converted with absint here. | Validate the original unslashed form value by field. Retain exact action and request ID syntax. Reject malformed IDs, versions and overflow at both boundaries. Change the padding test in the same future correction. Verify no write or success receipt on rejection. |
| P0 · Authorization, before accepting upload bytes | `Setup::access()` resolves a user, owner and capabilities. `Access::can_prepare()` consumes an assignment boolean. The current staff list joins membership before paging. That list cannot establish the caller’s right to use a later upload session. | Resolve the saved project, client, initiating user and exact membership record on the server. Verify every operation and replay. Repeat under the writer lock before persistence. Removal, reassignment, changed client and lost capability must prevent an old transfer from completing. |
| P0 · Private storage, before schema 2 tables | ADR 0006 describes the required host guarantees. The current ZIP contains no media adapter. There is no file-opening or TIFF comparison result in this snapshot. | Retain evidence for the intended service identity and filesystem, including safe writable opens and verified web mappings. Record the TIFF comparison. Unknown containment disables storage. Keep ambiguous TIFFs excluded pending a decision. |
| P0 · Resource use and file integrity, before upload release | ADR 0006 fixes per-file limits, reservations and attempt counts. Per-account and per-project request rates and effective host budgets still require measurement. A sequential browser queue cannot enforce server capacity. | Record numeric host, site, actor and project limits, time windows and handling at saturation. Verify simultaneous reservations, bounded decode, expiry without visits and one committed record set after interruptions. |
| P1 · Studio contact and audit, before production | `Studio::save()` cleans the support address before validation. `Studio::details()` checks stored shape and string types. `Studio::store()` verifies an option write under lock. It does not append the change receipt used by `Records`. Existing browser history assertions cover five other actions. | Check the address before lossy cleanup and again on read. Invalid contact data must not become a mail link. Record settings changes and material denials with minimal identifiers and reason codes. Test failure handling without logging addresses or form contents. |
| P1 · Bounded administration, before production | `Workspace::render()` limits the project page to 20 results. `staff()` limits candidates to 100. `edit()` loads all assigned members per displayed draft and resolves their accounts. These are different limits. | Bound assignment rendering and lookup work while preserving the ability to reach and remove every member. Check a full page and a large assignment list. |
| P1 · Operations, before production | The archive cannot establish server policy, MFA, proxy behavior, retention, current advisories or successful restoration of this candidate. The release contact remains an owner decision. | Attach host evidence, current dependency and secret reports, restore measurements, a working private reporting channel and the owner’s separate review. Close publication prerequisites in ADR 0005. |

The first row is a current contract difference. The next three describe future capability requirements. None is evidence of a client data breach. The next code change should be a focused correction to the existing input boundary and its tests, separately authorized from upload work.

## Ten practices applied to this source

| Practice | Evidence from 0.2.1 | Decision |
| --- | --- | --- |
| 1. Input and output | `Change::parse()` selects fields by action. Workspace and Studio use HTML, attribute and URL escaping. | Keep late escaping. Apply SEC-001 before transformations. Use constrained display text and strict machine fields. |
| 2. SQL and data scope | `Database::run()` prepares parameterized statements. Transaction control is literal. `Schema::create()` uses internal definitions. Staff lists scope rows in SQL. `Records::apply()` gates the current owner-only mutations. | Retain these patterns. A future staff write needs its own stored relationship check. A parent lookup alone cannot grant access. |
| 3. Request authority | Four authenticated admin form actions cover designation, setup retry, workspace changes and studio settings. Handlers check POST, permission and nonce. `Audit::receipt()` binds project workflow retries to actor, request, action and input digest. | Preserve separate anti-forgery and retry controls. The saved option path has a different contract. There are no custom REST handlers in this build. |
| 4. Direct access | The entry file checks ABSPATH. The release allowlist contains the plugin entry, eleven source PHP files and the license. | Keep the guard on executable entry points. Web mapping evidence remains mandatory for all private data. |
| 5. Configuration | `Requirements` and the release verifier retain WordPress 7.2, PHP 8.3 and single-site requirements. | Keep those minimums. The host operator must separately show supported patch levels, restricted credentials, ownership and hardening. |
| 6. Private ingestion | UP-1, UP-2 and OP-2 are open. No upload, preview or download handler ships. | Preserve the in-place design. The database transaction promotes a verified object into the asset catalog. A second copy or public attachment is unnecessary. |
| 7. Dependencies | Composer locks 34 development packages, including seven direct requirements, and zero third-party runtime packages. The installable ZIP excludes development tools. | Inventory the build environment separately from the runtime. No current advisory clearance follows from the lock or checksum. |
| 8. Assurance | Composer defines lint, analysis and tests. The verifier rebuilds twice. The source contains no hosted CI workflow. | Use the local evidence gate now. A passing ZIP check covers packaging only. Future automation must preserve the same decision rule. |
| 9. Authentication | Owner designation, recovery, direct delivery grants and active capabilities are distinct checks in `Setup`. WordPress supplies accounts. | Require separate privileged identities and host evidence. Keep client sessions distinct when the portal arrives. |
| 10. Operational protection | Schema verification, a writer lock, transaction rollback and constrained error messages support recovery. | Prove cache isolation and restore on the actual stack. A host incident must be recoverable without reopening revoked access. |

## Three decisions to preserve

1. **Setup and migrations.** The four admin form handlers use POST. Separately, `Admin::start()` can let an authorized administrative GET resume pending schema work through `Schema::ensure()`, consistent with the lifecycle in ADR 0004. Avoid describing every write as form protected. Before schema 2, record the permitted migration trigger, operator approval and recovery behavior. Keep GET upload status read-only. A change to the approved migration strategy requires an owner decision.
2. **Private bytes and permanent assets.** A file may occupy private disk while incomplete. It enters the catalog only after integrity, bounded decoding and current authorization succeed. One transaction records the image, ready original, reservation conversion, completed session and audit event. A database rollback cannot undo disk writes. Keep uncertain bytes private and charged until reconciliation.
3. **Revocation.** Local streams can enforce the next request. A previously issued cloud bearer URL may survive until its own expiry. Treat that as incompatible with immediate revocation. Require mediation for that guarantee. Resolve any future exception explicitly before activating cloud delivery. No cloud delivery is in scope for 0.3.0.

## Evidence ledger

| Check | Result | Scope |
| --- | --- | --- |
| Candidate digest and contents | PASS | The saved checksum and recorded evidence match the installable archive. All 13 entries match source. The full bundle adds only the same ZIP and checksum to its source tree. |
| Rebuild and metadata | PASS | Ran `python3 scripts/verify-release.py` against the saved candidate. Both independent rebuilds matched. Header, Composer, PHPCS minimums, active version and license metadata agreed. |
| Lock identity | PASS | SHA-256 matched the recorded lock. This is an identity comparison only. |
| PHP checks and WordPress integration | HISTORICAL | `docs/adr/evidence/v0.2.1.json` records 20 tests and 92 assertions for each of two PHP versions, two browser runs of 64 checks each, and database fixtures. These were not rerun for this documentation review. |
| Current security tooling and deployment | UNKNOWN | No new Composer advisory audit, secret scan, taint analysis, site checks or restore. PHP, Composer and the locked vendor tools were unavailable in the selected project environment. No JavaScript manifest exists in the baseline. |
| Upload acceptance | OPEN | No prototypes, upload tests or migration ran. The earlier OP-1 decision concerns its historical build only. |

### Reviewed inputs

These identify the archives before this documentation revision. The installable archive and lock are unchanged.

| Item | SHA-256 |
| --- | --- |
| Original source | `7a30cae606de68acf17c8604e9dab603c07196817bde4339afa5e8aa917f75d9` |
| Original full bundle | `96ba7c6e1d7ee21bee5fdc110eb6b23e79f97b6be209be572aa847ce43c7cca0` |
| Installable 0.2.1 | `7b94321633f52f8f4140daa9075b618b153f0466155f89b42b36c67ce079134a` |
| Composer lock | `6da651cc1f0f87f7a0aac9e8544b623ed0f4093f2aed2e14100edec3352b195a` |

The archived six-file brief describes an older baseline. This assessment uses the versioned project documents and ADRs in the matching source and full bundles. The separate older PRD was not substituted for the active product requirements. The governing rules are in `docs/governance/SECURITY.md` and the evidence procedure is in `docs/engineering/SECURITY-GATES.md`.

### Technical references

- WordPress on [validating values](https://developer.wordpress.org/apis/security/data-validation/), [text sanitization](https://developer.wordpress.org/reference/functions/sanitize_text_field/), [nonce limitations](https://developer.wordpress.org/apis/security/nonces/) and [REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/).
- WordPress on [query preparation](https://developer.wordpress.org/reference/classes/wpdb/prepare/), [LIKE expressions](https://developer.wordpress.org/reference/classes/wpdb/esc_like/), [hardening](https://developer.wordpress.org/advanced-administration/security/hardening/) and [XML-RPC scope](https://developer.wordpress.org/reference/hooks/xmlrpc_enabled/).
- OWASP on [authorization](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html), [file uploads](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) and [outbound request restrictions](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html). PHP on [unsafe deserialization](https://www.php.net/manual/en/function.unserialize.php).
