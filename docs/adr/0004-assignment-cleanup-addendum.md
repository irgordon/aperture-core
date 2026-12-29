# ADR 0004 addendum · Deleted WordPress accounts

**Approved December 28, 2026 · v0.2.6 · Schema 1 unchanged**

## Decision

The owner authorizes removal of a deleted WordPress account's project assignments, with a receipt for each affected project. An account deletion previously left its assignment rows behind. Do not transfer assignments to WordPress's selected content reassignment account.

Register the core [`deleted_user`](https://developer.wordpress.org/reference/hooks/deleted_user/) action on all supported requests, including REST and CLI. Only act after confirming that the account is absent from the persisted WordPress users table. The action supplies the subject; it is not a public mutation route and does not accept form fields. Preserve the owner mapping and all historical receipts. A deleted owner still requires the recovery procedure in [ADR 0004](0004-schema.md#owner-recovery-and-first-setup).

Use the existing site writer lock and verified schema 1. Remove only the deleted account's assignment rows, bump each affected project's version and append one `member.removed` receipt per project in a single InnoDB transaction. Read assignments in bounded batches. The actor is the current WordPress user ID, or 0 for a system operation. Derive a separate 32-character hexadecimal request ID from the assignment row's identity and a fixed deletion-specific prefix. The input digest also identifies the subject, project and prior version. Normal removal shares the same checked delete, project update and receipt operation. New assignments check persisted account existence under the writer lock as well as their existing permission checks.

Core account deletion itself is outside the studio transaction. On any cleanup failure, roll back the studio changes where possible, emit a fixed redacted server-log line, and do not recreate the account, change ownership or retry automatically. A failed or interrupted cleanup can leave orphaned rows; the owner can remove each using the existing **Remove assignment** action on the project, where the missing user appears as its number. The same recovery applies to rows left by earlier builds, inactive plugins or out-of-band deletions. An unconfirmed commit requires the owner to inspect Activity and the assignment list before retrying.

## Verification and consequences

SEC-001, SEC-002, SEC-003, SEC-011, SEC-012, SEC-013 and SEC-019: use persisted account absence, the narrow core action, prepared identifiers, the site lock, affected-row checks, bounded batches and atomic receipts. The existing disposable database lab exercises an account assigned to two projects, deletes it from a non-admin request as a separate WordPress administrator, and verifies both removals, versions and receipts. CI evidence is recorded by the development workflow; this approval does not assert that checks have passed.

This is a schema 1 maintenance patch, not upload implementation authority. The reference host and representative TIFF gates remain UNKNOWN; schema 2 and upload runtime remain BLOCKED. No data migration, release or live site change is authorized. A rollback to the prior plugin preserves the same schema and committed receipts; follow the matching-backup recovery procedure if integrity is uncertain.
