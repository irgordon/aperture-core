# ADR 0020 · Studio transactions and cleanup

P0.03 Steps 2–5 cover ownership, proof selections, approvals, financial state, delivery transactions and per-photo uploads. The original development baseline is 39b2a84. Step 6 records the local regression and outstanding host evidence.

The [proposed schema evolution](ADR-0018.md) builds on these transaction guarantees. The [migration gates](SCHEMA_EVOLUTION_SPEC.md) require separate evidence. The results below cover Studio 1.0.0.

## Decision

Keep the nine Studio tables at schema 1.0.0. Use one non-nested transaction on the WordPress connection. Reject entry when autocommit is off or a transaction characteristic cannot be set. This prevents START TRANSACTION from committing a caller's unit. No DDL, redirects, exit, mail or streaming inside the unit.

WordPress 7.2 can reconnect and resubmit a statement when its handle disappears or error 2006 occurs. Bind a random session token to the original connection. Every business write and required receipt checks the token in SQL. A replay on a fresh connection has no token. Check write outcomes and SQL errors immediately. An unchanged autosave may affect zero rows. Verify the savepoint and session before commit and verify the session again after commit. Never retry failed business writes automatically.

- **COMMITTED** permits post-commit effects.
- **ROLLED_BACK** ends a refused or failed unit before the caller records a denial. Never roll back a foreign transaction.
- **UNCERTAIN** withholds success and notifications. After ending the local unit, look up the exact audit ID and request correlation on the current connection. A durable receipt warrants checking pending notifications. Absence alone cannot disprove an in-flight commit. The fixed fallback contains no SQL or request data. Retain private files until a healthy read behind the project lock establishes that the unique target is absent.

## Ownership

Activation, setup and compatibility claims share a bounded advisory lock derived from database and site prefix. Check the holder and bind a second session token. Require transactional WordPress options and user metadata for this mutation. Query the owner and completion options directly. Lock the single site capabilities row and preserve unrelated entries. An absent or zero owner may be claimed only before setup completion. The exact recorded administrator can repair missing capabilities on activation. A different administrator cannot displace an owner. A healthy repeat creates no duplicate receipt.

Write the owner, capabilities and receipt together. Evict positive and negative option caches and the affected user cache after the database outcome and before releasing the lock. Refresh the acting user's in-memory capabilities when applicable. Standard staff role setup remains outside this unit. An unavailable or incompatible WordPress table blocks the claim. Inspect engine and capability metadata before retrying. No core schema conversions are performed.

## Proofing

Autosave and approval lock the same project by primary key and recheck client, revision and proofing status. Recheck invitation and session validity under token locks before accepting either write. Read selected proofs in selection-row order, validate the current proof associations and preserve numeric asset order in the approval snapshot. The unique project and revision key remains the final duplicate guard.

Commit the snapshot, project state and receipt together. A losing request rolls back, records a denial and follows the existing conflict redirect. Notify the owner only after confirmed commit. A delivery failure cannot undo approval. No durable mail queue or exactly-once SMTP guarantee is implied.

## Standards and verification

The Studio rulesets, dependencies and PHP inventory are unchanged. The statement-level WPCS exceptions cover WordPress.DB.DirectDatabaseQuery.DirectQuery and WordPress.DB.DirectDatabaseQuery.NoCaching where WordPress has no API for session commands, guarded writes, locking reads or an uncached commit check. The affected core caches are explicitly invalidated. WordPress.PHP.DevelopmentFunctions.error_log_error_log is limited to a fixed operational diagnostic when the audit outcome itself is uncertain. Review these annotations with the SQL. No rule excludes a file or changes the reporting threshold.

Use the [disposable integration instructions](../wiki/UNIT-TESTS.md#studio-transaction-races). The local run used macOS arm64, WordPress 7.2, PHP 8.4.29 and MariaDB 11.8.10. The existing serial lane and optional race lane each run the same 258 regression checks. The additional 20 checks include four independently witnessed races. The Step 2 candidate reports 0 PHPCS errors, 219 warnings and 748 maximum-level PHPStan findings against 0, 223 and 776 at the base. No added reported findings by file, method, identifier, message and occurrence.

| Contention | FPM PID / MariaDB connection | Result |
| --- | --- | --- |
| Claim and setup | 34627 / 154, 34626 / 157 | One winner with four capabilities, one audited 403 with zero grants |
| Approval twice | 34768 / 293, 34769 / 296 | One snapshot, one denial and one notification |
| Approval before autosave | 34768 / 311, 34769 / 314 | Late change refused, snapshot preserved |
| Autosave before approval | 34769 / 324, 34768 / 327 | Last proof deselected, stale approval refused, no mail |

The disposable fixture closes the wpdb handle during query dispatch to exercise reconnect and replay. It does not simulate a production network outage. The mail sink observes WordPress mail calls. MySQL 8, shared persistent object caches and target-host behavior remain unverified.

## Step 3 · Financial state transitions

Step 2 was checkpointed locally at `316987f`. Step 3 keeps the existing currency, signed integer-cent ledger and nine-table schema. Payment screens open before this change need a reload because the form nonces now cover the operation or reviewed ledger position.

### Ledger and receipts

Lock the project, check its current revision approval and read the project ledger in ascending ID order under lock. The shared evaluator checks currency, positive amounts, entry types, integer bounds and the running settled balance. Reject inconsistent state before writing. A missing approval permits early payment but cannot authorize release. The current approval sets the amount due. Projects without a payment requirement still need approval and a clear hold. Inspect inconsistent historical records before continuing. No automatic corrections or schema changes are applied.

Bind a server-generated 16-character operation identifier to the project and WordPress nonce. Use the existing audit correlation field for that operation. Under the project lock reject an earlier committed payment receipt for the same operation, including a retry with changed fields. A rolled-back attempt has no success receipt. Independent forms can record distinct installments of equal value. This protects form retries. It cannot identify the same external payment manually entered through two new forms.

The payment page derives the displayed entries and latest ID from the same read. The hold review nonce includes that ID. After locking, require an active hold and the same latest ID. A newer entry requires fresh review. Reject any refund above the current settled balance. Preserve the operator's existing full or partial classification.

### Refund consequences

A partial refund sets the hold and preserves existing delivery. A full refund locks releases and then tokens by ascending ID, revokes outstanding releases and download grants, and returns a released project to approved. Every write and the required receipt use the guarded session. Report a denial after rollback. An unconfirmed commit prompts manual reconciliation before retrying.

The six statement-level exceptions to WordPress.DB.DirectDatabaseQuery.DirectQuery and WordPress.DB.DirectDatabaseQuery.NoCaching cover live project, approval and child locks plus the three guarded revocation updates. The ruleset is unchanged. Release creation uses the shared evaluator for preflight only. Step 4 still needs locked revalidation after ZIP staging, serialized management and the matching reopen lock order.

### Local Step 3 evidence

The PHP 8.4.29 and MariaDB 11.8.10 disposable lab observed both waiting connections before releasing each barrier. The baseline is the local Step 2 checkpoint.

| Race | Worker PID / connection | Outcome |
| --- | --- | --- |
| Two installments | 45093 / 353, 45094 / 356 | Two receipts and 5,000 cents settled |
| Competing full refunds | 45093 / 377, 45094 / 380 | One refund, one denial and zero net balance |
| Partial refund before stale clearance | 45093 / 393, 45094 / 396 | New refund committed, clearance denied and hold retained |

The serial lane passed 258 checks and the FPM lane repeated all 258 plus 37 additional checks, including 17 new financial checks. A forced receipt failure rolled back the entry and hold. A forced grant revocation failure rolled back the release and ledger. An existing ZIP remained accessible during a partial hold while extension was refused. Full refund denied the same client session. Repeated payment submission failed, as did an edited hold review identifier. A fresh hold review succeeded.

The Step 3 ruleset comparison found zero PHPCS errors, 216 warnings and 704 maximum-level PHPStan findings. Step 2 had 219 warnings and 748 findings. No new reported findings by file, method, identifier, message and occurrence.

## Step 4 · Releases and download allowances

Step 3 was checkpointed locally at `5d72168`. This increment preserves the nine tables, approval snapshot format, release manifest and bearer binding. The prior Step 3 limitation on unlocked release creation is addressed here. Reload existing proofing forms to obtain the revision-bound reopen nonce.

### Staging and commit

1. Check role, project, approval, outstanding balance, refund hold and restoration scope. Match the latest final for each selected proof. Build the ZIP outside the transaction under a random exclusive temporary key in the project's private archive directory. Keep an open descriptor after ZIP close.
2. Lock the project, approval and ledger. Verify the revision, client, actor, payment watermark and eligibility again. Rebuild the ordered manifest from locked final rows. Compare IDs, keys, labels, stored source hashes and local file identity metadata. This check does not recompute a content digest under the lock.
3. Lock releases and then tokens in ascending ID order. A live release prevents another issue. Only an owner can replace the latest revoked release for this revision. Check that its archive remains privately readable. Retire superseded grants, promote the attempt by same-directory rename and verify its descriptor identity. Insert the new release and digest-bound grant, change project status and require the audit receipt on the guarded session.
4. Show the private URL only after confirmed commit. After rollback, remove only a path matching the attempt's open descriptor. If commit is uncertain, withhold the link and reacquire the project lock in a separate unit before checking for the unique ZIP key. Cleanup requires a successful absence check and confirmed end of that unit. Keep committed or unresolved files for inspection. If the grant committed without a usable link, inspect the receipt and use the existing revoke and owner restoration workflow.

An extension requires eligibility, the latest current release, an unchanged active expiry, a readable contained ZIP and one matching outstanding download token. Revocation remains available independently of payment eligibility. Reopening checks the reviewed revision and approval, retires delivery and all outstanding portal grants, advances the round and records its receipt atomically. Prior releases, approvals and committed archives remain intact.

### Download ordering

Verify the source and open its handle before claiming an allowance. The conditional release update checks the bound release, project, revision, expiry, revocation, remaining count and transaction token. Lock the grant and session after the release. Commit the increment and transfer-start receipt together before streaming. An unsuccessful claim produces one audited 403. A successful start does not prove receipt by the client. Revocation cannot retract bytes already sent.

### Inspection limits

The statement-level WPCS annotations explain why live locking reads, guarded writes and reconciliation use direct uncached SQL, why local atomic promotion uses rename and why cleanup failure needs a redacted operational log. No ruleset or threshold changed. The lab uses a private PHP-FPM socket and a temporary MariaDB database. The disconnect fixture removes the wpdb handle during query dispatch. MySQL 8 and production host behavior remain unverified. Step 5 still needs per-photo upload compensation and coordination with the project lock. A worker killed between filesystem and database operations may leave a private file that requires reconciliation.

### Local Step 4 evidence

The serial lane and FPM lane passed the 258 existing assertions. The latter also passed 56 transaction checks, including 19 new delivery checks. These tests ran against PHP 8.4.29, WordPress 7.2 and MariaDB 11.8.10. The harness verified a distinct waiting database session for each worker before releasing the barrier.

| Scenario | FPM PID / connection | Result |
| --- | --- | --- |
| Concurrent creation | 48587 / 442, 48588 / 445 | One private link, one release, one live grant and one ZIP |
| File versus ZIP | 48796 / 677, 48795 / 680 | One stream and charge, one audited 403 |
| Revoke before download | 48795 / 688, 48796 / 691 | No stream or charge after revocation |
| Concurrent restoration | 48988 / 894, 48989 / 897 | One replacement with prior history intact |
| Final metadata changed after staging | 49039 / 960, 49040 / 963 | Both stale attempts refused and cleaned up |

A rejected transfer receipt rolled back the allowance. A failed grant insert rolled back the release and removed only its promoted ZIP. Both forced disconnects withheld the URL. Before commit, the absence check permitted cleanup. After commit, the referenced archive remained available for review.

The Studio rulesets reported zero PHPCS errors, 196 warnings and 631 maximum-level PHPStan findings. No new reported finding was added against Step 3 or the original development baseline using the same file, method, identifier, message and occurrence comparison.

## Step 5 · Per-photograph uploads

A batch is a series of independent attempts. Bind the upload form to the project, revision, kind and parent. Validate the PHP upload, size, MIME type and dimensions before allocating private files. Create two exclusive random keys in their final directories. No additional rename is needed because Studio discovers media through committed rows. Keep the originals resolver private to ingestion. The delivery resolver still rejects originals.

Copy the original and check its byte count and SHA-256. Render to the open derivative descriptor, sync both files and verify the output type and length. Check JPEG and PNG end markers because GD can report success on a short write. Keep this work outside row locks.

Lock the expected project revision and recheck access and status. Proofs require a draft or proofing round with no approval. A final requires an approved or released round and a selected parent proof in that same project and revision. Verify both descriptors and sizes again under lock. Insert the asset and its success receipt in one guarded transaction. Report failures after rollback and continue the batch.

On failure, remove only a canonical regular file with one link whose device and inode match the still-open descriptor. No directory cleanup is attempted. Native streams provide exclusive creation, encoder handles and sync. A filtered removal could change the verified target, so cleanup uses a checked direct unlink with a fixed diagnostic. The Studio coding rules are unchanged.

On an uncertain commit, preserve both files unless a separate transaction acquires the project lock and confirms neither generated key is referenced. Prompt the owner to review the project before retrying. A terminated worker or inaccessible database may leave private files for manual reconciliation. This increment does not add a background sweeper or guarantee recovery from host power loss.

### Local Step 5 evidence

Both disposable WordPress 7.2 runs passed 259 integration assertions on PHP 8.4.29 and MariaDB 11.8.10. The FPM run passed 66 additional race and failure checks. The delivery opener rejected an existing private original. Workers 52711 and 52710 on connections 995 and 998 waited on the same project while the final pair was staged. Reopening won and the upload left no row, receipt or file. A proof missing from the approval could not receive a final.

A corrupt JPEG between two valid uploads failed GD decode after staging. The two valid pairs and receipts remained. Rejected asset and receipt inserts preserved the previous inventory and hashes. Forced disconnects before and after commit produced a review warning. Only the persisted pair survived.

PHP and JavaScript syntax passed. PHPCS reported zero errors and 184 warnings. Maximum-level PHPStan reported 628 findings. Neither comparison added reported findings against Step 4 or 39b2a84. These disposable tests do not establish production filesystem behavior, MySQL 8 compatibility or recovery from a hard process kill.

## Step 6 · Local regression and AD-01

The local release candidate uses the runtime at `cb5e219` on `p0/studio-transactions`. The comparison starts at `39b2a84`. Step 6 adds one inventory assertion and removes only the synthetic cross-project files the negative tests create. The check runs after reactivation and before the disposable uninstall test. It compares every file key under originals, proofs, finals and archives with the asset and release rows, verifies original SHA-256 digests and derivative lengths, reads each ZIP for CRC errors, and rejects links, extra files and temporary entries.

| Local run | Checks | Assets | Releases | Files | Temporary or unreferenced |
| --- | --- | ---: | ---: | ---: | ---: |
| Cold PHP CLI server | 260 passed | 6 | 3 | 15 | 0 |
| Cold PHP-FPM | 260 repeated and 66 additional passed | 9 | 4 | 22 | 0 |
| Trusted HTTPS on aperture.test | Edge and Mailpit walkthrough passed | 7 | 3 | 17 | 0 |

The two disposable databases used WordPress 7.2, PHP 8.4.29 and MariaDB 11.8.10 on macOS. The 326 distinct checks include rollback, disconnect and concurrency cases. The serial results repeat the common assertions. File counts include two files per asset and one per historical release, including revoked releases.

After a graceful reload of the dedicated PHP-FPM pool, Caddy served the local site over trusted TLS. The loopback allowance was absent from wp-config.php. Fresh Microsoft Edge 159.0.4402.72 sessions exercised these steps on a synthetic project.

- A corrupt middle JPEG failed after staging. Two valid proofs survived. The Mailpit invitation and OTP opened the proofing session. Selection and approval produced one approval row, one receipt and one owner message. The disposable mail probe separately checked transaction ordering.
- Replaying the payment form recorded no second payment. A partial refund set the hold. A subsequent payment invalidated the earlier review. Only the fresh form matching the latest ledger ID cleared the hold.
- Duplicate issuance produced no second release. The individual JPEG matched the ZIP member. Reopening advanced the revision, retired the release and denied both retries without charging another allowance.

PHP and JavaScript syntax passed. The Studio rules reported zero PHPCS errors, 184 warnings and 628 maximum-level PHPStan findings. Compared with 39b2a84, 39 warnings and 148 findings were removed with zero additions under the file, method, identifier, message and occurrence comparison. All 51 added PHPCS ignore lines in the runtime diff carry inline explanations. The nine-table schema stays at 1.0.0. The schema definition, uninstall handler, roadmap, analysis rules and legacy plugin remain unchanged.

### AD-01 · Ian Gordon Photography host evidence

No matching read-only target connection, hosting specification or Site Health export was available for this review. No production connection, configuration change, installation or deployment was made. Each item below remains UNKNOWN until verified on the target or supported by operator evidence.

| Target dimension | Status | Evidence needed | Decision affected |
| --- | --- | --- | --- |
| Runtime | UNKNOWN | Native web PHP version against 8.4.0 and WordPress against 7.2 | Activation and P5 release |
| Database | UNKNOWN | Engine and version, default InnoDB support, collation, foreign keys, generated columns and GET_LOCK | P1 schema and transaction support |
| Images and archives | UNKNOWN | ZipArchive, GD functions, Imagick version, JPEG and TIFF delegates, verified lcms2 ICC transform | P1.1 previews and P2 AD-04/AD-05 processing |
| Storage and mounts | UNKNOWN | Outside-webroot path, ownership and writability, device IDs and capacity for private storage, upload_tmp_dir, sys_get_temp_dir() and MAGICK_TMPDIR | P1.1 upload feasibility and P2 multi-mount reservations |
| Workers and web server | UNKNOWN | SAPI, memory_limit, upload_max_filesize, post_max_size, max_execution_time, persistent object cache, X-Accel-Redirect and X-Sendfile | Upload sizing, cache coherency and P2/P4 streaming |
| Scheduling, TLS and caching | UNKNOWN | System cron, WP-CLI, WP-Cron, proxy trust, is_ssl(), private response cache isolation and host/CDN purge APIs | P2 jobs, P3 unpublish and P4/P5 deployment |

Resolve material upload and preview constraints before P1.1. MySQL 8 and external object-cache behavior need separate verification. A hard kill or worker timeout can bypass finally blocks, leaving temporary ZIPs or unreferenced upload pairs under final names. P2 maintenance must reconcile references before removing stale files. No automatic cleanup of such leftovers was tested or introduced. The local checks support PR review only.

## Reversal

Revert this increment as a unit before further dependent work. Retain existing owners, assets, approvals and receipts. No schema reversal is needed. Reverting reopens the concurrency risks, so suspend competing mutations pending a replacement.
