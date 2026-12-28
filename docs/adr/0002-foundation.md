# ADR 0002 · Historical foundation decision

**December 26, 2026 · Implemented and tested for development use**

This digest retains the original ownership decision. For the current startup requirements see [ADR 0007](0007-wordpress-minimum.md). The complete historical verification is in the original source archive.

## Context

One photographer runs the site. Installing the plugin should never grant studio control to every WordPress administrator. An assistant needs a separate account without access to site configuration. The [schema decision](0004-schema.md) later added projects, assignments and owner recovery.

## Decision

- Check the host requirements before loading studio classes. Keep test tooling outside the installable ZIP.
- On activation, register the limited `aperture_staff` role with `read` and `aperture_manage_projects`. Do not replace a conflicting role. Use WordPress Users to add staff.
- Require an explicit POST by a logged-in user with both `manage_options` and `promote_users`. Check the WordPress nonce. Read the account ID from the session. Serialize setup with a WordPress lock and recheck ownership inside it.
- Verify the four individual capabilities before saving `aperture_owner_id`. Attempt to restore previous grants if setup fails. The request cannot supply a different owner ID. Reactivation preserves the owner.
- Gate Health on owner identity and the settings capability. Check screen permissions again inside callbacks. Keep the project assignment and delivery policy independent of WordPress for testing. The initial build had no project assignment endpoint.
- Build only the approved runtime files. Use a fixed order, permissions and timestamps. The current [license and documentation decision](0005-source-and-documentation.md) governs subsequent work.
