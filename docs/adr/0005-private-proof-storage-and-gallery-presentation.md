# ADR 0005 — Private proof storage and gallery presentation

**Accepted** · 2026-12-31 · Target v0.2.0

## Context

A photographer prepares watermarked proofs, reviews the collection privately
and publishes it on the client’s existing session page. Clients can browse
on a phone or desktop. The [roadmap](../ROADMAP.md) reserves favorites,
notes and selection revisions for v0.3.0.

Keep the [project and access model](0004-project-records-session-lifecycle-and-private-access.md),
the [two entry points](0002-dual-entry-client-routing.md) and the
[private media and revision rules](../INVARIANTS.md). Finished photographs
remain with the [external delivery service](0003-project-and-delivery-boundaries.md).

## 1. Schema and upgrade

Add one InnoDB table. Leave clients, sessions, covers and credentials intact.
Use `$wpdb->prefix` in place of `wp_` and append `$wpdb->get_charset_collate()`
before the final semicolon.

```sql
CREATE TABLE wp_aperture_assets (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    session_id bigint(20) unsigned NOT NULL,
    file_name char(36) NOT NULL,
    original_stem varchar(180) NOT NULL,
    chapter varchar(100) NOT NULL DEFAULT '',
    sort_order int(10) unsigned NOT NULL DEFAULT 0,
    width int(10) unsigned NOT NULL,
    height int(10) unsigned NOT NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY session_file (session_id,file_name),
    KEY session_stem (session_id,original_stem),
    KEY session_order (session_id,sort_order,id)
) ENGINE=InnoDB;
```

Use the existing activation and admin upgrade paths in
[Database](../../plugin/includes/class-database.php). Run `dbDelta()`, check
for outstanding changes and verify all three tables use InnoDB. Set
`aperture_db_version` to `2` only after the schema and indexes are present.
Store timestamps in UTC and intrinsic dimensions in pixels.

Keep `session_stem` non-unique. A project may eventually retain several
versions of the same photograph, but only one may appear in its current
gallery. This avoids a future upgrade to drop a unique index.

## 2. Identity and writes

An asset ID identifies one JPEG version for one session. Preserve the ID
when changing the chapter or order. Give every replacement a new ID and
private basename, even if the original filename is unchanged.

Use the filename stem as the shared reference for the photographer and
client. Remove the path and final extension, trim surrounding whitespace
and reject empty stems, nonprintable characters and stems longer than
180 characters. Never truncate. Preserve spelling and escape on output.
Photographers should export with names suitable for clients.

Serialize gallery writes and publication changes on the same parent
session. Check permissions and project eligibility first. Prepare the JPEG
and write any new file before taking the lock.

1. Begin a short transaction. Lock the project row by ID with
   `SELECT ... FOR UPDATE`. Recheck the stage, null outcome and ownership
   of any targeted asset against current data.
2. For uploads and replacements, compare the current project’s active
   stems after acquiring the lock. Reject a case-insensitive duplicate.
   Apply Unicode case folding in PHP to both incoming and saved stems
   independently of the site collation. Exclude only the row being
   replaced. All rows are active in v0.2.0.
3. Insert, reorder, replace or remove only while the project is `booked`.
   On replacement, remove the old row and insert its successor in the
   same transaction, preserving chapter and order. Reject stale targets.
4. On failure, roll back and discard the new file. After a successful
   commit, remove any superseded file through `Media::remove()`.

Before enabling selection revisions in v0.3.0, distinguish active assets
from retained versions. Preserve both the row and file for any proof
referenced by an immutable revision. A revision must always resolve to
the exact asset ID originally submitted.

## 3. Uploads and private storage

Add **Proof Gallery** to Edit Project. Show the effective WordPress upload
limit. Accept multiple files in the picker and submit one JPEG per request
in selection order. Show progress and a result for each file. A failed
item leaves completed uploads intact. Without JavaScript, support a
single-file multipart form.

If file 18 duplicates a stem, report “IGP_4821 already exists. Use Replace
on its row.” Continue with file 19. Only the explicit **Replace** action
can replace a proof. Never pause a batch for a replacement dialog.

The photographer exports upright, web-sized, watermarked sRGB JPEGs
[on the workstation](../ENGINEERING.md#media-preparation). Reuse
`Jpeg::prepare()` for covers and proofs. Return the validated width and
height with the cleaned bytes. Strip private metadata without recompressing
the image and preserve its embedded color profile. The photographer checks
the watermark.

Store one JPEG per proof alongside the cover under the private root in
`sessions/<id>/`. Reuse `Media` for directory containment, generated
32-hex-character basenames with a `.jpg` extension, exclusive writes,
streaming and removal. Keep storage paths and generated filenames private.

## 4. Administration and previews

Require HTTPS and `manage_options` for all proof administration. Require
same-origin POST and a project- and action-specific nonce for every change.
Bind row actions to the asset ID as well.

Use a separate admin preview URL built from `Admin_Booking::url()`, for
example `admin.php?page=aperture&action=edit&id=27&proof_preview=142`.
For GET requests, check the administrator’s capability and resolve the
asset by both project and asset ID before streaming. Set `loading="lazy"`
on table previews and send the same private headers as client media.
A photographer can preview proofs while `booked` without a client cookie
or invitation.

Give **Save Order** its own form. Associate the chapter and order inputs
in each row with that form by using the HTML `form` attribute. Give
**Replace** and **Remove** independent forms. Never nest forms. All
controls must work without JavaScript.

## 5. Chapters and labels

Append proofs in increments of ten. Read each project in `sort_order, id`
order. Trim chapter names, collapse internal whitespace to one space and
limit the result to 100 characters. Match names with the same PHP Unicode
case folding on save and display. Reuse the existing spelling for a match.

Render the empty chapter first as an unlabeled grid, followed by named
chapters in order of first appearance. Preserve photograph order within
each group. The viewer follows this same flattened sequence.

Show no visible filenames in the grid. Give each link an accessible name
using the proof reference. Show the escaped stem and position in the viewer,
for example **IGP_4821 · 12 / 75**. The position can change with ordering.
Only the asset ID identifies a particular version internally.

## 6. Publication and cancellation

| Action | From | Result |
| --- | --- | --- |
| Publish Proofs | `booked` | Move to `proofs_ready` and expose the reviewed collection |
| Withdraw Proofs | `proofs_ready` | Return to `booked`, hide proofs and retain the files |
| Cancel | `booked` or `proofs_ready` | Keep the stage, set `outcome = 'cancelled'` and revoke outstanding access |

Uploads never publish a gallery. Require an explicit publication decision,
a valid booking, at least one proof and a readable private file for every
asset. Recheck the reviewed collection under the project lock before
publishing. Require withdrawal before any gallery edits. If another
request changed the collection, ask the photographer to review it again.

Extend `Invitation::eligible()` to include `proofs_ready`. Publication and
withdrawal preserve existing invitations. A photographer can publish before
sending an invitation.

For both `booked` and `proofs_ready`, keep the date required in `Admin_Form`.
Keep the booking checklist visible in `Admin_Booking` and allow `Session`
to replace an agreement or deposit waiver with the corresponding real
confirmation. Clear the waiver in the same update. Final release still
requires an actual signature.

Allow direct cancellation from a published gallery. Use the existing
confirmation step and guarded update to set the outcome and revoke an
issued, unrevoked credential together. Block subsequent writes and access.
Withdrawal alone keeps the private session page and cover available.

## 7. Client media

Dispatch the existing `session.media` route for a positive asset ID at
`/session/{slug}/media/{id}` on the client host and
`<home>/clients/session/{slug}/media/{id}` on the primary host.

For each GET, apply the existing HTTPS, host, signed-cookie and live
invitation checks. Require `proofs_ready` and a null outcome. Use the
authenticated project ID for the second parameter in this lookup.

```sql
SELECT file_name
FROM wp_aperture_assets
WHERE id = %d AND session_id = %d
LIMIT 1;
```

Return a generic 404 for unauthorized, withdrawn, missing or cross-project
proofs. Resolve the private file through `Media::stream()`. Preserve the
[private response headers](../SECURITY.md), including
`Cache-Control: private, no-store` and
`X-Robots-Tag: noindex, nofollow, noarchive`. Revocation prevents future
requests. It cannot recall an image already displayed.

## 8. Client viewer

Render a responsive chapter grid on the existing session page. Use the
stored dimensions to reserve space and load images lazily. Each proof
links directly to its authenticated JPEG so the gallery works without
JavaScript. Use a native `<dialog>` for the full-screen viewer with
`object-fit: contain`, previous and next controls, arrow keys, Escape
and a visible close button. Restore focus to the originating link on close.

Accept a one-finger horizontal swipe only at normal zoom. Cancel the
gesture as soon as a second touch appears, on touch cancellation or when
`window.visualViewport.scale > 1` where available. Ignore the rest of that
gesture even if one finger lifts. Preserve browser pinch-to-zoom.

Assume opening the viewer can trigger another authenticated request.
Only the current request may update the photo, caption, counter or error
message. Ignore stale load and error callbacks after navigation or close.
Avoid preloading the full collection.

## Consequences

One stored JPEG keeps upload processing and storage small. Browsing a
large gallery can still transfer substantial data. Keep the private cache
policy and assess smaller derivatives only if actual gallery use warrants
them. The viewer remains read-only until selection work begins.
