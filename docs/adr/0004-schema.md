# ADR 0004 · Schema 1 and owner recovery

**Approved December 26, 2026 · Schema 1 remains in use in 0.2.1**

**Historical acceptance** [OP-1 closed](#historical-op-1-closure)

## Historical development baseline · December 27, 2026

The owner accepted the [0.1.0 build](#candidate-identity) as the development baseline. After the remaining checks passed, the owner separately approved [OP-1 closure](#historical-op-1-closure) for this build. Publication and production deployment remain separate decisions.

[ADR 0005](0005-source-and-documentation.md#consequences-and-distribution) still applies. Before publication, confirm the copyright holder and rights to all included material, preserve upstream notices and review WordPress’s position on derivative works. Earlier packages retain their original terms.

## Decision in brief

Use four tables so the photographer can save a client, open a draft project, assign or remove a helper and inspect the history. Keep ownership tied to the **same WordPress account** through upgrades, deactivation and recovery.

The [earlier roadmap](../product/ROADMAP.md) sets the scope. This decision covers schema 1 in [Implementation, sections 5 and 7](../engineering/IMPLEMENTATION.md). The owner subsequently authorized implementation and focused testing. The first runtime build was verified on disposable WordPress sites. Only OP-1 has closed. [Release approval](../governance/GOVERNANCE.md) is separate.

## Schema 1

Follow [ADR 0001](0001-single-studio.md). Use the site's WordPress users. Build each name from `$wpdb->prefix . 'aperture_'` and the suffix below, for example `studio_aperture_projects`. Use InnoDB and the site's character set and collation. Use [prepared queries](https://developer.wordpress.org/reference/classes/wpdb/prepare/) with `%i` for identifiers.

Every table has `id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY`. Other numeric IDs and row versions use `BIGINT UNSIGNED`. All times use `DATETIME` written in UTC. Columns are required unless marked `?`. Optional columns default to `NULL`. The application supplies all other values. Row versions start at 1.

| Table suffix | Other columns | Secondary indexes in key order |
| --- | --- | --- |
| `clients` | `name VARCHAR(191)`, `email VARCHAR(254)`, `version`, `created_at`, `updated_at` | `email(191)` |
| `projects` | `client_id`, `title VARCHAR(191)`, `lifecycle VARCHAR(24)`, `version`, `created_at`, `updated_at` | `(client_id, id)`, `(lifecycle, id)` |
| `project_members` | `project_id`, `user_id`, `created_at` | **Unique** `(project_id, user_id)`, plus `(user_id, project_id)` |
| `audit_events` | `project_id?`, `actor_user_id`, `action VARCHAR(48)`, `subject_id`, `reason VARCHAR(48)`, `request_id BINARY(16)`, `input_digest BINARY(32)`, `result_version?`, `created_at` | **Unique** `(actor_user_id, request_id)`, plus `(project_id, created_at, id)` |

- **Clients and projects.** Validate names, titles and email addresses before saving. Two clients can share an address. Compare the full address after using the prefix index. Each project belongs to one existing client. A client can have several projects. Only `draft` is valid in this release.
- **Assignments.** One row assigns one existing WordPress user to a project. Removing a helper deletes that pair and appends a removal event. Reassigning creates a new row. The owner needs no membership. Check relationships in the application. Use database uniqueness constraints without foreign keys or cascading deletes.
- **Append-only audit log.** Use controlled action and reason codes. The action identifies the subject type. Record the client ID for client changes, project ID for project changes and affected WordPress user ID for assignments, claims or recovery. Only project and assignment events carry `project_id`. Owner events have no `result_version`. Exclude contact details, credentials, raw requests and free text. Restrict history to the owner. Append corrections. The plugin never edits or deletes an event.

**Deferred from §5.** Add terms, review holds, proof revisions, payment and delivery states and the release reference when their workflows arrive. A draft implies no payment or delivery decision. Defer all other §5 records, including media, uploads, proofing, approvals, payments, releases, access grants, sessions and pending work. Add them by versioned migration when there is a workflow to test.

## Writing a record

Use the [security policy](../governance/SECURITY.md) and [transaction rules](../architecture/ARCHITECTURE.md). Only the owner can change clients, projects or assignments. Require `aperture_manage_projects` and, for assignments, `aperture_manage_settings` as well. Limit staff to work details. Check live assignments and effective capability on every request. Filter before searching, counting or paginating. Revocation takes effect on the next request. Never infer delivery rights or ownership from a membership.

Within one InnoDB transaction for each client, project or assignment change, follow these steps.

1. Lock the affected existing records. Recheck permissions and references.
2. Look up the actor and request ID. If already committed, compare the action and SHA-256 digest of normalized input, including target and expected version. Return the recorded IDs and version on an exact retry. Reject changed input. A retry after removal must never recreate an assignment.
3. For a new request, reject stale versions. Increment the edited record's version, including the project's version on assignment changes. Commit the change and its audit event together. Roll back both on failure.

## Installation and interrupted upgrades

[WordPress updates can skip activation](https://developer.wordpress.org/plugins/creating-tables-with-plugins/). Check the non-autoloaded site option `aperture_schema_version` on activation and on load. This integer changes independently of the plugin version.

1. **Keep the site usable.** Until the schema is ready, block studio data access, claims and recovery. Allow a limited administrator notice and a protected retry. Run setup on activation or the next authorized admin request after replacement. Keep public requests out of migration work.
2. **Serialize changes.** Migrations and plugin writes share one `GET_LOCK(name, 0)` lock. Derive its name from the database and site prefix, within 64 characters. Use one writer connection throughout. Re-read persisted state under the lock, bypassing cached option values. On contention, retry later. If locking fails or the connection changes, stop. Prevent [automatic query replay](https://developer.wordpress.org/reference/classes/wpdb/query/) on a new session. Call `RELEASE_LOCK` in `finally`. This trades parallel writes for simpler recovery on one small site. Keep slow work outside the lock.
3. **Start once.** When both the version and all four tables are absent, initialize or resume the owner state below. Save and verify `0` before creating tables. A missing version alongside existing tables is ambiguous. Stop for review. An invalid or newer version also blocks changes.
4. **Resume from evidence.** At `0`, verify every existing table before making changes. Create only absent tables in the order listed, including indexes in each creation statement. Inspect each result. Verify engine, collation, columns, types, nullability, defaults, primary key, automatic numbering and ordered indexes including uniqueness and prefix lengths. Skip exact matches. Stop on conflict. Never drop, truncate, merge rows or silently rebuild a table.
5. **Advance last.** Verify all four tables together, then persist `1` and read it back from storage. On an uncertain write, re-read on retry. At `1`, verify once per request that uses studio tables. Missing or incompatible structures now require repair from evidence or backup. Creating an empty replacement could hide lost records.

For example, if WordPress stops after creating `projects`, the next attempt verifies `clients` and `projects`, creates the remaining two tables and checks all four. Table creation can commit independently on [MySQL](https://dev.mysql.com/doc/refman/8.0/en/implicit-commit.html) and [MariaDB](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit). The [MySQL lock](https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html) and [MariaDB lock](https://mariadb.com/docs/server/reference/sql-functions/secondary-functions/miscellaneous-functions/get_lock) end when their session ends.

## Owner recovery and first setup

[ADR 0002](0002-foundation.md) permits initial designation when `aperture_owner_id` is absent. Once the studio holds records, losing that option must never reopen setup. Preserve [ADR 0003](0003-staff-role.md) role checks and local edits. Keep `aperture_owner_id` as the sole owner reference.

- **New installation.** Before provisioning the staff role, record `unclaimed` in a separate non-autoloaded option, `aperture_owner_state`, only on a clean activation with no prior setup evidence. Start a claim only with `unclaimed`, an absent owner ID and empty tables. Under the lock, require the signed-in administrator's own account, `manage_options`, `promote_users`, a confirmed POST and a valid nonce.
- **Existing studio.** Import a valid pre-schema owner as `claimed` without changing the ID, individual permissions or staff role. Never assign the activating user. An absent owner setting on an existing site cannot establish that setup was never completed. An existing role with unknown ownership, missing state on an established schema, a missing owner after claim or a deleted account requires administrator review. Keep setup closed.
- **Lost access.** The site administrator verifies the photographer through the site's trusted process, restores access to the original WordPress account and invalidates old sessions. If the account or owner mapping was lost, restore it from a verified matching backup. A matching email or a newly created account with a reused ID is insufficient. If identity cannot be established, keep access blocked.
- **Confirm recovery.** After signing in again, the original owner confirms recovery by POST. Under the lock, verify the nonce, saved identity, `manage_options`, `promote_users` and all four direct and effective plugin capabilities. Route missing grants to the trusted administrator for repair. Append `owner.recovered` once on success. This action grants no permissions and accepts no replacement ID.

For a first claim, persist `claiming` with the candidate and request ID before applying grants. Under the same lock, verify grants, save the ID, append `owner.claimed` once and mark `claimed` last. Clear the pending details in that final state change. Interrupted claims permit only that candidate to resume after fresh checks. WordPress option and user changes can outlive a failed request. Never open studio access on a partial claim or reopen designation on retry.

Ownership transfer remains separate. It requires the current owner, WordPress user-management permission, explicit confirmation and an audit entry. No staff member becomes owner automatically.

The [studio guide](../wiki/STUDIO-GUIDE.md) explains the recovery boundary.

> If you lose access, ask your site administrator to restore your original WordPress account. Sign in again and confirm recovery in Aperture Core. This version cannot transfer ownership to another account.

## Preservation and rollback

Preserve records, history, options, capabilities and files through upgrades, deactivation, reactivation and ordinary uninstall. Apply no automatic purge in this development release. Later erasure and retention work must preserve required facts and separate personal details from history. Use synthetic data only.

Rehearse restoring a matching backup of the database, plugin, settings and media before upgrading. Prefer a verified forward retry. If that fails, stop writes, preserve the failed state, reconcile any later changes and restore the matching snapshot with outbound mail and payments disabled. Verify the owner, records and files before reopening. Never lower the version marker or install old code alone as a rollback.

## Historical evidence required for 0.1.0

**OP-1 is the only [PRD test](../product/PRD.md) eligible to close.** “Updates and deactivation preserve records and media. Interrupted migrations resume safely.”

| Exercise | Required observation |
| --- | --- |
| Fresh install and active 0.0.2 ZIP replacement without reactivation | A nondefault prefix works. The schema verifies at `1`. Existing owner, grants and edited staff permissions survive. A second run changes nothing. |
| Populated replacement and deactivation | Seed schema 1 with two clients, multiple projects, assignments, history and synthetic media fixtures. Replace this populated test build in place with the candidate, then deactivate and reactivate. Compare ordered row contents, IDs, settings, file paths and checksums at every step. Include existing media outside the plugin directory. |
| Interrupt and retry | Stop before and after each table creation, after final verification and on both sides of the version write. Include preexisting rows in completed tables. Simulate a failed option write. Retry twice. No early `1`, lost rows, duplicate keys or repeated effects. |
| Contention and damage | Race two runners, attempt a concurrent write and disconnect the lock holder. Test incompatible indexes, a missing table at `1` and a future version. Only a verified runner advances. Conflicts leave data intact. Rehearse snapshot restoration. |

Also test failed audit writes, duplicate requests, stale edits, assignment removal, interrupted claims, missing owner data, staff and unrelated administrator denials, and successful same-account recovery with one audit event. These checks were required for the schema 1 milestone. AC-1 and AC-2 stayed open. The [historical roadmap](https://github.com/irgordon/aperture-core/blob/c1d65df31c4fe22b1113254eacbf1c8da95bf6c3/docs/product/ROADMAP.md#path-to-100) schedules client and staff isolation for the portal milestone and staff restrictions and assigned delivery for the staff milestone. The assignment table supplies only one part of both workflows.

The full historical results and original environment matrix remain in the 0.1.0 archive. Use [ADR 0007](0007-wordpress-minimum.md) for current host checks.

## Historical OP-1 closure

**December 27, 2026 · Closed for the 0.1.0 development build.** The owner approved closure after reviewing the results. The original evidence files and candidate ZIPs remain together in the project archive. This copy retains the schema contract and acceptance decision.

- [x] Verify the build on MySQL.
- [x] Replace the ZIP on an active, populated installation and compare records and media.
- [x] Disconnect the migration lock holder and verify recovery.
- [x] Restore a complete test backup and verify the recovered site.
- [x] Record the owner’s review and decision for OP-1.

### Forced connection loss

A separate MySQL session verified the migration connection held the named lock and disconnected that session. A temporary WordPress query filter timed each interruption. The server released the lock in all ten cases. The interrupted request stopped without replaying the failed operation.

| Interruption | Completed tables before and after the operation | Stored version before and after |
| --- | --- | --- |
| Create clients | 0 and 1 | 0 and 0 |
| Create projects | 1 and 2 | 0 and 0 |
| Create memberships | 2 and 3 | 0 and 0 |
| Create audit events | 3 and 4 | 0 and 0 |
| Write the verified schema version | 4 and 4 | 0 and 1 |

Each side of each operation used its own database. Where the clients table existed, a synthetic row was present at disconnection. A fresh PHP process ran setup twice after each interruption. Each case finished at version 1 with all four tables and the expected owner and client data. No extra rows appeared. During the last pre-write pause, a competing migration and a save both returned `busy`.

### Populated ZIP replacement

Version 0.0.2 had no project tables. To verify preservation of actual rows, the second exercise used an active 0.1.0 installation with schema 1. It held two clients, three drafts, two current assignments and nine audit events, including an assignment removal. Two test files were in WordPress uploads and a third was outside the web root.

After the restore rehearsal, WordPress replaced the active plugin with the same accepted 0.1.0 ZIP. A disposable marker in the old plugin folder disappeared and all 12 installed files matched the ZIP. The plugin stayed active. Ordered rows and IDs, studio options, owner mapping, user and role grants, media paths and file hashes matched before replacement, after replacement, while inactive, after reactivation and after another schema check. The helper still saw only the two assigned drafts.

### Backup restoration

With the test server stopped, the rehearsal captured a consistent SQL dump, site files including configuration and plugin, the matching ZIP and the separate media directory. Restoration used an empty database and a new site directory on the same VM. The test configuration selected the recovery database at runtime. Mail, scheduled jobs and external update requests were disabled. There were no payment integrations or provider credentials.

The first comparison stopped because a second SQL dump explicitly declared `utf8mb4` on 59 columns. A fresh rehearsal checked every differing line. Each difference was an explicit character set declaration. Column types, character sets, collations, indexes, storage engines, automatic numbering and ordered data statements matched. The two dumps represented the same stored data with different SQL text.

All 16 tables matched. File paths and SHA-256 checksums matched for 4,142 site files and one separate media fixture. Source and restored tables passed MySQL integrity checks. The restored site rejected the old session after invalidation. Fresh logins confirmed the original owner’s access, the helper’s restrictions and the earlier assignment removal. The source database remained unchanged throughout the restore.

### Owner release review

The owner approved closing OP-1 on December 27 after receiving the MySQL, migration, replacement, restoration and access results. The technical review covered the [security policy](../governance/SECURITY.md) controls for owner identity, request checks, assignment filtering, transaction rollback, lock loss and session invalidation. The archived evidence includes the ten interruption outcomes and seven matching preservation snapshots. The temporary fault and backup tools stayed outside the repository. Only synthetic records and media were used.

This approval covers OP-1 for the identified development build. AC-1, AC-2 and OP-4 remain outside this decision. No Git commit or release tag was available for this snapshot. The ZIP contains no Composer runtime dependencies. Its license metadata matches BSD 3-Clause. [ADR 0005](0005-source-and-documentation.md#consequences-and-distribution) still requires a rights and notices review before distribution. No publication or production deployment was approved.

### Candidate identity

Composer validation passed. Two separate clean builds matched the 0.1.0 candidate byte for byte. The SHA-256 digest for `aperture-core-0.1.0.zip` is below.

```text
6ed5a9395a5925dafa072ffcc954444715917dc8daa0e295ec4b6409307f4f8d
```

The corresponding source archive is `aperture-core-0.1.0-source.zip` (SHA-256 `36641ba08525c7d212c8f6802845a4fdd5136838fb6974c9d253fe7d55018aa2`). Both archives predate the December 27 acceptance record and remain unchanged.
