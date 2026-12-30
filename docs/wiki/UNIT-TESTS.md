# Studio integration checks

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
