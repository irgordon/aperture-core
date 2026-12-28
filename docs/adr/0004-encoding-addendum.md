# ADR 0004 addendum · Database encoding and activation

**December 27, 2026 · Historical compatibility fix · Superseded by 0.2.1 · Schema 1**

A site can now finish setup when WordPress leaves its database character set or collation blank. This patch keeps the four tables, owner, grants and schema version from [ADR 0004](0004-schema.md). It adds no migration, public interface or dependency.

## Historical failure

A character set defines which text the database can store. A collation controls how it compares text. WordPress can supply one, both or neither. Core [determines these values](https://developer.wordpress.org/reference/classes/wpdb/determine_charset/) and [omits empty clauses](https://developer.wordpress.org/reference/classes/wpdb/get_charset_collate/) from its table options.

Aperture Core 0.1.0 always emitted both SQL identifiers. An empty collation produced an invalid table statement. The four tables were absent, the schema marker was 0 and the notice suggested checking a backup. Omitting the empty clause alone would still leave the verifier comparing a real collation with an empty string.

## How the patch decides

[Schema::resolve_encoding()](../../src/WordPress/Schema.php) uses the existing studio database session and prepared metadata queries. It resolves the settings once for that session before table creation and verification. The global WordPress settings stay untouched.

| Effective WordPress values | Source of the pair used by Aperture |
| --- | --- |
| Both present | Keep the values WordPress supplied. No lookup. |
| Character set only | Read the server’s default collation for that character set from `information_schema.CHARACTER_SETS`. |
| Collation only | Look up the matching character set in `information_schema.COLLATIONS`. |
| Both blank | Read the current database’s defaults in `information_schema.SCHEMATA`. |

If a lookup cannot identify one complete pair, setup stops and asks the administrator to check the settings. When an existing table uses a different collation, setup stops and names the mismatch. See the [retry instructions](../wiki/STUDIO-GUIDE.md#retry-an-interrupted-installation). No table is converted. A site using `latin1` still has that character set’s limits. Changes to server defaults may require the administrator to confirm the original settings.

## Continuing regression

The original verification matrix and archives retain their historical digests. The [new regression](../../tests/Integration/empty-collation.php) starts on a fresh local site with the plugin inactive. It requires an empty effective collation and tests activation before invoking the original [table check](../../tests/Integration/verify-charset.php). See [ADR 0007](0007-wordpress-minimum.md) for current results and the historical comparison.

The new check covers schema 1. Reuse it on the source baseline before starting the [planned schema 2 migration](0006-private-uploads.md#migration-and-interrupted-finalization) once authorized. The [historical OP-1 decision](0004-schema.md#historical-op-1-closure) applies to the original build.
