# ADR 0004 — Project records, session lifecycle and private access

**Accepted** · 2026-12-31 · Target v0.1.0

## Context

A repeat client can have several projects. Each needs its own stage, private
page, optional cover and invitation. A photographer must be able to confirm
a booking before proofing, even when invoice tracking is still manual.

Keep the [two entry points](0002-dual-entry-client-routing.md) and the
[single project record](0003-project-and-delivery-boundaries.md). The
[booking and release rules](../INVARIANTS.md) apply independently.

## 1. Ownership and administration

One client can have multiple projects. A project in the dashboard is a session
internally. Clients need no WordPress account. Each of **Projects**,
**Clients** and **Settings** requires `manage_options` on every screen and
handler. Admin changes also require same-origin validation and an
action-specific WordPress nonce. Keep project notes private to administrators.

Use the existing router and WordPress database connection. No new runtime
packages, client user roles, browser-session table or payment ledger are needed.

## 2. Schema

The following DDL describes schema version 1. At installation, replace
`wp_` with `$wpdb->prefix` and append `$wpdb->get_charset_collate()` before
each final semicolon. Use InnoDB for transactional project creation.

```sql
CREATE TABLE wp_aperture_clients (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    first_name varchar(100) NOT NULL,
    last_name varchar(100) NOT NULL,
    email varchar(254) NOT NULL,
    phone varchar(32) DEFAULT NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY email (email(191)),
    KEY last_name (last_name)
) ENGINE=InnoDB;
```

```sql
CREATE TABLE wp_aperture_sessions (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    client_id bigint(20) unsigned NOT NULL,
    reference varchar(32) NOT NULL,
    slug varchar(64) NOT NULL,
    title varchar(200) NOT NULL,
    session_type varchar(100) DEFAULT NULL,
    scheduled_at datetime DEFAULT NULL,
    location varchar(255) DEFAULT NULL,
    inquiry_source varchar(100) DEFAULT NULL,
    inquiry_reference varchar(191) DEFAULT NULL,
    stage varchar(32) NOT NULL DEFAULT 'inquiry',
    outcome varchar(32) DEFAULT NULL,
    agreement_signed_at datetime DEFAULT NULL,
    agreement_waived_at datetime DEFAULT NULL,
    deposit_confirmed_at datetime DEFAULT NULL,
    deposit_waived_at datetime DEFAULT NULL,
    notes text,
    cover_file varchar(255) DEFAULT NULL,
    cover_x tinyint(3) unsigned NOT NULL DEFAULT 50,
    cover_y tinyint(3) unsigned NOT NULL DEFAULT 50,
    access_hash char(64) DEFAULT NULL,
    access_expires_at datetime DEFAULT NULL,
    access_revoked_at datetime DEFAULT NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY reference (reference),
    UNIQUE KEY slug (slug),
    KEY client_id (client_id),
    KEY stage (stage),
    KEY scheduled_at (scheduled_at)
) ENGINE=InnoDB;
```

Use [dbDelta()](https://developer.wordpress.org/reference/functions/dbdelta/)
on activation and when the stored `aperture_db_version` trails the schema.
Keep one definition per line, no blank lines inside a table, consistent
unsigned integer widths and two spaces after `PRIMARY KEY`. Record the new
schema version only after both tables and required indexes are in place.
Store times in UTC and display them in the WordPress timezone.

Index the first 191 characters of email for compatibility with older InnoDB
row formats. Compare the full address when suggesting existing clients.
Allow shared addresses. Never merge records or grant access by email alone.
Require an existing client and prevent deletion while projects reference it.

## 3. Project creation

Generate a unique, opaque lowercase slug. Keep it stable. Neither the slug
nor the project reference is an access credential.

1. Begin a transaction. Insert the project with a random temporary reference
   consisting of `tmp-` and 16 random hexadecimal characters.
2. Capture `$wpdb->insert_id` immediately. Format the permanent reference
   from the configured prefix, local creation year and ID padded to at least
   four digits, for example `STUDIO-2027-0001`. Validate the 32-character
   limit without truncating the ID.
3. Update that row by ID and temporary reference. Require exactly one row
   changed. Commit only on success. Roll back on failure. Never display,
   email or otherwise publish a temporary reference.

## 4. Lifecycle and booking

The photographer controls these transitions. Validate them on the server.

| From | To | Required action |
| --- | --- | --- |
| New | `inquiry` | Enter a client and project title |
| `inquiry` | `proposed` | Accept the inquiry and prepare a proposal |
| `proposed` | `booking_pending` | Begin booking arrangements |
| `booking_pending` | `booked` | Confirm the scheduled date and both booking requirements |

For each requirement, both timestamps start empty. Record a real signature
or verified deposit in its confirmation field. An explicit photographer
waiver sets only the corresponding waiver timestamp. Never infer a waiver
from a missing value or a zero amount. A later confirmation clears the
corresponding waiver as part of the same update. Reject conflicting states.

**Waivers apply to booking only.** A complimentary shoot can reach `booked`.
Final release still requires a signed agreement, a settled balance with no
unresolved holds and every other release condition. Waiving a deposit never
records money received.

A null outcome permits progression. Record `declined` for an unaccepted
proposal or `cancelled` for a stopped booking. Retain the last stage, revoke
access and block further transitions and invitations. Proofing and later
stages enter with their features. Sending an invitation never changes stage.

## 5. Invitations

Issue or regenerate one reusable credential for an active project from
`proposed` onward. Generate 32 random bytes with `random_bytes()` and encode
as unpadded base64url. The printable code and the link use the same secret.

- Store only its SHA-256 hex digest, a UTC expiry (30 days by default,
  adjustable per project) and a null revocation time. Replace these together
  on regeneration. The Revoke action sets `access_revoked_at` immediately. Revoke
  existing access on reassignment to another client.
- After persistence succeeds, call [wp_mail()](https://developer.wordpress.org/reference/functions/wp_mail/)
  using the confirmed client email. Include the preferred HTTPS session URL
  with `#access=<code>`, the printable code and expiry.
- Show the link and code once in the private, non-cacheable admin response,
  even on mail failure. Report whether WordPress accepted the message for
  sending. Receipt is unconfirmed. A failed send leaves the new credential
  usable for manual sharing. Never restore the previous credential.
- Never save plaintext for later retrieval or include it in logs, query
  strings or analytics. If the copy is lost, regenerate. Anyone with the
  invitation can use it until expiry, revocation or replacement.

## 6. Entry with or without JavaScript

Only the configured home host and derived client host may serve the portal.
Keep unknown sessions at 404. A known project without a valid browser cookie
shows an access-code form and no private details. Use an ordinary same-origin
HTML POST to the current project's `session.action` route. Use
`Referrer-Policy: same-origin` on pages with forms. The router's existing
`no-referrer` policy can produce a [null Origin on form submissions](https://fetch.spec.whatwg.org/#append-a-request-origin-header).
Keep rejecting missing, null and cross-origin values.

When present, `portal.js` reads the fragment into memory, removes it with
`history.replaceState()` and submits the same form. Without JavaScript or
when a mail client drops the fragment, the client pastes the printed code.
Keep the form usable after a failed attempt. Never echo the submitted code.

Require the exact expected HTTPS Origin on exchange. Include a hidden CSRF
token in the form, signed for the requested project, exchange action and a
short-lived random pre-authentication cookie. Use the same signing rules as
for authenticated actions, with a distinct purpose label.
Compare the submitted code's digest to the live
record with `hash_equals()`. On success replace the pre-authentication state
with a fresh signed cookie and redirect to the clean session URL.

## 7. Browser access and client actions

Use a distinct cookie name per slug, such as `aperture_s_<slug>`. Omit
`Domain`, set `Secure`, `HttpOnly` and `SameSite=Lax`, and use the following
paths. Both slash variants of the session page and its child routes work.

| Host | Cookie path |
| --- | --- |
| Client subdomain | `/session/` |
| Primary site | `<home_path>/clients/session/` using the URL path from `home_url()` |

Each host authenticates independently. Sign the session ID, slug, host,
absolute expiry, fresh browser nonce and a keyed fingerprint of the current
`access_hash`. Use HMAC-SHA-256 with `wp_salt( 'auth' )`, unambiguous field
encoding and distinct purpose labels for fingerprint, cookie and CSRF tokens.
Keep both the invitation and its raw digest out of the cookie. Expire it
at the earlier of 24 hours or invitation expiry, without sliding renewal.
For a root site the primary cookie path is `/clients/session/`, even if the
WordPress installation lives under `/wp/`.

On every private page, action and cover request, load the project by slug.
Require a null outcome, a stage eligible for invitations, a present digest,
a future invitation expiry and no revocation. For cookie authentication,
verify the signature, binding and cookie expiry against that row. Compare
authenticators with `hash_equals()`. Regeneration
or revocation invalidates existing cookies on their next request.

For authenticated actions, derive a stateless CSRF token from the validated
cookie, project and action using `hash_hmac( 'sha256', …, wp_salt( 'auth' ) )`.
Require the token in the POST body and an exact Origin match. Reject missing
or mismatched values. Apply the same rule to future selection actions.

## 8. Private cover

Use `session.cover` at `/session/{slug}/cover` on the client host and
`<home>/clients/session/{slug}/cover` on the main site. Reserve
`/media/{id}` for positive asset IDs. Serve the optional JPEG through the
same access check and [private response headers](../SECURITY.md) as the
session. Display a branded fallback when no cover exists.

Resolve the existing private root, `ABSPATH`, `$_SERVER['DOCUMENT_ROOT']`
and any additional public roots with `realpath()`. Compare whole directory
boundaries after resolving symlinks. Reject overlapping roots and fail
closed when separation cannot be established. A directory beside a WordPress
subdirectory can still be public.

Keep a generated basename under `sessions/<id>/`. Validate the resolved
session directory inside the private root and the file inside that directory
before reading or writing. For a new file, validate the existing parent first.
Strip private JPEG metadata without recompressing the image, preserving its
sRGB profile. Reuse this processing for later proofs. Validate focal points
from 0 through 100 and apply them with CSS `object-position`.

## Consequences

Clients can open multiple projects on the same device. A single credential
keeps revocation simple but affects all browsers for that project. The
photographer cannot revoke just one device. Invoice reconciliation, proof
assets and external delivery remain separate milestones.
