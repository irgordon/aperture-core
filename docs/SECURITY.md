# Security

Aperture Core protects private client photographs, personal contact details, and delivery approvals through simple, layered controls.

## Reporting a Vulnerability

Use GitHub's private vulnerability reporting. Do not open a public issue.

## Transport, Cookies & Caching

- Serve all studio admin actions and client session routes over HTTPS.
- Scope client session cookies to the active request host (`HttpOnly`, `Secure`, `SameSite=Lax`) rather than issuing broad wildcard domain cookies.
- Send `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow, noarchive` headers on client session pages and private media streams so edge proxies, web server caches, and search engines do not store private client content.

## Private Photograph Storage

- Store covers and proofs in a private directory outside every public web root (including WordPress subdirectories).
- Stream authorized images through PHP after checking session access and confirming the resolved file path stays inside the active session's folder.
- Strip private camera metadata (EXIF, GPS coordinates, XMP, IPTC, comments, and embedded thumbnails) from client-visible covers and proofs while preserving image clarity and intended sRGB color profiles.

## Access Control & State Changes

- Require WordPress capability checks, same-origin validation, and action-specific nonces on every `wp-admin` mutation.
- Require `manage_options` for Projects, Clients and Settings, including their handlers.
- Store only cryptographic hashes of invitation codes. The link and printable code carry the same secret.
- Validate the signed browser cookie against the current project on every private page, cover and authenticated action. Reject closed projects, expired or revoked access and replaced credentials.
- A session slug identifies a session and grants nothing. Access requires a random, revocable, expiring credential.
- Require a session-bound CSRF token and an exact matching `Origin` on client mutations. Bind invitation exchange to a pre-authentication cookie. Set `Referrer-Policy: same-origin` on form pages.
- Freeze client selection submissions into numbered revisions so approved picks and notes stay accurate during editing and billing.

## Agreements and payments

- Keep signatures and card entry with the external providers. Record agreement
  and invoice references, confirmation dates, amounts in integer cents and status.
- Verify the invoice directly with its provider before recording a manual payment.
  A hosted payment link can expire. Retain the invoice ID when replacing the link.
- For automated intake and payments, verify webhook signatures and reject
  repeated event IDs. Retrieve the current invoice before updating payment
  status. A notification or browser redirect alone cannot authorize release.

## External delivery

Apply the [release conditions](INVARIANTS.md) whenever the portal reveals
a private gallery link and before a photographer sends a separate transfer.
Keep private URLs out of public pages and logs.

Record the portal display deadline separately from provider expiry. Set an
expiry at the provider or arrange manual revocation at the deadline. Hiding
a link in Aperture cannot invalidate a copy already shared.

If access is revoked or a payment hold arises, suppress the link and flag
any disclosed destination for review. The photographer revokes access at
each affected service and records confirmation in the project.
