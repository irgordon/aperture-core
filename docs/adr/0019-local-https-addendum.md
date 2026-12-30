# ADR 0019 addendum · Project media boundaries and local HTTPS

December 29, 2026 · P0.02 Step 6 · Integrated in [PR #17](https://github.com/irgordon/aperture-core/pull/17) at `39b2a84`

## Decision

At 173688a two disposable tests supplied inconsistent release metadata. A final and an archive under another project inside the same private root were each served and charged once. The fixture controlled the stored keys. It did not establish that a client could change those records.

Require the exact generated parent directory before any lookup or creation. Only positive project IDs and the proofs, finals and archives categories are eligible. The caller supplies the category and the authorized project independently of the stored key. For example, a final for project 1 must have the parent `finals/p1`. A sibling such as `finals/p10`, a nested directory or an original fails. The existing resolver checks the key grammar, canonical equality of each parent and file, and rejects symbolic links. The [Step 5 descriptor checks](0019-private-delivery-addendum.md) still apply.

- Proofs use the current project's proof row and proofs directory. Derivative writes use the category chosen by the renderer.
- Individual downloads require the final row for the authorized project, revision and asset ID. Its derivative key must exactly match the frozen manifest entry. Even matching keys must pass the finals directory check.
- Archive downloads require the release's project to match the authorized project. ZIP construction opens each source under finals and creates its destination under archives for that project.

A row or manifest mismatch records `manifest_mismatch`. A refused file open records `storage_containment_denied`. Both return a generic 404 before a download claim. No transfer-start receipt is written. The canonical HTTP transport denial reason remains `transport`.

No schema or data migration is required. Previously inconsistent metadata may now block delivery. Investigate the affected records before issuing a replacement. Reverting the scope checks would restore the cross-project exposure. Keep affected downloads paused if rollback is necessary.

## Verification

The [disposable suite](../../tests/Integration/studio_install.py) passed all 258 assertions across AUTH-01 through AUTH-24 on WordPress 7.2, PHP 8.4.29 and MariaDB 11.8.10. PHP 8.3.38 exercised installation refusal. The schema remains 1.0.0 with nine tables.

The tests change synthetic metadata and restore it without resetting allowances or deleting receipts. They cover disagreement between the manifest and asset, matching wrong-project keys, project 1 versus 10, incorrect categories, invalid scopes, proof reads and archive creation. Each refused download leaves the counter at zero with one denial. Two authorized transfers spend one allowance each. An insert failure forced by a disposable MariaDB trigger still produced generic 403 and 405 responses, two redacted fallback entries and unchanged business state.

| Studio check | 175bce0 | 173688a | Step 6 |
| --- | ---: | ---: | ---: |
| PHPCS 3.13.6 errors | 0 | 0 | 0 |
| PHPCS warnings | 234 | 223 | 223 |
| PHPStan 2.4.1 maximum | 1,108 | 783 | 776 |

The repository rulesets and WordPress stubs were unchanged. Neither comparison added findings by file, enclosing method, identifier, message and count. All eight PHP files and the Studio admin JavaScript passed syntax checks.

## Local browser evidence and remaining gates

At 173688a Caddy served the local site with trusted TLS and PHP-FPM 8.4.29. The loopback HTTP exception was undefined. Caddy redirected HTTP with 308. Direct plain-HTTP FastCGI checks on portal, proof, file, ZIP and administrator requests returned generic 403 responses without cookies and with unchanged business table counts. Owner setup used storage outside the web root. Re-entry into each completed step was denied and audited. A separate temporary HTTPS installation denied a second administrator.

After the correction, isolated Edge 159 profiles repeated the positive workflow on https://aperture.test using a new synthetic project. Mailpit supplied the invitation and OTPs. Native invitation and delivery POSTs sent a null Origin, same-origin Fetch Metadata and no Referer. Both exchanged with 303 and Secure, HttpOnly, SameSite=Lax v1 cookies. The browser rendered the 1,800 px proof, submitted a selection, comment and approval, then downloaded a JPEG and matching ZIP after the test payment. Revocation blocked both retries. The final database check confirmed two allowances spent and no link transients.

Local testing covers this Mac. P4/P5 still require verification of production TLS termination, proxy trust, cache isolation, browser coverage, live mail and the target storage permissions. The host must prevent untrusted writers from replacing directories during operations.
