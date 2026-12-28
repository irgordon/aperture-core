# ADR 0012 · GitHub development checks and delivery

December 27, 2026 · [Workflow](../../.github/workflows/ci.yml) · [Stage checks](../engineering/SECURITY-GATES.md)

## Decision

The owner authorized importing the [first upload checkpoint](0011-upload-prerequisites.md) and development automation into the public GitHub repository. The executable baseline remains [0.2.3](0010-baseline-addendum.md). Retain the original repository notice in [NOTICE](../../NOTICE) and the checkpoint [license](../../LICENSE) in the plugin. Exclude generated packages, private configuration, dependencies, browser profiles and host logs from source control.

Use pull requests into main and review the proposed merge. Run the same checks on main, merge queue entries, manual dispatch and the Monday schedule. Only new revisions of the same pull request cancel prior runs. Use GitHub-hosted runners, read-only repository contents, no stored checkout credentials and no deployment secrets. Review changes to scripts, workflows, tool versions and hashes as executable changes. Never run pull request code with a privileged target event.

## Development gate

| Job | Required evidence |
| --- | --- |
| Source | [Workflow and secret checks](../../.github/ci/check-tools.sh) and [tracked files](../../.github/ci/source.py). Check local documentation targets, JSON and Python syntax, prohibited files and the browser lock. |
| PHP | Run Composer validation, locked installation, platform checks, syntax, WPCS, maximum PHPStan and PHPUnit on PHP 8.3, 8.4, 8.5 and 8.6. |
| WordPress | Install the verified ZIP on a new loopback WordPress 7.2 site. Use PHP 8.3 with MySQL and PHP 8.6 with MariaDB and blank collation. Exercise owner and staff permissions, denied changes, receipt rollback, explicit setup, query budgets and restoration. [Browser runner](../../.github/ci/wordpress.sh) |
| Experiments | Run the generated storage and TIFF fixtures as an unprivileged user in a [disposable container](../../.github/ci/Upload.Dockerfile). Disable networking and mount test inputs read-only during execution. |
| Package | Audit the lock, compare the installed inventory, check the runtime allowlist and checksum, rebuild twice and [reject an altered ZIP](../../.github/ci/package.py). |

The stable check name is **Development gate**. It requires success from every listed job. A failed, cancelled, skipped, missing or unknown result blocks delivery. Require this check in the main branch ruleset after a successful hosted run. That setting is separate from the workflow.

On successful main pushes a fresh checkout rebuilds the plugin and compares the tested digest. Keep the source commit and checksum in Actions for 14 days. The installable ZIP stays on the temporary runner. No tags, releases, site changes or deployments occur. This decision grants no production or distribution approval.

## Maintenance and limits

- Pin actions to full commit identifiers. Verify the actionlint, Gitleaks and WordPress downloads and the [Linux Python 3.12 wheels](../../.github/ci/browser-linux-py312.txt) against SHA-256. Refresh wheel hashes with the integration requirements. Runner tools, OS packages, browser versions and PHP patch levels can move. The reproducibility check covers plugin bytes.
- The [Gitleaks configuration](../../.gitleaks.toml) matches the exact historical Access and AccessTest checksum lines in three evidence files. New values still require review. No directory or rule is exempt.
- Synthetic success does not approve the actual hosting environment, real TIFF exports or schema 2. Follow [ADR 0011](0011-verification-addendum.md). Historical upgrade fixtures, full taint analysis, host controls and owner review remain separate requirements.
- If verification fails, retain the failed run, correct the cause in a reviewed change and run all checks again. Revert the automation commit to withdraw the workflow. No data migration or plugin rollback is needed.

## Local verification

Before upload, the PHP 8.4.29 run passed 71 tests with 194 assertions. WordPress 7.2 and Chromium 156 completed 134 browser checks on MySQL 8.4.13 and 137 on MariaDB 11.8.9 with blank collation. Both used PHP 8.4.29. The synthetic probe ran directly on unprivileged Linux. Hosted runner versions, container execution and artifact delivery still require a GitHub run.
