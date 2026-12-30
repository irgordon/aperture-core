# ADR 0007 · WordPress 7.2 minimum in Aperture Core 0.2.1

**December 27, 2026 · Owner decision · Schema 1**

## Decision

The owner selected 0.2.1 for the move to WordPress 7.2 or newer. That decision applied to that build only. It supersedes the archived compatibility candidate. The [one-time pre-1.0 exception](../adr/0009-release-addendum.md#one-time-pre-10-exception) applies only to this WordPress transition. PHP stays at 8.3 or newer, multisite remains unsupported and the general major-version rule remains in force.

Use the version header and startup guard to refuse older sites before studio classes load. The [compatibility check](../../scripts/verify-release.py) must reject an inconsistent package. Keep the source tests, stubs and coding standard aligned. This decision carries forward the [encoding fix](0004-encoding-addendum.md) and the accepted [schema](0004-schema.md#schema-1). A warning about limited character support on Health must never rewrite data.

The [0.3.0 upload design](0006-private-uploads.md#owner-decision) received separate design approval. The [earlier roadmap](https://github.com/irgordon/aperture-core/blob/c1d65df31c4fe22b1113254eacbf1c8da95bf6c3/docs/product/ROADMAP.md#path-to-100) records the legacy release sequence. This decision applied to 0.2.1. Schema 2, implementation, acceptance, publication and deployment remain outside this decision.

## Upgrade and recovery

Preserve a verified backup of WordPress, configuration, the database and files together. Update WordPress first on an isolated copy. Confirm compatible PHP and single-site operation. Replace the plugin, check Health and confirm the original owner, client names and staff access. Stop on a mismatch. Retain the original site snapshot for recovery. Restoring the matching previous plugin on the supported core does not require reversing a schema migration. Do not downgrade WordPress or edit the schema marker.

## Verification

The [evidence file](evidence/v0.2.1.json) records the runtime checksum, locked tools, database scenarios and browser results. Use the [source checks](../wiki/readme.md#check-the-build) and the [integration fixtures](../wiki/UNIT-TESTS.md#integration-fixtures) on disposable sites.

| Check | Observed result |
| --- | --- |
| Locked PHP checks | PHP 8.3.38 and 8.6.1 each passed Composer validation, syntax and PHPCS for 20 files with zero errors or warnings, PHPStan at maximum level and PHPUnit 12.5.51 with 20 tests and 92 assertions. No failed or skipped tests. |
| Installation | WordPress 7.2, each PHP version and both MySQL 8.4.13 and MariaDB 11.8.9. Each combination passed a fresh activation with `latin1` and blank collation and a fresh activation with both settings omitted. All eight runs verified schema 1, four studio tables and the fresh options table collation. |
| Below the minimum | On WordPress 7.2, simulate 7.1.99 using the core test override and the plugin’s runtime input. Core returned `plugin_wp_incompatible`. The runtime named 7.2, left the schema class unloaded and created no schema marker or tables. No older core installation is claimed. |
| UTF-8 upgrade | A synthetic client name with accented Latin and Japanese characters matched exactly after replacement on MySQL and MariaDB. |
| Browser, fresh | WordPress 7.2, PHP 8.6.1 and MariaDB. 64 of 64 passed. Health displayed the owner-only `latin1` warning. |
| Browser, upgrade | WordPress 7.2, PHP 8.3.38 and MariaDB. 64 of 64 passed. WordPress replaced the active plugin and Health showed no limited-character warning on `utf8mb4`. |
| Packaging | The 13 installed files matched the ZIP on each site. Two clean builds matched the candidate. The source archive includes the dependency lock, tests and decision records. The installable ZIP contains the runtime and license. |

The SHA-256 of `aperture-core-0.2.1.zip` is `7b94321633f52f8f4140daa9075b618b153f0466155f89b42b36c67ce079134a`.

### Independent review of 0.2.1

The reviewer reported clean PHPCS and maximum-level PHPStan results, 20 tests and 92 assertions on PHPUnit 9.6, and a rebuilt installable ZIP matching the recorded checksum. On WordPress 7.2 with PHP 8.3, the existing owner retained a client and could continue setup. The reviewer reported that staff saves, GET requests, invalid tokens, blank names and invalid email addresses were refused. Quotes and multilingual input displayed correctly. Script markup did not survive the check.

On an unsupported WordPress installation the reviewer observed the upgrade notice, blocked access and refusal to reactivate. The client record remained intact. This was a refusal check only. The reviewer did not repeat the browser walkthrough, empty-collation fixture or PHP 8.6 checks. The [project evidence](evidence/v0.2.1.json) records the separate locked runs.

The follow-up changes affect documentation only. They align the roadmap with the minor release rule and identify the [encoding addendum](0004-encoding-addendum.md) by filename. The installable ZIP and schema are unchanged.

### Historical comparison

The original 0.1.1 plugin is deprecated. It served only as an archived control and the starting point for replacement. The dedicated activation test also passed on that unchanged control in four cases on WordPress 7.2 with PHP 8.6.1, spanning both database engines and both blank-setting configurations. The original source had only a post-activation table comparison. The active source retains that check and adds the explicit activation precondition.

### Verification limits

Both browser runs exercised [studio onboarding](0008-studio-onboarding.md#verification) on local sites with synthetic accounts. WordPress could not reach its public update service in this test environment. External updates and email delivery were outside these checks. The lower-version refusal used the WordPress test override.

The original [OP-1 closure](0004-schema.md#historical-op-1-closure) remains historical. This pass did not repeat destructive migration interruptions, force connection loss or rehearse the full backup restore. The [publication caveats](0005-source-and-documentation.md#consequences-and-distribution) stand. No upload tests, publication or production deployment took place.
