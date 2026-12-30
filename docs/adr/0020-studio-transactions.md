# ADR 0020 · Studio transactions and cleanup

P0.03 Step 2 implementation candidate for review against 39b2a84. This record covers ownership, proof selections and approvals. The remaining P0.03 increments stay open.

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

## Reversal

Revert this increment as a unit before further dependent work. Retain existing owners, assets, approvals and receipts. No schema reversal is needed. Reverting reopens the concurrency risks, so suspend competing mutations pending a replacement.
