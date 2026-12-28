# ADR 0003 addendum · Historical verification

**December 26, 2026 · Archived review**

The reviewed plugin preserved the edited Studio Staff role and continued to deny staff access to Health. The source rebuilt to the exact ZIP described in the independent report. No finding requires a code change for this milestone. The two original archives remain unchanged.

## One reporting discrepancy

Line 19 of the supplied verification report records 32 packages installed. The source lockfile lists 34 development packages and zero production packages. Composer listed all 34 locked packages, and the installed inventory matched all 34 names, versions and distribution references. The reviewer’s install log was not included, so the reason for the different count remains unresolved. An installation operation count and a complete dependency inventory can differ.

Use the following wording in the release record.

> The lockfile contains 34 development packages. The release workspace matched all 34. The independent reviewer reported 32 package installations on PHP 8.4.28. The raw installation log was unavailable.

Keep the original report intact. In future verification runs, save the install log and the output of both `composer show --locked --format=json` and `composer show --format=json`.

## Archived verification

The project archive retains the original verification report, source, runtime, checksums and full environment records for 0.0.2. Use them together for a historical review. The [license decision](0005-source-and-documentation.md) preserves their original terms.
