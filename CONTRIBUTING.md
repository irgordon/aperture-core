# Contributing

Agree on the product outcome and scope with the owner before starting.
Follow [Coding](docs/CODING.md) and preserve all [invariants](docs/INVARIANTS.md).
Keep provider-specific findings in [notes](docs/notes/).

Follow [owner review](docs/ENGINEERING.md#owner-review) for testing and
acceptance. Explain the change and its purpose, list the files and report any
checks that were skipped or failed. Use a highlighted **BLUF** only when
proposing or reporting a change to testing. Obtain explicit approval for each Git
and release action listed in [Engineering](docs/ENGINEERING.md#completion-and-release).

## Verification

Run `composer check` and `npm run lint` from the repository root.
See [Engineering](docs/ENGINEERING.md#development-and-checks) for setup and limits.
