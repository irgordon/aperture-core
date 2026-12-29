# ADR 0015 · Private local storage interface and resumable upload protocol

December 28, 2026 · Owner decision for v0.3.0 development · [Roadmap](../product/ROADMAP.md) · [Decision index](../wiki/readme.md#decision-records)

## Decision and scope

Build the upload runtime against assumed limits on disposable sites with non-client files. Defer measurements to the v0.3.0 verification checkpoint. This permits development before the two evidence sets are available. It does not certify a host, approve client use, publish a build or move proof generation and Action Scheduler forward from 0.4.0.

See the [roadmap](../product/ROADMAP.md) for current status.

This supersedes the sequencing restrictions in [ADR 0011](0011-upload-prerequisites.md), [ADR 0014](0014-php-reopen.md) and the [kickoff](0014-kickoff-addendum.md) for this scope. [ADR 0006](0006-private-uploads.md) still governs unless amended below. Assumptions guide implementation. Missing prerequisites at runtime must stop the operation.

## 1. Private local storage

Configure `APERTURE_PRIVATE_ROOT` outside all web mappings, WordPress, content and uploads. Bind owner approval to the canonical root, filesystem identity, site and configuration revision. A disposable `@wordpress/env` fixture may use a separate protected mount outside served trees. Require denied anonymous access even there. Never fall back automatically to a public directory.

Treat directory mode `0750` and file mode `0640` as maximum development permissions. Group read access broadens the owner-only rule in ADR 0006. Allow it only for a dedicated trusted group with no additional readers. Otherwise use `0700` and `0600`. Verify effective permissions, ACLs and ancestors. Enforce [trusted writers and handle identity](0014-php-reopen.md#decision) throughout. No writer may substitute entries mid-operation.

| Provider operation | Required behavior |
| --- | --- |
| Write and commit a stream | Create exclusively under a random server key distinct from the upload reference. Append only verified bytes through the locked, identity-checked handle. Sync and recheck before confirming progress. Seal in place. |
| Open a private read stream | Check authorization, root, containment and identity. Return a bounded stream without exposing a path or URL. |
| Inspect metadata | Return type, size and identity for comparison with the saved object. Refuse links, nonregular files and uncertain identity. |
| Delete | Under the same lock, verify ownership, identity and eligibility. Refuse to remove a committed original through session cleanup. Record confirmed reclamation once. |

Atomic commitment means the image, ready original variant, receipt and session transition become visible in one database transaction. The file stays in place. A rollback cannot undo bytes written to disk. Reconcile uncertain writes against the saved cursor and digests before continuing. Check for an existing commit before cleanup.

## 2. Authenticated REST sessions

Register the [five ADR 0006 routes](0006-private-uploads.md#3-transfer-and-resume) under `aperture-core/v1` on `rest_api_init`. Require a permission callback, authenticated session and REST nonce. Resolve the project, client and current assignment on the server. Require `aperture_manage_projects` and owner or assigned staff access. Bind staff sessions to the exact membership row. Reassignment cannot revive a revoked upload. Only the initiating uploader may append or complete. Preserve the owner's progress and cancellation rights.

- **Start.** Validate the immutable plan and request ID. Under the site writer lock reserve the whole file and one of 2,000 project slots. Count committed, reserved and unreclaimed bytes once. Warn at 80% and refuse projected usage at or above 95%. Check physical space for concurrent work and scratch separately.
- **Transfer.** Accept 1 to 200,000,000 bytes per file and at most 1,000 sequential chunks. Advertise at most 5,000,000 bytes per chunk. Lower this before planning for the proxy, web server, finite PHP `upload_max_filesize` and `post_max_size`, available memory and overhead. Never change an agreed plan silently. Enforce body bounds upstream because [WordPress can buffer a whole request](https://developer.wordpress.org/reference/classes/wp_rest_server/get_raw_data/).
- **Confirm.** Verify length and SHA-256 before appending. Advance the cursor only after durable confirmation. Return saved progress for exact retries. Reject gaps and altered retries. A bad chunk leaves prior progress intact. Only newly confirmed bytes refresh the 24-hour receiving deadline.
- **Status and cancellation.** Status is read-only. Return the confirmed prefix and next index. Restrict the manifest to the uploader. Cancel unfinished transfers idempotently. Use the [approved replay, expiry and error rules](0014-kickoff-addendum.md#owner-approved-protocol-clarifications).

Stream assembly to disk. Treat a 512 MB PHP memory ceiling and 30–60 second request timeouts as planning assumptions. Measure actual peak use and latency. Take the session lock before the short site writer lock, fail busy without consuming an attempt and never hold a transaction during transfer or decode. Recheck authorization, expiry and state before recording progress or committing.

## 3. Integrity and rejection (UP-2)

1. **Seal.** Require every byte confirmed before expiry. Start the fixed 24-hour validation deadline. Return HTTP 202. The upload is still private and pending.
2. **Integrity and headers.** In a separate bounded operation, stream the sealed file, compare every planned SHA-256 digest and total length, and compute the whole-file SHA-256. Require agreement among extension, signature, Fileinfo MIME and bounded header inspection. Allow only `image/jpeg`, `image/png` and `image/tiff`. Use a constrained `pingImage()` or [getimagesize()](https://www.php.net/manual/en/function.getimagesize.php) for metadata. Require positive dimensions and check width against 100,000,000 divided by height before multiplying. Reject malformed, animated, ambiguous or multipage inputs. Never select a first page silently.
3. **Background decode.** This changes the synchronous decode response in ADR 0006. A matching decode request may dispatch work and return 202 while pending. No HTTP handler rasterizes the full image. Repeated dispatch must not duplicate work. A worker locks the session, checks identity, policy and authorization, then persists an attempt before decoding. Retain two starts per step, the prior deadline and crash recovery rules. A status read never starts work. Verify completeness, format and dimensions, then recheck identity and authority before the single commit. Only the committed result returns 200 with the stable public reference. Headers alone never make an original usable.
4. **Reject and reclaim.** Reject deterministic integrity or decode failures. Clean rejected, cancelled and expired files under the same identity safeguards, using the existing daily sweep design for outstanding work. Charge unreclaimed bytes until deletion is confirmed. Preserve evidence of failure without paths or client data.

**Worker assumptions.** Model a 2 vCPU, 4 GB host. At 100 million pixels, 16-bit RGB or RGBA samples alone occupy 600–800 MB before decoder overhead. Trial limits per worker are 256 MB memory, 512 MB memory map, one thread and 1–2 GB private disk cache. These [ImageMagick limits](https://imagemagick.org/script/security-policy.php) do not bound total process memory. Enforce independent time, process and scratch limits. Restrict coders and delegates. Refuse unsafe jobs before decoding. Confirm actual concurrency, disk headroom and effective policy before accepting the profile.

## 4. Resumable uploader (UP-1)

Load only on the project screen. Hash one slice at a time. Persist the site, account, project, request ID, session reference, sizes and ordered hashes in IndexedDB. Exclude photographs, credentials and nonces. On resume, reauthenticate, reselect and compare the entire file including the unsent tail. Query the authorized server manifest and cursor. Send only unconfirmed chunks. Poll pending validation without spending attempts.

## Consequences and verification

**Pros.** Development can exercise recovery and quota enforcement before host selection. In-place assembly avoids a second full copy. Background decoding keeps raster work off the request path.

**Cons.** A worker can stall or exhaust scratch space. Group readability requires an access review. Real exports may be refused. Host findings could require revising the sealed identity fields and another migration.

**Owner decision · December 29, 2026.** Build JPEG upload, resume and validation for disposable development sites, using plain JavaScript without a build step and WP-Cron for validation. Changes within this scope and the existing security boundary need only PR review and CI. This replaces the TypeScript plan for this uploader. A promotes the tested plan and session rules, transfers and seals private bytes. B runs validation later. A sealed transfer grants no access. Action Scheduler stays in 0.4.0.

**Constraints.** Use the five routes above. Creation uses `request_id`, `display_name`, `total_bytes`, `chunk_bytes` and `digests`. Errors expose a fixed code only. Serialize mutations per session without waiting, from the fresh cursor read through recovery, append and database confirmation. Acquire the site writer second and keep it out of byte transfer. Require operator-enforced request and rate bounds. Use the injected approval on disposable sites only. No new dependency, schema, public access or deployment. Plain JavaScript removes a build dependency but requires browser checks. WP-Cron may need an external trigger on quiet sites. Review worker concurrency before B.

Before closing v0.3.0, follow the [reference evidence procedure](0014-reference-evidence-addendum.md). Test as the PHP service account, inventory writers and public aliases, verify private creation, reopen, deletion and direct access denial. Measure body limits, peak memory, duration and scratch use. Compare untouched non-client Lightroom, Photoshop, camera and true multipage TIFF exports with bounded directory and frame results, resource use or documented refusals. Record versions and settings. Review deviations and repeat the applicable UP-1, UP-2 and OP-2 checks. Synthetic CI alone cannot close these gates.

**Rollback.** Disable new sessions and worker dispatch, stop writes, reconcile in-flight work and preserve private bytes, reservations and receipts. This record alone has no runtime effect. For a runtime rollback, return to the matching 0.2.7 schema 2 build and verified backup as a coordinated set. Reconcile later changes before reopening. Never lower the schema version by hand.
