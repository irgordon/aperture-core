# ADR 0010 addendum · Development baseline for v0.3.0

**Adopted by the studio owner on December 27, 2026.**

The owner formally adopts **Aperture Core v0.2.3, schema 1**, as the development baseline for v0.3.0. Start future work from this source and use its behavior as the reference for regression, upgrade and recovery checks.

## What the owner adopted

The baseline combines the [security fixes](0009-security-hardening.md) with [explicit setup recovery, bounded queries and form feedback](0010-stabilization.md). The [verification record](0010-verification-addendum.md) and [original evidence](evidence/v0.2.3.json) describe the checks and their limits.

| Original artifact | SHA-256 |
| --- | --- |
| `aperture-core-0.2.3-source.zip` | `ada495992bec41f04dd85ff218953bacaa860ec709a78f8f811bb6195fb157ed` |
| `aperture-core-0.2.3.zip` | `201443f817db9908b3c6b85f55cc3f9774b3462f999814a5aae5a53475a88335` |

These digests identify the original archives before this documentation update. The development bundle includes the decision and the unchanged installable ZIP with its checksum.

## Effect on the upload design

[ADR 0006](0006-private-uploads.md#owner-decision) remains the approved design. Its v0.2.1 references record the original review and compatibility case. Use populated, isolated v0.2.3 sites as the primary migration fixtures when authorized. Retain the earlier compatibility case.

- Preserve explicit setup recovery. A page view may report pending work but must never advance a migration.
- The staff list serves the editor. Future upload checks must resolve the current project and exact assignment on the server for each request. Reassignment cannot restore a revoked transfer.
- Keep the private file opening and TIFF evaluations ahead of schema changes. UP-1, UP-2 and OP-2 remain open.

## Scope

This decision selects the starting point only. Upload prototypes, implementation, testing, migration, publication and deployment still require separate authorization. No security gate is waived. No data changes or rollback are needed. If the baseline changes, record the replacement decision and retain this evidence.
