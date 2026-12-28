# ADR 0006 · Private local storage and resumable uploads

**Approved design baseline only · December 27, 2026 · Target 0.3.0 · Schema 2**

**Current development baseline.** See the [owner’s adoption of v0.2.3](0010-baseline-addendum.md) for the source and migration reference. See [ADR 0011](0011-upload-prerequisites.md) for the subsequent start of development. The original design decision follows.

**Starting point at design approval.** [Aperture Core 0.2.1](0007-wordpress-minimum.md) uses [schema 1](0004-schema.md#schema-1). The [roadmap](../product/ROADMAP.md) assigns [UP-1, UP-2 and OP-2](../product/PRD.md) to the upload milestone. All three are open.

**Approval scope.** The owner approved this amended design only. The design was approved against 0.2.1 with schema 1. This decision does not authorize prototypes, implementation, testing, migration, publication or deployment. No upload acceptance results are claimed.

**First work after separate authorization.** Start the [private file opening prototype](#private-file-opening-prototype) alongside the [TIFF comparison](#decoder-and-tiff-compatibility), before creating any schema 2 tables. Record the results and limits of both. If safe file access cannot be demonstrated on the intended host, stop and revisit the storage design. The TIFF preview rule stays provisional until the evidence supports an exception. Before a migration, rerun the [empty-collation activation check](../../tests/Integration/empty-collation.php) on schema 1. Use isolated copies of populated 0.2.1 sites for migration checks.

## The studio workflow

A photographer opens a draft project and selects a 73 MB TIFF. With 5 MB chunks, the server expects 14 full pieces and a final 3 MB piece. The browser closes after the server saves eight. On return, the photographer selects the same file again. Aperture compares its contents with the original selection, asks the server where to continue and sends the remaining seven pieces. If the eighth confirmation was lost, the server still reports 40 MB saved.

Show progress, **Resume**, **Retry** and **Cancel** inside the project. Flag stalled or rejected uploads on Projects for the uploader and owner. Distinguish **Checking image** from **Saved privately**. Only a validated, committed image counts as saved. A helper sees work details for assigned projects only.

## Decision

Use one private directory on the WordPress host. Transfer one file at a time per browser queue, with chunks in order. Append verified chunks to a single private file. Two resumable validation steps precede the single transaction that records the original. The file stays in place. This saves the space of a second full-size copy. The tradeoff is that a single file cannot use parallel transfers.

The owner can use the entire workflow alone. An assigned helper can upload. No client upload, original download, Media Library attachment, proof, thumbnail or public URL is created. Proofs and Action Scheduler are planned for 0.4.0. Invitations, finals, delivery and S3 follow the roadmap. Keep [ADR 0005](0005-source-and-documentation.md#consequences-and-distribution) in force.

**Compatibility.** Require [WordPress 7.2 or newer and PHP 8.3 or newer](../governance/GOVERNANCE.md#supported-environment) on a single site. Keep uploads disabled until the implementation passes the required checks and the owner authorizes use.

## 1. Select a private location

The site administrator provisions a dedicated local directory and specifies its absolute path in the host configuration as `APERTURE_PRIVATE_ROOT`. The owner opens **Health**, checks the location, sets a byte quota and enables it. Require `Access::can_manage_settings()` for changes. Store the approval in `aperture_local_storage`, bound to this site, root identity and host configuration revision. Keep the path out of forms, database records, logs, errors and browser responses.

| Check | Required behavior |
| --- | --- |
| Location | Resolve the root and each existing path component. Allow trusted deployment links up to and including the configured root. Pin a fingerprint of the [canonical directory](https://www.php.net/manual/en/function.realpath.php) and its filesystem identity at approval. Check both the configured and resolved locations against public mappings. Reject traversal, nonlocal wrappers, untrusted writable parents, overlapping public trees and paths under WordPress, content, plugins or uploads. Reject nonregular files and unexpected hard links. Create files exclusively with owner-only permissions. |
| Public access | The trusted host operator must verify the effective web roots, aliases, static mounts and proxy mappings for all serving names. Set `APERTURE_STORAGE_REVISION` in host configuration only after reviewing the mappings. Reject any overlap or missing evidence. A deny rule, a random name or a single HTTP 404 cannot establish privacy. |
| Working space | Require private request buffering and decoder scratch space. Check write, sync, reopen, lock, available space and removal with a harmless generated probe. Verify the root belongs to this site before admitting files. |
| Continued use | Clear cached path results, resolve the configured path again and verify the fingerprint, directory identity and mapping revision before use. Use only that verified canonical target for I/O. Refuse every symlink below the root, including the final entry. A retargeted deployment link, replaced root or uncertain containment suspends reads, writes and cleanup until reapproval. Changing roots with files or sessions present requires a separate verified move. Never redirect an existing key. |

PHP cannot discover every external mapping. A host that cannot supply a trustworthy mapping review is unsupported for local uploads. The operator must remove the revision before changing server mappings and supply a new one after review. Only the trusted service account may change entries below the root. If the adapter cannot exclude a link swap between checking and opening a file, reject the location. An unreported change at the host is a residual exposure risk. For background, see [OWASP file storage guidance](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html#file-storage-location). A controlled alias test is part of OP-2. Never probe arbitrary user-entered URLs or send a real photograph as a test.

Apply the [deployment requirements](../engineering/IMPLEMENTATION.md#1-deployment-and-compatibility) for this workflow, including HTTPS, transactional storage, Fileinfo, bounded Imagick decoding and the required codecs. Report the failed check, corrective action and **Check again** to the owner. If uploads are unavailable, keep safe project administration and diagnostics accessible. Show staff a short availability message. Never fall back to public storage.

### Private file opening prototype

The first storage question is whether the adapter can guarantee that the file it opens is the object it checked. A path component could otherwise change between those operations. Before any table work, evaluate creation and reopening under the intended PHP service account, filesystem and hosting restrictions. Cover both the parent directories and the final entry. Use a disposable private directory with harmless test data.

Document which operating system or storage guarantees prevent a link substitution from redirecting an open, including a writable open. A path check followed by a separate open, a check made only after writing or a run with no observed failure cannot establish that guarantee. Record the supported configurations and the reason for every refusal. Reject a location whenever the guarantee is absent or unknown. Keep safe administration available. Any additional dependency requires its own review.

## 2. Decide who may act

Reuse `Setup::access()` and `Access::can_prepare()`. Resolve the project and current membership on the server. Require a verified owner mapping, the effective `aperture_manage_projects` capability and either ownership or a live assignment. Keep the existing staff role intact. WordPress `upload_files` is neither required nor sufficient.

Bind each session to its initiating WordPress user, project, current client association and, for staff, the exact membership row. A different helper cannot take it over. Removing a helper ends access on the next request. Reassignment creates a new membership and cannot resurrect the old session. A changed client association stops the transfer for owner review. The owner may inspect progress and cancel a stalled staff upload. Only the original authorized uploader may send bytes or finish.

Check each request before revealing progress or opening a file. Recheck schema, user, role, membership, project, limits and session state under the writer lock immediately before recording progress or committing an original. Revocation during a long operation must prevent commitment. Use the same missing-resource response for absent and inaccessible references. Do not disclose another project's existence, filenames, counts or receipts.

## 3. Transfer and resume

Use a small TypeScript uploader only on the relevant project screen. Register the internal REST routes once under `aperture-core/v1` on `rest_api_init`. Every route has a [permission callback](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/). For the signed-in dashboard use [WordPress cookie authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) with `X-WP-Nonce`. Reauthenticate on session expiry. Exclude these responses from shared caches. A reference identifies a session and grants no access.

| Method and route | Contract |
| --- | --- |
| `POST /projects/{project}/uploads` | Require a request ID, display name, integer `total_bytes` from 1 through the effective limit, chunk size and ordered SHA-256 chunk digests. Reject zero bytes with HTTP 400 and `empty_file` before creating a session, reserving bytes or an image slot, or creating a file. Validate the plan, reserve capacity and return the reference, expiry and next index. Identical retries return the same session. Reject changed input under the same request ID. |
| `GET /uploads/{ref}` | Return authorized state, expiry, accepted byte count, next index and the fixed plan. Only the authorized uploader receives the digest list. Include the same `state`, `validation_step`, `validation_attempts` and conditional `public_ref` as completion. Reading status never starts a check or spends an attempt. |
| `PUT /uploads/{ref}/chunks/{index}` | Accept one bounded binary body. Derive offset and expected length from the saved plan. Accept new bytes only at the next index. An exact replay returns current progress without appending. Reject gaps, altered retries and wrong lengths. |
| `POST /uploads/{ref}/complete` | Require JSON fields `expected_step` (`seal`, `integrity` or `decode`) and `expected_attempts` (the saved start count, zero for sealing). Perform at most that one matching operation. Return `state`, `validation_step` and `validation_attempts`. HTTP 202 reports the next validation step. HTTP 200 reports `committed` and the same `public_ref` on every authorized replay. See the [completion contract](#completion-contract). |
| `DELETE /uploads/{ref}` | Cancel an unfinished transfer. Repeat safely. Never remove an original through this route. |

### Completion contract

The uploader sends the step it intends to run and the count it last observed. The server controls the saved count. It compares both fields under the session lock after authorization. `seal` closes a fully received upload. The two stored validation steps are `integrity` and `decode`. Return `validation_step` as null and `validation_attempts` as zero outside validation. Only a committed response includes `public_ref`.

| Request for a fully received file | Response after success | Next action |
| --- | --- | --- |
| `expected_step=seal`, `expected_attempts=0` | 202 · `state=validating`, `validation_step=integrity`, `validation_attempts=0` | Check integrity on a separate request. |
| `expected_step=integrity` with the current count | 202 · `state=validating`, `validation_step=decode`, `validation_attempts=0` | Decode on a separate request. |
| `expected_step=decode` with the current count | 200 · `state=committed`, `validation_step=null`, `validation_attempts=0`, `public_ref` | Keep the original receipt. |

Apply these rules in order for an authorized request.

1. Refuse a missing or malformed field with HTTP 400. Require an integer count from zero through two. Only zero is valid for `seal`. A count of two never authorizes a third start.
2. If the session lock is busy, return HTTP 409 with `busy`. Spend no attempt. After acquiring the lock, recheck access and read the saved state.
3. Return HTTP 200 with the original receipt for a committed upload. Resolve expiry and exhausted starts as described in [validation](#validate-in-bounded-requests). For a cancelled, expired or rejected session return HTTP 409 with the saved state and reason. Never restart a closed session.
4. For an active upload, compare steps before counts. A completed step returns HTTP 202 with the current saved validation state. A future step or an incomplete upload returns HTTP 409 with the reason. Neither case performs work.
5. On the current step, an older count returns HTTP 202 with the saved state. A count ahead of the server returns HTTP 409. Only a match can start work. After a lost response, read status before retrying.

For example, repeating `seal` after its reply was lost reports the pending integrity step without hashing. If the first integrity request was interrupted after its start was recorded, repeating its original count of zero reports the saved count of one. The uploader must request that second start explicitly with a count of one.

### Transfer plan and recovery

**Plan.** Reject an empty selection in the browser. The server independently enforces the positive length on creation, even for an empty digest list. Show the effective chunk ceiling on the project screen before selection. Include a bounded list of the current uploader’s resumable sessions for that project, filtered before pagination. Accept a positive chunk size within the advertised ceiling or refuse the plan. Never silently change a submitted size.

**Progress.** Freeze the size for the session. Number chunks from zero. For an admitted file of size `N` and chunk size `C`, expect exactly `ceil(N / C)` hashes, with at least one chunk. Chunk `i` has length `min(C, N − i × C)`. Return the first unconfirmed index. Every lower index is confirmed. If the server can no longer accept the agreed size, pause and explain the required correction.

**File identity.** Read the file locally in slices. Use [Web Crypto](https://developer.mozilla.org/en-US/docs/Web/API/SubtleCrypto/digest) on one slice at a time. Store the request ID, reference, project, byte counts, size plan and ordered digest list in IndexedDB, scoped to the site and account. Keep photographs, credentials and nonces out of it. Compare the entire selected file against the saved plan on resume, including the unsent tail. A matching name and size alone do not qualify. The server compares actual bytes with its own immutable copy of the plan.

**Recovery.** Persist the request ID and plan locally before the first POST. Retry a lost creation response with the original request ID. After a reload, timeout or lost chunk response, query status before resending. Recover a missing browser record through the signed-in user's active project sessions and a fresh file comparison. Remove local resume data on completion, cancellation, expiry or account change.

**Transfer retry.** Return a stable reason and the next action. For transient failures, use exponential backoff with jitter, respect any server delay and stop after three retries. Offer a manual transfer retry. Validation has its own persisted limit below. Require corrective action for revoked access, changed content, quota exhaustion and unsafe storage.

## 4. Validate before use

The protocol caps each file at **200 MB (200,000,000 bytes)**. The effective maximum is the smallest of that ceiling, any tighter site limit and the measured host limit. No configuration can raise it. Use decimal MB throughout. See the [image and queue limits](../engineering/IMPLEMENTATION.md#4-image-and-queue-limits).

| Limit | Enforcement |
| --- | --- |
| File and request | 200 MB per file and 5 MB per chunk. Lower the chunk ceiling for proxy, web server, PHP and memory limits with room for overhead. Enforce request limits at the host before [WordPress reads the body](https://developer.wordpress.org/reference/classes/wp_rest_server/get_raw_data/). Cap the manifest at 1,000 chunks. |
| Images | At most 100 million pixels and 2,000 images per project, including reserved slots. Reject invalid dimensions and overflow before multiplication. |
| Space | Reserve the full file size and one image slot at creation under the site writer lock. Count all committed files, active reservations and unreclaimed bytes once. Budget scratch and concurrent requests separately against physical free space. Warn at 80%. Refuse a new reservation that would reach 95% of quota. |
| Time | Expire receiving sessions 24 hours after creation or the last newly confirmed chunk, whichever is later. A sealed upload has a separate fixed 24-hour validation deadline. Status reads and duplicate requests do not extend either deadline. Bound requests and retries per account and project. |

### Validate in bounded requests

Accept only JPEG, PNG and TIFF originals. Normalize the display basename, allow `.jpg`, `.jpeg`, `.png`, `.tif` and `.tiff` and generate the storage key independently. Reject RAW, SVG, mismatches and ambiguous input. The browser's MIME type is advisory.

| Durable state | Work in one request | Next result |
| --- | --- | --- |
| `receiving` | Verify each chunk's length and SHA-256 before appending. A bad chunk leaves the cursor unchanged. Completion checks that every byte is confirmed, seals the file and records `validating` with step `integrity`. | Return 202 with the saved step. No hashing pass or decode runs in the sealing request. |
| `validating` · `integrity` | Under the file lock, stream the sealed file once. Compare each slice with its saved digest, verify total length and compute the full SHA-256 in that same pass. Persist the digest and sealed file identity. | Save step `decode` and return 202. A mismatch rejects the file. |
| `validating` · `decode` | Verify the same immutable object, current host policy, resource budget and user access. Decode the permitted still image under limits. Recheck identity and authorization at commitment. | Commit once or reject. Only a committed original is usable. |
| `committed` | Look up the existing receipt after checking access. | Return 200 and the same reference. Never repeat decoding or audit insertion. |

The project screen drives one POST per step and reads status after a lost response. Follow the [completion contract](#completion-contract) for the expected step, start count and replay response. A reload resumes the saved step. Neither the REST status request nor a scheduled cleanup acts as the uploader. An expired, cancelled or rejected transfer cannot resume.

**Interrupted checks.** Serialize all operations on a session using its file lock. A competing request returns busy without spending an attempt. Under the writer lock, persist the step's attempt count **before** starting expensive work. Allow two starts per step, including the first. An unexpected exit releases the file lock but leaves the count. A fresh authorized request may retry that step once. Store `validation_step` and `validation_attempts` on the session, separate from browser retry counters. After two interrupted starts, the next authorized completion request or sweep takes the file lock and records a terminal rejection without running the step again. Reset the count only on successful step advancement. Check host prerequisites before consuming an attempt. A deterministic content failure is terminal immediately. Blocked sessions still expire.

Keep the file lock across a step, never across requests. Make the sealed object read-only to the upload workflow. Check the pinned root, key, file identity, size and modification metadata before and after each step. If identity or integrity is uncertain, block commitment and retain the evidence. Never reopen a sealed file for writes. Derive the allowed file size and decode budget from the host's measured request limits. Lower the ceiling if either step cannot finish safely. The retry limit prevents an endless loop. Images that exceed the host budget must be refused.

### Decoder and TIFF compatibility

The host operator installs and maintains [ImageMagick's security policy](https://imagemagick.org/security-policy/) in `policy.xml`. Require evidence for the effective policy of the same ImageMagick build and service account used by PHP. Deny unneeded coders, indirect reads, network access and external delegates. Bound dimensions, frame count, memory, mapped memory, disk, time and threads. Keep scratch storage private.

Health must check policy identity, codec availability and bounded positive and negative probes on that runtime. Require operator evidence for restrictions PHP cannot inspect. An absent, changed, permissive or unverifiable policy blocks decoding until rechecked. Extension presence or a policy file on disk alone is insufficient. The plugin may tighten limits within its process. It cannot certify or replace host policy.

Require agreement between the extension, signature, Fileinfo and [bounded metadata inspection](https://www.php.net/manual/en/function.getimagesize.php). Pin the reader to the verified JPEG, PNG or TIFF coder for both probing and decoding. Use only the server-generated private path. Reject missing or unsafe dimensions, overflow, excess pixels and resource estimates before full decode. Verify decoded format, dimensions and completeness. Preserve the original bytes privately.

**Provisional TIFF rule.** Support one primary still image. Do not equate a decoder's second reported image with a second photograph. Before approving a preview exception, compare sanitized, non-client Lightroom, Photoshop and camera TIFF exports with a genuine multipage document. Record exporter version, settings, directory structure, reported frames, selected primary and resource cost. Use a strict bounded inspection limit and count all inspected content against the budget. Until the distinction is demonstrated, accept only unambiguous single-image TIFFs. Reject ambiguous or true multipage files with guidance to export a flattened single-image TIFF. Do not silently discard pages or pick the first frame. Animated inputs remain unsupported. No real-export results are claimed.

## 5. Persist the minimum records

Extend [schema 1](0004-schema.md#schema-1) with three InnoDB tables under the existing site prefix. Retain unsigned bigint keys, UTC timestamps, prepared queries and application-level relationship checks. These are design requirements for the future migration. Schema 1 remains active.

| Record | Minimum stored facts | Constraints |
| --- | --- | --- |
| `upload_sessions` | Reference, start request ID, project, client association, uploader, optional membership ID, root ID, generated key, display name, total and chunk bytes, ordered digest list, next index, reserved bytes, state, expiry, validation step, attempt count for the current step, sealed file identity, verified checksum, failure code and cleanup time | Unique reference, unique key and unique (uploader, request ID). Index (project, uploader) and (state, expiry). |
| `images` | Project ID, source session ID, opaque `public_ref BINARY(16)`, display filename and sort order | Unique source session and unique public reference. Index project, sort order and ID. |
| `variants` | Image ID, kind `original`, version 1, provider `local`, root ID, private key, SHA-256, byte count, verified format, dimensions and status `ready` | Unique image plus kind plus version. Unique provider plus root plus key. |

Generate `public_ref` from 16 random bytes on first commit, independent of the private key and the upload reference. Encode it as 32 hexadecimal characters for an authorized receipt. Enforce uniqueness in the database and retry a collision with a fresh value. Keep numeric IDs for internal relationships. This avoids a later backfill without introducing client routes. Knowledge of the reference never grants access.

Reserve the session row and capacity in one transaction before creating any file. Allocate distinct random values for the reference and storage key. Store the ordered chunk digests as a bounded binary list. A 1,000-entry list of binary SHA-256 values needs 32,000 bytes. No per-chunk table or acknowledgments in WordPress options. Keep the approved root identity, configuration revision, quota and tighter site limits in one non-autoloaded setting. The directory itself stays in host configuration.

### Migration and interrupted finalization

Run the existing schema 1 setup first on a fresh site. For the next migration take the existing site writer lock, confirm ownership of the lock and read the saved schema version and `aperture_schema_upgrade` together from the database. An absent marker means the option does not exist.

| Saved version | Upgrade marker | Required action |
| --- | --- | --- |
| 1 | Absent | Verify the four schema 1 tables and ensure all three new table names are unused. Write the non-autoloaded marker `1-to-2` and verify it before the first addition. |
| 1 | `1-to-2` | Resume. Verify the four existing tables and every new table already present. Create only missing additions. Verify all seven definitions before advancing the saved version to 2. Read back the version and marker under the lock. |
| 2 | `1-to-2` | **Known, resumable finalization.** A crash may have occurred after the version write. Reverify all seven tables under the lock. If the version and marker still match, clear only this marker and confirm version 2 with no marker. Never recreate a table or repeat the version write. |
| 2 | Absent | Verify all seven definitions before normal use. No migration work remains. |

The ordinary upgrade follows the same finalization path as recovery. An unexpected marker, unsupported combination, table collision, conflicting definition or missing table at version 2 stops access for repair. Preserve the marker and data on verification failure. If a write is uncertain, the lock is lost or marker removal cannot be confirmed, keep access paused. Reacquire the lock and read both values again on the next authorized setup attempt. Preserve owner, grants, rows and audit history. Never lower the version to force a retry.

### File and database recovery

A database rollback cannot undo a file write. Use the same [exclusive local lock](https://www.php.net/manual/en/function.flock.php) for writing, validating, cancelling and cleaning a session. Fail closed if locking is unavailable. Take it before the short database writer lock. Check the live session again after waiting. Allow writes only in the unexpired `receiving` state. Never hold a database transaction open during transfer or decode.

1. **Receive.** Write only at the confirmed boundary. Flush and [sync](https://www.php.net/manual/en/function.fsync.php) the file before advancing the database cursor. Acknowledge the chunk only after that update commits.
2. **Recover.** After a crash or uncertain commit, reread the durable cursor and state. For a receiving session, the confirmed length is the smaller of total bytes and next index times chunk size. Under the lock, verify the confirmed prefix against its digests. Discard only the provably uncommitted tail and request that chunk again. If confirmed bytes are missing or altered, stop, flag damage and preserve the file for review. Never reset progress silently.
3. **Commit.** Keep the file locked through the decode step and final authorization check. Insert the image, original variant and one `image.committed` audit event, convert reserved space to used space and mark the session `committed` in one transaction. Link the event to the image and project. Keep names, keys, file contents and paths out of audit details. A retry looks up the receipt by source session before doing work. Return it only after fresh authorization.
4. **Reclaim.** Mark unfinished sessions `cancelled`, `expired` or `rejected` before deleting anything. Only these three terminal states qualify for cleanup. Recheck the exact root, key, eligible terminal state and absence of any variant reference while locked. Release space only after confirmed removal or verified absence. Retry cleanup failures. Leave unexplained files untouched and flag them on Health. Never remove committed originals.

If commitment fails, retain the private bytes and reservation for reconciliation within the attempt and expiry limits. On an uncertain outcome, resolve database state and check for a committed receipt before attempting work or marking a failure. An image is usable only when its ready variant resolves to the expected intact object.

### Daily cleanup

Register the `aperture_cleanup_uploads` handler on normal plugin load. After activation or a successful in-place upgrade, check [wp_next_scheduled()](https://developer.wordpress.org/reference/functions/wp_next_scheduled/) and [schedule one daily event](https://developer.wordpress.org/reference/functions/wp_schedule_event/) under the site lock. Repair a missing schedule on an authorized Health check. [Clear the hook](https://developer.wordpress.org/reference/functions/wp_clear_scheduled_hook/) on deactivation without touching files. Recreate it once on reactivation. No Action Scheduler dependency in this release.

Drive WP-Cron with the [host scheduler](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/) even on days with no visits. Expiry denies access immediately, independently of file removal. Scan a bounded, indexed batch of expired transfers, exhausted validation attempts or pending removals in expiry and ID order. Skip locked work and advance past failures to avoid starving other rows. Schedule at most one follow-up if a backlog remains. Use the same guarded cleanup during Health checks and new admissions. For an exhausted validation step, take the session lock, recheck the saved state and both interrupted starts, and record terminal rejection if still eligible. This is a status change only. The sweep never runs integrity checks or decoding, spends an attempt or commits an image.

Report the last successful run, pending count and failures on Health. Warn if a daily run is overdue or no reliable trigger exists. The owner can rerun cleanup from Health without starting another upload. Cleanup cannot delete a ready variant, an active validation or a file whose identity is uncertain.

## 6. Implementation boundaries and rollback

- **WordPress** owns Health, the upload panel, REST registration, request parsing and permission callbacks. Register routes outside the existing admin-only startup path. Check schema readiness on REST requests. Leave migration to the authorized setup path.
- **Media** owns transfer rules, validation and a private storage interface limited to creating a key, opening a bounded stream, checking file identity and removing verified temporary data. Implement only local storage. Use WordPress filesystem services where supported. Confine any direct stream, lock and sync operations to this adapter and review them against the [coding rules](../engineering/CODING_STYLE.md) before implementation.
- **Projects** supplies authorization, assignments and audit receipts. Reuse the site database connection and existing locking and version checks. Do not route binary bodies through the text form parser. The [wiki](../wiki/UPLOADS.md) distinguishes design names from implemented symbols.
- **Build** requires a reviewed uploader build plan and locked development dependencies before adding TypeScript tooling. Update the package allowlist and clean-build verification alongside the first asset. No new library, toolchain, minimum runtime or public extension API is approved here.

Before upgrading, back up the matching database, configuration, plugin and private directory. Test the restore on an isolated copy. On failure, stop writes and preserve the failed state. Prefer a verified forward retry. Otherwise restore the matching set together, reconcile newer changes and verify identities, records, paths and checksums before reopening. Never lower the schema marker by hand. Deactivation and ordinary uninstall preserve the database and private files. On reactivation check integrity, authority and expiry before resuming.

## 7. Acceptance plan

Use synthetic fixtures on isolated sites. Reuse the existing browser walkthrough, WordPress users, database checks and [quality commands](../wiki/readme.md#check-the-build). Run WordPress 7.2 with the minimum and maintained PHP versions on real MySQL and MariaDB. Use older WordPress only to check refusal of unsupported installations. Add unit cases only for new deterministic decisions such as chunk boundaries, replay conflicts and quota arithmetic. Test permissions, filesystem behavior, decoders and failures on the actual stack.

| Open criterion | Minimum evidence for closure |
| --- | --- |
| **UP-1** | Interrupt a real upload after a confirmed chunk and after a committed chunk whose response was lost. Reload, reselect the same file and capture the requested indices. Confirm no acknowledged chunk is resent. Reject a different file with the same name and size. Interrupt a file write and each validation step. Verify durable retry limits after a process exit, then lose a successful final response. Verify one intact original, one image, one variant and one completion event. |
| **UP-2** | Accept a valid still JPEG, PNG and unambiguous TIFF. Record the TIFF export comparison separately before allowing embedded previews. Reject a bad chunk, damaged assembled bytes, misleading extension, disallowed type, invalid image and byte, pixel or decode-budget excess. Verify no rejected input is usable and unsafe dimensions stop before full decode. |
| **OP-2** | Test a supported private root, a public directory, a trusted link to a pinned root, a link below it, a retargeted root, a real web-server alias and an unverified mapping. Check missing or permissive decoder policy, unavailable codecs and insufficient space. Verify corrective notices, blocked writes and no public fallback. Verify that a synthetic private object cannot be fetched anonymously. |

Include these checks in the existing scenarios once testing is authorized.

- **UP-1** · Repeat each completion request after a lost reply. Confirm the returned step, count and receipt. Repeat a request after an interrupted start and verify that a stale count consumes no retry. After two interrupted starts, confirm the sweep records rejection without running either step.
- **UP-2** · Reject a zero-byte creation before any storage or reservation. Check the fixed upper boundary and a lower host limit. A valid size still requires full format and resource checks.
- **OP-2** · Retain the [file opening evidence](#private-file-opening-prototype) alongside the [TIFF comparison](#decoder-and-tiff-compatibility). An inconclusive storage result leaves the location disabled.
- **Migration** · Interrupt between the version write and marker removal. Verify that a complete schema finalizes on retry without repeating table changes. A missing or conflicting table must leave the marker intact and access paused.

Across those journeys verify owner-only setup, assigned helper access, cross-user denials, removal during validation, safe cancellation and expiry. Trigger the daily sweep without a page visit. Check duplicate scheduling, locked work and retained originals through deactivation and reactivation. Repeat the relevant upgrade, interrupted migration, preservation and restore checks for schema 2. Preserve the [historical OP-1 decision](0004-schema.md#historical-op-1-closure). AC-1, AC-2, PR-1, PR-2 and OP-4 remain assigned to later milestones.

Record exact environments, asset and dependency checks, failures and remaining limits here and in the [unit test summary](../wiki/UNIT-TESTS.md) as applicable. Closure requires observed results and [owner review](../governance/GOVERNANCE.md#review-before-release). Upload acceptance tests have not run.

## Owner decision

On December 27, 2026 the owner approved the amended 0.3.0 design baseline only. The decision covers the completion contract, empty-file refusal, interrupted migration finalization, the private file opening prototype as an initial prerequisite alongside TIFF evaluation, and cleanup of exhausted sessions without running validation. The 200 MB ceiling is fixed. Sequential uploads, backup and restore requirements, and the provisional TIFF rule remain in force.

UP-1, UP-2 and OP-2 remain open. All work beyond this design requires separate authorization.
