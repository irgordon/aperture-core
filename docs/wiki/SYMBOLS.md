# PHP reference

## Studio transaction boundary

[Admin](../../studio/includes/class-admin.php) uses `lock_financial_state()` for manual entries and hold reviews. It takes the project lock and reads the current approval before calling `compute_financial_state()` for the ledger, balance and eligibility. The same evaluator supplies the payment screen and release preflight. `lock_delivery()` locks releases before grants. `retire_delivery()` revokes them under those locks. `release_plan()` matches the stored approval to its current finals. [Media](../../studio/includes/class-media.php) stages the ZIP and verifies its identity during promotion. `archive_unreferenced()` checks for an uncertain write before compensation. `Media::ingest_upload()` stages a pair of exclusive files per photograph. `accepts_upload()` rechecks the locked round and approval. `upload_unreferenced()` and `finish_upload_file()` govern recovery and descriptor-bound cleanup. `finish_financial_action()` runs after the transaction ends.

[Security](../../studio/includes/class-security.php) owns the transaction outcome, live connection checks, site owner lock and required receipts. [Portal](../../studio/includes/class-portal.php) shares the locked proofing project and invitation checks across autosaves and approvals. See [ADR 0020](../adr/0020-studio-transactions.md) for the order of operations.

[Schema](../../studio/includes/class-schema.php) defines the nine current tables and installation markers. [ADR 0018](../adr/ADR-0018.md) describes future fields. The proposed tables and service names are absent from Studio 1.0.0.

## Legacy plugin and prototype reference

The following sections describe the root plugin and its experiments. See the [historical additions and changes](../adr/0010-stabilization.md#reference) and [test summaries](UNIT-TESTS.md).

The [upload experiments](../adr/0011-verification-addendum.md) run separately from the plugin.

## Naming rules

Use the [WordPress PHP naming conventions](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/#naming-conventions) with the [project ruleset](../engineering/phpcs.xml). Follow the [minimal PHPDoc rule](../engineering/CODING_STYLE.md#minimal-phpdoc) in source and tests. Keep detailed explanations of identifiers here.

| Kind | Convention | Example |
| --- | --- | --- |
| Variables, parameters, properties and methods | Lowercase words separated by underscores. Name the value or action precisely. | `$actor_id`, `can_open_projects()` |
| Plugin functions, custom actions, option keys and capabilities | Lowercase with the `aperture_` prefix | `aperture_activate()`, `aperture_owner_id` |
| Classes | Capitalize each word and separate words with underscores. Keep acronyms uppercase. | `Access`, `Setup` |
| Class constants | Uppercase with underscores | `STAFF_DEFAULTS` |
| Class files | Match the namespace path and exact class spelling under `src/` using PSR-4 | `WordPress/Setup.php` |

The filename exemptions apply to PSR-4 paths only. Preserve WordPress identifiers, PHP special names such as `__construct()` and the existing PHPUnit class names. Keep display labels separate from persisted keys.

## Entry point

[aperture-core.php](../../aperture-core.php) declares these functions in `ApertureCore`.

| Function | Responsibility and variables |
| --- | --- |
| `aperture_requirement()` | Pass the PHP version, WordPress global `$wp_version` and multisite flag to the compatibility check. |
| `aperture_environment_error()` | Translate the `$problem` code into a user-facing message. An empty result allows startup. |
| `aperture_activate()` | On activation, stop on a nonempty `$message` or run `Schema::ensure()`. Translate a setup `$error` into a safe notice. |
| `aperture_user_deleted( $user_id )` | Listen for WordPress account deletion on supported requests and report failed cleanup in a redacted server log. |
| `aperture_start()` | On `init`, call `Admin::start()` on a supported admin request. The anonymous `admin_notices` callback captures `$message` for an eligible administrator. |

## Runtime classes

| Class and source | Purpose |
| --- | --- |
| [ApertureCore\Requirements](../../src/Requirements.php) | Check compatibility before loading the remaining plugin classes. |
| [ApertureCore\WordPress\Setup](../../src/WordPress/Setup.php) | Resolve identity, provision the staff role and handle first designation. |
| [ApertureCore\Projects\Access](../../src/Projects/Access.php) | Evaluate a single account's access from the supplied identity and permissions. |
| [ApertureCore\WordPress\Studio](../../src/WordPress/Studio.php) | Display and save owner-only studio details. |
| [ApertureCore\WordPress\Admin](../../src/WordPress/Admin.php) | Register and render owner and staff screens. |
| [ApertureCore\WordPress\Database](../../src/WordPress/Database.php) | Use the current WordPress session without replay after disconnection. |
| [ApertureCore\WordPress\Schema](../../src/WordPress/Schema.php) | Verify schema 1 or 2 and resume authorized migrations. |
| [ApertureCore\WordPress\Workspace](../../src/WordPress/Workspace.php) | Show drafts, client forms, assignments, history and recovery. |
| [ApertureCore\Projects\Change](../../src/Projects/Change.php) | Normalize and validate a command. |
| [ApertureCore\Projects\Records](../../src/Projects/Records.php) | Apply a change and audit it in one transaction. |
| [ApertureCore\Projects\Audit](../../src/Projects/Audit.php) | Read a prior receipt or append an event. |

### Requirements

`problem( $php_version, $wordpress_version, $multisite )` returns `multisite`, `php`, `wp` or the empty string. The values are runtime inputs. The method checks them in that order. The required minimums are PHP 8.3 and WordPress 7.2. An older core returns `wp` before studio classes load.

### Setup

| Method | Variables and result |
| --- | --- |
| `activate()` | `$role` holds the WordPress role. `$missing` lists the required grants that would block activation. |
| `staff_role_status( $capabilities )` | Filter the role map into `$enabled` grants. Sort `$extra` and return the `missing` and `extra` lists. |
| `initialize()` | Use `$db`, `$active`, the prior `$state` and `$owner` to establish an `$expected` setup state. |
| `valid_owner()`, `owner_id()` | Validate the stored `$value` as a positive `$id` belonging to an existing account. Require a completed claim for access. |
| `administrator()`, `can_designate()` | Require `manage_options` and `promote_users`. Start only on an empty unclaimed studio. Resume only as the original candidate. |
| `access()` | Build an Access instance. Delivery requires both an individual grant and effective permission. |
| `can_recover()`, `granted()` | Verify identity and native permissions. Test each effective `$capability` against the reloaded `$stored` user. |
| `designate()`, `claim()` | Handle `admin_post_aperture_designate_owner`. Check `$_SERVER` for POST, validate the nonce and lock. Apply grants to `$user`, restore `$previous` grants if verification fails and use `$audit` to record a successful claim. An `$error` leaves setup closed to other accounts. |

| Constant | Meaning |
| --- | --- |
| `OWNER` | The `aperture_owner_id` option. |
| `STATE` | The `aperture_owner_state` option. It records unclaimed, a pending candidate and request, or claimed. |
| `CAPS` | `aperture_manage_projects`, `aperture_manage_payments`, `aperture_manage_delivery` and `aperture_manage_settings`. |
| `STAFF_DEFAULTS` | `read` and `aperture_manage_projects` on `aperture_staff`. |

### Access

`__construct()` stores `$actor_id` and `$owner_id` as integers. The four booleans `$projects`, `$payments`, `$delivery` and `$settings` describe permissions on `$this`. The caller supplies `$assigned` for the specific project.

| Method | Allowed when |
| --- | --- |
| `is_owner()` | A positive actor ID matches the owner ID. |
| `can_open_projects()` | Both IDs are positive and the actor has project permission. |
| `can_prepare( $assigned )` | The actor can open Projects and is the owner or is assigned. |
| `can_manage_projects()` | The actor is the owner with project permission. |
| `can_deliver( $assigned )` | The actor has delivery permission and can prepare this project. |
| `can_manage_payments()` | The actor is the owner with payment permission. |
| `can_manage_settings()` | The actor is the owner with settings permission. |

### Admin

| Method | Variables and result |
| --- | --- |
| `start()`, `check_action()` | [Administration](../adr/0010-stabilization.md#reference) |
| `retry()`, `failure()` | Handle `admin_post_aperture_retry`. Translate a failure `$code` into a safe `$message`. Name `$missing` grants on the `$role` when applicable. |
| `register()` | On `admin_menu`, use `$access` and `$setup` to choose the menu `$capability` and whether to show Health. |
| `projects()` | Recheck `$access` and display the initial form or the appropriate workspace. |
| `clients()`, `settings()`, `history()`, `screen()` (private) | Dispatch the existing authorized renderers through `$render`. A caught runtime exception sets HTTP 503 when headers remain writable and displays an escaped pause message. |
| `setup_form()` (private) | Show the signed-in account and post the `aperture_designate_owner` action with its nonce. |
| `health()` | `Admin::start()` retains the character set from the verified studio session in `self::$charset`. Only the owner sees the `latin1` warning. Read `$staff` and its permission comparison `$roles`. Populate `$rows` for each `$extension` and escape each `$name` and `$value` for display. |

### Studio

| Method | Variables and result |
| --- | --- |
| `render()` | Open `aperture-core-settings` for the owner. Read `$raw` through the checked database session, distinguish an absent option from a failed query and attach its keyed `$revision` as `aperture_revision` beside a new `request_id`. Render validated `$details` only. |
| `save()` | Handle `admin_post_aperture_save_studio`. Check the owner, settings grant, method and `aperture_save_studio` nonce. Read `aperture_studio_name` into `$name` and `aperture_support_email` into `$email`. A rejected submission leaves both values unchanged. |
| `valid()`, `valid_name()` | Check the name and support email before storage and before display. |
| `store()` | Under the writer lock verify `$engine`, schema and grants. Compare `$old` with the serialized `$next` value. Reject any changed contact based on a stale revision. Bind `$request` to `$actor` and contents in `$audit`. Commit the option and `studio.updated` receipt or roll back on `$failure`. |
| `details()` | Read the non-autoloaded site option `aperture_studio` named by `OPTION`. Return `name` and `support_email` as strings, or null for an incomplete record. |
| `summary()` | Display the owner’s contact card or a link to finish setup. The caller checks `can_manage_settings()` before loading details. |

### Database

| Methods | Values |
| --- | --- |
| `__construct()`, `check_connection()` | Bind the current `$wpdb` handle. Never reconnect for this operation, regardless of the WordPress `$allow_bail` flag. |
| `run()`, `change()`, `rows()` | Prepare `$sql` with `$args`, execute `$query` and check `$result`. Map each `$record` into a `$row` by `$key` and `$value`. Require one affected row for a record change. |
| `acquire()`, `release()` | Use a database and prefix specific `$lock_name`. Check `$lock` for successful acquisition. |
| `option()`, `persist()` | Read `$name` directly from storage. Replace `$old` with `$next` only when the prior value matches. Verify `$changed` and read back the result. |

### Schema

| Methods | Values |
| --- | --- |
| `ensure()`, `require_current()`, `migrate()` | Read `$version` from `VERSION` (`aperture_schema_version`). `$install` allows a migration. `$active` distinguishes activation. Verify the version again under lock. |
| `resolve_encoding()` | Resolve missing `$db->charset` or `$db->collate` on the studio session. Require one `$defaults` row containing `charset_name` and `collation_name`. Keep the global WordPress connection settings unchanged. |
| `inspect()`, `verify()` | For `$names`, match `$tables`, `$columns` and `$indexes` to the declared `COLUMNS` and `INDEXES`. Track `$existing` and `$missing` for each `$table`. |
| Column comparison | Normalize each `$column` by `$kind`, `$nullable` and `$extra`. Compare the resulting `$fields` with `$expected`. |
| Index comparison | For each `$index`, group the ordered `$item` with its `$prior` columns under the `$label` and `$name`. Compare `$actual` keys from `$keys` to `$wanted`. |
| `create()`, `empty_studio()` | Build `$parts` from the approved `$suffix` and column `$type`. The shared numeric type is `ID`. Check for any records before a first claim. |

The failure code `charset` means the database returned no unambiguous pair. The code `collation` identifies an existing table with different text comparison rules. `Admin::failure()` translates both for the administrator.

The table names combine the site prefix and `aperture_` with `clients`, `projects`, `project_members` and `audit_events`. See [ADR 0004](../adr/0004-schema.md) for the storage contract.

### Change, Records and Audit

| Methods | Values |
| --- | --- |
| `Change::__construct()`, `parse()` | Match the submitted `$action` and `$request` in `$input`. Validate each `$field` from `FIELDS` and store only `$valid` values in `$data`. |
| `allowed()`, `digest()`, `check_version()` | Check `$access`, fingerprint the normalized fields and compare the expected version to `$current`. |
| `Records::__construct()`, `save()`, `apply()` | Bind `$db`. Authorize `$actor` for `$change`. Use `$audit` to return a stored `$receipt` or save a new `$result`. Roll back on `$failure`. |
| `Records::remove_deleted_user()`, `user_exists()`, `remove_member()` | Verify the persisted account is absent, process bounded `$rows` under the writer lock, derive the deletion request from the assignment ID, and commit each removed assignment, project version and receipt together. Normal removal uses the same checked operation. |
| `parent_version()`, `write()` | Lock `$id` in its `$table` and read the version from `$rows`. Update `$clients`, `$projects` or `$members` using `$client`, `$project`, `$user` and the next `$version`. |
| `Audit::denied()` | Bind `studio.denied` or `workspace.denied` to the authenticated actor and UTC minute. Use `access.denied` for the reason. No event before ownership is established. |
| `Audit::__construct()`, `receipt()`, `append()` | Match the request by actor, action and `$digest`. Choose a fixed reason for the action and reject unknown actions. Record the affected `$subject` and require one event `$written`. |

### Workspace

| Methods | Values |
| --- | --- |
| `save()` | [Form outcomes](../adr/0010-stabilization.md#reference) |
| `form()`, `submit()` | Open a nonce-protected form for `$operation` with hidden `$fields` and a submit `$label`. |
| `clients()`, `client_form()` | Render `$clients` and the current `$client` or an empty form. |
| `render()`, `edit()` | Select `$projects` for the `$owner` or the signed-in helper. Draft controls use the selected `$project`. |
| `batch()`, `batch_links()` | Read `aperture_members_<project ID>` independently and share `aperture_candidates`. Keep only visible page keys in `$navigation`. Render navigation from `$batch` and the extra row flag `$more`. |
| `Memberships::read()` | Bind offsets from `$pages` by visible project ID. Exclude assigned candidates even when their membership is off the current page. |
| `staff()` | [Membership lists](../adr/0010-stabilization.md#reference) |
| `history()`, `recovery()` | Render each `$event` from `$events` or confirm the original owner's recovery. |
| `page()`, `pages()` | Calculate the page `$offset` using `PAGE_SIZE`. Use `$count`, the `HOME` path and a menu `$suffix` for the next or previous `$url`. |

### Isolated upload prototype

These tested rules now run under `ApertureCore\Upload`. [Host](../../src/Upload/Host.php) verifies the injected profile. [Sessions](../../src/Upload/Sessions.php) checks current access, reserves capacity and serializes recovery, confirmation and cancellation. [Uploads](../../src/Upload/Uploads.php) owns the REST callbacks and Projects controls. Local bridges a bounded body to its checked stream and reports available space.

| File and methods | Values |
| --- | --- |
| [Chunk_Plan](../../src/Upload/Chunk_Plan.php) · `parse()`, `offset()`, `length()`, `accepted_bytes()`, `same_as()`, `chunk()` | Check the fixed plan against passed-in limits and decode lowercase hexadecimal digests; derive progress and classify measured chunks as append, replay, gap or mismatch. |
| [Request_Fields](../../src/Upload/Request_Fields.php) · `completion()`, `chunk_index()`, `allowed_extension()`, `creation_metadata()`, `same_creation()`, `error_status()` | Check typed step/count and zero-based index, normalize the display basename, compare canonical creation fields and plan, and map approved refusal statuses. No transport or authorization. |
| [Session_Rules](../../src/Upload/Session_Rules.php) · `deadline()`, `chunk()`, `after_chunk()`, `terminal_action()`, `completion()`, `after_success()`, `cancellation()` | Classify a supplied snapshot and project a confirmed chunk, seal or successful step advancement. A work decision never performs work or records an attempt; the session service must establish authority, locks and durable state. |

[Back to the wiki](readme.md)

## Private storage

These internal types live under `ApertureCore\Storage`. See the [provider contract](../adr/0015-implementation-addendum.md). They register no routes or settings.

| Symbol | Purpose |
| --- | --- |
| [Provider](../../src/Storage/Provider.php) | Verify a root, create, inspect, append, read bounded slices, reconcile confirmed digests and delete eligible objects. |
| [Local](../../src/Storage/Local.php) | Check the configured canonical root against injected site, revision, root fingerprint, device, inode, service identity and optional dedicated group. The host callback supplies a current mapping and trust review including ACLs, service groups and writers. Never derive approval from request fields. |
| [File_Identity](../../src/Storage/File_Identity.php) | Compare structural fields separately from size and modification time. |
| [Storage_Error](../../src/Storage/Storage_Error.php) | Return only an approved reason. Keep native errors private. |

The caller generates a random 32-byte key, uses lowercase hex for the provider and binds it to the session before creation. Pass a verified chunk stream at its starting position. The caller owns the input. A read consumer receives byte strings only. Pass confirmed lengths and binary SHA-256 values in order to reconcile. The session service must serialize cursor changes and quota release. A successful unlink returns true. Verified absence returns false. Both require checking durable accounting before crediting space.
