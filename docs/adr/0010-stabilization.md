# ADR 0010 · Explicit setup recovery and bounded administration

December 27, 2026 · Aperture Core 0.2.3

The owner requested a stabilization patch after the WPDF review. This decision changes the recovery trigger in [ADR 0004](0004-schema.md). It retains schema 1, the four existing authenticated actions, owner and staff policy, and existing installation minimums. [Private uploads](0006-private-uploads.md) remain design only.

## Decision

Activation may install. An administrator with both installation capabilities may resume pending work through the existing POST retry with a valid action nonce. A page view may diagnose pending setup and offer that form. It must never advance the marker, create a role or create a table. Continue to verify the schema before using studio data. Keep unrelated saves out of that inspection when setup is complete.

Read memberships in batches limited to the displayed drafts. Preserve per-project paging, exclusion of already assigned helpers across pages, and the existing membership filter for staff. Keep the original grants, version and receipt checks inside the writer lock.

Show the actual outcome once to the submitting user. On invalid editable input, identify the field and return a correction form in the same private response. Preserve the submitted version so an edit made in another tab still wins. Never put client details in a redirect or stored notice.

## Recovery

Stop writes if setup stalls. Verify the backup, administrator and database configuration before retrying. There is no data conversion. Restore a matching snapshot if integrity is uncertain. Reverting to the prior plugin restores automatic recovery on page load, so resolve pending setup first. Discard open forms after replacement and check owner access, staff assignments and activity before reopening.

See the [verification addendum](0010-verification-addendum.md).

## Reference

| Control | Implementation | Reason |
| --- | --- | --- |
| SE-04 | [Admin](../../src/WordPress/Admin.php) | `start()` may inspect setup. It omits installation permission on ordinary requests. `retry()` requires POST, site installation and settings capabilities and the action nonce. `check_action()` verifies readiness before the three other dispatched handlers when startup has not already verified it. |
| PF-02 | [Memberships](../../src/WordPress/Memberships.php) and [Workspace](../../src/WordPress/Workspace.php) | `render()` fetches the eligible staff batch once. `Memberships::read()` builds a limited, ordered branch per visible draft, joins display names once and checks the visible candidate IDs against all assignments for these drafts. `edit()` receives a group containing members and assigned IDs. Only the owner with both grants gets these lists. |
| FU-02 | [Records](../../src/Projects/Records.php) and [Studio](../../src/WordPress/Studio.php) | `Records::save()` returns a replay indicator with the receipt. `Studio::store()` distinguishes a new receipt, an existing receipt and unchanged values after commit. An unchanged studio contact creates no event. A submitted client or project edit that advances its version still counts as a recorded operation. |
| FU-02 | [Feedback](../../src/WordPress/Feedback.php) | `redirect()` returns a 303. A random reference locates a short-lived result code. `key()` binds it to the actor and login. `notice()` displays a known result only after consuming it. The reference lasts two minutes. If the temporary store fails, no success is inferred. Activity distinguishes an empty page from a read error. |
| AX-05 | [FieldError](../../src/Projects/FieldError.php), [Change](../../src/Projects/Change.php) and [Feedback](../../src/WordPress/Feedback.php) | `parse()` identifies the rejected field without adding its contents to the exception. `valid_name()` distinguishes studio name errors from address errors. `correct()` renders labeled controls, a linked explanation and a focused field. `value()` bounds reflected data before escaping. The form retains concurrency identifiers and generates a new action nonce. Invalid hidden references require a reload. |
| SEC-011 and SEC-020 | [Disposable lab](../../tests/Integration/lab.py) | An injected receipt failure proves rollback. A separately restored database and site copy demonstrate preserved data, session invalidation and assignment restrictions. The test programs and evidence stay outside the plugin ZIP. |

The query limit bounds returned rows and round trips. Each project still has its own indexed subquery and large offsets can cost more work. No new project cache is introduced. Successful notice consumption changes temporary feedback state only. No form values or authorization decisions are stored in that state.

The release does not add a membership service for uploads. A future transfer needs a trusted lookup of the specific membership and project relationship. A boolean supplied to the access policy cannot establish continuity across removal and reassignment. Reconcile [ADR 0006](0006-private-uploads.md) with this baseline before changing the schema.
