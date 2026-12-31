# Working on Aperture Core

Read [Invariants](docs/INVARIANTS.md), [Engineering](docs/ENGINEERING.md),
[Coding](docs/CODING.md) and the [Roadmap](docs/ROADMAP.md) first.

## Owner decisions

- Work only within the approved scope. Roadmap entries do not authorize work.
- Before testing, follow the [owner review process](docs/ENGINEERING.md#owner-review).
  Only the owner decides what warrants testing and whether results are acceptable.
- Give a full summary of changes and their purpose. List actual file changes
  separately from proposed paths. Only for testing changes, lead with a
  highlighted **BLUF** as described in Engineering.
- Obtain explicit approval before adding dependencies, changing invariants or
  architectural boundaries, or expanding a milestone.
- Obtain explicit approval before committing, pushing, merging, tagging,
  publishing a release or deploying. Approval for one action covers only that action.
- Preserve history and archive branches. Never inspect or reuse archived work
  without explicit permission.
- Invariants take precedence. Stop and report conflicting instructions.

## Navigation

| Task | Reference |
| --- | --- |
| Components, routes, stages, data | [Architecture](docs/ARCHITECTURE.md) |
| Access, files, payments, webhooks | [Security](docs/SECURITY.md) |
| Decisions and operational findings | [Decisions](docs/adr/) and [notes](docs/notes/) |
| Development utilities and practical guides | [Tools](docs/tools/README.md) and [wiki](docs/wiki/README.md) |

Inspect current classes, functions, constants and variables before introducing
new ones. Plugin code lives in `plugin/`, tests in `tests/` and scripts in `tools/`.

## Verification

Run `composer check` and `npm run lint` from the repository root.
See [Engineering](docs/ENGINEERING.md#development-and-checks) for setup and limits.
