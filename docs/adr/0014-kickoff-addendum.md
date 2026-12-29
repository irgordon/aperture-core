# ADR 0014 addendum · v0.3.0 kickoff

December 28, 2026 · [Storage experiment](0014-php-reopen.md) · [Upload design](0006-private-uploads.md) · [Roadmap](../product/ROADMAP.md)

## Baseline and scope

The owner directed work on v0.3.0 and a simple version history from v0.0.0 through v0.2.4. Start from v0.2.4, schema 1, commit [7537447](https://github.com/irgordon/aperture-core/commit/75374470e6398a14fdb8363c600bb0252884d55e). The baseline [development workflow](https://github.com/irgordon/aperture-core/actions/runs/52235105971) completed successfully. See [ADR 0013](0013-studio-patch.md) and its [evidence ledger](evidence/v0.2.4.json) for the runtime and its limitations. Historical evidence is not renewed by this documentation change.

This checkpoint organizes the next engineering work; it grants no new implementation, migration, distribution or production authority. WordPress 7.2+, PHP 8.3+, single site and BSD 3-Clause remain unchanged. ADR 0007 supersedes the original WordPress 6.5 minimum.

## Entry gates

**Current status.** [ADR 0015](0015-storage-upload-protocol.md) supersedes the implementation blocks below. Schema 2 merged in 0.2.7. Host and TIFF evidence are deferred under explicit assumptions. Upload development is unblocked. The table and prototype notes below preserve the earlier decisions.

### Historical gates

| Work | Status | Evidence needed |
| --- | --- | --- |
| Reference host containment | UNKNOWN — blocked | Actual PHP service identity, filesystem, trusted writers, public mappings, private root and scratch, effective codec policy, limits and negative probes. Demonstrate exclusive creation, identity-checked reopen, safe deletion and denied anonymous access. |
| Representative TIFF exports | UNKNOWN — blocked | Sanitized non-client Lightroom, Photoshop, camera and genuine multipage TIFF samples. Record exporter versions and settings, directory relationships, frames, resource use and admission or refusal. Retain strict single-image admission until reviewed. |
| Storage decision | BLOCKED | Compare both evidence sets against ADR 0006 and ADR 0014. Resolve containment guarantees and obtain explicit owner implementation approval. No implicit adapter or dependency approval. |
| Schema 2 tables and migration | AUTHORIZED | [v0.2.7 exception, decisions and constraints](0006-schema-2-addendum.md). Only the database increment may precede host and TIFF evidence. |
| Upload runtime | BLOCKED | Pass the preceding gates, settle bounded lock waits and membership resolution, rerun schema 1 blank-collation activation and demonstrate coordinated recovery. Register routes, tables and uploader assets only within subsequently approved scope. |

Do not use real client data or images. Preserve the original source and sanitized evidence. No client paths, credentials, raw metadata or original sample images belong in GitHub.

## Original implementation sequence before the schema exception

1. Private storage adapter and fail-closed Health checks. Verify parent and leaf identity under the actual PHP service; refuse unknown mappings and unsafe writers.
2. Schema 2 with restartable, additive migrations and a matching restore exercise. Preserve owner, grants, receipts and existing records.
3. Server-owned project authorization, exact membership and transfer state; strict typed request parsing, bounded chunks, replay, expiry and revocation.
4. Bounded integrity and format validation and atomic original commitment. Refuse empty, malformed, ambiguous or over-budget files. The fixed 200 MB ceiling may only be lowered.
5. Uploader interface, cleanup and end-to-end tests. A separate build decision precedes TypeScript or dependency changes. No public URL, thumbnail, proof, Media Library attachment or download in this milestone.
6. Apply the [stage checks](../engineering/SECURITY-GATES.md#5-before-and-during-030) and [acceptance plan](0006-private-uploads.md#7-acceptance-plan). UP-1, UP-2 and OP-2 remain open until observed results and owner review establish closure.

## Owner-approved isolated logic

The following historical approval applies to the prototype. The [later schema exception](0006-schema-2-addendum.md) changes only the database scope.

December 28, 2026 · Baseline: [v0.2.5, schema 1](https://github.com/irgordon/aperture-core/commit/afb4052f704607498c10f086a8bcb0380a2c9449).

> The owner authorizes isolated PHP logic for chunk planning, request field validation, and upload session state and replay rules, following ADR 0006. It lives outside `src/`, ships in no package, and has unit tests in the existing suite. It adds no routes, tables, filesystem access or plugin wiring. Both evidence gates remain UNKNOWN, and schema 2 and upload runtime remain BLOCKED.

The exception is limited to [prototype/Upload](../wiki/SYMBOLS.md#isolated-upload-prototype) and its existing-suite tests. The plan checks the ordered lowercase hexadecimal SHA-256 values and stores decoded 32-byte digests. Session decisions take a caller-established snapshot, time, and relevant lock/host conditions. They propose work, not durable changes. A successful-operation projection is conditional on the caller actually completing the required work. No PHP service access, host policy, receipt persistence, authorization, locking, recovery or image admission is demonstrated. The package allowlist and plugin version remain unchanged.

### Owner-approved protocol clarifications

December 28, 2026 · PR #9 review. The owner approves the following rules and the isolated confirmation transition. This clarifies ADR 0006 within the existing exception; it does not grant upload runtime or schema 2 authority.

| Decision | Approved rule |
| --- | --- |
| Creation request ID | Exactly 32 lowercase hexadecimal characters, consistent with schema 1. |
| SHA-256 wire representation | Each ordered digest is exactly 64 lowercase hexadecimal characters, decoded to 32 bytes internally. |
| Display filename | Normalize to a valid UTF-8 basename with no control characters, at most 191 Unicode characters, and a lowercase extension from ADR 0006. Compare the normalized request ID and display name with the saved values and compare the entire immutable plan on retry. The caller checks the saved uploader, project, client and membership binding before any lookup or response. |
| Receiving confirmation | Following a successful matching append, project the next index and the receiving deadline of 24 hours from the confirmed event, without shortening the existing deadline. Persist the cursor and deadline together before acknowledging. A replay changes neither. Sealing at or after the existing deadline is refused. |
| Terminal precedence | Expiry wins when expiry and exhausted validation starts coincide. Cancellation of an already expired or exhausted active session proposes that terminal state, not cancellation. |
| Chunk replay after sealing | An exact replay in an unexpired, non-exhausted validating session or a committed session returns saved progress only. Altered bytes, gaps and closed sessions are refused; no append, deadline extension or attempt consumption occurs. A committed session does not expire. |
| Refusal mapping | HTTP 400 for malformed input (including `empty_file`), 409 for state or plan conflicts, a single 404 response for absent or inaccessible resources, and 503 for a blocked host. Busy remains 409. Preserve the completion success and replay codes in ADR 0006. |

The basename implementation recognizes both slash styles, discards directory components, preserves the UTF-8 stem without Unicode folding or truncation, rejects invalid UTF-8, control characters, overlong basenames or an absent stem/allowed extension, and lowercases only the ASCII extension. This is display metadata, never a filesystem path. The prototype supplies one `not_found` refusal mapping; a future authorized transport must use that same response for both absent and inaccessible resources. It cannot establish access control or emit an HTTP response.

### Remaining open protocol and host decisions

- Digest list wire field name, JSON envelope and unknown-field policy, and upload route reference encoding.
- Exact external error bodies and reason strings beyond the approved status mapping.
- Host and site ceilings, bounded lock waits, per-account/project request limits, and actual clock and duration checks across in-flight operations. Take supplied effective limits and time; do not select host defaults or live policy.

The existing unit suite checks the written arithmetic, typed inputs, confirmation, completion order, retries and deadline rules. Passing those tests would not close UP-1, UP-2 or OP-2. Creation replay persistence, request transport, authorization, nonces, locking, actual time/expiry enforcement, persistent cursor changes, file operations, and recovery remain future runtime work. Both evidence gates remain UNKNOWN, and schema 2 and upload runtime remain BLOCKED.

## Changelog convention

The root [changelog](../../CHANGELOG.md) is a dated, reverse-chronological version summary. Use one heading per recorded version, no separate development or design-status headings, and brief change bullets with ADR links. The prior non-versioned single-studio design entry is retrospectively identified as 0.0.0; neither it nor the historical 0.2.0 design number identifies an installable build. Add 0.3.0 only when a corresponding verified version exists. Preserve the first numeric heading convention required by the package verifier. This formatting decision supersedes only the changelog presentation sentence in the [release policy](0009-release-addendum.md#versioning-and-distribution), not compatibility, approval or distribution requirements.

Detailed records remain in the ADRs: [approved design and constraints](0006-private-uploads.md), [security assessment](0009-assessment-addendum.md), [previous baseline](0010-baseline-addendum.md), [lab work](0011-verification-addendum.md), [CI](0012-development-ci.md), [manual builds](0012-build-addendum.md) and [PHP reopen results](0014-php-reopen.md). The [decision index](../wiki/readme.md#decision-records) connects these records. No evidence or historical decision is removed.

## Reversal and verification

Revert this checkpoint and isolated logic if necessary. They have no runtime, schema, dependency or stored-data effect. Confirm the changed paths, version headings, links and unchanged package bytes; run the repository's normal checks against the exact pull request revision. No release or host validation is inferred from documentation or hosted CI alone.
