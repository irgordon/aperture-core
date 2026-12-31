# ADR 0002: Dual-Entry Client Routing (`clients.` Subdomain and `/clients` Path)

Status: Accepted
Date: 2026-12-31

## Context

Clients benefit from a dedicated gallery subdomain (`clients.<domain>/session/{slug}`), while a studio may also want `/clients/session/{slug}` on the primary domain to resolve to the exact same page without running WordPress Multisite or maintaining a second WordPress installation.

## Decision

1. The `clients.` subdomain reaches the same WordPress installation as the main site.
2. `Aperture\Router` matches both entry points in `parse_request`, against the path
   relative to the home URL. No rewrite rules or public query variables are used,
   so nothing needs flushing and no other URL can select a portal route.
3. Matched requests finish before the theme and `redirect_canonical` run.
4. The client host is derived from the home URL. Other subdomain page requests
   redirect with 302 until both hosts are verified in production.
5. Unknown sessions return 404.

## Consequences

- One installation serves both URLs.
- Both hosts must deliver requests to the WordPress front controller.
- Client cookies, when added, are host-only, `Secure`, `HttpOnly` and `SameSite=Lax`.
