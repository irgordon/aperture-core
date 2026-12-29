# ADR 0016: Studio installation and integrity

Status: Owner approved on 2026-12-29; implementation candidate, not release authorization.
Baseline: development/studio at 8a1a04b4d392ca068fa9f1911e142fa524c0321d.
Scope: p0/studio-install-integrity, proposed PR 01. Main remains untouched.

## Decision

Use a read-only compatibility inspection on activation, plugins_loaded, Health and destructive uninstall. Reject legacy-only table names and options, an active legacy entry point, unrecognized or absent versions alongside existing tables/options, missing tables, incorrect engine, unexpected columns or defaults, incorrect indexes, and a pending-install marker. Never repair or migrate during ordinary boot. Destructive uninstall requires a verified current Studio schema as well as the existing purge confirmation.

A fresh install holds a site-specific database lock and writes a pending marker before DDL. The fixed schema manifest defines both creation and verification. The nine InnoDB tables are verified before settings and version are persisted. Clear the pending marker only after successful completion. An interruption is a deliberate fail-closed condition: preserve all state for an operator-directed recovery rather than assuming incomplete tables are safe. There is no automatic recovery, legacy migration, or destructive cleanup in this increment. A failed table creation leaves the version unset. A failure clearing the pending marker after version persistence still pauses runtime.

Require PHP 8.4.0 or later for Studio. PHP 8.3 and earlier are explicitly unsupported; activation and runtime must refuse them. The owner superseded the original 8.3 floor on 2026-12-29. GD JPEG/PNG codecs are required because the existing renderer uses GD for those formats. Imagick TIFF/JPEG support is optional; TIFF is refused when unavailable. Fileinfo and ZipArchive are required. No upload, pixel or archive budget changes. The Health status uses the same checks.

Security gates: SEC-003, SEC-014, SEC-018; preserve stored data and the existing proof-to-delivery behavior. Uncached database metadata inspection is intentional; measure its hosting cost in a later increment. No production deployment, migration, source publication, or destructive data operation is authorized.

## Locked sequence

1. Installation and schema integrity (this PR).
2. Authorization, CSRF, HTTPS and explicit session/grant/release binding.
3. Transactional business operations, owner claims and cleanup.
4. Repository-standard static compliance and hosted CI regression.
5. Explicit legacy migration, preservation and recovery.
6. Professional image capacity and background gallery delivery.

Do not introduce work from later stages into this increment. Keep maximum PHPStan and the repository PHPCS rules unchanged. Mandatory FAIL or UNKNOWN remains a release block.

## Verification

Run with disposable loopback MariaDB, PHP 8.4 or newer, WordPress 7.2 ZIP (SHA-256 1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7), existing integration lab dependencies and synthetic fixtures only.

The HTTP test runner uses Python test-environment packages httpx 0.28.1, lxml 6.1.1, Pillow 13.0.0, numpy 2.3.5, playwright 1.62.0. These are not plugin dependencies. No Composer dependency or workflow changes; use a disposable already-provisioned environment. Formal hosted CI integration remains stage 04.

```sh
python tests/Integration/studio_install.py --wordpress /path/to/wordpress-7.2.zip
# For a separately extracted MariaDB installation, specify --db-basedir /path/to/usr.
find studio -name '*.php' -exec php -l '{}' \;
vendor/bin/phpcs --standard=docs/engineering/studio-phpcs.xml studio
vendor/bin/phpstan analyse --configuration=docs/engineering/studio-phpstan.neon --no-progress --error-format=json studio
```

The Studio PHPStan profile sets max, phpVersion 80400, and WordPress stubs. The historical local analysis used the former 80300 target with explicit Studio and stub paths. Local syntax and JavaScript syntax checks are separate. Test runner uses HTTP forms and direct SQL assertions, not browser UI interaction. It uses WordPress activation API with unchanged candidate source files, not dashboard ZIP installation.

The Studio-specific development profiles target PHP 8.4, with maximum PHPStan and the same PHPCS sniffs. Legacy root tooling remains isolated; the hosted Studio CI and Composer alignment belong to stage 04. Test the minimum supported runtime natively and confirm rejection below it.

### Historical local evidence (9b6043f, before the PHP floor revision)

- Native PHP 8.4.27, WordPress 7.2, MariaDB 11.8.9: 48 passing assertions.
- PHP 8.3 native execution was unavailable. This compatibility gate is now retired; negative rejection and fresh PHP 8.4+ regression evidence are required for the revised candidate.
- PHPCS: zero errors, 234 warnings (baseline 2 errors, 222 warnings). Warnings still open. Schema metadata uses intentional direct uncached queries; no ruleset changes.
- PHPStan maximum: 1,108 findings (baseline 1,115); FAIL. Full remediation remains stage 04. No baseline suppression was introduced.
- No changes to root v0.3.0 runtime or CI. No live customer data or mail.
- Legacy fixtures represent incompatible populated shared and exclusive tables and legacy options, not a full installation of each prior release. Rehearsal of actual legacy versions remains a migration gate.
- The DDL fault probe denies CREATE before the first table; the pending marker and missing/unknown/drifted schema tests verify refusal. Interruption between individual DDL statements has not been fault-injected.

### PHPStan categorized snapshot

| Identifier | Findings |
| --- | ---: |
| cast.int | 273 |
| property.nonObject | 222 |
| cast.string | 182 |
| method.nonObject | 151 |
| property.notFound | 126 |
| argument.type | 68 |
| missingType.iterableValue | 17 |
| constant.notFound | 15 |
| binaryOp.invalid | 14 |
| foreach.nonIterable | 13 |
| return.type | 12 |
| offsetAccess.nonOffsetAccessible | 7 |
| function.alreadyNarrowedType | 4 |
| notIdentical.alwaysFalse | 2 |
| notIdentical.alwaysTrue | 1 |
| preInc.type | 1 |

### Native HTTP and installation assertions

- PASS Missing GD JPEG encoder blocks activation
- PASS Codec failure writes no Studio tables
- PASS Legacy activation refused
- PASS Legacy tables, rows, plugin options, roles and capabilities unchanged by activation
- PASS Legacy active runtime registers no portal, mutation or cron handlers: 'PAUSED'
- PASS Legacy forced purge preserves all sampled data, permissions and storage
- PASS Unmarked shared table refused without mutation
- PASS Denied DDL cannot report successful activation
- PASS DDL failure leaves version unset
- PASS DDL failure records pending marker
- PASS Interrupted install refuses automatic retry
- PASS Native clean activation: ACTIVE
- PASS Nine plugin tables created
- PASS Schema marker written
- PASS All nine table definitions and indexes verified
- PASS Pending marker cleared after completion
- PASS Drifted index prevents active runtime registration
- PASS Drifted index prevents installation repair
- PASS Drifted column prevents active runtime registration
- PASS Unknown version prevents active runtime registration
- PASS Unknown version not overwritten
- PASS Test JPEG >3 MiB: 6.26 MiB
- PASS Owner login
- PASS Onboarding private root created
- PASS Onboarding completes
- PASS Create project and client
- PASS Upload and generate proof
- PASS Proof derivative maximum dimension 1800px
- PASS Publish invitation
- PASS GET invitation creates no session
- PASS Client exchanges invitation for session
- PASS Client sees proof
- PASS Authenticated proof stream
- PASS Anonymous proof denied
- PASS Client selects photo
- PASS Client approval snapshot and price
- PASS Match approved proof to final
- PASS Release blocked before payment
- PASS Record manual payment
- PASS Gallery released
- PASS Download link produced
- PASS Authenticated ZIP delivery
- PASS ZIP contains exactly the approved final
- PASS Revoke release
- PASS Revoked session cannot access ZIP form
- PASS Revoked download request denied
- PASS Repeat activation succeeds
- PASS Repeat activation preserves populated business records

### Historical reviewed runtime blob identities

- `studio/aperture.php`: `185f278285415ae4f1aa4d96449d714537ead5e0`
- `studio/includes/class-admin.php`: `4fb6fd66fbe76b8759ce31620ed372a2ef2c2fd4`
- `studio/includes/class-media.php`: `3b7f2608eb4f60334860522570de4f5a48339029`
- `studio/includes/class-schema.php`: `9cc11a7448eed51d1ee64dc392d60bc01cc678ad`
- `studio/uninstall.php`: `3f7aa0d2ea8c110fcf54fde304bcf31116626494`
