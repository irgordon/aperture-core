# ADR 0005 · Source license and documentation

**December 26, 2026 · Owner direction for project source**

## Context

Photographers need a short introduction and a route to the studio guide. Maintainers need the exact names in the source, the reasons behind each decision and evidence tied to a particular build. These readers need different documents.

## Decision

- Keep the root [README](../../README.md) focused on the photographer. Link to the [wiki](../wiki/readme.md), [governance](../governance/GOVERNANCE.md), [security](../governance/SECURITY.md), [license](../../LICENSE) and [changelog](../../CHANGELOG.md). Put setup, commands, version status and technical details in the appropriate documents.
- Keep design rationale, implementation tradeoffs and cross-system evidence in the relevant ADR. Record each test's purpose, outcome and limitations in the [unit test summaries](../wiki/UNIT-TESTS.md). Maintain the [PHP reference](../wiki/SYMBOLS.md) alongside changes to names or responsibilities.
- Use [minimal PHPDoc](../engineering/CODING_STYLE.md#minimal-phpdoc) on PHP files, classes, functions and methods, including tests. Keep each summary to one short sentence. Preserve required tags, WordPress metadata and translator hints. The existing PHPCS rules remain in force.
- Increment the changelog for each new version. Label a design decision with the target version and date. Update the same entry with verified changes and release details when they exist. A design entry gives no authority to implement, test or publish.
- Apply [BSD 3-Clause](https://opensource.org/license/bsd-3-clause) to original Aperture Core material in this working tree. Use the [SPDX identifier](https://spdx.org/licenses/BSD-3-Clause.html) `BSD-3-Clause` in the WordPress header, Composer metadata and package verification rule. Keep the full text in `LICENSE`.

## Consequences and distribution

The source snapshot carries the collective notice “Aperture Core contributors.” Confirm the holder and rights to all included material before publication. Preserve upstream notices. The license choice does not relicense WordPress, third-party files or previously distributed copies. Review [WordPress's position on derivative works](https://wordpress.org/about/license/) before publishing or distributing a plugin package.

### Historical licensing

The original 0.0.2 ZIPs retain the GPL-2.0-or-later terms and hashes recorded in the [0.0.2 verification addendum](0003-verification-addendum.md). The design snapshot retained the 0.0.2 runtime version. The first runtime built with this policy is 0.1.0. Keep earlier packages intact.

## Historical package recovery

Keep the archived source and plugin together. To reproduce 0.0.2, use that source, its license, verifier and dependency lock as a set. This decision changes no database, ownership state, roles or executable plugin behavior.
