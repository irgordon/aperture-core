# ADR 0021 · Workstation preparation and shared-host fulfillment

**Status** — Implemented in the Increment 7 candidate. Production host acceptance is pending. The development baseline was `main` at `ac5cac4` (PR #23). This record amends the v1.0.0 delivery direction in [ADR 0017](0017-studio-delivery-governance.md) and the archive sizing guidance in the [private delivery addendum](0019-private-delivery-addendum.md). It retains [ADR 0019](0019-studio-authorization.md) authorization and [ADR 0020](0020-studio-transactions.md) transaction rules.

## Context and AD-01 evidence

The photographer already prepares exports in Lightroom or Photoshop. Uploading 240 MiB of edited finals to discover that a job needs local packaging wastes time and shared-host resources. A client approval already identifies the photographs to export.

The owner's WordPress Site Health report dated 2026-12-30 supplements the [earlier host assessment](0020-studio-transactions.md). It describes the WordPress installation under `/wp/` on x10premium.

| Observed | Consequence for v1.0.0 |
| --- | --- |
| WordPress 7.2 single site, HTTPS detected, PHP 8.4.29 through LiteSpeed, MariaDB 10.6.20 | Runtime versions meet the baseline. Database capabilities require separate verification. |
| GD 2.3.3 with JPEG and PNG, Imagick unavailable | Prepare oriented, web-ready sRGB JPEGs at the workstation. Keep the existing GD workflow available. |
| PHP memory 128 MiB, reported admin limit 256 MiB, 30-second execution limit | Budget against actual request memory. A 24 MP full-resolution GD final alone needs about 275 MiB under Studio's estimate. |
| 2 MiB effective per file, 8 MiB POST, 20 files per request | Continue sequential uploads, one photo per request. A single oversized final can justify manual fulfillment even for a small job. |

The design assumes the current hosting plan. Retain schema 1.0.0, nine tables, eleven runtime files and existing dependencies. [ADR 0018](ADR-0018.md) stays deferred. Larger capacity, workers and color conversion belong to later roadmap work.

## Decision

### Prepare photographs once

Offer an explicit **Workstation-prepared JPEG** choice per upload batch, including the HTML fallback. Default to today's processing. Explain that prepared proofs must already carry the desired watermark and that finished JPEGs must be exported separately. Carry the choice through sequential upload and retries. A retry must reconcile its original asset even if the UI setting later changes.

For prepared JPEGs, preserve the compressed image data and intended sRGB ICC profile. Skip GD rasterization, resampling, watermarking and re-encoding. Keep the uploaded source private and create a distinct client-safe derivative in the correct project and category. Keep MIME and image-header checks, file and pixel ceilings, project and revision authorization, staged writes, atomic persistence and compensation. Continue applying the actual host upload ceiling.

Header checks alone cannot establish metadata safety. Before exposing prepared bytes, validate JPEG structure and strip or reject private metadata including EXIF/GPS, IPTC, XMP, comments, embedded thumbnails and trailing payloads. Require orientation baked into the pixels. Reject malformed or unsupported inputs with an actionable export message. Preserve only validated image data and permitted color information. Verify the result with real export fixtures. ICC checks cover RGB profile structure and bounds. The photographer selects sRGB during export. If this cannot be done safely within the host budget, retain the current sanitized path and use manual fulfillment. Keep privacy disclosures accurate for both watermark modes.

### Choose fulfillment on Release & Delivery

Show two explicit actions after current-round approval and financial clearance. Recheck the current approval, settled balance or payment exemption, and zero partial-refund hold under the project lock. A missing payment, stale approval, reopened round or hold blocks either action. Never trigger a handoff or email just by viewing a page.

| Action | Eligibility | Result |
| --- | --- | --- |
| **Create Private ZIP Release** | Every approved proof has a matching final and both input and completed archive fall below the ceiling | Existing authorized release, private archive, bounded grant and download accounting |
| **Fulfill Manually** | Owner chooses local packaging at any size, including zero or partial final uploads | Approved proof list, authenticated project summary and owner notification |

Offer manual fulfillment when the automatic path is unavailable. Preserve the existing delivery-grant rules for automatic ZIP creation and owner-only restoration. Keep payment and hold details restricted to authorized users.

### Enforce one exclusive ZIP ceiling

Use one constant in Media, `12 * 1024 * 1024` (12,582,912 bytes). Label the limit **Under 12 MiB**. Retire the editable 1–512 MiB budget control (128 MiB default) and ignore legacy `max_zip_mb` values for new builds. The setting cannot raise the ceiling. Preserve existing archives, grants, expiries and counters. Apply the new rule to restoration whenever it builds a new archive.

1. Use the reviewed, nonce-bound plan in approval order. Resolve only same-project, same-round matched final derivatives under `finals/p{id}`. Never substitute proofs or originals.
2. Sum actual file sizes. At or above 12,582,912 bytes, refuse staging and offer manual fulfillment. Keep the file-backed builder, JPEG `CM_STORE`, containment checks and free-space reserve.
3. After ZIP close, check the actual staged file size before acquiring project locks. Headers and the central directory consume bytes too. If the archive reaches the ceiling, discard the attempt and return to manual selection without issuing a grant.
4. Revalidate the plan and financial state under lock before promotion and commit. Preserve existing rollback and uncertain-commit reconciliation.

### Record manual work once

Use a dedicated owner-only POST with HTTPS, origin, projects and delivery capabilities, project access and an approval-bound nonce. Use the existing transaction runner. Lock the project first, revalidate the current approval and ledger, then check delivery rows in ADR 0020 order. Limit the initial manual path to an approved round with no existing release for that round. Preserve existing release management for previously issued packages.

Resolve the frozen approved proof IDs in snapshot order against this project and revision. Reject missing, duplicate or foreign IDs. Use proof labels and current comments for the work list. Transition `approved` to `released` and insert one redacted `release.manual_fulfillment` commit receipt tied to the project and approval in the same transaction. Repeated or concurrent submissions must produce one transition and one notification attempt. Roll back before recording a denial. Reconcile uncertain commits before any retry.

Here `released` records the owner's choice of fulfillment. Display **Manual fulfillment requested** on the project using the matching receipt for this approval. Keep the portal free of download promises and controls for manual jobs. Client download authority still requires a real eligible release and its matching grant. Create no release row, ZIP, token or allowance for a manual job. Reopening starts a distinct round. Refunds and erasure preserve redacted history. An external transfer already made by the photographer cannot be recalled by Studio.

### Keep the work list available

Render a durable owner view from the approval and retained proof records. Show the project and client reference, round, proof IDs, approved filenames, count, current comments, payment state and a copyable comma-separated Lightroom search list. Preserve the approval order and offer ordinary text selection as a fallback. Studio sanitizes labels and truncates them at 180 bytes. Recommend matching unique export stems to source filenames. Flag collisions and retain the ID list for manual reconciliation. The Lightroom string is a search aid.

Only after confirmed commit, send the summary once via `wp_mail()` to the designated owner with an authenticated project link. Include no bearer URLs, file paths or attachments. If sending returns false, show a warning and keep the summary available. Mail acceptance cannot prove delivery. A refresh must never resend. Respect erasure when redisplaying comments and client data. Keep personal data out of audit receipts.

## Acceptance and reversal

- Test zero-final and partial-final manual jobs, owner versus staff, cross-project and stale nonces, paid and payment-exempt jobs, unpaid balances, holds, reopening, duplicate requests, failed receipts and failed mail. Verify exactly one committed manual receipt, no archive or download authority and a recoverable work list.
- Replace the large-archive success fixture with a real downloadable ZIP below the limit, input at exactly 12,582,912 bytes, input above it and a smaller input pushed over by ZIP overhead. Check cleanup, legacy settings and restoration.
- Compare prepared JPEG compressed image data and permitted ICC bytes before and after processing. Exercise sensitive metadata, orientation, malformed files, ordinary GD watermarking, wrong-category paths and upload retry recovery.
- Run MariaDB, MySQL, multi-worker PHP-FPM, Edge desktop and mobile, WPCS, maximum PHPStan and reproducible packaging. Keep the existing static baseline or improve it with zero added diagnostics.
- Before tagging, verify Fileinfo, ZipArchive, GD functions, InnoDB and transactional WordPress tables, advisory locks, private storage outside **all** web roots, real TLS and cache isolation, invitation/OTP and owner mail, and a private 30–50-photo shoot. The suggested sibling of the site's `/wp/` directory is inside the public hosting tree. Verify a writable directory outside that tree.
- To reverse, stop new manual requests, reconcile open jobs from approval receipts and preserve database and storage snapshots together. Older code interprets `released` as online delivery. Review manual jobs before reverting the plugin. Never fabricate releases or reset download allowances.
