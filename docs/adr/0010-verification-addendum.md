# ADR 0010 addendum · Stabilization verification

December 27, 2026 · Aperture Core 0.2.3 · Schema 1

This private development candidate is for synthetic testing. The [decision](0010-stabilization.md) describes what changed. The [evidence ledger](evidence/v0.2.3.json) records the candidate, run details and limits. The [inventory](evidence/v0.2.3.inventory.json) lists runtime hashes and locked development dependencies.

## Repeat the checks

Use a disposable development machine. The examples assume Linux, Python 3.12, Composer, the PHP extensions required by the lock and WordPress, and a local Chromium installation. Use an unprivileged account. Run from the extracted source directory. Use the same PHP executable for Composer and its scripts. Keep the work directory outside the web root.

```sh
composer install --no-interaction --prefer-dist
composer validate --strict
composer check
composer audit --locked
composer build
python3 scripts/check-security.py dist/aperture-core-0.2.3.zip
```

The last command verifies the package against two clean builds, checks the installed dependency metadata, scans five focused credential patterns and writes an inventory beside the ZIP. Compare the SHA-256 value with the ledger. The unit suite includes a check that invalid client fields carry only the field name and a fixed error code.

Use a virtual environment outside the source tree. Set `WP_ZIP` to a trusted WordPress 7.2 archive containing the original `wordpress/` directory. Set `PREVIOUS` to the unmodified 0.2.2 installable ZIP and `APERTURE_CHROMIUM` to the Chromium executable. The browser driver is pinned in [requirements.txt](../../tests/Integration/requirements.txt). Keep the two database toolchains separate on PATH. The default server prefix is `/usr`. Use `--basedir` for another installation prefix.

```sh
python3 -m pip install -r tests/Integration/requirements.txt
# PHP 8.3.38
python3 tests/Integration/lab.py "$WP_ZIP"
python3 tests/Integration/lab.py "$WP_ZIP" --mysql --latin1
# PHP 8.6.1
python3 tests/Integration/lab.py "$WP_ZIP" --previous "$PREVIOUS" --latin1
python3 tests/Integration/lab.py "$WP_ZIP" --previous "$PREVIOUS" --mysql
```

Use MariaDB with `mariadb-install-db`, `mariadbd`, `mariadb` and `mariadb-dump`. The MySQL switch selects `mysqld`, `mysql` and `mysqldump`. Each invocation initializes a new private temporary directory, creates a database on loopback with generated credentials, starts a local PHP server and runs [studio.py](../../tests/Integration/studio.py). It never takes a database or site URL. No production copy or client photograph is needed. The fixture blocks WordPress mail and outgoing HTTP and restricts browser pages to the test site. Temporary passwords, cookies, dumps and logs are discarded when the test exits.

The lab stops on the first failed assertion. Keep the candidate hash, runtime versions, PASS lines, measurements and exit status. A partial log cannot establish a pass. The [measurement fixture](../../tests/Integration/lab-metrics.php) counts statements through the WordPress query filter. It records neither query text nor user data in the measurement headers. Never install these fixtures on the studio site.

## What the runs check

- Confirm ownership, administrator separation, role changes, invalid fields and nonce failures. Verify a genuine change, replay, no change, refresh, false URL flag, empty history and a keyboard correction with preserved email.
- Set only the disposable site's schema marker to pending. With blank collation, also move aside its empty membership table. Page loads, a GET retry, a missing nonce and a helper request cannot complete setup. A protected retry finishes and the next retry preserves the result.
- Force an audit insert failure using a temporary database trigger. Verify unchanged stored contact, unchanged receipt count and the prior contact on the next request. Remove the trigger, repeat twice and require a single new receipt. Test rejection of an invalid saved address.
- Load 20 projects, 21 memberships per project and more than 100 helper candidates. Confirm 400 first-page removal controls, 20 on the next page, no eligible duplicate and a working second candidate page.
- Restore a consistent synthetic dump and matching site into a separate database and directory with the same server. Invalidate copied sessions before use. Check both prior logins fail, sign in again, then verify the owner contact, 421 memberships, three studio receipts and the helper's assigned and revoked views.
- Only after candidate restoration passes, the upgrade run loads the digest-checked 0.2.2 package into the disposable restored copy for a controlled query comparison. No deployed site is downgraded.

## Observations

| Path | PHP | Database | Encoding | Passed checks |
| --- | --- | --- | --- | ---: |
| Fresh install | 8.3.38 | MariaDB 11.8.9 | omitted | 134 |
| Fresh install | 8.3.38 | MySQL 8.4.13 | latin1 / blank collation | 137 |
| Replace 0.2.2 | 8.6.1 | MariaDB 11.8.9 | latin1 / blank collation | 141 |
| Replace 0.2.2 | 8.6.1 | MySQL 8.4.13 | omitted | 138 |

The WordPress 7.2 checks use Chromium 158.0.8127.0, Python 3.12.16 and Playwright 1.62.0. Counts are assertions in the browser and database walkthrough, including settings, failure and recovery checks. They are separate from PHPUnit. The blank-collation cases also simulate a partially created schema. The omitted-encoding cases include a Unicode name. Each upgrade starts with an existing owner, grants and role state. The populated dataset is created after replacement.

The installed and restored copies matched all 16 files of the candidate. Each isolated restore retained the contact and permissions. An earlier PHP 8.3 MariaDB run timed out waiting for the helper workspace after session invalidation. It did not establish whether login had completed. The updated test clears the old cookies after proving revocation, visits the login page explicitly and checks the authenticated toolbar before checking the workspace. A second run with four concurrent sites hit a 30-second browser request timeout during an administrator denial check. These attempts remained inconclusive. The ledger includes only completed runs with the separate login and page assertions. Run one configuration at a time on a resource-constrained host. Keep raw failure traces private because browser tooling can include session headers.

### Query measurements

| Observed request | 0.2.2 | 0.2.3 | Acceptance rule |
| --- | ---: | ---: | --- |
| Unrelated admin POST, schema queries | 3 | 0 | No studio schema inspection after setup |
| Unrelated admin POST, total statements | 54 | 51 | Record total under the same instrumentation |
| Twenty drafts, membership queries | 40 | 2 | Two bounded statements when members and candidates are present |
| Twenty drafts, total statements | 86 | 48 | Preserve project filters and both membership pages |

The two upgrade runs compared the same restored dataset and login on each engine. The current plugin also issued two membership queries on the single-draft fixture. The 38 fewer statements on the large page reflect fewer round trips. The database still performs work for each limited branch. The batch has a memory cost. On both PHP 8.6.1 restore comparisons, peak PHP allocation for the 20-draft request rose from 6 MiB to 8 MiB. One observed MariaDB request went from 233 to 173 ms, while the MySQL request went from 215 to 370 ms. Recheck latency and memory with repeated warm requests before drawing a speed conclusion. The acceptance rule concerns bounded work and statement count. The ledger includes individual elapsed microseconds and peak PHP allocation. These measurements include startup effects, concurrent lab activity and cache differences. They are unsuitable as production latency targets.

### Build evidence

The installable ZIP has SHA-256 `201443f817db9908b3c6b85f55cc3f9774b3462f999814a5aae5a53475a88335`. Two independent rebuilds matched. The verifier rejected a modified ZIP. The full and source bundles each reproduced the same runtime on extraction.

The PHP 8.3.38, 8.4.29 and 8.6.1 checks used Composer 2.11.4. Each passed strict manifest validation, syntax and WordPress coding checks on 24 PHP files, maximum-level PHPStan and PHPUnit 12.5.51 with 71 tests and 194 assertions. No tests were skipped. The unchanged Composer lock and installed metadata matched all 34 development components. The locked audit listed no advisories or abandoned packages at review time. The runtime has no third-party package. The [browser requirements](../../tests/Integration/requirements.txt) pin the test driver and its Python dependencies separately. These development tools do not ship in the installable ZIP.

### Data flows and remaining limits

- **Inputs and output.** The parser reports a fixed error with a field identifier. Only the correction screen returns selected values to the authenticated submitter. It escapes values as attributes and excludes oversized or malformed controls. The original request identifier and form version remain subject to the same validation and authorization on resubmission. Hidden fields convey no authority.
- **Notices.** The result comes from a completed writer, including an existing receipt on replay. Only an opaque notice reference appears in the redirect. A missing, expired or consumed entry shows no result. The transient is informational and gives no access.
- **Reads and recovery.** Only staff with the current assignment can see its draft. The owner list uses project IDs from a bounded query and candidates from a capability-filtered batch. Query structure is fixed apart from the number of prepared branches and placeholders. The fixture's role changes, injected failures, login invalidation and database copy exist only in a disposable test site.
- **Open checks.** The focused local scan and manual data-flow review do not complete the separate owner review, full secret scanning or automated taint analysis. Keyboard and field checks do not establish screen reader, touch or complete accessibility coverage. Production cache isolation, operator controls, client retention, verified export and erasure, and permission retirement remain open. No private image handling or deployment was authorized or tested.
