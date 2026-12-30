# Aperture Studio documentation

Start with the [photographer’s guide](wiki/STUDIO-GUIDE.md) or the [maintainer index](wiki/readme.md). The active Studio code lives in [studio/](../studio/). The root plugin and its historical upload lab use a different installation and schema.

| Question | Source |
| --- | --- |
| What is in scope? | [Roadmap](product/ROADMAP.md), [product requirements](product/PRD.md) and [governance](governance/GOVERNANCE.md) |
| What runs today? | [Studio 1.0.0 operations](engineering/IMPLEMENTATION.md), [installation](adr/0016-studio-install-integrity.md), [authorization](adr/0019-studio-authorization.md) and [transactions](adr/0020-studio-transactions.md) |
| What has been tested? | [Regression instructions](wiki/UNIT-TESTS.md#studio-transaction-races) and [local results and AD-01 host evidence](adr/0020-studio-transactions.md) |
| What needs owner review? | [ADR 0018](adr/ADR-0018.md) and the [schema evolution specification](adr/SCHEMA_EVOLUTION_SPEC.md) |

The current nine-table schema remains at 1.0.0. The first proposed upgrade is 1.1.0. Its migration tests are acceptance requirements. Production hosting remains unverified. The [earlier handoff](handoff/Aperture-Studio-Handoff.md) and archived evidence describe their original checkpoints.
