# Aperture Studio Schema Evolution & Migration Specification (`1.0.0` → `1.3.0`)

**Proposed for owner approval · 2026-12-30.** This revision reconciles the 2026-12-29 draft from `17522c0` with Studio `1.0.0` at `71be484` ([PR #18](https://github.com/irgordon/aperture-core/pull/18)). No later schema is installed or approved by this document.

[Roadmap](../product/ROADMAP.md) · [Installation](0016-studio-install-integrity.md) · [Governance](0017-studio-delivery-governance.md) · [Portal binding](0019-portal-binding-addendum.md) · [Transactions and host evidence](0020-studio-transactions.md)

[ADR 0018](ADR-0018.md) owns the proposed progression of 9 → 10 → 13 → 16 tables. The [current manifest](../../studio/includes/class-schema.php) owns the nine-table baseline. Service names and SQL examples below describe proposed work. P0 verification did not execute these migrations.

---

## 1. Platform Floors, Legacy Boundaries & Identifier Scoping

### 1.1 Database Engine & Collation Floor
- **Proposed database targets.** MySQL 8.0+ and MariaDB 10.6+. P0 tested the existing schema locally on MariaDB 11.8.10. The target host remains UNKNOWN under AD-01. Require independent engine and recovery evidence for each compatibility claim.
- **Required Storage Engine:** `InnoDB` on every `{prefix}aperture_*` table.
- **Charset and collation.** Validate the site’s utf8mb4 collation and compatible character columns. Check canonical archive names for traversal, separators, control characters and case-insensitive collisions before packaging. Use the unique release/name index as an additional safeguard.

### 1.2 Preservation of All PR #16 Legacy Detection Rules
Keep every [ADR 0016](0016-studio-install-integrity.md) check, including active legacy entry points, partial installations and unknown versions.
- Reject prefix-scoped legacy table suffixes `project_members`, `audit_events`, `upload_sessions`, `images` and `variants`. Reserve `aperture_upload_sessions` permanently. P2 uses `aperture_chunk_sessions`.
- Reject legacy options `aperture_schema_version`, `aperture_schema_upgrade`, `aperture_owner_id`, `aperture_owner_state` and `aperture_studio` before DDL. A legacy pending marker requires operator review.

### 1.3 Prefix-Scoped Foreign-Key Naming (`MIG-11`)
Because MySQL and MariaDB scope `FOREIGN KEY` constraint names to the entire database schema rather than the individual table, constraint names incorporate a deterministic 10-hex-character SHA-256 prefix digest to dramatically reduce collision risk when multiple WordPress prefixes share one database while staying well below the 64-character identifier limit:

$$\text{fk\_name}(\text{prefix}, \text{slug}) = \text{ap\_} \parallel \text{substr}(\text{sha256}(\text{prefix}), 0, 10) \parallel \text{\_} \parallel \text{slug}$$

For `$wpdb->prefix = 'wp_'`, the digest begins with `ec2dc5ab6b`. The slug `ri_proj_rel` produces `ap_ec2dc5ab6b_ri_proj_rel`.
During preflight, reject an existing target constraint name owned by another table, including a different Studio prefix. Check the complete generated identifier length before DDL.

---

## 2. Unified Operation Marker, Mutation Drain & Phase Independence

### 2.1 Extending `aperture_core_install_pending` (Single Source of Authority)
Rather than introducing a second migration marker option, PR #16's existing `aperture_core_install_pending` option is extended into a structured JSON/array operation record governing both fresh installation and versioned migrations:

```json
{
  "operation": "migrate",
  "run_id": "d8f1c4e2-9a7b-4f10-832c-1d9e04a8c112",
  "from_version": "1.0.0",
  "to_version": "1.1.0",
  "current_phase": 3,
  "phase_checkpoint": "backfill_verified",
  "verified_target": false,
  "started_utc": "2026-12-29T18:00:00Z",
  "updated_utc": "2026-12-29T18:00:04Z"
}
```

### 2.2 Precedence & Crash-Recovery Boundary Rules (`MIG-06`, `MIG-07`, `MIG-14`)
1. **Marker precedence.** Normal runtime boot checks `aperture_core_install_pending` **before** evaluating `aperture_core_schema_version`. If `aperture_core_install_pending` exists—even when `aperture_core_schema_version` already matches `SCHEMA_VERSION`—runtime initialization MUST remain paused (`fail-closed`).
2. **Crash Between Version Write and Marker Clear:**
   - Phase 5 runs full `INFORMATION_SCHEMA` and relational data invariant verification, then updates `aperture_core_install_pending` with `"phase_checkpoint": "target_verified", "verified_target": true`.
   - Phase 6a writes `aperture_core_schema_version = to_version`.
   - Phase 6b deletes `aperture_core_install_pending` and releases the migration lock.
   - If PHP/MySQL crashes between Phase 6a and Phase 6b, subsequent recovery sees the outstanding `aperture_core_install_pending` record, acquires the migration lock, **re-runs full Phase 5 structural and data verification against the target version**, and clears `aperture_core_install_pending` only after verification passes.
3. **No speculative automatic repair.** Every phase (`1` through `6`) defines explicit entry and completion postconditions. If an interrupted migration reaches recovery in an unrecognized partial DDL state that violates the recorded phase's entry/completion postconditions, the migrator logs diagnostics, leaves `aperture_core_install_pending` intact, keeps runtime paused, and requires operator restore/intervention rather than executing guessed `ALTER` repairs.
4. **Draining / Blocking Concurrent Application Mutations (`MIG-09`):**
   - First acquire the same installation lock as `Schema::install()`, scoped by database and prefixed install name. Refuse migration if ownership cannot be confirmed. Stop old workers and scheduled tasks that lack the writer protocol. Validate the transactional options table and bypass option caches for lock and marker decisions.
   - Serialize marker publication with writer commits. Writers hold a shared lock on the existing schema version option row through commit and check the marker with a current locking read under that lock. Migration takes the exclusive lock on that same row, waits for writers to finish, persists the marker and commits before DDL. A plain read before commit alone leaves a race.
   - Apply this barrier before domain locks to every write path, including sessions, privacy, maintenance and upload persistence. Refuse normal writes while pending. Finish rollback before returning a generic 503. Do not redirect, exit or send mail inside the transaction.
   - Use ADR 0020’s non-nesting, connection identity, savepoint and session-token safeguards for transactional DML and required receipts. Verify advisory lock ownership before each migration step. Keep DDL outside business transactions. Stop on connection loss or uncertain results and verify the checkpoint under a fresh lock before resuming. Invalidate option and negative caches after durable marker or version changes.
   - Fresh installation has no existing version row. Only the locked installer may initialize a verified empty site. Normal writers require a verified current version and no pending marker.

---

## 3. Incremental DDL Specification (`1.0.0` → `1.3.0`)

`{prefix}` denotes `$wpdb->prefix`. `{fk_hash}` denotes `substr(hash('sha256', $wpdb->prefix), 0, 10)`.

### 3.1 Baseline `1.0.0` (`P0` — 9 Tables)
1. `{prefix}aperture_clients`
2. `{prefix}aperture_projects`
3. `{prefix}aperture_assets`
4. `{prefix}aperture_selections`
5. `{prefix}aperture_approvals`
6. `{prefix}aperture_payments`
7. `{prefix}aperture_tokens`
8. `{prefix}aperture_releases`
9. `{prefix}aperture_audit`

---

### 3.2 Schema `1.1.0` (`P1` — 10 Tables: Self-Contained Visual Workflow & Versioned Releases)

`1.1.0` operates completely independently of `1.2.0` (`P2`) tables.

#### A. Extensions to `{prefix}aperture_assets`
Keep all 1.0.0 columns. Root proofs have `parent_asset_id = 0`. Existing finals must match a proof in the approved round. The old `byte_size` measures derivative bytes and `sha256_hex` identifies the original. Preserve both. Independently measure the derivative when available. Record purge times separately for each file.

| Column | Definition | Purpose |
| :--- | :--- | :--- |
| `derivative_byte_size` | `BIGINT UNSIGNED NULL DEFAULT NULL` | Byte size of proof derivative (`asset_kind = 'proof'`) or sanitized final delivery file (`asset_kind = 'final'`). |
| `derivative_sha256_hex` | `CHAR(64) NULL DEFAULT NULL` | SHA-256 of `derivative_rel_path` (`INV-11`), distinct from uploaded `sha256_hex`. |
| `sanitization_policy` | `VARCHAR(32) NOT NULL DEFAULT 'legacy_unverified'` | `legacy_unverified`, `ad05_proof_srgb`, `ad05_jpeg_lossless`, `ad05_tiff_lossless` — prevents false claims on `1.0.0` migrated files. |
| `color_profile` | `VARCHAR(32) NULL DEFAULT NULL` | `srgb`, `adobe_rgb`, `display_p3`, `other_icc`, `untagged` (`NULL` when uninspected legacy). |
| `sort_order` | `INT UNSIGNED NOT NULL DEFAULT 0` | Explicit visual ordering within project (`P1.1`). |
| `processing_status` | `VARCHAR(32) NOT NULL DEFAULT 'ready'` | `pending`, `processing`, `ready`, `failed`, `rejected`. |
| `processing_error` | `VARCHAR(500) NULL DEFAULT NULL` | Actionable validation/processing diagnostic for admin UI. |
| `original_storage_state` | `VARCHAR(32) NOT NULL DEFAULT 'present'` | `present`, `purged_retention`, `missing` — tracks `original_rel_path` bytes independently. |
| `original_purged_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp when uploaded original bytes were retention-purged. |
| `derivative_storage_state` | `VARCHAR(32) NOT NULL DEFAULT 'present'` | `present`, `not_generated`, `purged_retention`, `missing` — tracks `derivative_rel_path` bytes independently (`MIG-12`). |
| `derivative_purged_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp when derivative/delivery bytes were retention-purged. |

**Added Indexes on `{prefix}aperture_assets`:**
- `UNIQUE KEY uniq_project_id_asset (project_id, id)` — composite FK target for cross-project asset isolation (`INV-03`).
- `UNIQUE KEY uniq_proj_rev_asset_id (project_id, proofing_revision, id)` — composite FK target ensuring approved proofs belong to the release's exact `(project_id, proofing_revision)` (`MIG-10`).
- `KEY idx_project_sort (project_id, asset_kind, proofing_revision, sort_order, id)`

#### B. Index Addition on `{prefix}aperture_approvals`
No column changes; adds one composite unique key to support relational approval-revision integrity across `releases` and `release_items` (`MIG-10`):
- `UNIQUE KEY uniq_proj_rev_approval (project_id, proofing_revision, id)`

#### C. Extensions to `{prefix}aperture_tokens`

| Column | Definition | Purpose |
| :--- | :--- | :--- |
| `release_id` | `BIGINT UNSIGNED NULL DEFAULT NULL` | `NULL` for project/proofing tokens; populated for release-bound download grants (`P1` & `P2`). |

**Added Indexes & Foreign Keys on `{prefix}aperture_tokens`:**
- `UNIQUE KEY uniq_project_release_token (project_id, release_id, id)`
- `KEY idx_release_purpose (release_id, purpose)`
- `CONSTRAINT ap_{fk_hash}_tok_proj_rel FOREIGN KEY (project_id, release_id) REFERENCES {prefix}aperture_releases (project_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT`

#### D. Extensions to `{prefix}aperture_releases`
Modifies `manifest_json`, `zip_rel_path`, and `expires_at` to `NULL DEFAULT NULL` (required while a new `P1` release is in `draft` / `queued` / `building`) and adds:

| Column | Definition | Purpose |
| :--- | :--- | :--- |
| `release_version` | `INT UNSIGNED NOT NULL` | Chronological monotonic per-project version (`1`, `2`, `3`...). |
| `supersedes_release_id` | `BIGINT UNSIGNED NULL DEFAULT NULL` | Prior release on same project superseded on `prepared → ready`. |
| `status` | `VARCHAR(32) NOT NULL DEFAULT 'draft'` | `draft`, `queued`, `building`, `prepared`, `build_failed`, `ready`, `superseded`, `expired`, `canceled`, `revoked`, `migration_hold`. |
| `delivery_scope` | `VARCHAR(32) NOT NULL DEFAULT 'full_approved'` | `full_approved`, `authorized_partial`. |
| `partial_delivery_reason` | `TEXT NULL DEFAULT NULL` | Required non-empty when `delivery_scope = 'authorized_partial'`. |
| `release_note` | `TEXT NULL DEFAULT NULL` | Administrator revision note (`Release 002` audit context). |
| `legacy_manifest_json` | `LONGTEXT NULL DEFAULT NULL` | Immutable verbatim backup of pre-migration `1.0.0` `manifest_json` (`MIG-05`); `NULL` for native `1.1.0+` releases. |
| `zip_sha256_hex` | `CHAR(64) NULL DEFAULT NULL` | Verified SHA-256 of `.zip` archive bytes. |
| `zip_byte_size` | `BIGINT UNSIGNED NULL DEFAULT NULL` | Verified byte length of `.zip` archive. |
| `zip_storage_state` | `VARCHAR(32) NOT NULL DEFAULT 'not_built'` | `not_built`, `present`, `purged_retention`, `missing`. |
| `entitlement_currency` | `CHAR(3) NULL DEFAULT NULL` | ISO 4217 currency matching `projects.currency` and `approvals.currency`. |
| `entitlement_approved_cents` | `BIGINT NOT NULL DEFAULT 0` | `approvals.total_price_cents` snapshot. |
| `entitlement_net_paid_cents` | `BIGINT NOT NULL DEFAULT 0` | Settled net payment calculated via Section 5.1 `entry_type` formula. |
| `entitlement_paid_item_count` | `INT UNSIGNED NOT NULL DEFAULT 0` | Count of manifest items with `entitlement_basis = 'approved_purchase'`. |
| `entitlement_comp_item_count` | `INT UNSIGNED NOT NULL DEFAULT 0` | Count of manifest items with `entitlement_basis = 'complimentary_grant'`. |
| `entitlement_verified_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp of latest entitlement check. |
| `entitlement_verified_by` | `BIGINT UNSIGNED NULL DEFAULT NULL` | WP user ID (or `0` only for migrated historical records where `released_by` is preserved). |
| `auto_activate_on_prepare` | `TINYINT(1) NOT NULL DEFAULT 0` | Explicit admin opt-in for post-prepare activation check. |
| `frozen_by` | `BIGINT UNSIGNED NULL DEFAULT NULL` | WP user ID who froze `draft → queued`. |
| `frozen_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp of `draft → queued`. |
| `prepared_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp of `building → prepared`. |
| `activated_by` | `BIGINT UNSIGNED NULL DEFAULT NULL` | WP user ID authorizing `prepared → ready`. |
| `activated_at` | `DATETIME NULL DEFAULT NULL` | UTC timestamp of `prepared → ready`. |
| `hold_or_revoke_reason` | `VARCHAR(500) NULL DEFAULT NULL` | Diagnostic code/note when `revoked` or `migration_hold`. |
| `active_project_slot` | `BIGINT UNSIGNED AS (CASE WHEN status = 'ready' THEN project_id ELSE NULL END) STORED` | Enforces single active `ready` release per project (`INV-05`). |

**Added Indexes & Foreign Keys on `{prefix}aperture_releases`:**
- `UNIQUE KEY uniq_project_version (project_id, release_version)`
- `UNIQUE KEY uniq_project_id_release (project_id, id)`
- `UNIQUE KEY uniq_proj_rev_app_rel (project_id, proofing_revision, approval_id, id)` — composite target binding child `release_items` to the release's exact project, proofing revision, and approval.
- `UNIQUE KEY uniq_single_active_release (active_project_slot)`
- `KEY idx_project_status (project_id, status)`
- `KEY idx_project_predecessor (project_id, supersedes_release_id)`
- `CONSTRAINT ap_{fk_hash}_rel_project FOREIGN KEY (project_id) REFERENCES {prefix}aperture_projects (id) ON DELETE RESTRICT ON UPDATE RESTRICT`
- `CONSTRAINT ap_{fk_hash}_rel_approval FOREIGN KEY (project_id, proofing_revision, approval_id) REFERENCES {prefix}aperture_approvals (project_id, proofing_revision, id) ON DELETE RESTRICT ON UPDATE RESTRICT`
- `CONSTRAINT ap_{fk_hash}_rel_supersedes FOREIGN KEY (project_id, supersedes_release_id) REFERENCES {prefix}aperture_releases (project_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT`

#### E. New Table #10: `{prefix}aperture_release_items`

Note: `approved_proof_asset_id` is **nullable** (`NULL` for `complimentary_grant`, non-null for `approved_purchase`), enabling direct composite FK verification against the project's exact `proofing_revision` without dummy `0` records (`MIG-10`).

```sql
CREATE TABLE `{prefix}aperture_release_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `release_id` BIGINT UNSIGNED NOT NULL,
    `project_id` BIGINT UNSIGNED NOT NULL,
    `proofing_revision` INT UNSIGNED NOT NULL,
    `approval_id` BIGINT UNSIGNED NOT NULL,
    `final_asset_id` BIGINT UNSIGNED NOT NULL,
    `approved_proof_asset_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `entitlement_basis` VARCHAR(32) NOT NULL DEFAULT 'approved_purchase', -- approved_purchase, complimentary_grant
    `comp_authorized_by` BIGINT UNSIGNED NULL DEFAULT NULL,
    `comp_authorized_at` DATETIME NULL DEFAULT NULL,
    `comp_reason` VARCHAR(255) NULL DEFAULT NULL,
    `display_filename` VARCHAR(190) NOT NULL,
    `archive_entry_name` VARCHAR(190) NOT NULL,
    `immutable_rel_path` VARCHAR(255) NULL DEFAULT NULL,
    `delivery_source_kind` VARCHAR(32) NOT NULL DEFAULT 'sanitized_derivative', -- sanitized_derivative, legacy_archive_verified, legacy_unverified
    `original_sha256_hex` CHAR(64) NULL DEFAULT NULL,
    `delivery_sha256_hex` CHAR(64) NULL DEFAULT NULL,
    `delivery_byte_size` BIGINT UNSIGNED NULL DEFAULT NULL,
    `mime_type` VARCHAR(64) NOT NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `added_by` BIGINT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_release_final` (`release_id`, `final_asset_id`),
    UNIQUE KEY `uniq_release_entry_name` (`release_id`, `archive_entry_name`),
    UNIQUE KEY `uniq_release_approved_proof` (`release_id`, `approved_proof_asset_id`),
    KEY `idx_item_release_context` (`project_id`, `proofing_revision`, `approval_id`, `release_id`),
    KEY `idx_item_proof` (`project_id`, `proofing_revision`, `approved_proof_asset_id`),
    KEY `idx_project_final` (`project_id`, `final_asset_id`),
    KEY `idx_release_sort` (`release_id`, `sort_order`, `id`),
    CONSTRAINT `ap_{fk_hash}_ri_rel_ctx`
        FOREIGN KEY (`project_id`, `proofing_revision`, `approval_id`, `release_id`)
        REFERENCES `{prefix}aperture_releases` (`project_id`, `proofing_revision`, `approval_id`, `id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `ap_{fk_hash}_ri_final_asset`
        FOREIGN KEY (`project_id`, `final_asset_id`)
        REFERENCES `{prefix}aperture_assets` (`project_id`, `id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `ap_{fk_hash}_ri_proof_asset`
        FOREIGN KEY (`project_id`, `proofing_revision`, `approved_proof_asset_id`)
        REFERENCES `{prefix}aperture_assets` (`project_id`, `proofing_revision`, `id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB {charset_collate};
```
*(Under InnoDB `UNIQUE` and `MATCH SIMPLE` `FOREIGN KEY` semantics: multiple `complimentary_grant` items in the same release may have `approved_proof_asset_id IS NULL` without colliding on `uniq_release_approved_proof`, whereas any non-null `approved_proof_asset_id` can be claimed at most once per release and MUST exist in `aperture_assets` under the exact `(project_id, proofing_revision)`.)*

---

### 3.3 Schema `1.2.0` (`P2` — 13 Tables: Background Jobs, Chunked Uploads & Download Leases)

#### A. New Table #11: `{prefix}aperture_jobs`

```sql
CREATE TABLE `{prefix}aperture_jobs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `job_type` VARCHAR(64) NOT NULL,                 -- proof_derivative, final_sanitize, release_zip, public_derivative
    `operation_key` VARCHAR(190) NOT NULL,           -- Revision-scoped deterministic key (e.g. "release_zip:rel_42:v1")
    `project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `subject_type` VARCHAR(64) NOT NULL,
    `subject_id` BIGINT UNSIGNED NOT NULL,
    `subject_revision` INT UNSIGNED NOT NULL DEFAULT 1,
    `status` VARCHAR(32) NOT NULL DEFAULT 'pending', -- pending, running, completed, failed, superseded, canceled
    `active_operation_slot` VARCHAR(190) AS (CASE WHEN `status` IN ('pending', 'running') THEN `operation_key` ELSE NULL END) STORED,
    `lease_token` CHAR(36) NULL DEFAULT NULL,
    `lease_expires_at` DATETIME NULL DEFAULT NULL,
    `fencing_epoch` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `attempt_staging_rel_path` VARCHAR(255) NULL DEFAULT NULL, -- Scoped to (job_id, fencing_epoch) so stale workers never collide
    `storage_volume_id` VARCHAR(64) NULL DEFAULT NULL,
    `reserved_storage_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `temp_volume_id` VARCHAR(64) NULL DEFAULT NULL,
    `reserved_temp_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `progress_pct` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `payload_json` LONGTEXT NULL DEFAULT NULL,
    `result_json` LONGTEXT NULL DEFAULT NULL,
    `last_error_code` VARCHAR(64) NULL DEFAULT NULL,
    `last_error_message` TEXT NULL DEFAULT NULL,
    `completed_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_active_operation` (`active_operation_slot`),
    KEY `idx_operation_lookup` (`operation_key`, `status`),
    KEY `idx_claim_queue` (`status`, `lease_expires_at`, `id`),
    KEY `idx_volume_reservations` (`status`, `storage_volume_id`, `temp_volume_id`),
    KEY `idx_subject` (`subject_type`, `subject_id`, `subject_revision`)
) ENGINE=InnoDB {charset_collate};
```

#### B. New Table #12: `{prefix}aperture_chunk_sessions`

```sql
CREATE TABLE `{prefix}aperture_chunk_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_uuid` CHAR(36) NOT NULL,
    `project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `upload_purpose` VARCHAR(32) NOT NULL,           -- project_proof, project_final, public_direct (public_direct forbidden prior to 1.3.0)
    `owner_user_id` BIGINT UNSIGNED NOT NULL,
    `original_filename` VARCHAR(190) NOT NULL,
    `declared_mime_type` VARCHAR(64) NOT NULL,
    `expected_byte_size` BIGINT UNSIGNED NOT NULL,
    `expected_sha256_hex` CHAR(64) NULL DEFAULT NULL,
    `chunk_byte_size` INT UNSIGNED NOT NULL,
    `committed_offset` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `committed_prefix_sha256` CHAR(64) NULL DEFAULT NULL, -- Optional rolling/chunk digest checkpoint for crash reconciliation
    `last_chunk_sha256` CHAR(64) NULL DEFAULT NULL,
    `staging_rel_path` VARCHAR(255) NOT NULL,
    `volume_id` VARCHAR(64) NOT NULL,
    `reserved_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `status` VARCHAR(32) NOT NULL DEFAULT 'open',    -- open, reconciling, finalizing, completed, canceled, expired, failed
    `completed_asset_id` BIGINT UNSIGNED NULL DEFAULT NULL,        -- Used ONLY when upload_purpose IN ('project_proof', 'project_final')
    `completed_public_asset_id` BIGINT UNSIGNED NULL DEFAULT NULL, -- Used ONLY in 1.3.0+ when upload_purpose = 'public_direct'
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_session_uuid` (`session_uuid`),
    KEY `idx_status_expires` (`status`, `expires_at`),
    KEY `idx_volume_active` (`status`, `volume_id`),
    KEY `idx_owner_status` (`owner_user_id`, `status`)
) ENGINE=InnoDB {charset_collate};
```

#### C. New Table #13: `{prefix}aperture_download_leases`

```sql
CREATE TABLE `{prefix}aperture_download_leases` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `lease_hash` CHAR(64) NOT NULL,                  -- SHA-256 of high-entropy bearer lease token
    `issuance_idempotency_key` VARCHAR(128) NOT NULL, -- Scoped to (grant_token_id, client_operation_nonce) for network-retry safety
    `project_id` BIGINT UNSIGNED NOT NULL,
    `release_id` BIGINT UNSIGNED NOT NULL,
    `client_id` BIGINT UNSIGNED NOT NULL,
    `grant_token_id` BIGINT UNSIGNED NOT NULL,
    `session_binding_hash` CHAR(64) NOT NULL,
    `zip_sha256_hex` CHAR(64) NOT NULL,
    `zip_byte_size` BIGINT UNSIGNED NOT NULL,
    `range_requests_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `cumulative_bytes_streamed` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `expires_at` DATETIME NOT NULL,                  -- Default: LEAST(UTC + 24h, release.expires_at, grant_token.expires_at)
    `revoked_at` DATETIME NULL DEFAULT NULL,
    `revoke_reason` VARCHAR(190) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `last_request_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_lease_hash` (`lease_hash`),
    UNIQUE KEY `uniq_grant_idempotency` (`grant_token_id`, `issuance_idempotency_key`),
    KEY `idx_lease_grant` (`project_id`, `release_id`, `grant_token_id`),
    KEY `idx_release_active` (`release_id`, `revoked_at`, `expires_at`),
    CONSTRAINT `ap_{fk_hash}_dl_proj_rel`
        FOREIGN KEY (`project_id`, `release_id`)
        REFERENCES `{prefix}aperture_releases` (`project_id`, `id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `ap_{fk_hash}_dl_proj_rel_tok`
        FOREIGN KEY (`project_id`, `release_id`, `grant_token_id`)
        REFERENCES `{prefix}aperture_tokens` (`project_id`, `release_id`, `id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB {charset_collate};
```

---

### 3.4 Schema `1.3.0` (`P3` — 16 Tables: PHP-Mediated Public Portfolio)

#### A. New Table #14: `{prefix}aperture_public_assets`

On authorized private promotion, require a matching project and asset pair. A direct public upload has neither field. The composite foreign key protects the pair when both values exist. The service rejects half-populated pairs. If the referenced private row is later deleted, both pointers clear together. Purging only the private bytes leaves the row and references intact. Preserve the promotion receipt in the non-public audit history.

```sql
CREATE TABLE `{prefix}aperture_public_assets` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `public_uuid` CHAR(36) NOT NULL,
    `source_type` VARCHAR(32) NOT NULL,              -- direct_upload, promoted_private
    `source_project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `source_asset_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `publication_state` VARCHAR(32) NOT NULL DEFAULT 'staged', -- staged, generating, generation_failed, ready_staged, published, unpublished, purged
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `content_version` INT UNSIGNED NOT NULL DEFAULT 1,
    `staged_master_rel_path` VARCHAR(255) NULL DEFAULT NULL,
    `variants_json` LONGTEXT NULL DEFAULT NULL,
    `mime_type` VARCHAR(64) NULL DEFAULT NULL,
    `width` INT UNSIGNED NULL DEFAULT NULL,
    `height` INT UNSIGNED NULL DEFAULT NULL,
    `byte_size` BIGINT UNSIGNED NULL DEFAULT NULL,
    `sha256_hex` CHAR(64) NULL DEFAULT NULL,
    `metadata_sanitized_at` DATETIME NULL DEFAULT NULL,
    `default_title` VARCHAR(190) NOT NULL DEFAULT '',
    `default_alt_text` VARCHAR(500) NOT NULL DEFAULT '',
    `is_decorative` TINYINT(1) NOT NULL DEFAULT 0,
    `default_caption` TEXT NULL DEFAULT NULL,
    `authorized_by` BIGINT UNSIGNED NOT NULL,
    `consent_reference` VARCHAR(255) NULL DEFAULT NULL,
    `published_at` DATETIME NULL DEFAULT NULL,
    `unpublished_at` DATETIME NULL DEFAULT NULL,
    `purged_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_public_uuid` (`public_uuid`),
    UNIQUE KEY `uniq_source_asset` (`source_asset_id`),
    KEY `idx_private_source` (`source_project_id`, `source_asset_id`),
    KEY `idx_pub_state_enabled` (`publication_state`, `is_enabled`),
    CONSTRAINT `ap_{fk_hash}_pub_provenance`
        FOREIGN KEY (`source_project_id`, `source_asset_id`)
        REFERENCES `{prefix}aperture_assets` (`project_id`, `id`)
        ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB {charset_collate};
```

#### B. New Table #15: `{prefix}aperture_portfolio_collections`

```sql
CREATE TABLE `{prefix}aperture_portfolio_collections` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(190) NOT NULL,
    `title` VARCHAR(190) NOT NULL,
    `description` TEXT NULL DEFAULT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'draft',   -- draft, published, unpublished
    `cover_public_asset_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `layout_mode` VARCHAR(32) NOT NULL DEFAULT 'grid',
    `aspect_ratio` VARCHAR(32) NOT NULL DEFAULT 'original',
    `columns_desktop` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `items_per_page` SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    `enable_lightbox` TINYINT(1) NOT NULL DEFAULT 1,
    `cache_generation` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_by` BIGINT UNSIGNED NOT NULL,
    `published_at` DATETIME NULL DEFAULT NULL,
    `unpublished_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_collection_slug` (`slug`),
    KEY `idx_status` (`status`),
    KEY `idx_cover_asset` (`cover_public_asset_id`),
    CONSTRAINT `ap_{fk_hash}_col_cover_asset`
        FOREIGN KEY (`cover_public_asset_id`)
        REFERENCES `{prefix}aperture_public_assets` (`id`)
        ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB {charset_collate};
```

#### C. New Table #16: `{prefix}aperture_portfolio_collection_items`

```sql
CREATE TABLE `{prefix}aperture_portfolio_collection_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `collection_id` BIGINT UNSIGNED NOT NULL,
    `public_asset_id` BIGINT UNSIGNED NOT NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `is_visible` TINYINT(1) NOT NULL DEFAULT 1,
    `title_override` VARCHAR(190) NULL DEFAULT NULL,
    `alt_text_override` VARCHAR(500) NULL DEFAULT NULL,
    `is_decorative_override` TINYINT(1) NULL DEFAULT NULL,
    `caption_override` TEXT NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_collection_asset` (`collection_id`, `public_asset_id`),
    KEY `idx_collection_render` (`collection_id`, `is_visible`, `sort_order`, `id`),
    KEY `idx_asset_membership` (`public_asset_id`, `is_visible`),
    CONSTRAINT `ap_{fk_hash}_pci_collection`
        FOREIGN KEY (`collection_id`)
        REFERENCES `{prefix}aperture_portfolio_collections` (`id`)
        ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT `ap_{fk_hash}_pci_public_asset`
        FOREIGN KEY (`public_asset_id`)
        REFERENCES `{prefix}aperture_public_assets` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB {charset_collate};
```

---

## 4. Six-Phase `1.0.0` → `1.1.0` Fail-Closed Migration Protocol

### Phase 1: Lock, Legacy Sentinel Check & Runtime Pause
- **Entry Condition:** `aperture_core_schema_version === '1.0.0'` and either no `aperture_core_install_pending` exists or an interrupted `1.0.0 → 1.1.0` Phase 1 marker exists.
- **Actions:**
  1. Acquire site-scoped migration lock (`MIG-09`).
  2. Run **all** PR #16 legacy table and option sentinel checks plus the `1.0.0` deep structural verifier (`MIG-08`) and verify absence of external `ap_{fk_hash}_*` constraint collisions.
  3. Under the Section 2 writer barrier, recheck version and marker ownership. Commit `aperture_core_install_pending` (`operation = 'migrate'`, `from_version = '1.0.0'`, `to_version = '1.1.0'`, `current_phase = 1`, `verified_target = false`). Runtime pause is now active; in-flight mutators cannot commit (`Section 2.2`).
- **Verifiable Completion Condition:** `aperture_core_install_pending.current_phase === 1` persisted and `1.0.0` structural verification clean.

### Phase 2: Transitional Additive DDL
- **Entry condition.** Require a verified Phase 1 checkpoint with the exact baseline. Accept a completed Phase 2 fingerprint only after verifying every transitional column, index and table. Stop on unrecognized partial DDL.
- **Actions:**
  1. Add all Section 3.2 A columns and indexes, including `idx_project_sort`.
  2. Add `uniq_proj_rev_approval` on `aperture_approvals`.
  3. Add `release_id`, `uniq_project_release_token` and `idx_release_purpose` on `aperture_tokens`. Defer its foreign key.
  4. Apply the nullable header changes in Section 3.2 D. Add the ordinary release columns with `status DEFAULT 'migration_pending'` and `release_version DEFAULT 0`, plus `idx_project_status` and `idx_project_predecessor`. Defer the generated slot, all four new unique release keys and foreign keys until Phase 4.
  5. Create `{prefix}aperture_release_items` (without FKs until Phase 4).
  6. Advance `aperture_core_install_pending.current_phase = 2`.
- **Verifiable Completion Condition:** All 10 tables and transitional columns exist in `INFORMATION_SCHEMA`; zero foreign keys or active-slot unique constraints exist yet.

### Phase 3: Idempotent Backfill, ZIP Archive Inspection & Non-Expanding Authorization Reconciliation
- **Entry Condition:** `current_phase` is `2` or `3`. Every per-project transaction below is strictly **idempotent** (`MIG-07`): if re-entered after a crash mid-Phase 3, projects whose releases have already moved out of `migration_pending` (with verified `release_items` and correlated migration audit records) are skipped without duplicating rows or audit events.
- **Per-project processing.** Work in ascending project ID order. Read files outside row locks while runtime writes are paused. Revalidate the inventory, project revision, evidence and lock ownership before publishing each project’s backfill in a short guarded transaction. Preserve `download_count` and `max_downloads` exactly on every release.
  1. **Asset Storage Lifecycle Inspection (`MIG-12`):**
     - Resolve `originals/p{id}` privately for inspection. Require the exact canonical project parent under `proofs/p{id}`, `finals/p{id}` or `archives/p{id}` according to purpose. Reject links, unexpected subdirectories, wrong kinds and non-regular files. Never expose originals through the delivery resolver.
     - Verify original SHA-256 against the uploaded digest when present. Compute the derivative length and SHA-256 from its own bytes. Record conflicts as failed evidence. Do not copy an original digest into a delivery field. Initialize visual ordering deterministically within each project, kind and revision using the existing ID as the tie-breaker.
     - Classify missing bytes as `purged_retention` only with file-specific evidence of completed removal. Expiry alone is insufficient. Record `not_generated` only for a known unbuilt derivative. Otherwise record `missing` and leave unverified measurements null.
     - Set `sanitization_policy = 'legacy_unverified'`. Do not infer color handling or lossless sanitization from existing bytes.
  2. **Chronological Version Numbering:**
     - Order the project's `aperture_releases` rows by `created_at ASC, id ASC` and assign `release_version = 1..N`.
  3. **Verbatim Manifest Preservation & Historical ZIP Verification (`MIG-05`, `MIG-12`):**
     - Copy raw `manifest_json` into `legacy_manifest_json` (`COALESCE(legacy_manifest_json, manifest_json)`) before any normalization; **never** modify or rebuild historical `.zip` files on disk.
     - The 1.0.0 array stores `proof_asset_id`, `final_asset_id`, `derivative_rel_path` and `display_label`. Verify the selected proof, parent, asset kind, revision and project. Match the exact stored key to the final. Reconcile ZIP member names against [the original packaging rules](../../studio/includes/class-media.php), including duplicate-name handling. A display label alone cannot identify a file.
     - Inspect the verified archive path read-only.
       - If the `.zip` file exists: compute `zip_sha256_hex` and `zip_byte_size` (`zip_storage_state = 'present'`), open the archive read-only via `ZipArchive`, enumerate every archive entry, and compute the SHA-256 stream digest of each entry inside the `.zip`.
       - Require a one-to-one mapping with safe names and matching counts, lengths and entry hashes. Compare against available delivery bytes. Missing or conflicting evidence cannot authorize new individual access. Never substitute a newer final. Preserve verifiable archive-only evidence as `legacy_archive_verified`.
       - If the `.zip` file is absent and corroborated by retention purge on an already expired/revoked release: set `zip_storage_state = 'purged_retention'`, preserve manifest item rows from `legacy_manifest_json` with `delivery_sha256_hex = NULL` and `delivery_source_kind = 'legacy_unverified'` (never invent hashes).
       - If the `.zip` file is missing without retention corroboration: set `zip_storage_state = 'missing'` and `archive_evidence_valid = false`.
     - Insert normalized items only during the guarded `migration_pending` backfill. Read back and compare on retry. Keep the preserved payload unchanged. Generate the compatibility projection from verified rows. Never invent proof membership, complimentary authority, paths or hashes to satisfy constraints. If required relationships cannot be represented safely, stop with the marker in place.
  4. **Payment Ledger Arithmetic (`Section 5.1`, `MIG-13`):**
     - Compute `net_paid_cents` from `aperture_payments` by `entry_type`:
       $$\text{net\_paid\_cents} = \sum_{\text{payment}} \text{amount\_cents} - \sum_{\text{refund\_partial}} \text{amount\_cents} - \sum_{\text{refund\_full}} \text{amount\_cents}$$
       verifying all ledger rows match `projects.currency` and `approvals.currency` (any unrecognized `entry_type` or currency mismatch flags `ledger_anomaly = true`).
  5. **Non-Expanding Historical Authorization Classification (`Portal::active_release()` Parity — `MIG-03`, `MIG-04`):**
     - For a project in `released` state, first select the highest release ID for the project and its current proofing revision (`ORDER BY id DESC LIMIT 1`). Include revoked rows in that selection. Only then check revocation, UTC expiry, remaining allowance and matching approval. A failed check ends access. Never fall back to an older row. Chronological version numbering cannot change this decision.
     - For any unrevoked, unexpired release with unresolved archive evidence, record `migration_hold` and the reason. A review cannot restore access to an older release. For the remaining rows, any historical release that is **not** that effective `1.0.0` candidate MUST NOT receive `status = 'ready'`:
       - If `revoked_at IS NOT NULL` → `status = 'revoked'`.
       - Else if `expires_at <= UTC_TIMESTAMP()` → `status = 'expired'`.
       - Else → `status = 'superseded'`. An older release cannot resume when the newest release is revoked, expired, exhausted or invalid.
     - Evaluate the single `1.0.0` candidate release against **all** pre-migration `Portal::active_release()` and integrity predicates:
       1. `projects.status === 'released'`
       2. `release.proofing_revision === projects.proofing_revision`
       3. `release.revoked_at IS NULL`
       4. `release.expires_at > UTC_TIMESTAMP()`
       5. `release.download_count < release.max_downloads` (if `download_count >= max_downloads`, classify as `expired` with `hold_or_revoke_reason = 'download_allowance_exhausted'`, matching `1.0.0` denial)
       6. Linked `approval` exists with `approval.project_id === release.project_id` and `approval.proofing_revision === release.proofing_revision`
       7. `!ledger_anomaly` and (`projects.payment_required == 0` OR `net_paid_cents >= approval.total_price_cents`, **or** `projects.partial_refund_hold == 1` where `1.0.0` explicitly preserved active release access post-partial-refund)
       8. `archive_evidence_valid === true` and `zip_storage_state === 'present'`
     - Outcome for the `1.0.0` candidate with the archive hold rule above taking precedence over allowance exhaustion:
       - If revoked / expired / exhausted → `revoked` or `expired` accordingly.
       - Else if predicates (1)–(8) all hold → `status = 'ready'`.
       - Else (e.g., `archive_evidence_valid === false`, ledger anomaly, approval mismatch, or missing ZIP on an otherwise live release) → `status = 'migration_hold'`, `hold_or_revoke_reason = '<specific_code>'` (access denied pending operator review).
  6. **Idempotent Token Binding & Audit Appending (`MIG-07`, `MIG-13`):**
     - Existing `aperture_audit` rows are **never** mutated or deleted. Any migration-generated audit entry uses a deterministic correlation/idempotency check so Phase 3 re-entry never duplicates audit rows.
     - A stored `token_hash` contains a digest, without a recoverable release ID. Matching project, client and timing are necessary filters. Even together they cannot prove issuance. Preserve the existing digest and require unambiguous evidence of the original binding. Revoke and audit ambiguous grants. If no independent evidence exists, this can require reissuing access through an authorized workflow after migration. Never convert an unbound historical link into a valid grant.
     - Restrict candidates to unconsumed, unrevoked and unexpired `download` grants for the current, unerased client and the same project. Only a `ready` release can receive an active binding. Reject pre-issuance grants. Equal-second creation is possible and does not disambiguate two releases.
     - ADR 0019 verifies `ap_dl_v1` using the presented secret and release ID. Preserve that check alongside the relational binding. Neither the hash format nor release ID can be inferred from a 64-character digest. Keep historical unbound links unusable. Do not populate release IDs on invitation, session or OTP rows. Never persist bearer material or mint a replacement during migration. Recheck the originating grant for sessions. Leave proofing grants and sessions independent.
- **Verifiable Completion Condition:** Zero rows in `aperture_releases` have `status = 'migration_pending'` or `release_version = 0`; `current_phase = 3` persisted.

### Phase 4: Install Integrity Constraints & Final Defaults
- **Entry Condition:** `current_phase === 3` and query confirms at most one `status = 'ready'` release per `project_id` and unique `(project_id, release_version)` pairs.
- **Actions:**
  1. `ALTER TABLE {prefix}aperture_releases` to remove the transitional default on `release_version`, set `status DEFAULT 'draft'`, add `active_project_slot` stored generated column, and add `uniq_single_active_release`, `uniq_project_version`, `uniq_project_id_release`, and `uniq_proj_rev_app_rel`.
  2. If an orphaned approval or project prevents a required constraint, halt with the marker intact and report the affected identifiers for operator recovery. A hold alone cannot make an invalid foreign key valid. Install all prefix-hashed composite foreign keys on `aperture_releases`, `aperture_release_items`, and `aperture_tokens`.
  3. Advance `aperture_core_install_pending.current_phase = 4`.
- **Verifiable Completion Condition:** All `1.1.0` indexes, generated columns, and foreign keys exist in `INFORMATION_SCHEMA`.

### Phase 5: Deep Structural & Data Invariant Verification Checkpoint
- **Entry Condition:** `current_phase` is `4` or `5` (or recovery with `aperture_core_schema_version === '1.1.0'` while `aperture_core_install_pending` remains set).
- **Actions:**
  1. Execute full `1.1.0` `INFORMATION_SCHEMA` deep verifier (Section 7).
  2. Execute relational post-migration invariant checks:
     - Zero releases in `migration_pending`; every migrated release retains non-null `legacy_manifest_json`.
     - Recheck all Phase 3 candidate predicates for each migrated `ready` release, including current approval, payment policy, expiry, allowance and verified ZIP digest. Require at least one valid item, preserved counters and exact correspondence with the pre-upgrade authorization set or a safe subset.
     - Every active download token has a non-null `release_id` pointing to a `ready` release on the same `project_id`.
  3. Persist checkpoint inside `aperture_core_install_pending`: `current_phase = 5`, `phase_checkpoint = 'target_verified'`, `verified_target = true`.

### Phase 6: Version Persistence & Marker Removal (`MIG-06`, `MIG-14`)
- **Entry Condition:** `aperture_core_install_pending.verified_target === true`.
- **Actions:**
  1. Persist `aperture_core_schema_version = '1.1.0'`.
  2. Read back the durable version and verified checkpoint under the same lock, then clear the matching marker. Verify its absence, invalidate caches and release the lock. A failed or uncertain clear requires a fresh state inspection.
- **Crash Recovery Guarantee:** If termination occurs between Step 1 and Step 2, `aperture_core_install_pending` still exists at next boot, keeping runtime paused until recovery re-executes Phase 5 verification and completes Step 2.

---

## 5. `P1` (`1.1.0`) Self-Contained Domain & Transaction Contracts

P1 runs on ten tables. It cannot query or require P2 job, chunk or lease tables. The schema PR must preserve the existing proof-to-delivery workflow with the proposed structures. Visual management follows separately.

### 5.1 Payment Ledger Arithmetic & Partial-Refund Policy
- **Authoritative Balance Formula:** Across `aperture_payments` for `project_id` (requiring every row's `currency === projects.currency`):
  - `entry_type = 'payment'` → `+amount_cents` (must be `> 0`)
  - `entry_type = 'refund_partial'` → `-amount_cents` (stored positive, subtracted)
  - `entry_type = 'refund_full'` → `-amount_cents` (stored positive, subtracted)
  - Apply [the Studio ledger evaluator](../../studio/includes/class-admin.php) in ascending payment ID order. Reject unknown entry types, nonpositive amounts, mismatched approval currency, overflows and refunds exceeding the running balance. Preserve operation replay protection and bind hold clearance to the latest reviewed payment ID.
- **`partial_refund_hold` Policy:**
  - When `projects.partial_refund_hold = 1`, **new** release freezes (`draft → queued`), **new** activations (`prepared → ready`), and release expiration extensions are **blocked**.
  - Preserve existing authorized downloads subject to expiry, allowance, revocation and session checks. A hold also blocks restoration. Full refunds revoke delivery. A project refund hold differs from `releases.status = migration_hold`, which blocks delivery.

### 5.2 Mutual Entitlement Integrity & Freeze (`Draft` → `Queued`)
Use `Security::transaction()` and the Section 2 writer barrier. Lock the project first, then current approval, ledger, relevant assets, draft release and its items. Lock each set in ascending ID order. All ordinary item writes require a locked draft parent. The Phase 3 backfill is the only transitional exception.
1. **Approval Consistency:** `release.approval_id` MUST belong to `(release.project_id, release.proofing_revision)` (enforced both in service logic and by `ap_{fk_hash}_rel_approval`).
2. **Per-item eligibility.** Require the final to belong to the same project and revision, have kind `final` and have a verified, present derivative. Check selection membership and kind in the service even when the foreign keys pass. Reject unsafe, absolute, nested, traversal or case-colliding archive names.
   - If `entitlement_basis === 'approved_purchase'`:
     - `approved_proof_asset_id` MUST NOT be `NULL`, MUST exist in `approval.selected_asset_ids_json`, MUST have `asset.asset_kind = 'proof'`, and the selected `final_asset_id` (`asset.asset_kind = 'final'`) MUST actually match that proof (`final.parent_asset_id === approved_proof_asset_id`).
     - `uniq_release_approved_proof` prevents two finals in one release from claiming the same approved proof.
   - If `entitlement_basis === 'complimentary_grant'`:
     - `approved_proof_asset_id` MUST be `NULL`.
     - `comp_authorized_by` (authorized staff/admin WP user ID), `comp_authorized_at`, and non-empty `comp_reason` MUST be recorded for that exact `final_asset_id`.
     - A paid replacement may cover the same approved proof once. A different complimentary final always needs fresh authorization, even for the same proof. Net-new paid scope requires approved, settled coverage.
3. **Omission & Ledger Check:** Verify all approved proofs are covered (unless `delivery_scope = 'authorized_partial'` with `partial_delivery_reason`), `projects.partial_refund_hold == 0`, and (`projects.payment_required == 0` OR `net_paid_cents >= approval.total_price_cents`).
4. **Snapshot freeze.** Copy the derivative key to `immutable_rel_path`, the uploaded digest to `original_sha256_hex` and the verified derivative digest and length to `delivery_sha256_hex` and `delivery_byte_size`. Record the entitlement totals and actor. Derive `manifest_json` from the frozen items in the service. Commit the queued state and success receipt together. No subsequent ordinary item edits are allowed.

### 5.3 Packaging Interface (`P1` Inline Runner → `P2` Persistent Queue)
- `P1` defines `ArchivePackagingRunnerInterface::dispatch(int $release_id): PackagingResult`.
- In P1, the inline runner stages a unique private `.tmp` file within `archives/p{id}`, outside database locks. Verify member digests and archive identity before promotion. Stop at `prepared`. On rollback remove only this attempt’s verified files. On uncertain commit preserve files unless a fresh, serialized read confirms absence.
- In `1.2.0` (`P2`), `QueuedArchivePackagingRunner` persists a job in `aperture_jobs` under the identical interface without changing `P1` controllers or manifest tables.

### 5.4 Atomic Release Activation (`Prepared` → `Ready`) Across `1.1.0` and `1.2.0`
1. Verify the prepared archive digest outside long-held locks and retain the verified descriptor. Enter `Security::transaction()` under the writer barrier.
2. Lock the project, current approval, ledger, relevant assets, releases, items and tokens in that order. Acquire each row set in ascending ID order.
3. Revalidate the prepared release, intended predecessor, approval and entitlement, absence of revocation and refund hold, and identity of the unchanged archive against the verified digest. Reject stale evidence.
4. **Supersede Preceding Active Release First:**
   - Update any existing `status = 'ready'` release on `project_id` to `status = 'superseded'` (clearing `active_project_slot` to `NULL`).
   - Revoke active download grants in `aperture_tokens` bound to the superseded `release_id`.
   - Call `DownloadRevocationExtensionInterface::onReleaseSuperseded($superseded_release_id)`: a no-op in `1.1.0` (`P1`), and wired in `1.2.0` (`P2`) to revoke `aperture_download_leases`.
5. **Activate Target Release:**
   - Set the target to `ready`, record activation actor, time and expiry, set project status to `released`, issue a release-bound digest and insert the success receipt in the same guarded transaction. Present the one-time link only after confirmed commit. On failure roll back before logging denial. Withhold the URL on uncertain commit and reconcile against durable evidence.

---

## 6. `P2` (`1.2.0`) & `P3` (`1.3.0`) Engineering Refinements

### 6.1 `P2` Background Jobs, Disk Reservations, Chunk Recovery & Leases
1. **Four-Mode Job Identity (`aperture_jobs`):**
   - *Duplicate active prevention:* `UNIQUE (active_operation_slot)` blocks enqueueing a second `pending`/`running` job for the same `operation_key`.
   - *Safe retry of failed jobs:* Retrying a `failed` job transitions or re-enqueues the same `operation_key` while incrementing `attempts` and `fencing_epoch`.
   - *Idempotent completed lookup:* Callers submitting an `operation_key` that already has a `status = 'completed'` row for the current `subject_revision` receive the existing `result_json` without re-running work.
   - *Intentional new processing revision:* Re-uploading/retouching increments `subject_revision`, producing a distinct `operation_key` (and marking any stale queued job for the older revision `superseded`).
   - *Attempt-scoped staging:* Every worker claim writes temporary outputs exclusively to `attempt_staging_rel_path` incorporating `(job_id, fencing_epoch)` (e.g., `staging/job-88-epoch-2.zip.part`), preventing a zombie epoch-1 worker from corrupting epoch-2's file before fencing rejects epoch-1's DB commit (`INV-06`).
2. **Serialized per-volume disk reservations.**
   - Resolve canonical physical device IDs (`stat()['dev']`) for private storage, upload staging, ZIP staging, and `MAGICK_TMPDIR`.
   - Acquire a per-volume database advisory/row lock (`ap_vol_lock_{volume_id}`) before summing active reservations across **both** `aperture_jobs` and `aperture_chunk_sessions` on that `volume_id`.
   - **Shared-Volume Accounting:** When `storage_volume_id === temp_volume_id`, compare `disk_free_space()` against `(active_storage_reservations + active_temp_reservations + requested_storage_bytes + requested_temp_bytes + safety_margin)` atomically before inserting/claiming the reservation and releasing the volume lock.
3. **Crash-Safe Resumable Upload Reconciliation (`aperture_chunk_sessions`):**
   - Enforce purpose/version guards: `completed_public_asset_id` and `upload_purpose = 'public_direct'` are rejected unless `SCHEMA_VERSION >= '1.3.0'`; `completed_asset_id` is permitted only for `project_proof` / `project_final`.
   - Because filesystem `fwrite()` cannot roll back with InnoDB if PHP crashes before `committed_offset` updates: whenever a chunk upload or status resume arrives and `filesize(staging_rel_path) !== committed_offset`:
     - Lock the `aperture_chunk_sessions` row (`FOR UPDATE`).
     - If `filesize > committed_offset`, `ftruncate()` the staged file back to `committed_offset` and verify `committed_prefix_sha256` (if recorded) before accepting the next chunk at `offset === committed_offset`.
     - If the staged length is below the committed offset or the prefix digest fails, mark the session failed. Remove only verified staging files owned by that attempt and require a clean restart.
4. **Idempotent Download Lease Issuance (`aperture_download_leases`):**
   - Client/controller supplies `issuance_idempotency_key` (derived deterministically from the download initiation action / grant request nonce).
   - Lock the release and grant in order and revalidate the session, client, grant, current release and archive binding before looking up or issuing a lease. Then check for an existing non-revoked, unexpired lease matching `(grant_token_id, issuance_idempotency_key)`. If found, return a freshly minted or re-bound lease response referencing that existing reservation **without** incrementing `aperture_releases.download_count` a second time.
   - Reject reuse of an expired or revoked operation key. For a fresh key, verify `release.download_count < release.max_downloads`, increment `download_count` by `1`, and insert the lease with `expires_at = LEAST(UTC_TIMESTAMP() + INTERVAL 24 HOUR, release.expires_at, token.expires_at)`.
   - Allowance exhaustion blocks new leases only. An existing valid lease may finish its reserved download, including Range retries. Verify revocation, expiry, session and archive binding on each request.

### 6.2 `P3` Public Portfolio Service Invariants
1. **Collection Cover Membership:** Setting or retaining `cover_public_asset_id` on `aperture_portfolio_collections` (and rendering it publicly) requires that `cover_public_asset_id` is currently `publication_state = 'published'`, `is_enabled = 1`, and an existing `is_visible = 1` member of that collection in `aperture_portfolio_collection_items`. Unpublishing or hiding a member asset automatically clears or suppresses its cover usage.
2. **Composite Private Provenance:** Enforced at the schema level by `ap_{fk_hash}_pub_provenance` (`FOREIGN KEY (source_project_id, source_asset_id) REFERENCES aperture_assets (project_id, id) ON DELETE SET NULL`) and service check ensuring `source_type = 'promoted_private'` requires both columns non-null at creation while `source_type = 'direct_upload'` requires both `NULL`.
3. **Origin Withdrawal Before `304 Not Modified`:** The PHP image streaming endpoint MUST execute the `INV-08` database authorization query (`public_assets.publication_state = 'published' AND is_enabled = 1` joined to at least one `is_visible = 1` item in a `status = 'published'` collection) **before** inspecting `If-None-Match` / `If-Modified-Since`. Withdrawn assets return `404 Not Found` with cache-busting `Cache-Control: private, no-store` headers even when the client presents a previously valid `ETag`. Published responses emit bounded `Cache-Control` TTLs aligned with `aperture_portfolio_updated` purge hooks.
4. **Comprehensive Alt-Text Gate (`INV-12`):** Define effective accessibility attributes for an item in a collection as:
   - `effective_decorative = COALESCE(item.is_decorative_override, asset.is_decorative)`
   - `effective_alt = TRIM(COALESCE(item.alt_text_override, asset.default_alt_text))`
   Any mutation that causes an asset to become—or remain—effectively visible in a published collection (publishing an asset, publishing a collection, toggling `item.is_visible = 1`, adding an asset to an already-published collection, or editing default/override alt text or decorative flags) MUST assert `effective_decorative == 1 || effective_alt !== ''`.

---



## 7. Deep Schema Verifier Specification

The installer verifies its own matching operation while paused. The normal runtime requires no marker. Include all foreign-key supporting indexes in each target fingerprint, with explicit names and column order in the implementation manifest. Validate the fingerprint on each supported engine. Check existing column definitions against the source manifest before migration.

Executed on fresh install, migration Phase 5, crash-recovery verification, health checks, and runtime drift checks:

1. **Legacy & Operation State:** Confirm **all** PR #16 legacy table and option sentinels are absent, and verify `aperture_core_install_pending` is absent before permitting normal runtime operation (`MIG-14`).
2. **Tables & Engine (`INFORMATION_SCHEMA.TABLES`):** Exact version-specific table set (`9`, `10`, `13`, or `16`), `ENGINE = 'InnoDB'`, and validated `utf8mb4*` `TABLE_COLLATION`.
3. **Columns (`INFORMATION_SCHEMA.COLUMNS`):** Exact `DATA_TYPE`, `COLUMN_TYPE` (length & `unsigned`), `IS_NULLABLE`, `COLUMN_DEFAULT`, and character `COLLATION_NAME`.
4. **Generated Columns (`INFORMATION_SCHEMA.COLUMNS`):** Verify `EXTRA` (`STORED GENERATED`) and canonicalized `GENERATION_EXPRESSION` across MySQL 8.0+ and MariaDB 10.6+.
5. **Indexes (`INFORMATION_SCHEMA.STATISTICS`):** Exact `NON_UNIQUE` flag and `SEQ_IN_INDEX`-ordered column lists for `PRIMARY`, `UNIQUE`, and required secondary indexes.
6. **Foreign Keys (`INFORMATION_SCHEMA.KEY_COLUMN_USAGE` + `REFERENTIAL_CONSTRAINTS`):** Exact `ap_{fk_hash}_*` constraint names, referenced table, `ORDINAL_POSITION` local-to-referenced column mappings, `DELETE_RULE`, and `UPDATE_RULE`.

---

## 8. Mandatory Schema & Migration Acceptance Matrix (`MIG-01` → `MIG-14`)

The proposed CI gate requires all 14 controls on real MySQL 8.0+ and MariaDB 10.6+ instances. Exercise the target version and its supported source versions at each increment. The matrix describes required evidence, not completed runs.

| Test ID | Scenario | Required Passing Evidence (Including Extended Controls) |
| :--- | :--- | :--- |
| `MIG-01` | Fresh installation of each supported schema version | For each increment, install its target on an empty site and verify the complete fingerprint. Repeat activation without changing data. PR 04 tests 1.1.0 and the 1.0.0 upgrade source. |
| `MIG-02` | Populated upgrade | Preserve all nine tables’ existing records, original manifest payloads, historical receipts and both allowance counters. Verify the inline workflow without P2 tables. |
| `MIG-03` | Historical access | Number by creation time and ID. Authorize by newest ID in the current revision only. Test a revoked newest row above an older live row, differing timestamp order, stale revisions, expired and exhausted releases, ambiguous equal-second grants, consumed grants and historical unbound links. No fallback is allowed. |
| `MIG-04` | Expired, revoked, exhausted, underpaid & partial-refund states | Revoked, expired, `download_count >= max_downloads`, and underpaid releases deny access after migration; pre-existing valid releases under `partial_refund_hold = 1` preserve `1.0.0` download continuity while blocking new releases/extensions. |
| `MIG-05` | Historical ZIP contents & original manifest preservation | Verbatim `1.0.0` JSON is preserved in `legacy_manifest_json`; historical `.zip` files remain byte-identical (unmodified mtime/SHA-256) with central-directory entry names and stream digests verified against normalized `aperture_release_items`. |
| `MIG-06` | Fault injection across all phases & post-version boundary | Injected failures after Phases 1–5 **and explicitly between writing `aperture_core_schema_version` and deleting `aperture_core_install_pending`** keep runtime paused until verified recovery completes. |
| `MIG-07` | Interrupted DDL & idempotent backfill re-entry | Re-running recovery after mid-Phase 3 failure does not duplicate `aperture_release_items` rows, token revocations, or migration `aperture_audit` entries; unrecognized corrupt partial DDL refuses automatic speculative repair. |
| `MIG-08` | Unknown schema, downgrade & full PR #16 legacy sentinels | Unknown versions (`9.9.9`), downgrades (`1.1.0` → `1.0.0`), legacy option markers, and all PR #16 legacy tables (`aperture_upload_sessions`, etc.) fail closed with zero destructive writes. |
| `MIG-09` | Concurrent writers | Observe distinct database sessions. A prior writer finishes before marker publication or rolls back. A waiting writer rechecks the marker and cannot commit during migration. Refuse a second migrator and test lock loss and reconnect. |
| `MIG-10` | Relationship enforcement | Exercise database rejection of cross-project final, release, grant and proof references and wrong-revision approval and proof references. Test kind, final revision, selection membership and complimentary authority separately in services. Test public provenance when P3 exists. |
| `MIG-11` | Shared-database multi-prefix isolation | Two WordPress prefixes (e.g., `wp_` producing `ap_ec2dc5ab6b_*` and `wp_stage_` producing its distinct hash) install and migrate in one database with zero FK name collisions. |
| `MIG-12` | Independent original vs. derivative byte retention | Asset with retained `original_rel_path` and purged `derivative_rel_path` records `original_storage_state = 'present'` and `derivative_storage_state = 'purged_retention'` independently without inventing derivative digests; live release missing its `.zip` enters `migration_hold`. |
| `MIG-13` | Ledger arithmetic & immutable historical audit trail | Entry-type payment balance (`payment − refund_partial − refund_full`), approvals, and pre-existing `aperture_audit` rows remain byte-for-byte unchanged while new migration audit events append cleanly once. |
| `MIG-14` | Matching schema version with outstanding marker blocks boot | A database where `aperture_core_schema_version === SCHEMA_VERSION` **and** `aperture_core_install_pending` is still present denies normal runtime initialization until deep structural and data verification passes. |

## Recovery and approval

Run applicable gates against real databases for each schema increment. Record deferred future-table checks separately. P0’s 326 automated checks and local HTTPS walkthrough establish the baseline only. They do not satisfy MIG-01 through MIG-14.

Before migration, verify a restorable snapshot of the database, private media, configuration and matching plugin. After an unrecognized interruption, keep runtime paused. Restore the coordinated snapshot for reversal. Do not lower the version option, remove a marker manually or substitute older PHP files alone.
