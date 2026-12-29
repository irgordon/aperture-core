# ADR 0017: Studio production scope and development governance

Status: Approved for documentation by owner on 2026-12-29. Implementation details remain subject to the relevant approvals.

## Decision

The [Studio roadmap](../product/ROADMAP.md) governs the single-studio production release. Required outcomes are an installable secure foundation, visual client and studio workflow, professional media and delivery, theme-agnostic public portfolios, verified operational readiness and authorized release. PHP 8.4.0+ and WordPress 7.2+ are the Studio minimum. Manual payment and private local storage are in scope; payment gateways, cloud storage and RAW delivery are not.

P0 installation, authorization and transaction/integrity gates precede P1. After P0 passes, P1–P3 may interleave with static compliance, CI and supported migration rehearsals. P3 may overlap P2 only where dependencies permit. This governs the sequencing of subsequent increments; all mandatory release gates still apply. New code adheres to maximum PHPStan and WPCS, and modifications introduce no new unresolved findings. Track outstanding findings in release evidence, not the roadmap. Schema changes require their own explicit approved decision and verified upgrade/recovery before integration. No proposed table layout or migration is approved by this ADR.

Use explicit immutable versioned delivery manifests, authorized retouch replacement, independent public publication, a default 24-hour authorized download resume window, and image fidelity including sanitized orientation preservation. Detailed schema, codec, lease and publication implementation designs must be specified and separately approved as applicable.

## Consequences

Progress is measured by demonstrable photographer workflows and candidate-specific evidence rather than time spent on infrastructure. Engineering remediation proceeds in parallel after P0, and all mandatory checks converge before production authorization. No deployment, release, merge or destructive operation is authorized by this documentation decision.
