# Aperture Core wiki

**Studio 1.0.0 · P0 complete.** [PR #18](https://github.com/irgordon/aperture-core/pull/18) uses the nine-table Studio schema. [ADR 0020](../adr/0020-studio-transactions.md) records local checks and the six unknown production host dimensions. The [1.1.0 migration proposal](../adr/ADR-0018.md) awaits owner approval. No production deployment or schema upgrade is authorized.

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
| Review the migration contract | [ADR 0018](../adr/ADR-0018.md) and [DDL, recovery and MIG-01–MIG-14](../adr/SCHEMA_EVOLUTION_SPEC.md) |

### Check the build

Use the [Studio entry point](../../studio/aperture.php), [Studio PHPCS rules](../engineering/studio-phpcs.xml) and [maximum-level PHPStan configuration](../engineering/studio-phpstan.neon). Follow the [verification instructions](../engineering/IMPLEMENTATION.md#6-verification). The 260 common integration checks and 66 additional FPM checks total 326. The Edge walkthrough over trusted local TLS was separate.

## Decision records

| Record | Scope |
| --- | --- |
| [0016](../adr/0016-studio-install-integrity.md) | Studio 1.0.0 installation, isolation and failure handling |
| [0017](../adr/0017-studio-delivery-governance.md) | Production scope and approval boundaries |
| [0018](../adr/ADR-0018.md) | Approved schema direction and [migration specification](../adr/SCHEMA_EVOLUTION_SPEC.md) |
| [0019](../adr/0019-studio-authorization.md) | Studio request checks, owner and staff permissions, release restoration and verification |
| [0019 addendum](../adr/0019-portal-binding-addendum.md) | Client sessions, release access, device verification and privacy erasure |
| [0019 Step 4](../adr/0019-client-csrf-addendum.md) | Session-specific form tokens, origin validation and allowance protection |
| [0019 Step 5](../adr/0019-private-delivery-addendum.md) | Private link presentation, file identity and download allowances |
| [0019 Step 6](../adr/0019-local-https-addendum.md) | Project media boundaries, authorization matrix and local HTTPS verification |
| [0020](../adr/0020-studio-transactions.md) | Owner claims, approvals, financial state, delivery transactions, archive recovery and per-photo cleanup |
| [0021](../adr/0021-shared-host-fulfillment.md) | Increment 7 design for workstation JPEGs, ZIPs under 12 MiB and manual fulfillment on shared hosting |
