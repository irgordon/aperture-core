# ADR 0003 · Preserve Studio Staff edits

**December 26, 2026 · Patch to the activation policy in ADR 0002**

## Historical context

In 0.0.1, a site could activate the plugin, add `upload_files` to `aperture_staff` and deactivate the plugin. Activation then stopped even though both required capabilities were enabled. The implementation compared the number of role entries to the number of defaults. That made an unrelated third entry a blocker.

## Decision

Create a missing role with `read` and `aperture_manage_projects`. For an existing role, test whether both are enabled. Keep all site edits. If an essential capability is missing or disabled, name it and leave repair to the site administrator. Show extra enabled permissions separately on the owner's Health screen. A disabled entry is not a grant. Read current role data on each Health visit, including after an in-place upgrade that skips activation.

Keep authorization independent from the health report. Studio settings and payments require owner identity. Delivery must be explicitly granted to the individual, in addition to project access. No delivery endpoint exists in this build.

## Consequences

The plugin never grants `upload_files` by default. A site administrator may grant it and WordPress will enforce that added permission. The warning is informational. It does not revoke external grants. Health reports the stored role, not individual user overrides or dynamic capability filters.

## Rollback and migration

No schema or data migration. Back up the site and role configuration before replacement. Keep a prior copy of the plugin. If a rollback is needed, restore a matching tested site snapshot. Do not remove legitimate grants merely to satisfy the old count check.

The [archived verification summary](0003-verification-addendum.md) covers the historical build. See [ADR 0007](0007-wordpress-minimum.md) for current host requirements.
