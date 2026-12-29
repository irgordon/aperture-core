# ADR 0014 addendum · v0.3.0 kickoff

December 28, 2026 · [Storage experiment](0014-php-reopen.md) · [Upload design](0006-private-uploads.md) · [Roadmap](../product/ROADMAP.md)

## Baseline and scope

The owner directed work on v0.3.0 and a simple version history from v0.0.0 through v0.2.4. Start from v0.2.4, schema 1, commit [7537447](https://github.com/irgordon/aperture-core/commit/75374470e6398a14fdb8363c600bb0252884d55e). The baseline [development workflow](https://github.com/irgordon/aperture-core/actions/runs/52235105971) completed successfully. See [ADR 0013](0013-studio-patch.md) and its [evidence ledger](evidence/v0.2.4.json) for the runtime and its limitations. Historical evidence is not renewed by this documentation change.

This checkpoint organizes the next engineering work; it grants no new implementation, migration, distribution or production authority. WordPress 7.2+, PHP 8.3+, single site and BSD 3-Clause remain unchanged. ADR 0007 supersedes the original WordPress 6.5 minimum.

## Entry gates

| Work | Status | Evidence needed |
| --- | --- | --- |
| Reference host containment | UNKNOWN — blocked | Actual PHP service identity, filesystem, trusted writers, public mappings, private root and scratch, effective codec policy, limits and negative probes. Demonstrate exclusive creation, identity-checked reopen, safe deletion and denied anonymous access. |
| Representative TIFF exports | UNKNOWN — blocked | Sanitized non-client Lightroom, Photoshop, camera and genuine multipage TIFF samples. Record exporter versions and settings, directory relationships, frames, resource use and admission or refusal. Retain strict single-image admission until reviewed. |
| Storage decision | BLOCKED | Compare both evidence sets against ADR 0006 and ADR 0014. Resolve containment guarantees and obtain explicit owner implementation approval. No implicit adapter or dependency approval. |
| Schema 2 and upload runtime | BLOCKED | Pass the preceding gates, settle bounded lock waits and membership resolution, rerun schema 1 blank-collation activation and demonstrate coordinated recovery. Register routes, tables and uploader assets only within subsequently approved scope. |

Do not use real client data or images. Preserve the original source and sanitized evidence. No client paths, credentials, raw metadata or original sample images belong in GitHub.

## Proposed implementation sequence after authorization

1. Private storage adapter and fail-closed Health checks. Verify parent and leaf identity under the actual PHP service; refuse unknown mappings and unsafe writers.
2. Schema 2 with restartable, additive migrations and a matching restore exercise. Preserve owner, grants, receipts and existing records.
3. Server-owned project authorization, exact membership and transfer state; strict typed request parsing, bounded chunks, replay, expiry and revocation.
4. Bounded integrity and format validation and atomic original commitment. Refuse empty, malformed, ambiguous or over-budget files. The fixed 200 MB ceiling may only be lowered.
5. Uploader interface, cleanup and end-to-end tests. A separate build decision precedes TypeScript or dependency changes. No public URL, thumbnail, proof, Media Library attachment or download in this milestone.
6. Apply the [stage checks](../engineering/SECURITY-GATES.md#5-before-and-during-030) and [acceptance plan](0006-private-uploads.md#7-acceptance-plan). UP-1, UP-2 and OP-2 remain open until observed results and owner review establish closure.

## Owner-approved isolated logic

December 28, 2026 · Baseline: [v0.2.5, schema 1](https://github.com/irgordon/aperture-core/commit/afb4052f704607498c10f086a8bcb0380a2c9449).

> The owner authorizes isolated PHP logic for chunk planning, request field validation, and upload session state and replay rules, following ADR 0006. It lives outside `src/`, ships in no package, and has unit tests in the existing suite. It adds no routes, tables, filesystem access or plugin wiring. Both evidence gates remain UNKNOWN, and schema 2 and upload runtime remain BLOCKED.

The exception is limited to [prototype/Upload](../wiki/SYMBOLS.md#isolated-upload-prototype) and its existing-suite tests. The plan uses an already decoded list of 32-byte SHA-256 values. Session decisions take a caller-established snapshot, time, and relevant lock/host conditions. They propose work, not durable changes. A successful-operation projection is conditional on the caller actually completing the required work. No PHP service access, host policy, receipt persistence, authorization, locking, recovery or image admission is demonstrated. The package allowlist and plugin version remain unchanged.

### Open protocol decisions

| Rule not fixed in ADR 0006 | Constraint on this increment |
| --- | --- |
| Creation request ID encoding, maximum length, display basename normalization (including character set, length and extension case), and identity comparison after normalization | Check nonempty string fields, the already-normalized extension against the listed types, and the entire immutable plan. Do not claim full creation-retry identity or file admission. |
| Digest list wire field name and representation (hex, base64, case), unknown request fields, route reference encoding | Accept typed values and decoded 32-byte digests only. Do not define a JSON envelope or a reference parser. |
| Exact persisted reason when expiry and two interrupted validation starts coincide; cancellation versus terminal resolution; replay status for chunks after sealing | Report overlapping terminal conditions without choosing a failure reason; do not append outside receiving or specify a later-state chunk replay response. |
| Error reason and HTTP mapping for plan conflicts, bad chunks, blocked host prerequisites and other unspecified refusals | Use internal decision labels; only the completion statuses specified by ADR 0006 are assigned. |
| Host and site ceilings, bounded lock waits, per-account/project request limits, actual clock and duration checks across an in-flight operation | Take supplied effective limits and time. Do not select host defaults, rate limits, timeout constants or live policy. |

The existing unit suite checks the written arithmetic, typed inputs, completion order, retries and deadline rules. Passing those tests would not close UP-1, UP-2 or OP-2. Full creation replay, request transport, authorization, nonces, locking, actual time/expiry enforcement, persistent cursor changes, file operations, and recovery remain future runtime work.

## Changelog convention

The root [changelog](../../CHANGELOG.md) is a dated, reverse-chronological version summary. Use one heading per recorded version, no separate development or design-status headings, and brief change bullets with ADR links. The prior non-versioned single-studio design entry is retrospectively identified as 0.0.0; neither it nor the historical 0.2.0 design number identifies an installable build. Add 0.3.0 only when a corresponding verified version exists. Preserve the first numeric heading convention required by the package verifier. This formatting decision supersedes only the changelog presentation sentence in the [release policy](0009-release-addendum.md#versioning-and-distribution), not compatibility, approval or distribution requirements.

Detailed records remain in the ADRs: [approved design and constraints](0006-private-uploads.md), [security assessment](0009-assessment-addendum.md), [previous baseline](0010-baseline-addendum.md), [lab work](0011-verification-addendum.md), [CI](0012-development-ci.md), [manual builds](0012-build-addendum.md) and [PHP reopen results](0014-php-reopen.md). The [decision index](../wiki/readme.md#decision-records) connects these records. No evidence or historical decision is removed.

## Reversal and verification

Revert this checkpoint and isolated logic if necessary. They have no runtime, schema, dependency or stored-data effect. Confirm the changed paths, version headings, links and unchanged package bytes; run the repository's normal checks against the exact pull request revision. No release or host validation is inferred from documentation or hosted CI alone.
