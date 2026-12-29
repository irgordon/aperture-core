# ADR 0015 addendum · Increment 1, private local storage

December 28, 2026 · [Storage decision](0015-storage-upload-protocol.md) · [Handle rules](0014-php-reopen.md) · [Recovery](0006-private-uploads.md) · [Index](../wiki/readme.md#decision-records)

## Owner authorization

The owner approved the private local provider, immutable file identity, redacted errors, scoped native PHP operations, creation-time identity and disposable integration coverage. This is the first provider increment for the 0.3.0 development build. It adds no REST handlers, queue, decoder, persistent option, Health UI, database migration or public file access. No release or live client use. Host and TIFF evidence remain deferred. UP-1, UP-2 and OP-2 stay open.

## Contract

Use ApertureCore\Storage. The [coding guide](../engineering/CODING_STYLE.md) requires capitalized words separated by underscores. The [PHPCS filename exceptions](../engineering/phpcs.xml) allow PSR-4 paths. Use File_Identity and Storage_Error with matching filenames. Preserve the existing Projects\FieldError spelling.

Bind Local to injected, trusted host context and a separate validated owner approval. Revalidate on each operation. Require the site, configuration revision, canonical root fingerprint, device and inode to match. Verify the service identity, trusted ancestors, effective permissions and exclusion from WordPress and all served mappings. Require current operator evidence for ACLs, aliases and writers PHP cannot enumerate. No fallback path. Use 0700/0600 by default. The dedicated trusted group requires explicit approval for 0750/0640. Keep read and write handles private. Keys are server-generated 32-byte random values represented as 64 lowercase hex characters at the adapter boundary.

| Provider operation | Result and required behavior |
| --- | --- |
| verify_root(approval) | Validate the binding and environment or refuse. |
| create(key) | Create exclusively, set and check permissions before content, return identity. Never replace an existing entry. |
| append(key, identity, offset, stream, length) | Consume exactly the declared verified chunk from a caller-owned stream at the confirmed offset. Return updated identity only after flush, sync and recheck. |
| inspect(key) | Return metadata for a locked, regular, single-link file. No separate exists check. |
| read_stream(key, identity, offset, length, consumer) | Pass bounded byte strings only. Never pass a native resource, path or URL to the consumer. |
| reconcile(key, identity, confirmed_bytes, digests) | Verify the entire confirmed prefix using the immutable chunk plan before truncating only an unconfirmed tail. Return synchronized identity. Preserve short or altered confirmed data. |
| delete_uncommitted(key, identity, eligibility_check) | Return true only for a verified unlink in this call. Return false only for verified prior absence. Refusal raises delete_blocked. Uncertain absence or failed removal is an error. |

**Identity.** Structural fields are device, inode, uid, gid, regular type, permissions and exactly one link. Bind identity to the approved root and key. Size and mtime describe progress. Append requires the exact saved boundary. Reconciliation and deletion tolerate a changed mtime and extra unconfirmed bytes while enforcing all structural checks. Never accept a short or damaged confirmed prefix for recovery. At session integration persist device and inode in schema 2 sealed_device and sealed_inode immediately on creation, before accepting bytes. Reverify them when sealing. This clarifies field timing without changing the schema. Never adopt an unexplained file after a crash.

**Locks and accounting.** Reopen without creation or truncation, acquire the nonblocking exclusive file lock, compare path and handle identity and use the same handle through sync and verification. Keep the file in place. Database commitment belongs to the session service. Under the file lock, the eligibility callback must recheck the exact root and key, terminal cancelled, expired or rejected state, and absence of a committed receipt or any variant reference under the site writer lock. Only controlled cleanup can unlink. For a missing object no file lock exists. The caller must still verify eligibility and serialize accounting. After confirmed removal or verified absence, conditionally mark cleaned_at and release the reservation once in one transaction. A retry after an interrupted accounting write must not double credit or leak space. Never infer reclamation from a boolean alone.

## Errors and scoped exception

Storage_Error extends RuntimeException and carries only a fixed reason. Use root_missing, root_unapproved, root_changed, root_unsafe, root_unwritable, invalid_key, not_found, already_exists, busy, identity_mismatch, offset_mismatch, io_failure, write_uncertain or delete_blocked. Never expose native warnings, keys, paths or raw exceptions. Trap filesystem warnings locally and restore the prior handler even on failure. Do not suppress application callback diagnostics. A possible partial write requires reconciliation before retry.

WP_Filesystem cannot hold the same checked handle through exclusive creation, locking, seek, read, write, flush, sync and truncation. Permit native primitives in Local.php for these guarantees and controlled deletion only. Each necessary PHPCS exception must identify its specific sniff and ADR 0014 rationale on the affected line. No global rule changes.

## Tradeoffs, checks and reversal

In-place storage avoids a second full copy. Advisory locks still require trusted writers. A host with uncertain containment is unavailable. Use disposable files under an unprivileged account for round trips, interruptions, mode checks, link and traversal refusals, root failures and guarded deletion. Reuse the existing reopen evidence. These tests cannot establish live containment or database crash recovery. Revert the provider, loader, package entries and tests together to withdraw this increment. Preserve any existing private data and schema 2.
