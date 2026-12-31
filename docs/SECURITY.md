# Security

Aperture Core protects private client photographs, personal contact details, and delivery approvals through simple, layered controls.

## Reporting a Vulnerability

Use GitHub's private vulnerability reporting. Do not open a public issue.

## Transport, Cookies & Caching

- Serve all studio admin actions and client session routes over HTTPS.
- Scope client session cookies to the active request host (`HttpOnly`, `Secure`, `SameSite=Lax`) rather than issuing broad wildcard domain cookies.
- Send `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow, noarchive` headers on client session pages and private media streams so edge proxies, web server caches, and search engines do not store private client content.

## Private Photograph Storage

- Store uploaded proofs, final photographs, and generated archives in a private directory outside every public web root (including WordPress subdirectories).
- Stream authorized images through PHP after checking session access and confirming the resolved file path stays inside the active session's folder.
- Strip private camera metadata (EXIF, GPS coordinates, XMP, IPTC, comments, and embedded thumbnails) from client-visible proofs while preserving image clarity and intended sRGB color profiles.

## Access Control & State Changes

- Require WordPress capability checks, same-origin validation, and action-specific nonces on every `wp-admin` mutation.
- Store client access tokens and download PINs as cryptographic hashes rather than plain text.
- A session slug identifies a session and grants nothing. Access requires a random, revocable, expiring credential.
- Require a session-bound CSRF token and a matching `Origin` on client mutations.
- Lock a download PIN after repeated failures. Use six digits.
- Freeze client selection submissions into numbered revisions so approved picks and notes stay accurate during editing and billing.

## External Integrations & Payments

- Keep payment card entry entirely on Square-hosted pages; Aperture stores only invoice references, payment totals in integer cents, and status summaries.
- Verify cryptographic HMAC signatures and reject duplicate event IDs on incoming webhooks from Google Apps Script and Square.
- Treat browser redirects after checkout as informational only; confirm payment status server-to-server and require photographer release authorization before unlocking final downloads.
- An external transfer link is shown only after release checks and MUST expire.
