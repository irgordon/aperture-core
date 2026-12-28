# ADR 0013 · Studio corrections and development baseline

December 28, 2026 · [Previous baseline](0010-baseline-addendum.md) · [Development delivery](0012-build-addendum.md)

## Decision

Use v0.2.4 on schema 1 as the development baseline for v0.3.0 once the patch passes the development gate. The owner authorized a 30-day development artifact. Production, a public release, a migration and upload implementation remain outside this decision.

- A draft edit with an unknown client number must identify the editable field after rollback. Keep the request, title, version and project. Hidden references still require reloading the original record. Stale versions and missing projects remain conflicts.
- Each visible project owns its member page. Preserve the other visible pages and the shared candidate page. Retain the two-query ceiling for membership reads. Ignore the old unscoped page and unknown projects.
- Record owner confirmation only for claim and recovery. Map other supported changes and denials to explicit reasons. Refuse unmapped actions before insertion. Existing receipts remain immutable.
- Keep the introduction short and tell photographers to use sample data only.

## Review of changed data flows

| Boundary | Checks and consequence |
| --- | --- |
| Client ID and title | SEC-001, 002, 005, 013. Authorize the owner and nonce. Parse a canonical integer and bind it in a prepared lookup under the writer lock. Missing clients abort the transaction. Only a bounded escaped value reaches the private correction form. Saving repeats all checks. |
| Member pages | SEC-002, 003, 019. Derive keys from authorized visible rows, bound page numbers, and bind only numeric offsets. Rebuild escaped navigation from known keys. Candidate exclusion still checks every assignment. No query parameter grants access. |
| Audit | SEC-011, 012, 013. Derive the reason from a fixed action map. Keep the actor from the authenticated session. Receipt failure rolls back the change. No submitted reason, client text or credential goes into the reason column. |

## Rollback and next work

Restore the verified v0.2.3 plugin after preserving a matching backup. No data conversion is required. Preserve all receipt rows, including newer reason values. Recheck permissions, assignments and studio settings.

[Storage work](0014-php-reopen.md) is a separate lab decision. Keep the current writer lock, admin startup and schema unchanged. Decide bounded lock waits, route registration, usability before migration and recovery before any schema 2 implementation. Require a separate TypeScript build decision before changing dependency or runtime allowlists.

## Verification

The [development ZIP](evidence/v0.2.4.json) contains 16 runtime files. Its SHA-256 is `69e4394f917f65132697b529d970fb886c6da788e0bc52e69256cd12fd0e899d`. The 34 locked build dependencies are unchanged. No third-party dependency ships in the plugin.

From a clean checkout run `composer validate --strict`, `composer install --no-interaction --prefer-dist --no-scripts`, `composer check` and `python3 .github/ci/package.py`. The package check produces the inventory in dist, compares two clean builds, checks the pinned digest and refuses a modified ZIP. Local PHP 8.4.29 passed coding standards, maximum PHPStan and 71 tests with 194 assertions.

The [WordPress jobs](../../.github/ci/wordpress.sh) require full Git history and Imagick. Run fresh installation and active replacement from the pinned v0.2.3 parent on both engines. Require preserved settings, owner, schema and existing receipt values. Exercise the failed and corrected forms, actor reasons, independent navigation across twenty projects, two membership queries and restore. Use the exact revision’s Actions logs for hosted results. The [manual build](0012-build-addendum.md) rechecks the gate before delivery.

The review above covers the changed data flows. Automated taint analysis and separate owner review remain open for a release. Test data only. A successful development build grants no production approval.
