# ADR 0020 · Studio transactions and cleanup

P0.03 Steps 2 and 3 cover ownership, proof selections, approvals and financial state transitions. The original development baseline is 39b2a84. The remaining P0.03 increments stay open.

## Decision

Keep the nine Studio tables at schema 1.0.0. Use one non-nested transaction on the WordPress connection. Reject entry when autocommit is off or a transaction characteristic cannot be set. This prevents START TRANSACTION from committing a caller's unit. No DDL, redirects, exit, mail or streaming inside the unit.

WordPress 7.2 can reconnect and resubmit a statement when its handle disappears or error 2006 occurs. Bind a random session token to the original connection. Every business write and required receipt checks the token in SQL. A replay on a fresh connection has no token. Check write outcomes and SQL errors immediately. An unchanged autosave may affect zero rows. Verify the savepoint and session before commit and verify the session again after commit. Never retry failed business writes automatically.

- **COMMITTED** permits post-commit effects.
- **ROLLED_BACK** ends a refused or failed unit before the caller records a denial. Never roll back a foreign transaction.
- **UNCERTAIN** withholds success and notifications. After ending the local unit, look up the exact audit ID and request correlation on the current connection. A durable receipt warrants checking pending notifications. Absence alone cannot disprove an in-flight commit. The fixed fallback contains no SQL or request data. For later media work, retain private files until a healthy read after the old session ends establishes the unique target is absent. No file deletion is introduced here.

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

## Reversal

Revert this increment as a unit before further dependent work. Retain existing owners, assets, approvals and receipts. No schema reversal is needed. Reverting reopens the concurrency risks, so suspend competing mutations pending a replacement.
