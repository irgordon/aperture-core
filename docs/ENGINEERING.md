# Engineering workflow

Keep changes small enough to review against an approved product outcome.
Reuse existing code and checks. Finish once the agreed outcome is met.

## Owner review

The owner alone decides whether testing is warranted, which checks and cases
are in scope, and whether the evidence is acceptable for release.

Use a full summary for ordinary work. Explain the changes, their purpose and
any limitations. List files added, modified and removed separately from planned
changes. Running existing approved checks alone does not call for a BLUF.

Only when proposing or reporting a testing change, start with a highlighted
**BLUF**. State what would change in testing and why in one or two sentences.
Then provide the full explanation and file list. This applies to adding,
changing or removing cases, changing test scope, or altering what CI verifies.

For a proposal, identify the implemented requirement or observed defect,
what existing coverage misses, the expected result and the decision needed.
Wait for explicit owner approval before changing testing or expanding an
approved run. Apply the same rule to manual and automated checks.

Report observed results, failures and unrun checks separately. Pause before
expanding coverage, repeating failed runs outside the agreed scope or changing
acceptance criteria. Surface unrelated findings separately. Never waive a failed
check or declare an untested change acceptable on the owner's behalf.

## Proportional testing

Prefer an existing check for the affected behavior. Reuse fixtures and helpers.
Tie each proposed case to an implemented requirement, an applicable invariant
or an observed defect. Explain the consequence of failure, especially for access,
data integrity and delivery. Avoid speculative cases, duplicate permutations,
testing framework internals and coverage quotas.

## Development and checks

See [platform requirements](ARCHITECTURE.md#platform-requirements).
Use PHP with GD, fileinfo, mbstring and zip. Composer manages development tools.
See the [tool guide](tools/README.md) for individual commands.

Use Node.js 26 and npm for development. Run `composer install` and `npm ci`
from the repository root. Local, pull request, main and release checks use
the same two commands before packaging.

- `composer check` runs PHP coding standards, static analysis, the route
  test and repository checks.
- `npm run lint` runs ESLint on browser JavaScript and Stylelint on CSS
  under `plugin/`. JavaScript is optional. Adjacent CSS declarations with
  different values can supply browser fallbacks.

Aim for cyclomatic complexity near 6 and review functions over 10 for clarity.
These targets are advisory. PHP and JavaScript fail above 15. Nesting fails
above three levels in PHP, JavaScript and CSS. The owner reviews duplication
and scope.

## Completion and release

Report the approved outcome, applicable invariants, documentation changes,
files changed and evidence to the owner. The owner accepts the milestone.
Each commit, push, merge, tag, release publication and deployment needs explicit
approval. A matching version tag triggers publication, so obtain publication
approval before pushing it. Publication and production deployment are separate.

The packaging script creates `build/aperture.zip` and its SHA-256 checksum
from `plugin/` and `LICENSE`. The archive installs as `aperture/`.
Include staging verification in the release proposal.

## Media preparation

- Prepare web-sized sRGB JPEG covers and watermarked proofs on the workstation.
- Keep each file below the host’s upload limit and upload one image per request.
- Store covers and proofs outside all public web roots. Use CSS for cover framing.
- Prepare full-resolution exports and any archives on the workstation. Hand off
  the finished collection through an external gallery management service.
