# Changelog

## 0.2.4 · December 28, 2026

- Fixed client ID feedback and independent member paging. Corrected audit reasons and clarified test-only use. [Development baseline](docs/adr/0013-studio-patch.md) · [PHP storage experiment](docs/adr/0014-php-reopen.md)

## Development builds · December 28, 2026

- Added [manual, verified plugin downloads](docs/adr/0012-build-addendum.md) for development.

## GitHub development · December 27, 2026

- Added [automated checks and build evidence](docs/adr/0012-development-ci.md). The installable plugin is unchanged.

## Development started · 0.3.0 · December 27, 2026

- Added [private file and TIFF experiments](docs/adr/0011-verification-addendum.md). Uploads remain unavailable pending host and export checks.

## Development baseline · December 27, 2026

- The owner adopted [v0.2.3 as the starting point for v0.3.0](docs/adr/0010-baseline-addendum.md). Uploads remain design only.

## 0.2.3 · Engineering stabilization · December 27, 2026

- Require explicit setup recovery, reduce repeated database work and improve save and correction messages.
- Retain repeatable security and recovery checks. See the [decision](docs/adr/0010-stabilization.md) and [verification](docs/adr/0010-verification-addendum.md).

## Design approval · 0.3.0 · December 27, 2026

The owner approved the amended [private upload design](docs/adr/0006-private-uploads.md#owner-decision) only. This design was approved against 0.2.1 on schema 1. Prototypes, implementation, testing, migration and distribution require separate authorization.

- Added the [pre-implementation security assessment](docs/adr/0009-assessment-addendum.md), [20 security invariants](docs/governance/SECURITY.md#mandatory-security-invariants) and [evidence requirements](docs/engineering/SECURITY-GATES.md). Aligned the coding standard’s security section with strict validation. This documentation revision changes no runtime behavior, tests, schema, dependencies or installable ZIP.
- Defined the completion request and response fields, replay handling and rejection of empty files. The file limit is fixed at 200 MB and may only be lowered.
- Defined recovery when schema 2 is saved before the migration marker clears. Daily cleanup can record an exhausted step as rejected without running validation.
- Put the private file opening prototype alongside the TIFF export comparison before any new table work. UP-1, UP-2 and OP-2 remain open.

## 0.2.2 · Security hardening · December 27, 2026

- Reject malformed identifiers, versions, commands, request IDs and contact data before text cleanup. Check saved studio details before displaying them.
- Reject stale contact forms. Save changed studio details and a private receipt together. Coalesce repeated authorization denials. Bound the member list and page eligible helpers.
- Added [security regressions](docs/wiki/UNIT-TESTS.md), [release evidence](docs/adr/0009-release-addendum.md) and a [decision record](docs/adr/0009-security-hardening.md). No schema, public API, dependency or runtime minimum change.
- Moved release rules and historical context to the addenda. The [wiki](docs/wiki/readme.md) is the maintainer entry point. This is a development build. Upload authorization remains separate.

## 0.2.1 · WordPress compatibility and studio onboarding · December 27, 2026

**Breaking change.** WordPress 6.5 support has ended. WordPress **7.2 or newer** is required. Back up the site and update WordPress before replacing Aperture Core. PHP 8.3 remains the minimum. See the [one-time pre-1.0 exception](docs/adr/0009-release-addendum.md#one-time-pre-10-exception).

- Recorded the [independent review](docs/adr/0007-wordpress-minimum.md#independent-review-of-021) and renamed the [encoding addendum](docs/adr/0004-encoding-addendum.md). The [roadmap](docs/product/ROADMAP.md) now targets 0.3.0 for uploads, 0.4.0 for proofs and 0.10.0 for release preparation. The installable ZIP is unchanged by this documentation update.
- Added [studio onboarding](docs/adr/0008-studio-onboarding.md) after owner confirmation. The owner can save the studio name and support email, review both on Projects and change them in Studio Settings. Existing studios can continue setup without losing access to projects.
- Applied [ADR 0007](docs/adr/0007-wordpress-minimum.md) to the plugin header, activation and startup checks, administrator notice, PHPCS, WordPress stubs and package verification.
- Added an owner-only Health warning for `latin1` and an [activation regression](docs/wiki/UNIT-TESTS.md#integration-fixtures) for blank collations. Schema 1 is unchanged.
- Moved the WordPress 6.5 packages, test records and superseded development patch into the project archive. The earlier OP-1 approval remains specific to 0.1.0. [Publication caveats](docs/adr/0005-source-and-documentation.md#consequences-and-distribution) still apply.

## 0.2.0 · Design proposal only · December 27, 2026

- Drafted [ADR 0006](docs/adr/0006-private-uploads.md) for private local storage, resumable transfer and validation. The revision covers bounded validation attempts, trusted deployment links, host decoder policy, daily cleanup and opaque image references.
- This planning number never identified an installable build. The later 0.3.0 design decision supersedes this proposal. TIFF preview handling still needs representative exports. UP-1, UP-2 and OP-2 remain open.

## 0.1.1 · Deprecated · December 27, 2026

Superseded by 0.2.1. Retained only as an archived upgrade reference. Refer to the wiki for the active development build.

- Fixed activation when WordPress leaves its character set or collation blank. Setup resolves the missing values before creating or verifying tables. Existing records and schema version 1 stay in place.
- Added separate guidance for unresolved settings and a mismatch with existing tables. See the [studio guide](docs/wiki/STUDIO-GUIDE.md#retry-an-interrupted-installation).
- Recorded the [database and browser checks](docs/adr/0004-encoding-addendum.md) and locked test results in the archive. The owner’s OP-1 decision applies to 0.1.0.

## 0.1.0 · Development build · December 26, 2026

**December 27, 2026.** The owner accepted 0.1.0 as the [development baseline](docs/adr/0004-schema.md#historical-development-baseline--december-27-2026). The owner subsequently approved [OP-1 closure](docs/adr/0004-schema.md#historical-op-1-closure) after MySQL verification, populated ZIP replacement, ten migration disconnects and a full test restore. The [publication caveats](docs/adr/0005-source-and-documentation.md#consequences-and-distribution) still apply.

- Implemented [ADR 0004](docs/adr/0004-schema.md). Added four studio tables, version checks, a site writer lock and restartable setup. Updates preserve existing ownership and role grants.
- Added client and draft editing, project assignments, restricted staff views and owner-only activity. A save and its audit entry commit together. Retrying the same change returns its original result.
- Added resumable first designation and confirmation of trusted recovery for the original owner. Ownership transfer remains outside this build.
- Added four focused [unit tests](docs/wiki/UNIT-TESTS.md) and extended the existing WordPress walkthrough. See the [verification results](docs/adr/0004-schema.md#historical-op-1-closure). AC-1 and AC-2 stayed open for later phases. See the [current roadmap](docs/product/ROADMAP.md).
- Moved setup instructions, the [PHP reference](docs/wiki/SYMBOLS.md) and [unit test summaries](docs/wiki/UNIT-TESTS.md) into the [wiki](docs/wiki/readme.md). The root README introduces the studio and links to the project documents.
- Established [minimal PHPDoc](docs/engineering/CODING_STYLE.md#minimal-phpdoc) for PHP files, classes, functions and methods. The PHPCS ruleset stays unchanged.
- Adopted [BSD 3-Clause](LICENSE) for the project's own source going forward. [ADR 0005](docs/adr/0005-source-and-documentation.md) records the scope and documentation policy. The archived 0.0.2 packages keep their original licenses and checksums.

## 0.0.2 · December 26, 2026

- Fixed reactivation when the Studio Staff role has additional capabilities. Existing grants are preserved. Missing or disabled required permissions are named in the activation error.
- Added owner-only Health diagnostics for extra enabled permissions and missing requirements. A role-wide delivery capability alone cannot stand in for an individual delivery grant.
- Added role regression tests and a WordPress ZIP replacement test. See [ADR 0003](docs/adr/0003-staff-role.md).
- Selected GPL-2.0-or-later for this build and included LICENSE in both packages. Documented manual updates. The [implementation guide](docs/engineering/IMPLEMENTATION.md#notify) tracks the current update notice milestone.

No database migration or staff role reset is needed.

## 0.0.1 · December 26, 2026

First installable development build for a single WordPress site.

- Added startup checks, an explicit one-time owner designation and the Studio Staff role.
- Added permission checks and separate owner and staff Projects views. The owner can inspect runtime requirements in Health.
- Added PHPUnit, the supplied PHPCS ruleset, PHPStan, a browser walkthrough and a repeatable plugin ZIP build.
- Recorded decisions, test outcomes and limits in [ADR 0002](docs/adr/0002-foundation.md). No complete product acceptance criterion closes at this stage.

The owner option, account grants and staff role survive deactivation. Ownership recovery, real projects and client workflows remain outside this version.

## 2026-12-26 • Single-studio design revision

This entry records documentation changes. It does not designate a plugin release.

### Changed

- Defined one WordPress installation, one owner and optional staff with project assignments. Clients use invitations.
- Made release a deliberate decision. A payment can make a project eligible for release without publishing it.
- Kept local storage and S3 with CloudFront as alternatives. Preserved Stripe, PayPal and recorded offline payments.
- Defined a single maintainer review process and manual installation from GitHub Releases or the owner's website.
- Separated the current deployment target from the existing compatibility minimums.
- Moved project documents and the PHP ruleset under `docs/`. Added a root guide and explicit instructions for locating the ruleset.

### Added

- [Single-studio decision record](docs/adr/0001-single-studio.md), including consequences and recovery.
- [Acceptance criteria](docs/product/PRD.md) for solo operation, staff access, delivery, updates and recovery.
- [Release and recovery checks](docs/engineering/IMPLEMENTATION.md) for the owner.

No application code, database, credentials or live site changed.
