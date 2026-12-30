# ADR 0019 addendum · Submitted client CSRF tokens

December 29, 2026 · P0.02 Step 4 · Integrated in [PR #17](https://github.com/irgordon/aperture-core/pull/17) at `39b2a84`

## Decision

A browser can attach cookies automatically when submitting a request. Reading two cookies therefore cannot establish that the client opened a Studio form. Require a value delivered in the authenticated page and returned explicitly with its POST. Keep the [Step 3 grant, session and OTP checks](0019-portal-binding-addendum.md) on schema 1.0.0.

Studio renders native forms for OTP verification, resend, selection with comment, approval, individual download, ZIP download and logout. Each receives one hidden `aperture_csrf` field. There is no portal JavaScript submission path. A caller may instead supply `X-Aperture-CSRF`. Reject a request containing both sources to avoid ambiguous precedence. Never accept a token from a URL or cookie.

## Issuance and compatibility

1. Insert the session with a null verifier. The auto-increment ID is now available.
2. Use the authenticated v1 session secret as the HMAC-SHA256 key and `ap_csrf_v1|<decimal session ID>` as the message. Store SHA-256 of the resulting lowercase hexadecimal string in the session's `csrf_hash`. Require exactly one update matching the new session ID, purpose, token digest, null verifier and unrevoked state.
3. Only then issue any required OTP and the HttpOnly session cookie. Expire the obsolete CSRF cookie at exchange and logout using the shared cookie options. A failed initialization leaves an unusable row for normal retention and issues no cookie.
4. Recompute the form value from the authenticated session on each request. Reject an absent or inconsistent stored verifier before rendering. The page receives only the derived value. Existing Step 3 sessions must reenter through a valid link. Their release-bound links remain usable while eligible.

## Request checks

The initial GET is read-only and uses `Referrer-Policy: no-referrer`. Exchange requires a valid bearer and same-origin POST, then redirects with 303 to a clean URL. No session exists yet to supply a form token.

Dispatch requires POST for mutation actions and validates origin before exchange or authenticated dispatch. Follow [ADR 0019](0019-studio-authorization.md) for scheme, host and port comparisons. A null Origin requires same-origin Fetch Metadata, no Referer and the configured authority. A foreign Origin cannot fall back to Referer.

After authorization, each protected handler reaches the shared form check before writing or claiming a download. Validate exactly 64 lowercase hexadecimal characters. Compare the submitted value's SHA-256 digest to the session verifier using `hash_equals()`.

| Condition | HTTP status | Audit reason |
| --- | ---: | --- |
| GET or HEAD on a mutation or exchange | 405 | `invalid_method` |
| Origin evidence fails | 403 | `invalid_origin` |
| Missing or empty value, including cookie alone | 403 | `csrf_missing` |
| Malformed, conflicting, altered or other session's token | 403 | `csrf_mismatch` |

Use the generic denial body and redacted audit subject. Denial audit records are intentional writes. The test compares all eight business tables and Studio options across each denial group, including OTP attempts, cookies' backing session rows and download counts.

## Verification

All 206 named checks passed, including the 184 Step 3 cases and 22 additional checks. Four groups compared the exact audit sequence for 92 rejected requests. Grouped requests are part of the named checks. A valid file request spent one allowance and the paid ZIP workflow passed.

All eight Studio PHP files passed syntax checks. PHP_CodeSniffer 3.13.6 reported zero errors and 228 warnings. PHPStan 2.4.1 at maximum level reported 787 findings, down from 789. Neither comparison added findings by file, method, rule, message and occurrence count.

The fixture uses WordPress 7.2 on PHP 8.4.27 and MariaDB 11.8.9. HTTP clients exercise real forms with simulated origin headers on the explicitly permitted loopback site. They independently derive expected tokens, verify the stored hashes, submit comments by header, and exercise two sessions on one OTP-protected project. Production TLS and native browser behavior remain unverified.

Two local PHPCS annotations cover the custom session update and reading the verifier itself. The update must conditionally initialize a private database row without caching. Anonymous portal clients use this verifier independently of WordPress admin nonces. The repository rulesets remain unchanged. The [Step 5 addendum](0019-private-delivery-addendum.md) covers private link presentation, file containment and allowance claims.
