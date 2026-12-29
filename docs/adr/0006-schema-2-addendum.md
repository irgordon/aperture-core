# ADR 0006 addendum · Schema 2 for v0.2.7

**Owner approved December 28, 2026** · [Upload design](0006-private-uploads.md) · [Kickoff](0014-kickoff-addendum.md) · [Four decisions](0013-studio-patch.md)

> The owner authorizes schema 2 tables and the resumable schema 1 to 2 migration defined in ADR 0006, before the host and TIFF gates pass. The decisions on lock waits, routes, pre-migration use and recovery are recorded with this approval. It adds no upload routes, storage access, decoding or uploader interface. Both evidence gates remain UNKNOWN and upload runtime remains BLOCKED.

This exception supersedes the earlier sequencing requirements only for these tables, migration, administrator action and disposable integration checks. No distribution, live migration, storage configuration, scheduled work or 0.3.0 release is approved.

## Decisions and tradeoffs

| Decision | Pros | Cons | Constraints |
| --- | --- | --- | --- |
| Keep the site writer lock nonblocking | Contention returns immediately. | An administrator may have to retry. | Confirm lock ownership on the original connection. Defer upload wait policy to the routes. |
| Create three empty tables without upload routes | Table verification and recovery can be exercised now. | The feature remains unavailable. Host findings may require another migration. | No storage operations, decoder, upload permissions, routes or interface. Membership resolution remains future work. |
| Keep verified schema 1 usable until activation or an explicit administrator POST | Replacing the active plugin does not interrupt work. | Both complete schemas must be supported. | Fresh activation builds schema 1 first. A pending marker pauses studio access. Ordinary page loads never migrate. |
| Resume forward from a matching backup | Existing rows and receipts survive each additive step. | Restoring an older build requires downtime and reconciling later changes. | Back up and rehearse restoration before activation or upgrade. Restore the matching database, plugin, configuration and files together to return to 0.2.6. Never lower a version by hand. |

## Physical definitions

All three tables use the existing site prefix, InnoDB and the resolved site collation. Each starts with an auto-increment unsigned BIGINT primary key named `id`. Other numbers are unsigned BIGINT. All fields are required without defaults unless marked ? (nullable, default NULL). Timestamps are UTC DATETIME. Fixed binary fields store raw bytes. These widths are implementation choices for review.

| Table | Columns after id, in order | Secondary indexes, in key order |
| --- | --- | --- |
| upload_sessions | upload_ref BINARY(16), request_id BINARY(16), project_id, client_id, uploader_id, membership_id?, root_id BINARY(32), storage_key BINARY(32), display_name VARCHAR(191), total_bytes, chunk_bytes, chunk_digests BLOB, next_index, reserved_bytes, state VARCHAR(24), expires_at DATETIME, validation_step VARCHAR(24)?, validation_attempts, sealed_device?, sealed_inode?, sealed_bytes?, sealed_mtime DATETIME?, verified_sha256 BINARY(32)?, failure_code VARCHAR(48)?, cleaned_at DATETIME? | Unique upload_ref, unique storage_key, unique (uploader_id, request_id), (project_id, uploader_id), (state, expires_at) |
| images | project_id, source_session_id, public_ref BINARY(16), display_name VARCHAR(191), sort_order | Unique source_session_id, unique public_ref, (project_id, sort_order, id) |
| variants | image_id, kind VARCHAR(24), version, provider VARCHAR(24), root_id BINARY(32), storage_key BINARY(32), sha256 BINARY(32), byte_count, verified_format VARCHAR(24), width, height, status VARCHAR(24) | Unique (image_id, kind, version), unique (provider, root_id, storage_key) |

The BLOB accommodates 1,000 ordered 32-byte digests without exceeding the in-row size budget. Future admission code must enforce the 32,000-byte bound. Root IDs and keys are opaque. No pathname or host configuration is stored here. Device, inode, size and modification time are provisional. Their presence cannot establish containment or safe file identity. No runtime depends on these choices yet.

## Migration and verification

Use the [ADR 0006 state table](0006-private-uploads.md#migration-and-interrupted-finalization). Read version and marker together. Refuse preexisting additions before marking, verify every existing definition on resume and verify all seven before writing 2. With version 2 and marker present, reverify and clear only that marker. Never create a missing table at version 2. Any conflicting or uncertain state pauses access. The administrator uses the existing capability and nonce protected setup POST to upgrade or resume.

SEC-001, 002, 003, 005, 011, 013 and 020 apply to state validation, administrator authorization, preservation, failure handling and restore. Exercise the existing disposable lab on MySQL and MariaDB with blank collation, populated schema 1, interruption after the version write, failed verification with marker retained, forward retry and matching backup restoration. CI results are separate evidence. UP-1, UP-2 and OP-2 stay open.
