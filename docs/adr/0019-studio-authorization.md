# ADR 0019 · Studio request and administrator authorization

December 29, 2026 · P0.02 Steps 1 and 2 · Integrated with the subsequent addenda in [PR #17](https://github.com/irgordon/aperture-core/pull/17) at `39b2a84`.

## Decision

A studio owner can delegate work on a particular shoot without delegating control of the business. WordPress authenticates accounts. Studio checks the designated owner, capabilities and current assignment on each request. A WordPress administrator who has no Studio role receives no project access merely by holding `manage_options`. This controls the Studio UI and handlers. It cannot isolate data from someone who controls the host, database or plugin code.

### Request boundary

Use `transport` as the canonical audit reason for HTTP refusals. Keep transport enforcement on HTTP entrypoints so activation, CLI and maintenance can run without an HTTP request. Portal dispatch runs before WordPress canonical redirects. Use `is_ssl()` and configure TLS termination in WordPress. The HTTP exception requires explicit opt-in, the local environment, an allowed loopback peer and a loopback Host matching the configured home origin including its effective port.

Require positive evidence of same origin for portal and authenticated Studio form submissions. Compare scheme, host and port. Use Referer only when Origin is absent. A [no-referrer form can send a null Origin](https://fetch.spec.whatwg.org/#append-a-request-origin-header). Accept that case only with no Referer, an exact request authority match and `Sec-Fetch-Site: same-origin`. A same-site sibling fails. Clients that omit all provenance must supply a valid Origin. This check complements nonce verification.

### Administrator actions

Every authenticated callback starts with a fixed action name. The shared guard requires secure transport, POST, request provenance, login and the action's authority. Only then read identifiers needed to verify the submitted WordPress nonce. For revision-bound uploads, [ADR 0020](0020-studio-transactions.md) also requires a scoped project read to derive the nonce action before verification and a locked access check before persistence. Do not infer authority from a submitted user ID, the action text in the URL or an earlier form render.

| Actions | Required authority |
| --- | --- |
| Claim or designate owner | Administrator with `manage_options`, no owner and incomplete setup |
| Identity, storage, finish | Incomplete setup, designated owner, settings capability and `manage_options` |
| Save settings | Designated owner with settings capability |
| Create project, assign staff, publish invite, reopen proofing | Designated owner with project capability |
| Record payment, clear refund hold | Designated owner with project and payment capabilities |
| Upload proof or final | Project capability and owner identity or current assignment |
| Issue, extend or revoke delivery | Project access and delivery capability. Staff also need an explicit delivery grant |
| Restore | Designated owner with project and delivery capabilities |

Activation can designate the owner before the wizard finishes. Requiring an unclaimed site for every step would strand that owner. Allow designation once and keep the remaining configuration steps available only to the designated owner until completion.

Keep `wp_verify_nonce()` visible at each handler so WPCS recognizes verification before payload access. `Security::require_admin_nonce()` accepts only the two valid WordPress tick results. The narrow WPCS annotation in `posted_identifier()` covers the nonce and identifiers needed to construct its scope. Reject noncanonical or overflowing POST IDs. Nonces bind the action and project, plus upload kind and parent proof for finals, or release ID and operation for release management. A nonce may remain valid after unassignment. Check assignment on every use.

### Screen and release boundaries

The early `admin_menu` guard runs before WordPress decides which pages the current user may open. This gives Studio a chance to audit refusals and set headers. The existing SQL assignment predicate applies to both counts and results. Detail rendering rechecks scope. The same generic 403 covers inaccessible and absent projects. Financial controls require the payment authority and owner-only navigation has corresponding URL checks.

A cached issuance form could otherwise recreate access after revocation. Check the current revision again at creation. An active release blocks duplicate creation. When the latest release is revoked, only the explicit owner restore operation for that exact release may create a replacement. Keep the revoked row intact. Missing or unexpected query results fail closed. This check does not serialize concurrent requests. Transactional locking is P0.03 work.

### Denial and evidence

Use a generic no-store response. Return 405 for wrong verbs and 403 for authority, nonce or scope failures. Log a fixed reason and a generic Studio subject. `Security::deny()` rechecks schema compatibility before writing, suppresses database output during the attempt and uses one fixed fallback log message when persistence is unsafe or fails. The fallback contains no request, credential, exception or SQL text. Paused runtime registration remains unchanged.

## Verification

Run the disposable [installation and HTTP suite](../../tests/Integration/studio_install.py) with an official WordPress ZIP, a MariaDB basedir and a separate unsupported PHP executable. The fixture preloads update timestamps because an offline WordPress update warning can send output before an HTTP denial. Use synthetic images and separate logged-in sessions. The original approval workflow closes proof uploads, so test staff proof uploads on a second draft and final uploads on the approved project.

Test environment on December 29, 2026: WordPress 7.2, PHP 8.4.27 and MariaDB 11.8.9. PHP 8.3 is a negative activation fixture only.

All 114 named checks passed, including all 81 Step 1 checks. The suite verified 152 denials in order across three groups and counted 15 additional setup nonce denials. Positive owner tests covered all 15 handlers, including extension, revocation, replacement, partial refund hold clearance and reopening proofing.

| Control | Evidence collected |
| --- | --- |
| AUTH-01 | Normal activation and simulated unclaimed setup, second administrator exclusion, owner configuration, project workflow and explicit reissue after revocation |
| AUTH-02 | Two projects, scoped staff list, proof and final uploads, assignment withdrawal, delivery grant and refusal of a stale create form after revocation |
| AUTH-03 | Subscriber and Contributor each receive denials on all 15 actions and six screen routes |
| AUTH-11 | Missing, altered and unrelated nonces across the 15 actions in eligible states. Additional checks vary the project, parent proof, release and operation |
| AUTH-15 | GET and HEAD rejected for every action, with a 405 and an empty HEAD body |
| AUTH-23 | Ordered reason checks against generic denial events, before and after comparisons of eight business tables and Studio options, plus separate setup audit counts |

The suite uses a temporary, administrator-only WordPress fixture to issue a nonce for the compatibility claim action, which has no current form. It removes that fixture before submission. HTTP tests use local loopback and simulated browser headers. Production TLS, browser behavior, concurrent mutations and host compatibility require separate evidence.

| Tool and scope | Step 1 | Step 2 |
| --- | ---: | ---: |
| PHP syntax across Studio | 8 passed | 8 passed |
| PHP_CodeSniffer 3.13.6, repository Studio rules | 0 errors, 234 warnings | 0 errors, 234 warnings |
| PHPStan 2.4.1 maximum level, PHP 80400 with WordPress stubs | 1,105 | 1,065 |

Compare findings by file, enclosing method, rule identifier, message and count. Neither analyzer reported a new finding under this comparison. Narrowing the release row and removing duplicated guards reduced the maximum-level count. The remaining findings are open engineering debt. The rulesets and schema remain unchanged.

## Portal authorization

The [Step 3 addendum](0019-portal-binding-addendum.md) specifies how sessions retain their original grant and release on schema 1.0.0. The [Step 4 addendum](0019-client-csrf-addendum.md) covers submitted client CSRF tokens. The [Step 5 addendum](0019-private-delivery-addendum.md) covers private link presentation, file containment and allowance claims. The [Step 6 addendum](0019-local-https-addendum.md) records project and category checks, local HTTPS evidence and remaining host validation. The schema verifier and pending-operation pause remain in force.
