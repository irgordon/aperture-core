# ADR 0009 addendum · Release policy and evidence

## Versioning and distribution

Use MAJOR.MINOR.PATCH for installable releases. Incompatible changes to public interfaces, REST behavior, hooks or supported minimums require a major increment and advance notice. Compatible features, providers and additive schema changes use a minor increment. Compatible fixes and security corrections use a patch. Preserve deprecated functions and hooks for a minor cycle, use WordPress deprecation APIs and remove them only in a major release.

Keep one current source tree, matching plugin ZIP and verification record. Archive earlier packages separately. Use a dated changelog entry for each release or design decision. A design number does not change the runtime. Match the plugin header, release verifier, wiki, test target and build output. Follow [ADR 0005](0005-source-and-documentation.md) for BSD 3-Clause licensing, third-party terms and distribution review. The owner may distribute a separately authorized ZIP through GitHub Releases or a personal HTTPS site.

## One-time pre-1.0 exception

The owner authorized the 0.2.1 patch to raise the WordPress minimum to 7.2. [ADR 0007](0007-wordpress-minimum.md) records the breaking change. This exception expired with that transition. It does not apply to any subsequent change.

## 0.2.2 candidate

The owner requested the [security hardening build](0009-security-hardening.md). It supersedes 0.2.1 as the development candidate. Minimums remain WordPress 7.2 and PHP 8.3, single site, schema 1. No new dependency or public route. The [upload decision](0006-private-uploads.md#owner-decision) remains design only. This patch closes no upload or production acceptance criterion.

### Controls and observed results

The [evidence ledger](evidence/v0.2.2.json) identifies the candidate and records the checks. The [component inventory](evidence/v0.2.2.inventory.json) separates the distributed plugin from development tools.

| Area | Evidence |
| --- | --- |
| Build | ZIP SHA-256 `3531ceeb4c82638bbdc7317b365b61f02732f3ae8ca1370725910563ac5aa1f2`. Two clean rebuilds matched all 13 entries. The verifier refused an altered copy. |
| PHP | PHP 8.3.38 and 8.6.1 each passed Composer strict validation, syntax and WPCS on 20 files, maximum PHPStan, and PHPUnit 12.5.51 with 70 tests and 190 assertions. |
| Dependencies | The existing Composer lock is unchanged. Both locked audits returned no reported advisory or abandoned package. The installed package metadata matched all 34 development entries, including seven direct dependencies. All locked distribution references are pinned. No third-party runtime package or npm manifest. |
| Installation | WordPress 7.2 with each PHP runtime on both MariaDB 11.8.9 and MySQL 8.4.13. Eight fresh activations covered blank collation with latin1 and omitted charset and collation. Each created four studio tables matching the fresh options collation. |
| Focused database checks | On each of the four sites with omitted encoding settings, the isolated review ran 14 additional checks. These include a forced receipt failure, rollback and cache visibility, stale forms, retry preservation, denied writes, contact validation, multilingual text and bounded pages with 21 assignments and over 100 helpers. These are separate from PHPUnit. |
| Browser | Chromium 156 on WordPress 7.2. The PHP 8.3.38 and MariaDB fresh installation passed 82 checks. The PHP 8.6.1 and MySQL in-place replacement from 0.2.1 passed 83. Both installed copies matched the 13 packaged files. |

### Local recovery exercise

The operator stopped a disposable MariaDB instance, archived its data directory and matching WordPress site, and restored both into an isolated location. The source and restored directories matched before startup. The restored site loaded the same 13 runtime files. It retained the schema, original owner, grants, contact, multilingual client, all 21 memberships and the two contact receipts. The unassigned helper saw no draft. The assigned helper could see the draft without the client identity. The exercise took 59 seconds including backup and verification. This single synthetic observation sets no production recovery target. It did not exercise media or payment recovery.

### Repeating the focused database checks

1. Start from the plugin ZIP on a disposable WordPress installation without explicit charset or collation settings. Activate through the [fixture](../../tests/Integration/empty-collation.php) and verify the four tables. Confirm the designated owner and settings grant.
2. Save a contact and change it from another form. Retry the first committed command. Expect the newer values and two receipts. Repeat a no-op. Confirm a stale unused form cannot reverse the change.
3. In the disposable fixture, simulate a failed required audit insert. Verify the database and the WordPress option cache both retain the prior contact. Verify that an invalid stored address is withheld from display.
4. Check a helper with no settings permission at the writer boundary. Repeat the denied action within one UTC minute. Verify a single denial event and no contact text in action or reason fields.
5. Save a multilingual client, a draft and 21 assignments with more than 100 candidate accounts. Confirm the page holds 20 removable assignments, displays the next-page controls, excludes the assigned helper on the next page from the selector and never renders an account outside its candidate batch.

The one-off database and recovery harness used disposable local sites. The source includes the browser, activation and unit tests. It excludes local database snapshots, host configuration, temporary harnesses and credentials.

### Review of changed data flows

- **Forms.** The handlers use PHP’s original scalar POST values. They do not unslash a second time. The allowlisted operation and fields go through the strict parser. Only permitted display fields may lose exterior spaces. SQL receives bound values. HTML, attributes and mail links use their own escaping.
- **Contact.** The owner and settings permission are checked before access and again under the lock. The WordPress nonce protects the request. A keyed snapshot detects stale data. The separate receipt compares actor, request, action and input digest. The contact and receipt commit together. A storage or required audit failure rolls back. Invalid saved details do not produce a contact link.
- **Assignments.** Staff listing remains scoped by current membership. The owner workflow reads a bounded page and one lookahead row. A second query excludes assigned accounts from the displayed candidate batch, including assignments on other pages. Removal still verifies actor, project and revision. The two paging controls apply to the projects on the current screen.
- **Audit.** Successful events omit contact fields. Permission and method denials on the two write handlers are coalesced by authenticated user, action and minute after ownership is established. The diagnostic write is best effort. It cannot grant access or substitute for protected host logs. Invalid nonce and malformed field responses are outside these denial counters.
- **Build.** The focused scanner checks five credential patterns without printing suspected values. It refused synthetic matches and a missing installed package record. Its inventory compares package metadata. It cannot attest to downloaded vendor bytes, identify all secrets or replace a full taint scan.

### Verification limits

The first settings retry fixture retained a pre-reload request ID. The final fixture captures the submitted form and checks stale tabs independently. A later type check led to explicit refusal of an unverified serialized option. A reload in the first assignment check also cleared the browser selection. The corrected fixture inspects rejected state separately and verifies the actual selected user after submission. Only results from the final runtime and corrected checks are credited.

Browser sites used synthetic accounts and local HTTP with external updates and mail suppressed. The PHP requirements tests check refusal below the supported floor. A separate WordPress 7.2 test used its core override and runtime input to simulate 7.1.99. Core refused activation, the schema class stayed unloaded and no schema marker or tables appeared. No older WordPress installation is claimed. No full external secret scanner, automated taint analysis, production host review, independent release approval or distribution took place. Publication and production remain on hold. The local build is available for isolated evaluation.
