# ADR 0019 addendum · Private links and file delivery

December 29, 2026 · P0.02 Step 5 · Integrated in [PR #17](https://github.com/irgordon/aperture-core/pull/17) at `39b2a84`

## Link presentation

Only the authorized POST that issues an invitation, creates a release or restores access displays its link. The response has private, no-store and no-referrer headers. Its return URL contains the project and tab. The invitation still goes to the client by email. Subsequent project views show status and the existing replacement controls. Issue another invitation to replace one, or revoke and restore delivery access to issue a fresh release.

The [grant and session rules](0019-portal-binding-addendum.md) still allow reuse of an eligible link. Studio no longer writes, retrieves or deletes link transients. Old ten-minute entries age out under the existing cache policy. Browser history, copied links, third-party mail logs and external cache configuration remain outside this guarantee.

## Files and allowances

Resolve generated storage keys one directory at a time. Reject malformed keys, linked components and existing write destinations. Check each parent before creating a child. Open a readable regular file and compare the device and inode of the checked entry with the open descriptor. Require one link, a positive size and the same canonical path. Proofs, finals and ZIP responses use that descriptor and stop at the verified length.

Build ZIPs from the verified final handles so the archive library cannot reopen a substituted source path at close. Keep the 64 MiB total input limit and create the archive exclusively. Holding handles and buffering entries increases resource use. Large-gallery capacity remains unverified.

After the [request and CSRF checks](0019-client-csrf-addendum.md), verify the release and requested manifest entry, open the file, then make the conditional allowance claim. An unavailable file receives a generic 404 before the claim. A failed claim never streams the file. The file_transfer_started and zip_transfer_started audit reasons record the server's decision to begin sending bytes. A disconnect or read failure after this point can consume an allowance without a completed download.

## Verification and limits

The MacBook fixture used WordPress 7.2, PHP 8.4.29, MariaDB 11.8.10 and PHP 8.3.38 for rejection checks. The original PHP 8.4.27 and MariaDB 11.8.9 fixture was on Linux. The disposable installation now resolves the mail sink through PATH. The cache probe instruments only the temporary WordPress copy and records a flag without the bearer.

| Check | Step 4 reproduced | Step 5 |
| --- | ---: | ---: |
| Installation and HTTP assertions | 206 | 227 |
| Studio PHP syntax | 8 passed | 8 passed |
| PHPCS 3.13.6 with WPCS | 0 errors, 228 warnings | 0 errors, 223 warnings |
| PHPStan 2.4.1 maximum | 787 | 783 |

Neither analyzer added findings by file, method, identifier, message and occurrence count. The fixture checks all three issuance paths, invitation mail, cache writes, subsequent views, invalid keys, linked archive parents and sources, and missing, linked and nonregular media. Successful file and ZIP requests each spend one allowance.

Schema 1.0.0 and its nine tables are unchanged. The host must restrict private storage and its parents to trusted writers. PHP path checks cannot exclude a concurrent directory swap by another local writer. Production filesystem isolation, browser behavior, TLS and live mail remain unverified. Reverting this change requires no data conversion and would restore transient exposure and the earlier charge order. Disable affected delivery operations pending review if those protections cannot be maintained.
