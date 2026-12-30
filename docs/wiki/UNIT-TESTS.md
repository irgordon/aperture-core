# Unit test summaries

## Studio transaction races

The multipart cases post real JPEG files to the disposable FPM pool. They compare the complete original, proof and final file inventory and hashes with the asset rows and receipt count. They cover an unselected parent, reopening during upload, GD decode failure between valid images, rejected catalog and receipt inserts, and disconnects before and after commit.

The delivery cases race issuance and restoration on the project anchor. A release-row barrier tests the last slot and revocation before transfer. The harness also changes a final after two ZIPs are staged, rejects a grant and a start receipt, and drops the wpdb handle on both sides of commit. Verify the resulting archive inventory and absence of a bearer link on either uncertain path.

The financial cases use two independently rendered forms for installments and repeat one form to verify replay protection. Test a second refund against a stale hold review and two full refunds against one balance. Refuse a success receipt and a grant update in turn. Check the ledger, hold, release, grants, status and redacted outcomes. Exercise ZIP access during a partial hold and immediate session denial after a full refund. Re-establish active delivery before the original proofing regression.

Run the disposable Studio suite with the optional PHP-FPM executable. Use a local PHP 8.4 installation and MariaDB on PATH, the WordPress 7.2 ZIP, PHP 8.3 for rejection checks and the existing Python lab environment. Omit the last option for a serial run. For MySQL 8, put its tools on PATH, use its base directory and pass `--mysql` without `--race-fpm`. The packaged test checks each member against the source before installation.

```sh
python3 -m pip install -r tests/Integration/studio-requirements.txt
python3 scripts/build.py
python3 tests/Integration/studio_install.py --package dist/aperture-core-1.0.0.zip --wordpress "$WP_ZIP" --db-basedir "$MARIADB_BASE" --unsupported-php "$PHP83" --race-fpm "$PHP84_FPM"
```

The [race fixture](../../tests/Integration/studio_races.py) uses an isolated two-child pool on a private socket. A third connection holds the contested lock. Require two distinct worker PIDs and match both database connections to observed advisory or InnoDB waits. Check both autosave orderings, duplicate approval, competing claims, cache repair, failed capability and receipt writes, foreign and nested transactions and lost commit acknowledgements. Synthetic state is reset only inside the temporary site. See [ADR 0020](../adr/0020-studio-transactions.md).

At `71be484`, both cold runs passed the same 260 checks. The FPM run passed 66 additional checks. Before uninstall, the harness compares private keys with the database, checks original hashes, derivative sizes and ZIP integrity, and rejects leftover files. See [the local results and AD-01](../adr/0020-studio-transactions.md). The [migration matrix](../adr/SCHEMA_EVOLUTION_SPEC.md) is proposed coverage for later schemas.

## Legacy plugin verification

See the [earlier test record and instructions](../adr/0013-studio-patch.md#verification).

See the separate [upload experiment results](../adr/0011-verification-addendum.md). The [reference evidence addendum](../adr/0014-reference-evidence-addendum.md) describes the canonical-path and service-UID checks and the isolated reference decoder. Its self-test reuses the existing single and multipage generated fixtures; it does not verify real exports or the intended host.

The [schema migration](../adr/0006-schema-2-addendum.md) reuses the browser lab on both database engines. It covers fresh activation, active replacement from 0.2.3 and 0.2.6, interrupted marker removal, failed verification, forward recovery and restoration with the matching older plugin. These checks use disposable databases.

The browser suite checks missing client references, independent project navigation, reason codes, active replacement and restoration. The existing disposable-site regression run also simulates a failed read on Clients, Studio Settings and Activity, requiring a safe 503 response without database details. See the [PHP reopen experiment](../adr/0014-php-reopen.md) for its separate limits.

## Security hardening

The [release evidence](../adr/0009-release-addendum.md) records results for the previous build. The [fixture instructions](#integration-fixtures) explain how to repeat the integration checks. The test counts below exclude browser and database checks.

The PHP suite includes 48 invalid-field cases, the maximum positive integer and an invalid client reference alongside the foundation tests.

The requirements tests cover WordPress 7.2 on both PHP branches, its patch releases, a value immediately below the minimum, unknown WordPress versions, old PHP and multisite. The retired version-specific assertion was removed. Keep the single lower boundary test and the missing-version fallback.

### [ChangeTest](../../tests/Unit/ChangeTest.php)

| Method | What it establishes |
| --- | --- |
| `test_assignment_needs_owner_and_both_grants()` | An owner with both permissions may assign a helper. Missing settings permission or a different identity prevents assignment. |
| `test_retry_uses_normalized_target_and_version()` | Identical input preserves its digest. Padded IDs are invalid. Changing the helper or version changes the digest. |
| `invalid_fields()`, `test_rejects_invalid_field()` | Reject noncanonical identifiers, versions, request IDs and actions, including wrong types, whitespace and overflow. |
| `test_identifier_limit()`, `test_invalid_client_id()` | Preserve the largest representable ID and reject a padded client reference. |
| `test_stale_assignment_is_refused()` | A matching version is accepted. An older form cannot overwrite a newer assignment change. |
| `test_invalid_client_email_is_refused()` | A malformed address is refused before a client record can be written. |

`ASSIGN` holds one synthetic command. `$change` is its parsed form and `$digest` identifies its normalized contents. `$this` sets PHPUnit exception expectations. The database checks cover transaction rollback and receipt replay on a real database. No database mocks or future workflows are needed here.

## Existing coverage

### [RequirementsTest](../../tests/Unit/RequirementsTest.php)

| Method | Expected outcome |
| --- | --- |
| `test_minimum_pair()` | Accept the minimum pair and patch releases. |
| `test_studio_pair()` | Accept the target pair and the simulated newer patch values. |
| `test_old_php_is_refused()` | Return the PHP failure code below the minimum. |
| `test_old_wordpress_is_refused()` | Reject old and unknown WordPress versions. |
| `test_multisite_is_refused()` | Reject multisite even on a compatible version pair. |

### [AccessTest](../../tests/Unit/AccessTest.php)

| Method | Expected outcome |
| --- | --- |
| `test_owner_can_run_a_job_alone()` | The fully authorized owner needs no assignment. |
| `test_owner_without_permissions_is_denied()` | Identity alone confers no permissions. |
| `test_staff_must_be_assigned()` | Staff preparation requires assignment. Owner controls stay private. |
| `test_delivery_still_needs_project_access()` | An extra delivery grant cannot replace assignment or project permission. |
| `test_invalid_identity_is_denied()` | Missing and invalid identities fail every access check. |

The private helper `assert_denied( $access )` checks all six protected actions even with an asserted assignment. `$owner`, `$staff` and `$revoked` represent the account cases. `$ids` holds the identity pair for each invalid case.

### [StaffRoleTest](../../tests/Unit/StaffRoleTest.php)

| Method | Expected outcome |
| --- | --- |
| `test_default_role_is_clean()` | The two required grants produce no warning. |
| `test_media_grant_is_reported_without_blocking()` | Report `upload_files` as an extra grant while allowing the role. |
| `test_additions_are_sorted_and_denied_entries_are_omitted()` | Sort enabled additions and omit disabled additions. |
| `test_missing_and_disabled_requirements_are_named()` | Report both missing and disabled essentials even when another grant exists. |
| `test_disabled_read_is_missing()` | Treat an explicit denial of `read` as missing. |
| `test_missing_role_reports_both_requirements()` | An empty role has neither required grant. |

`REQUIRED` holds the baseline grants. `$role` is the edited permission map and `$result` is the comparison.

## Integration fixtures

These fixtures are outside the PHPUnit count. Use only disposable local sites with synthetic accounts.

**Empty collation.** Install the plugin files without activating them. Set `WP_ENVIRONMENT_TYPE` to `local`. Start with a fresh WordPress site using `DB_CHARSET=latin1` and an empty `DB_COLLATE`. Repeat on a second fresh site with both constants omitted. From each WordPress root, run the following with the actual absolute source path.

```sh
php -r 'require "wp-load.php"; require $argv[1];' /path/to/aperture-core/tests/Integration/empty-collation.php
```

The fixture activates the plugin. A wrong starting configuration, a prior install or an activation failure stops the check. On success the schema marker is 1 and the four studio tables share the fresh options table’s collation. Avoid applying this comparison to an older site that has changed its database settings.

**Security cases.** On a supported site use real forms to check unmodified field validation, unauthorized submissions, invalid nonces, retry conflicts, unchanged assignments and redacted contact and denial history. A successful retry cannot add a second receipt.

**Browser.** Run the existing walkthrough on a separate empty site hosted on loopback. Copy the two role fixtures into the test site's `wp-content/mu-plugins`. Enable `APERTURE_TEST_ROLE` and `APERTURE_TEST_GRANT` as local constants and set both environment variables to `1`. Set `APERTURE_EXPECT_LATIN1` to `1` for the warning or `0` for the UTF-8 control. Set `APERTURE_PREVIOUS_ZIP` to an archived plugin only for an upgrade run. Use `python3 tests/Integration/studio.py PORT` with Playwright and Chromium after building the current ZIP.


- [deny-first-grant.php](../../tests/Integration/deny-first-grant.php) uses an anonymous metadata filter. `$check` is the prior result, `$user_id` identifies the account, `$key` identifies the metadata field and `$value` contains the proposed grants. It simulates a failed first permission write.
- [edit-staff.php](../../tests/Integration/edit-staff.php) uses an anonymous deactivation callback. It changes `$role` to simulate an external edit.
- [empty-collation.php](../../tests/Integration/empty-collation.php) checks the initial WordPress `$wpdb` settings. `$aperture_plugin` identifies the installed entry point and `$aperture_result` captures WordPress activation. It reuses the table fixture after activation.
- [verify-charset.php](../../tests/Integration/verify-charset.php) runs in a bootstrapped local CLI site. `$aperture_db` is the studio database session. `$aperture_tables` holds five collation results for the four studio tables and the WordPress options table. Use this comparison only on a fresh site created under the same settings.
- [studio.py](../../tests/Integration/studio.py) drives the browser on a disposable loopback site. Browser assertions are separate from unit assertions.

### Deleted WordPress accounts

The existing [database lab](../../tests/Integration/lab.py) assigns an existing synthetic helper to two projects, calls WordPress account deletion from a non-admin request as another administrator, and checks account absence, both assignment removals, both project version increments, and two distinct `member.removed` receipts attributed to that administrator. This adds one integration scenario and no PHPUnit cases. See the [assignment cleanup addendum](../adr/0004-assignment-cleanup-addendum.md).

### Studio onboarding

Keep fresh installation and in-place replacement counts separate from the PHP unit suite. Record the exact build, environment, failures and skips in the [release addendum](../adr/0009-release-addendum.md).

The [browser walkthrough](../../tests/Integration/studio.py) exercises the actual WordPress form. It checks the blank first setup, contact link, persisted edits, invalid name and email, nonce rejection, owner-only access and recovery after reactivation. On replacement it starts with an owner who already has projects access and follows the setup link. These checks use WordPress permissions and site options directly and add no mock unit tests. See [ADR 0008](../adr/0008-studio-onboarding.md) for the contact contract. The hardened walkthrough captures the request identifier again after a reload, then checks an older open form separately from a retry of the committed request.

### Upload rules and transfer

[UploadPrototypeTest.php](../../tests/Unit/UploadPrototypeTest.php) reuses the existing PHPUnit suite, exercising the same rules as the uploader. Cases cover the plan ceiling and exact final chunk, empty input, malformed types and hexadecimal manifest, normalized creation metadata, measured chunk replay/conflict, confirmation cursor and deadline refresh, completion field and index checks, one-step completion, stale counts, busy and blocked decisions, exhausted starts, expiry precedence, sealed replay and cancellation. The fixture uses supplied hexadecimal manifests, binary body digests, state and time, not a network, database, clock or filesystem. These checks do not establish live replay safety, containment or decoder admission. See the [scope exception](../adr/0014-kickoff-addendum.md#owner-approved-isolated-logic).

The disposable [browser lab](../../tests/Integration/lab.py) interrupts one transfer, holds a competing session lock across an unconfirmed append, resumes from the database cursor, checks exact bytes and cancels the pending transfer. It uses a JPEG from the pinned WordPress distribution.

## Reporting the next run

After approval, add a dated entry for the exact source revision, PHP and PHPUnit versions, suite counts, assertions, skipped cases, failures and evidence location. Explain each new case here. Record cross-system behavior, limitations and decisions in the relevant ADR. For migration changes, repeat the [preservation exercises](../adr/0004-schema.md#historical-evidence-required-for-010) on real databases.

[Back to the wiki](readme.md)

## Local storage provider

The fresh WordPress lab runs [storage.php](../../tests/Integration/storage.php) with an unprivileged account and a temporary private directory. It checks exclusive creation and modes with umask 0022, partial append recovery, bounded reading under lock, traversal, symlink and directory refusals, eligibility and repeated deletion, and missing or unwritable roots. The separate reopen probe still exercises substitution and repeated offsets. Neither proves the live host or database reclamation.
