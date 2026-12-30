# Start here

- [Wiki and checks](../wiki/readme.md) · [Product requirements](../product/PRD.md) · [Roadmap](../product/ROADMAP.md)
- [Governance and approvals](GOVERNANCE.md) · [Architecture](../architecture/ARCHITECTURE.md) · [Decisions](../wiki/readme.md#decision-records)
- [Security policy](SECURITY.md) · [Verification gates](../engineering/SECURITY-GATES.md)
- [Coding style](../engineering/CODING_STYLE.md) · [Studio PHPCS](../engineering/studio-phpcs.xml) · [Studio PHPStan](../engineering/studio-phpstan.neon) · [Legacy PHP standards](../engineering/phpcs.xml) · [Implementation](../engineering/IMPLEMENTATION.md)
- [PHP reference](../wiki/SYMBOLS.md) · [Tests](../wiki/UNIT-TESTS.md) · [Changelog](../../CHANGELOG.md)

## Development rules

- Follow the roadmap for product scope, the approved ADRs for technical decisions, and issue/PR acceptance criteria for execution.
- After P0 gates pass, functional increments may interleave with static compliance, CI and migration readiness under governance. Maintain regression and security gates on every change.
- Do not redesign the schema or approve migrations without an explicit owner-approved decision. Do not treat development evidence as production authorization.
