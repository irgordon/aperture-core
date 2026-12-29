# Aperture Core · Implementation and operations

This plan describes work to build and verify. The [product requirements](../product/PRD.md) define acceptance. The [architecture](../architecture/ARCHITECTURE.md) defines the workflow. The [roadmap](../product/ROADMAP.md) controls version scope. See [ADR 0002](../adr/0002-foundation.md) for the foundation and [ADR 0003](../adr/0003-staff-role.md) for staff role checks. [ADR 0007](../adr/0007-wordpress-minimum.md) governs activation for the current build.

## 1. Deployment and compatibility

Run one WordPress installation on a suitable shared host or VPS. The studio deployment target on December 26, 2026 is WordPress **7.2** and PHP **8.6.1**. Before installation, confirm the current [WordPress release](https://wordpress.org/download/releases/), [PHP 8 security release](https://www.php.net/ChangeLog-8.php) and [WordPress PHP support table](https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/). Test and apply newer stable security fixes promptly.

[ADR 0007](../adr/0007-wordpress-minimum.md) sets the minimum at WordPress 7.2 and PHP 8.3. Test WordPress 7.2 with each PHP environment on isolated sites. Block unsupported core versions before studio classes load. Do not create tables, set a schema marker or change roles on refusal. Reconcile the plugin header, runtime check, notice, PHPCS configuration, WordPress stubs and [release verifier](../../scripts/verify-release.py) before packaging. Use the [release addendum](../adr/0009-release-addendum.md) for compatibility decisions.

The table below describes the full product. Apply each feature check when that feature is available. The current setup form collects the studio name and support email.

| Check | Deployment requirement |
| --- | --- |
| Site | Single site, HTTPS, working email and WordPress administrative access |
| PHP | Imagick with JPEG, PNG and TIFF support, sodium, mbstring, fileinfo and zip. PHP memory limit at least 512 MB. |
| Database | Maintained MySQL 8.0+ or MariaDB 10.6+ with InnoDB and transactional writes |
| Host | Reference VPS with 2 vCPU and 4 GB RAM, or shared hosting meeting the same job and memory checks |
| Scheduling | Host scheduler running WP-Cron or the Action Scheduler queue every minute |
| Files | Private writable temporary area for chunks and ZIPs. Local storage also requires a permanent location outside the web root. |
| Optional services | Credentials and encryption key only for selected integrations. Require signed payment callbacks for online checkout. |

On activation, detect unsupported versions, multisite and missing runtime features before loading incompatible code. Explain how to correct failures. During setup, test file isolation, available space, email, image codecs, scheduler progress and any selected services. Disable an unsafe destination or incomplete provider. Never fall back to public uploads. Show recent check results and retry actions on Health.

## Studio setup

[ADR 0008](../adr/0008-studio-onboarding.md) defines the owner’s setup form. Use the native WordPress admin form, table, card and notice styles. On the first claim, send the owner to Studio Settings. Existing installations without a saved profile show the owner a link on Projects. Enter and update a name and support email without touching core settings. Leave portal configuration out until the portal exists.

The [future stepper](../product/ROADMAP.md#guided-studio-setup--future-phase) will present a welcome message, the results of the system checks and guided setup. Read the results from the same checks that protect activation and Health. If WordPress cannot load the plugin, the installation or activation notice remains the place to explain the problem.

## 2. Workflow milestones

1. **Owner workflow.** Load the plugin safely. Designate the owner and implement project settings and access checks. Prove one private local upload, one watermarked proof, client approval, recorded payment and explicit delivery using sample photographs.
2. **Daily studio use.** Add assigned staff, resumable batches, comments, revisions, expiry, revocation, one-time codes, ZIP preparation, queue recovery, export and erasure.
3. **Optional services.** Verify S3 with CloudFront and the Stripe and PayPal checkout paths individually. A studio can leave all three unconfigured.
4. **Release checks.** Test the [minimum supported configuration](../governance/GOVERNANCE.md#supported-environment) and the maintained studio configuration. Record the exact WordPress and PHP versions. Complete the owner and client journeys, restore a backup and test installation and upgrade from the built ZIP.

These describe the eventual workflows. Follow the [version roadmap](../product/ROADMAP.md) for delivery order. Version 1.0.0 requires the full [acceptance table](../product/PRD.md).

## 3. WordPress integration

- Use `aperture-core/aperture-core.php` as the installed entry point. Include `Requires PHP`, `Requires at least`, `Text Domain`, `License`, `License URI` and the stage-appropriate update header described below. Guard direct access. Make the entry and preflight check parse on older runtimes before loading the autoloader.
- Map the PHP namespace `ApertureCore\` to `src/` with Composer PSR-4. Keep functions, capabilities, option names and hooks under `aperture_`. Use the `aperture-core` text domain.
- Use WordPress hooks, settings, options, REST controllers and the HTTP API. Bundle Action Scheduler without prefixing it so its version selection works. Isolate the AWS SDK with PHP-Scoper. Use the WordPress HTTP API for payment requests. Review dependencies before adding them.
- Keep Projects as the landing screen. Render admin controls with WordPress components and `@wordpress/element` where interaction warrants it. Use server-rendered portal templates, the Interactivity API and a plain JavaScript uploader. Load assets only on plugin screens.
- Use [WordPress capabilities](https://developer.wordpress.org/plugins/users/roles-and-capabilities/) and a project assignment check for staff. A client session is separate from WordPress login. The [access policy](../governance/SECURITY.md) defines both. Store no invitation or download secrets in IndexedDB.
- Use the Composer lockfile. The uploader ships directly without an npm build. Keep PHP_CodeSniffer, WordPress Coding Standards, PHPCompatibilityWP, PHPStan with WordPress stubs, PHPUnit and browser tooling in development dependencies.

## 4. Image and queue limits

[ADR 0006](../adr/0006-private-uploads.md) sets the approved design limits for 0.3.0. See [the roadmap](../product/ROADMAP.md) for status and [ADR 0015](../adr/0015-storage-upload-protocol.md) for development scope. The design covers private local storage, resumable transfers, two persisted validation steps and daily WP-Cron cleanup. Use a host trigger on quiet sites. Verify the host decoder policy and the real resolved storage root before enabling uploads. Proof processing and Action Scheduler are planned for 0.4.0.

| Setting | Design limit or value |
| --- | --- |
| Maximum file | 200 MB (200,000,000 bytes). Reject zero bytes at creation. |
| Maximum pixel count | 100 megapixels |
| Upload chunk | 5 MB, reduced to fit server and provider limits |
| Images per project | 2,000 |
| Preview and thumbnail | 2,048 px and 400 px on the long edge, without enlarging smaller images |
| Storage quota | Set during setup. Warn at 80% and block new uploads at 95%. |

Count temporary files, originals, finals, derivatives and ZIPs. Reserve space before accepting new work. The file ceiling is fixed. A stricter host or studio limit can only lower it. A file inside the ceiling can still exceed host resources. Reject it with a clear reason before decoding.

Use IndexedDB for resumable progress. Reconcile with the server's accepted chunk list after a reload. Request the same file again if the browser no longer has it. Verify its identity, stream assembly, validate the completed checksum and commit the private original once. Use bounded exponential backoff with jitter for transient failures.

Process one image per job with Imagick limits for memory, disk, pixels and time. Apply orientation, convert previews to sRGB, resize, remove sensitive metadata and watermark both preview sizes. Validate the result before exposing it. Keep originals unchanged. Build clean final copies and ZIPs in private working storage. Expire orphaned chunks and ZIPs separately.

Show queue age, depth, last successful run, failed jobs, storage availability and last valid provider event. Batch owner alerts to avoid an email per failed image. Recover missing jobs from durable pending work. Retry safely, cap retries and let the owner inspect persistent failures. When the owner opens Projects or Health, compare the last run to the expected schedule. This reveals a stopped queue even when no job can run.

## 5. Records and schema scope

Retain the [encoding rules](../adr/0004-encoding-addendum.md) on the active database connection. The resolved character set and collation govern both creation and inspection. Warn the owner when the verified tables use `latin1`. Leave any conversion to the administrator after backup and testing.

Use `$wpdb->prefix . 'aperture_'` for table names. Each table has an unsigned bigint primary key and UTC timestamps. Use integer minor units and currency codes for money. Store a single owner ID, studio defaults and encrypted provider settings in WordPress options. No studio identifier is needed on each row.

[ADR 0004](../adr/0004-schema.md) defines schema 1 for the active plugin. Only clients, draft projects, project assignments and append-only audit events belong to it. The [schema 2 design](../adr/0006-private-uploads.md#5-persist-the-minimum-records) covers upload sessions, images and original variants. The table below describes the longer-term product model. Follow ADR 0004 for schema 1 and [ADR 0006](../adr/0006-private-uploads.md#migration-and-interrupted-finalization) for schema 2. A saved version of 2 with the marker `1-to-2` requires final verification of all seven tables under the site lock before clearing the marker. See the [historical OP-1 decision](../adr/0004-schema.md#historical-op-1-closure) for the original preservation checks.

| Record | Important fields and constraints |
| --- | --- |
| `clients` | Name and email. Index email. |
| `projects` | Client ID, three states, terms, review hold, proof revision, current release and version. Index client and lifecycle. |
| `project_members` | Unique project and WordPress user pair. No owner row required. |
| `images` | Project, display filename and sort order. Index project. |
| `variants` | Image, type, file version, provider, private key, checksum, size, dimensions and status. Unique image, type and version. |
| `upload_sessions` | Project, user, chunk manifest, checksum and indexed expiry. |
| `selections` and `comments` | Scope both to project, image and revision. Keep one selection per image per round. Record comment author and text. |
| `approvals` | Unique project and revision. Preserve selected IDs, terms, total, approver reference and timestamp. |
| `payment_obligations` | Project, revision, due amount, currency, method and status. Index project. |
| `payment_events` | Obligation, provider, event and transaction IDs, verified amount, currency, payload digest and processing state. Unique provider and event ID. Manual entries require an owner and reason. |
| `releases` | Project, approval, recipient reference, exact variant versions, release time, actor and optional archive key and expiry. Keep the manifest immutable. |
| `grants` | Project, client, recipient binding, purpose, relevant revision or release, session binding, unique token hash, usage limits, expiry and revocation. |
| `sessions` | Project, client, unique token hash, code verifier, attempts, code expiry, consumption and session expiry. |
| `audit_events` | Project, actor, action, reason, request identifier and time. Append only. Index project and time. |
| Pending work | Persist work identifiers, command deduplication keys, input digests and dispatch status with the change. Index pending work for retries. |

Enforce relationships in application code and unique constraints in the database. Use a transaction for workflow changes. Check ownership and file references before cleaning data. The [architecture](../architecture/ARCHITECTURE.md) defines invalidation, replay and refund behavior.

## 6. Verification

Use the [security gates](SECURITY-GATES.md) alongside these checks. Record which are mandatory for the current change and which apply when a feature first ships. For 0.3.0, retain evidence of the migration trigger, authorization at each transfer step, limits measured on the host, isolated storage and successful recovery. A completed documentation review leaves runtime acceptance open.

Run the [source checks](../wiki/readme.md#check-the-build) on every candidate. For each database server, create two disposable WordPress 7.2 sites. On one set `DB_CHARSET` to `latin1` and `DB_COLLATE` to the empty string. Omit both constants on the other. Use the [activation fixture](../wiki/UNIT-TESTS.md#integration-fixtures) before any activation. For schema 2, start with the [file opening prototype](../adr/0006-private-uploads.md#private-file-opening-prototype) and [TIFF comparison](../adr/0006-private-uploads.md#decoder-and-tiff-compatibility) once authorized. Repeat the activation fixture before any table additions. Retest populated UTF-8 records in place. Record unsupported-version refusals separately from supported-site tests.

Run checks on each proposed change and on the exact release candidate. Pin tested versions in the build record and refresh them on upstream security releases. Run dependency audits on changes and weekly.

| Check | What to prove |
| --- | --- |
| PHP and frontend | Run `vendor/bin/phpcs --standard=docs/engineering/phpcs.xml .` from the root, PHPStan, JavaScript and style lint, and a clean asset build. |
| PHPUnit | Test amounts, grant expiry, transition rules, retry limits and replay behavior without WordPress. |
| WordPress integration | Use a real transactional database with WordPress in an isolated environment. Exercise the supported minimums and the maintained studio configuration on single-site installations. Test denials, concurrent approval, replays, interrupted transfers, privacy handlers and migrations. |
| Browser | Use Playwright with owner, default staff, assigned delivery staff and two unrelated client sessions. Test a gallery with multiple pages, interrupted uploads, an expired link, a refund and a reopened approval. |
| Services | Use fake providers for automated tests. Run sandbox transactions and private storage tests before release. Never use studio secrets or client media in tests. |
| Recovery | Simulate upgrade failure, stopped jobs and an inaccessible private path. Verify restoration, permission boundaries and releases. |

Target WCAG 2.2 AA for both journeys. Combine axe checks with manual keyboard, contrast, focus, screen reader and mobile tests. Reserve image dimensions, paginate and lazy-load galleries. On the reference host, run signed-in mobile Lighthouse tests. Target performance at least 90, largest contentful paint at most 2.5 seconds, cumulative layout shift at most 0.1 and total blocking time at most 200 ms. Target interaction to next paint at most 200 ms when field data is available. Mark unavailable measurements as unverified.

## 7. Installation, upgrades and removal

[ADR 0004](../adr/0004-schema.md) governs schema 1. Distinguish a clean installation from missing ownership data. Resume interrupted creation under the site lock and verify all four tables before advancing the schema version. Restore the original owner through the trusted administrator process. Job scheduling applies only once jobs exist.

- On activation check requirements, initialize tables and capabilities and schedule recurring work once. Protect setup until the owner is designated.
- Compare the saved schema version on load. Run versioned, restartable migrations under a lock. Prevent inconsistent writes during migration. Verify completion before advancing the version.
- On deactivation unschedule work and keep records, settings and files. On reactivation resume eligible work once. Recheck revocation and expiry before sending queued notifications.
- Preserve data on uninstall by default. An owner must explicitly opt into deleting local records and separately authorize remote object removal. The [governance rules](../governance/GOVERNANCE.md) apply.

## 8. Release and update checklist

The owner maintains one installable artifact. Select GitHub Releases or a personal HTTPS website as the primary download location. If both are used, publish identical bytes and the same checksum. The plugin has no dependency on a commercial updater, license server or WordPress.org listing.

### Build

Use the [source license decision](../adr/0005-source-and-documentation.md) and match the license text, WordPress header, Composer metadata and package verifier. Never regenerate a historical release from a newer working tree. Use the original matching source for reproduction.

1. Verify the release commit, versions, checks, migration plan and changelog. Tag the reviewed source. Build using locked dependencies.
2. Create `aperture-core-X.Y.Z.zip` containing exactly one top-level `aperture-core/` directory with the entry point, LICENSE, PHP source, required production dependencies, translations, runtime templates and compiled assets. Exclude docs, development tools, test data, credentials, user data and repository metadata.
3. Test a fresh install and replacement of the previous version. Compute a SHA-256 checksum of the tested ZIP. Attach that ZIP, checksum, requirements, change summary and recovery notes to the release. [GitHub's automatic source archives](https://docs.github.com/en/repositories/releasing-projects-on-github/about-releases) are separate.
4. For a security fix, identify affected versions, impact, mitigation and the fixed version. Keep private client details out of release materials.

### Notify

**Development builds before 0.10.0.** Use [`Update URI: false`](https://make.wordpress.org/core/2021/06/29/introducing-update-uri-plugin-header-in-wordpress-5-8/). The owner checks for releases and installs each ZIP manually. The plugin supplies no update feed, dashboard version notice or automatic package installer. Keep this setting until a real release origin is controlled and tested.

**0.10.0 milestone.** Record the selected origin and feed contract in the planned update decision. Before 1.0.0, set a unique [Update URI](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/) to prevent a name collision with a directory plugin. That header alone does not discover releases. For dashboard notices, use the [hostname update filter](https://developer.wordpress.org/reference/hooks/update_plugins_hostname/) scoped to this plugin and a controlled, read-only HTTPS source for version information.

Validate the response, version and allowed host. Cache checks and display the last successful check. Provide a release information link only. Omit automatic package installation and never send project or client data. When metadata is unavailable, show that the status is unknown and let the owner check the release page manually. For a private repository, keep GitHub credentials out of the plugin and use manual checks if there is no accessible feed.

### Install

1. Check that WordPress is at least 7.2 and PHP is at least 8.3. Update the backed-up site first if needed. Sign in to the selected distribution site if necessary. Obtain the built ZIP and compare its SHA-256 digest with the trusted release record. Stop on a mismatch. A digest verifies file equality, so also verify the release source.
2. Back up the database, settings and private files. Check the separately held encryption key. Test upgrades on an isolated copy before changing the studio site.
3. Use the WordPress plugin upload screen to install or replace the plugin. Verify the version, migration state, access rules, scheduler and a test gallery. Check a previously revoked link.
4. If checks fail, stop writes and restore the matching backup. Never downgrade only the plugin across incompatible schema versions.

WordPress core security patches and PHP runtime updates follow the site's own administration and hosting processes. The plugin does not replace either runtime.

## 9. Recovery and portability

Use host or storage tools to back up the database, settings, private media, provider references and matching plugin build. Keep the encryption key separately. Test a restore before upgrades and after changes to storage or key handling. Use a private copy with email, checkout and outbound notifications disabled. Reconcile payment changes and access revocations since the backup, invalidate stale grants and sessions, then verify before reopening the site.

Provide a separate owner-only export with versioned JSON, a media inventory, checksums and optional files. Omit credentials, tokens and secrets. An export supports portability. Full recovery requires the backup set above. Automated backup APIs are deferred.
