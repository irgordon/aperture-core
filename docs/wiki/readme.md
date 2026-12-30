# Aperture Core wiki

**Studio 1.0.0 · P0.03 review.** [PR #18](https://github.com/irgordon/aperture-core/pull/18) uses the nine-table Studio schema. [ADR 0020](../adr/0020-studio-transactions.md) records local checks and the six unknown production host dimensions. The [1.1.0 migration proposal](../adr/ADR-0018.md) awaits owner approval. No production deployment or schema upgrade is authorized.

## For photographers

[Set up a test studio](STUDIO-GUIDE.md) and check the [current milestone](../product/ROADMAP.md). Use sample information only.

| I want to understand | Start here |
| --- | --- |
| Save the studio name and support email | [Studio setup](STUDIO-GUIDE.md#set-up-your-studio) |
| Who can see studio information | [Access and security](../governance/SECURITY.md) |
| What a full client job involves | [Studio workflows and acceptance criteria](../product/PRD.md) |
| What each version covers | [Changelog](../../CHANGELOG.md) and [roadmap](../product/ROADMAP.md) |
| Who approves changes and releases | [Governance](../governance/GOVERNANCE.md) |
| How this source is licensed | [BSD 3-Clause](../../LICENSE) |

## For maintainers

| Task | Start here |
| --- | --- |
| Check the current build | [Integration tests and FPM races](UNIT-TESTS.md#studio-transaction-races) and [security gates](../engineering/SECURITY-GATES.md) |
| Plan a change | [Contributor instructions](../governance/AGENTS.md), [coding style](../engineering/CODING_STYLE.md) and [governance](../governance/GOVERNANCE.md) |
| Trace a request | [Runtime reference](SYMBOLS.md#studio-transaction-boundary), [architecture](../architecture/ARCHITECTURE.md) and [operations](../engineering/IMPLEMENTATION.md) |
| Review a proposed migration | [ADR 0018](../adr/ADR-0018.md) and [DDL, recovery and MIG-01–MIG-14](../adr/SCHEMA_EVOLUTION_SPEC.md) |

### Check the build

Use the [Studio entry point](../../studio/aperture.php), [Studio PHPCS rules](../engineering/studio-phpcs.xml) and [maximum-level PHPStan configuration](../engineering/studio-phpstan.neon). Follow the [verification instructions](../engineering/IMPLEMENTATION.md#6-verification). The 260 common integration checks and 66 additional FPM checks total 326. The Edge walkthrough over trusted local TLS was separate.

ADRs 0001–0015, the [0.3.0 upload lab](UPLOADS.md) and older evidence describe earlier work. The [MacBook handoff](../handoff/Aperture-Studio-Handoff.md) stops at P0.02 Step 4. Use the records from 0016 onward for Studio installation, authorization and transaction decisions.

## Decision records

| Record | Subject |
| --- | --- |
| [0001](../adr/0001-single-studio.md) | One photographer, one WordPress site and optional staff |
| [0002](../adr/0002-foundation.md) | Compatibility, initial owner selection and access checks |
| [0003](../adr/0003-staff-role.md) | Preserve staff role edits and report differences |
| [0004](../adr/0004-schema.md) | Schema 1, owner recovery and historical acceptance |
| [0004 addendum](../adr/0004-encoding-addendum.md) | Database encoding and activation checks |
| [0004 assignment cleanup addendum](../adr/0004-assignment-cleanup-addendum.md) | Deleted WordPress accounts and project assignment cleanup in 0.2.6 |
| [0005](../adr/0005-source-and-documentation.md) | Source licensing and where to maintain explanations and evidence |
| [0006](../adr/0006-private-uploads.md) | Private uploads and validation for 0.3.0, design approval only |
| [0006 schema addendum](../adr/0006-schema-2-addendum.md) | Schema 2 approval, tradeoffs, migration and recovery |
| [0007](../adr/0007-wordpress-minimum.md) | WordPress 7.2 minimum for 0.2.1 |
| [0008](../adr/0008-studio-onboarding.md) | Owner onboarding and Studio Settings |
| [0009](../adr/0009-security-hardening.md) | Structured input, settings receipts, access denials and bounded staff pages |
| [Assessment](../adr/0009-assessment-addendum.md) | Baseline review and control gaps |
| [Release addendum](../adr/0009-release-addendum.md) | Release rules, compatibility and verification evidence |
| [0010](../adr/0010-stabilization.md) | Engineering stabilization and [verification](../adr/0010-verification-addendum.md) |
| [0011](../adr/0011-upload-prerequisites.md) | Upload prerequisites and [results](../adr/0011-verification-addendum.md) |
| [Previous baseline](../adr/0010-baseline-addendum.md) | Development starting point for 0.3.0 |
| [0012](../adr/0012-development-ci.md) | GitHub development checks and [manual builds](../adr/0012-build-addendum.md) |
| [0013](../adr/0013-studio-patch.md) | Studio corrections and development baseline |
| [0014](../adr/0014-php-reopen.md) | PHP file identity experiment and outstanding host checks |
| [0014 kickoff addendum](../adr/0014-kickoff-addendum.md) | v0.3.0 baseline, entry gates and changelog convention |
| [0014 reference evidence addendum](../adr/0014-reference-evidence-addendum.md) | Host containment criteria and bounded reference-export decoder |
| [0015](../adr/0015-storage-upload-protocol.md) | Private storage interface, upload protocol, deferred evidence and v0.3.0 verification |
| [0015 implementation addendum](../adr/0015-implementation-addendum.md) | Local provider, handle identity, guarded deletion and error contract |
| [0016](../adr/0016-studio-install-integrity.md) | Studio 1.0.0 installation, isolation and failure handling |
| [0017](../adr/0017-studio-delivery-governance.md) | Production scope and approval boundaries |
| [0018](../adr/ADR-0018.md) | Proposed schema evolution and [migration specification](../adr/SCHEMA_EVOLUTION_SPEC.md) |
| [0019](../adr/0019-studio-authorization.md) | Studio request checks, owner and staff permissions, release restoration and verification |
| [0019 addendum](../adr/0019-portal-binding-addendum.md) | Client sessions, release access, device verification and privacy erasure |
| [0019 Step 4](../adr/0019-client-csrf-addendum.md) | Session-specific form tokens, origin validation and allowance protection |
| [0019 Step 5](../adr/0019-private-delivery-addendum.md) | Private link presentation, file identity and download allowances |
| [0019 Step 6](../adr/0019-local-https-addendum.md) | Project media boundaries, authorization matrix and local HTTPS verification |
| [0020](../adr/0020-studio-transactions.md) | Owner claims, approvals, financial state, delivery transactions, archive recovery and per-photo cleanup |
