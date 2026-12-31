# Deployment note: Cloudflare

Applies only to sites that proxy through Cloudflare. Confirm each item in the dashboard.

- TLS mode Full (strict), with certificates covering the domain and `clients.`.
- Cache rule: bypass for the `clients.` host and the `/clients/` path. Do not use
  a "cache everything" rule that includes them.
- Turn off response rewriting on portal routes (for example Rocket Loader and
  email obfuscation).
- Bot and firewall rules must not challenge `/wp-json/aperture/` requests, or
  webhooks and form intake will fail.
- Have the origin restore the visitor IP from trusted Cloudflare addresses, so
  rate limits do not count every visitor as one.
