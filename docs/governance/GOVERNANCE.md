# Aperture Core · Governance

The studio owner decides what the plugin does, which risks the studio accepts and when software may be distributed. Permission to work on a client project grants no authority to change software or publish it.

## Working rules

- Start with the [product requirements](../product/PRD.md) and [roadmap](../product/ROADMAP.md). Use the [architecture](../architecture/ARCHITECTURE.md) to place responsibilities and the [security policy](SECURITY.md) to define what each operation protects.
- Keep each change small enough to review. Apply the same rules to human, generated and third-party code. The owner may work alone. Contributions from others require a pull request.
- Resolve conflicting instructions before changing behavior. Verify WordPress hooks and signatures against the installed source or the developer reference. Use the [coding standard](../engineering/CODING_STYLE.md) and [PHP rules](../engineering/studio-phpcs.xml). Document the precise rule and rationale for any proposed exception.
- Never edit WordPress core, installed dependencies or generated output by hand. Keep client data and credentials out of source, test fixtures, logs and build artifacts.
- Keep the root introduction focused on photographers. The [wiki](../wiki/readme.md) connects contributors to the [PHP reference](../wiki/SYMBOLS.md), [test summaries](../wiki/UNIT-TESTS.md) and [implementation guide](../engineering/IMPLEMENTATION.md). Update them with the work they describe.
- Keep decisions, amendments and supporting evidence under `docs/adr/`. Maintain release records in the [changelog](../../CHANGELOG.md). Preserve past evidence and distinguish it from new observations.

## Decisions that need a record

| Change | Review |
| --- | --- |
| Implementation inside approved scope | Pull request and applicable CI |
| Routine fixes, tests, documentation and minor enhancements | Normal review |
| New user workflow | One owner approval covering design and implementation |
| Schema, migration, stored format, public contract or security boundary | Decision record and explicit owner approval |
| New dependency, integration or runtime requirement | Explicit owner approval |
| Publication, deployment or destructive data operation | Separate explicit owner authorization |

Record significant decisions, scope, consequences and reversal in the relevant ADR. One approval can cover the workflow, hooks and implementation together. Reopen only material changes to scope or risk. Authentication, token binding, encryption, file acceptance and distribution trust are security boundaries. Changes to the coding standard or PHP ruleset still require separate permission. Use the [roadmap](../product/ROADMAP.md) as the forward-looking product and release specification. Record progress in issues, pull requests and candidate-specific release evidence; keep technical rationale in ADRs and engineering addenda.

## Development sequencing and release gates

P0 installation, authorization and integrity gates are prerequisites for feature work. Following P0 acceptance, P1–P3 functional increments MAY proceed concurrently with static compliance, CI and supported migration rehearsals. P3 MAY overlap P2 where its dependencies and security/fidelity requirements are satisfied. Each increment MUST preserve verified workflows and include applicable regression tests. New code MUST meet maximum-level PHPStan and WPCS requirements; modified functionality MUST introduce no new unresolved findings. Track outstanding findings explicitly without weakening rules or concealing defects. A schema-changing increment MUST verify its Studio upgrade and recovery path before integration. Mandatory production gates apply to the exact candidate; no unresolved mandatory failure, missing observation or skipped check can authorize release. Architecture, schema, migration and public contract choices still require the decision and approval rules above.

## Security decisions

Map changes to the [mandatory invariants](SECURITY.md#mandatory-security-invariants) and [security gates](../engineering/SECURITY-GATES.md). Include invalid input, refused operations, replay, loss of access and recovery where relevant.

- **Security severity P0** blocks the affected release. It covers authorization, private files, path containment, outbound requests, data parsing, resource limits, session integrity and financial entitlement.
- **Security severity P1** blocks production readiness. It covers concurrency, audit and monitoring, credentials, privacy, retention, cache isolation, migrations and recovery. Apply the earlier block when a failure also crosses a P0 boundary.
- Every mandatory check in scope requires PASS. FAIL, UNKNOWN and SKIPPED block. Explain an inapplicable check. An exception for a nonmandatory item needs a named owner, compensating evidence, expiry and retest date. It cannot turn a missing observation into a pass.

## Review before release

| Responsibility | Evidence |
| --- | --- |
| Author | Identify source by immutable digest or commit. Record scope, tests, exact environments, limitations and unresolved risks. |
| Reviewer | Compare actual behavior against requirements and denied cases. Review authentication, sensitive files, queries, secrets, provider events, packaging and migration decisions separately. |
| Owner | Check the exact candidate, evidence, rights to distribute, upgrade path and demonstrated recovery. Record the decision and any conditions. |
| Host operator | Verify identity controls, supported software, filesystem ownership, private mappings, logs, backups and rollback readiness on the intended site. |

Use an independent qualified reviewer when available. A solo owner records a separate review pass for sensitive changes. A successful build cannot authorize distribution. Retain the tested artifact and checksum together with its review.

## Supported environment

Support one studio per WordPress site. The Studio production floor is PHP 8.4.0 and WordPress 7.2; older runtimes are unsupported. Keep runtime checks, plugin metadata, development tools and documentation aligned. Test at the supported floor and on the maintained studio configuration. Verify rejection below the floor before loading incompatible code or writing studio data. Follow the [deployment and compatibility requirements](../engineering/IMPLEMENTATION.md#1-deployment-and-compatibility).

## Data and dependencies

Preserve client records, approvals, payments, audit history and media through updates and deactivation. Verify migrations can resume or fail closed with controlled recovery. Rehearse recovery before changing stored data. Preserve data on ordinary uninstall. Obtain explicit, separate confirmation for deleting plugin records, local media and remote objects. Never remove unrelated files.

Review locked dependencies, sources, licenses and security advisories. Preserve third-party notices and isolate provider libraries when necessary. Keep shared scheduler arbitration intact. Verify adapters against their contracts and authorized test environments. Apply the [privacy and retention rules](SECURITY.md#request-handling-and-retention) to records and their backups.
