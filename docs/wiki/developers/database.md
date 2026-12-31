# SQL schema

Aperture stores clients and projects in two InnoDB tables per WordPress site.
A project is a session in the database. One client can have many sessions.

| Table | Columns | Primary key | Unique keys | Other indexes |
| --- | ---: | --- | --- | --- |
| `{prefix}aperture_clients` | 7 | `id` | — | `email(191)`, `last_name` |
| `{prefix}aperture_sessions` | 25 | `id` | `reference`, `slug` | `client_id`, `stage`, `scheduled_at` |

The [schema version 1 SQL](../../adr/0004-project-records-session-lifecycle-and-private-access.md#2-schema)
lists the column types, defaults and indexes. The [installer](../../../plugin/includes/class-database.php)
uses `$wpdb->prefix` for the table names and the site's character set and collation.
Both primary keys are auto-incrementing unsigned integers. Timestamps use UTC.

## Clients

Each row holds `id`, `first_name`, `last_name`, `email`, optional `phone`,
`created_at` and `updated_at`. Clients may share an email address. The index
covers the first 191 characters of the 254-character field. Compare the full
address when looking for matches.

## Sessions

| Purpose | Columns | Rules |
| --- | --- | --- |
| Identity | `id`, `client_id`, `reference`, `slug` | `client_id` refers to the client primary key. Aperture enforces the relationship in application code. |
| Planning | `title`, `session_type`, `scheduled_at`, `location` | Only the title is required at creation. |
| Intake | `inquiry_source`, `inquiry_reference` | Optional source and external identifier. |
| Lifecycle | `stage`, `outcome`, `notes` | Starts at `inquiry` with a null outcome. Notes are internal. |
| Booking | `agreement_signed_at`, `agreement_waived_at`, `deposit_confirmed_at`, `deposit_waived_at` | Confirmations and booking-only waivers have separate timestamps. |
| Cover | `cover_file`, `cover_x`, `cover_y` | Optional basename and focal point, centered at 50, 50 by default. |
| Access | `access_hash`, `access_expires_at`, `access_revoked_at` | Initially null. The slug grants no access. |
| Record history | `created_at`, `updated_at` | Set together on creation. |

The schema reserves fields for booking, covers and invitations. These workflows
are still under development.

## Installation and upgrades

The [activation and admin hooks](../../../plugin/includes/class-plugin.php)
run installation on activation and check for upgrades during admin initialization
for users with `manage_options`. The installer applies `dbDelta()`, checks for
remaining changes without executing them and confirms both tables use InnoDB.
Only then does it record `aperture_db_version = 1` in WordPress options.
This schema version is independent of the plugin version.

## Creating a project

[`Session::create()`](../../../plugin/includes/class-session.php) locks the client
row in a transaction, inserts the inquiry with a temporary unique reference
and reads the assigned session ID. It replaces the temporary reference using
both the ID and the temporary value to identify the row.

The permanent reference includes the studio prefix, the creation year in the
site timezone and the ID padded to at least four digits, such as `STUDIO-2027-0001`.
The sequence follows the table ID across years. The transaction commits only
when exactly one row is updated. A failed write or a reference longer than
32 characters rolls back the insertion.
