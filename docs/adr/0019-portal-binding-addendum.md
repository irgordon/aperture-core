# ADR 0019 addendum · Client sessions and delivery access

December 29, 2026 · P0.02 Step 3 · Integrated in [PR #17](https://github.com/irgordon/aperture-core/pull/17) at `39b2a84`

Extends [Studio request and administrator authorization](0019-studio-authorization.md). Schema 1.0.0 has nine tables. A token row identifies its project and client, but has no parent grant or release column. Two grants on one project can exist at the same time. Their timestamps cannot establish which grant the client presented.

## Which link opens which files

A client who opens an invitation can view current proofs and submit selections and approval for that project and round. A client who opens a delivery link can download only the finals and ZIP for its release. Each browser cookie identifies one session. Opening another link and completing exchange replaces that cookie.

| Credential | Presented value | Stored SHA-256 input |
| --- | --- | --- |
| Invitation | Existing 64-character lowercase hex secret | Unchanged secret |
| Delivery | `secret.release_id` | `ap_dl_v1\|secret\|release_id` |
| Session | `v1.secret.grant_id.purpose.release_id` | `ap_sess_v1\|secret\|grant_id\|purpose\|release_id` |

Use independent 32-byte random secrets encoded as lowercase hex. Reject unknown versions, extra fields, overflow and noncanonical decimal IDs. Only an invitation session uses release ID zero. The digest covers the identifiers and purpose so editing a cookie cannot transfer authority. Look up the exact token purpose and compare the digest with `hash_equals()`.

The link landing performs read-only eligibility checks. Invalid links share a generic 404 response. This avoids writing audit rows on link previews. A POST exchange rechecks eligibility, audits rejection and redirects successful exchanges with 303 to a clean URL. A redirect cannot erase existing browser history. Set and clear cookies with the same path, domain, HttpOnly, SameSite Lax and transport policy. Only the explicitly configured local HTTP fixture omits Secure.

On every authenticated request, load the session and its originating grant by ID, purpose, project and client. Both must be unexpired, unconsumed and unrevoked. Verify the project still belongs to that client, the client has no erasure timestamp and the project permits the grant. Sessions expire at the earliest of 14 days, grant expiry and applicable release expiry. Logout revokes that session. Exchange leaves invitations and delivery grants reusable.

Check the latest release for the current project and proofing revision before accepting its ID. Require released project status, matching approval, remaining allowance and an unexpired, unrevoked release. Reject a disabled latest release without falling back to an older row. Check again before spending an allowance. Require the posted release ID and verify individual files against the manifest. Proof and selection lookups include project, revision and proof kind. Missing, foreign and stale proof IDs receive the same 404.

## Two devices verifying one client

For OTP rows only, store SHA-256 of `ap_otp_owner_v1|session_id` in `csrf_hash`. This temporary use preserves the OTP purpose and the existing client-wide privacy revocation query. Session rows retain their CSRF meaning. The challenge digest covers the six-digit code and session token digest. Lookups and resend revocation include the owner digest, project, client and purpose. Resend and verification rate limits include the session ID.

While verification is pending, the client may see the code prompt, verify, resend or log out. Each wrong attempt conditionally increments the live challenge counter up to five. Correct verification requires exactly one consumed challenge row and exactly one promoted session row. A failed promotion leaves the code spent and access denied. These are separate guarded writes. A client can request a fresh code. Simultaneous database races remain outside the interleaved device test.

## Privacy and compatibility

The registered WordPress eraser already revokes every token purpose by client ID. Its retained-record query supplied table names before the project IDs expected by the SQL placeholders. MariaDB consequently received a numeric table name. Count approvals and payments independently through the client's projects using fixed placeholders. Separate counts avoid multiplying rows for projects with multiple payments.

Old session cookies and unbound delivery links cannot establish their original authority. Reject them. Reopen a valid invitation or use the owner's revoke and restore workflow to issue a new delivery. Review outstanding deliveries before deployment. The [Step 4 addendum](0019-client-csrf-addendum.md) governs submitted form tokens. The [Step 5 addendum](0019-private-delivery-addendum.md) covers private link presentation, file containment and allowance claims.

## Local verification

Use the existing disposable WordPress 7.2 HTTP suite with PHP 8.4.27 and MariaDB 11.8.9. It captures synthetic mail through WordPress and uses two separate cookie jars. AUTH-04 and AUTH-06 exercise project and revision boundaries. AUTH-07 through AUTH-10 and AUTH-20 exercise purpose, release replacement, lifecycle, isolated challenges and withdrawal. The fixture explicitly re-enables the first grant to test release identity independently of grant revocation. The eraser must report only the second client's retained approval and deny both devices. No production host, live SMTP, browser or real TLS termination is exercised.

All 184 named checks passed, including the 114 Step 2 cases and 70 additional checks. The revoked-session case now requires a 403 and absence of the ZIP form. The positive gallery, approval, payment, ZIP and reactivation cases still run. PHP 8.3 serves only as a negative installation fixture.

All eight PHP files passed syntax validation. PHP_CodeSniffer 3.13.6 reported zero errors and 228 warnings, down from 234. PHPStan 2.4.1 at maximum level reported 789 findings, down from 1,065. Compare by file, method, rule, message and occurrence count. Neither analyzer introduced new findings. Explicit session context types and checked database results narrowed the portal values. Both rulesets remain unchanged. The remaining findings are open.
