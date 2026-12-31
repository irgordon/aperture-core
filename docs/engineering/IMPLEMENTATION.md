# Aperture Studio · Implementation and operations

Use the [roadmap](../product/ROADMAP.md) for scope and the [governance rules](../governance/GOVERNANCE.md) for approvals. This guide covers the [Studio runtime](../../studio/aperture.php) through PR #23.

## 1. Deployment and compatibility

Use one WordPress site per studio. Verify the actual web worker, database, storage and HTTPS configuration. The [AD-01 evidence table](../adr/0020-studio-transactions.md) records the original host unknowns. [ADR 0021](../adr/0021-shared-host-fulfillment.md) adds Site Health evidence and the proposed Increment 7 delivery rules. Local checks establish no production capacity or compatibility claim.

| Component | Current requirements and checks |
| --- | --- |
| Runtime | WordPress 7.2+, PHP 8.4.0+, single site. PHP 8.3 is a negative fixture. |
| Media | GD JPEG and PNG encoding and decoding, Fileinfo and ZipArchive. TIFF also requires Imagick with TIFF and JPEG support. |
| Data | Nine Studio InnoDB tables. Owner designation also requires transactional WordPress options and user metadata. Verify advisory lock support and the actual site prefix. |
| Host | Trusted HTTPS, correct WordPress HTTPS detection, working email and a private writable directory outside every public mapping. Check permissions, free space and temporary paths. |
| Evidence | Local WordPress 7.2, PHP 8.4.29, MariaDB 11.8.10 and MySQL 8.4. Production proxy and private cache behavior still need verification. |

## Studio setup

Follow the [test studio guide](../wiki/STUDIO-GUIDE.md). Only the designated owner can configure the studio. Never remove the owner option to restart setup. Check settings and health after activation and after any change of host or storage. Keep loopback HTTP allowances out of the HTTPS test and production configurations.

## 2. Workflow milestones

Studio 1.0.0 accepts per-photograph uploads, issues invitations, captures selections and approvals, records manual payments and delivers matching finals through an authorized individual or ZIP transfer. The current release manifest is JSON. Visual proof management and batch final matching are available. Owners can record manual fulfillment from the approved work list when they will package and deliver photographs themselves. Manual fulfillment records the choice and emails the owner after commit. The client gallery shows that the photographer is preparing delivery. See [ADR 0021](../adr/0021-shared-host-fulfillment.md). Explicit manifest curation is deferred. P2 adds capacity and resumable work. P3 adds the separate public catalog. None of these future increments is a dependency of the current installation.

## 3. WordPress integration

Use the Studio plugin directory and its `aperture.php` entry point. Check native capabilities and project assignment on each administrator action. Verify the action nonce and business state independently. For a client, recheck the session, originating grant, project, current client and release where applicable. See [ADR 0019](../adr/0019-studio-authorization.md) and the [portal addendum](../adr/0019-portal-binding-addendum.md).

[ADR 0020](../adr/0020-studio-transactions.md) describes the transaction and lock order. Preserve session-bound writes and required receipts. End transactions before redirects, denial audits and email. Reconcile uncertain writes before retrying or removing files. Studio uses private local storage and manual payments. Payment gateways and cloud storage are outside the initial release.

## 4. Image and queue limits

| Studio 1.0.0 operation | Bound |
| --- | --- |
| Per file | 10 MiB by default, configurable from 1 to 64 MiB. PHP, WordPress and upstream request limits can be tighter. |
| Decoded dimensions | 25 MP by default, configurable up to 64 MP, subject to available memory |
| Studio-rendered proof | Watermarked JPEG, longest edge up to 1,800 pixels |
| Workstation-prepared JPEG | Export as sRGB with orientation and any proof watermark baked in. The uploader keeps compressed image data and structurally valid RGB ICC profiles up to 16 KiB. It strips EXIF, IPTC, XMP, thumbnails and comments. File and pixel limits apply. |
| Synchronous ZIP | Under 12 MiB (12,582,912 bytes) for the combined inputs and the finished archive, including ZIP overhead. The limit applies to new builds and restoration builds. |

The current uploader processes multipart files independently. Use exact project directories under the private root. Ingestion alone handles `originals/p{id}`. Delivery reads authorized files under `proofs/p{id}`, `finals/p{id}` and `archives/p{id}`. A hard worker termination can leave files for reconciliation. Avoid automatic deletion based only on age or extension.

The upload form displays the lower of the configured Studio limit and `wp_max_upload_size()`. A queued file keeps its selected preparation mode across interruptions and retries. Each multipart request must also fit the host POST limit. The server revalidates each upload.

## 5. Records and schema scope

The [Studio schema manifest](../../studio/includes/class-schema.php) defines `clients`, `projects`, `assets`, `selections`, `approvals`, `payments`, `tokens`, `releases` and `audit` under the site’s Aperture prefix. Store monetary values in integer cents. Treat uploaded and delivered bytes separately. The original digest and derivative length have different meanings.

[ADR 0018](../adr/ADR-0018.md) and its [schema specification](../adr/SCHEMA_EVOLUTION_SPEC.md) propose the 10-, 13- and 16-table stages. The only proposed first upgrade is 1.0.0 → 1.1.0. It requires owner approval, real-database migration checks, populated recovery and the applicable review under governance. No P1 schema is active in this build.

## 6. Verification

Run the [Studio regression instructions](../wiki/UNIT-TESTS.md#studio-transaction-races) in disposable environments. Use both the serial and multi-worker lanes. Compare the post-run private file inventory before uninstall. Exercise trusted HTTPS separately with clean browser sessions and captured test mail. Keep evidence of refused operations, partial batches, simultaneous writers, grant revocation and recovery. Apply the [security gates](SECURITY-GATES.md).

From the repository root with the locked development dependencies installed, run each check and record its result.

```sh
find studio -type f -name '*.php' -exec php -l {} \;
node --check studio/assets/admin.js
vendor/bin/phpcs --standard=docs/engineering/studio-phpcs.xml --report=json studio
vendor/bin/phpstan analyse -c docs/engineering/studio-phpstan.neon --no-progress --memory-limit=768M --error-format=json studio
```

Compare findings by file, method, rule, message and occurrence. Lower totals alone cannot establish zero additions. Record configuration, versions, source identity and outstanding findings with the candidate.

Run checks on each proposed change and on the exact release candidate. Pin tested versions in the build record and refresh them on upstream security releases. Run dependency audits on changes and weekly.

| Check | What to prove |
| --- | --- |
| PHP and frontend | Run the Studio checks above and applicable frontend lint and asset builds. |
| Studio integration | Exercise payment amounts, grant expiry, transitions, retry limits and replay behavior on disposable WordPress sites. |
| WordPress integration | Use a real transactional database with WordPress in an isolated environment. Exercise the supported minimums and the maintained studio configuration on single-site installations. Test denials, concurrent approval, replays, interrupted transfers, privacy handlers and migrations. |
| Browser | Use Playwright with owner, default staff, assigned delivery staff and two unrelated client sessions. Test a gallery with multiple pages, interrupted uploads, an expired link, a refund and a reopened approval. |
| Services | Capture mail in an isolated test mailbox and verify private storage before release. Never use studio secrets or client media in tests. |
| Recovery | Simulate upgrade failure, stopped jobs and an inaccessible private path. Verify restoration, permission boundaries and releases. |

Target WCAG 2.2 AA for both journeys. Combine axe checks with manual keyboard, contrast, focus, screen reader and mobile tests. Reserve image dimensions, paginate and lazy-load galleries. On the reference host, run signed-in mobile Lighthouse tests. Target performance at least 90, largest contentful paint at most 2.5 seconds, cumulative layout shift at most 0.1 and total blocking time at most 200 ms. Target interaction to next paint at most 200 ms when field data is available. Mark unavailable measurements as unverified.

## 7. Installation, upgrades and removal

Follow [ADR 0016](../adr/0016-studio-install-integrity.md). The current installer verifies compatibility and creates a fresh nine-table schema under a site lock. An unknown version, drift, forbidden legacy state or pending operation blocks normal use. An existing version string alone never proves completion. No migration or speculative repair runs on a public request.

Deactivation preserves data. Uninstall preserves data by default. Only a separately authorized, explicitly confirmed purge of a verified compatible installation may remove Studio records and files. Exercise destructive fixtures solely in a disposable lab.

## 8. Release and update checklist

Obtain separate release authorization. Use the Studio entry point and verify the exact package on a clean installation and a compatible populated site. Keep the package, checksum, test evidence and recovery instructions together. Verify that any build tool targets Studio before relying on its output.

### Build

Run `python3 scripts/build.py` and `python3 scripts/verify-release.py`. Match the license text, WordPress header, Composer metadata and package verifier. Never regenerate a historical release from a newer working tree. Use the original matching source for reproduction.

1. Verify the release commit, versions, checks, migration plan and changelog. Tag the reviewed source. Build using locked dependencies.
2. Create `aperture-core-X.Y.Z.zip` containing exactly one top-level `aperture-core/` directory with the entry point, LICENSE, PHP source, required production dependencies, translations, runtime templates and compiled assets. Exclude docs, development tools, test data, credentials, user data and repository metadata.
3. Test a fresh install and every supported upgrade path. Compute a SHA-256 checksum of the tested ZIP. Attach that ZIP, checksum, requirements, change summary and recovery notes to the release. [GitHub's automatic source archives](https://docs.github.com/en/repositories/releasing-projects-on-github/about-releases) are separate.
4. For a security fix, identify affected versions, impact, mitigation and the fixed version. Keep private client details out of release materials.

### Install

1. Confirm the requirements above and the candidate identity. Test a coordinated backup and restore before replacing files.
2. Install only the reviewed package. Verify version, pending state, permissions, private storage, mail, scheduling and a sample gallery. Reload forms.
3. If checks fail, stop writes and restore the matching backup. Never downgrade only the plugin across incompatible schemas.

## 9. Recovery and portability

Back up the database, configuration, private media and matching plugin together. Test restore in an isolated copy with external mail and notifications disabled. Reconcile later payments and revocations before reopening. Preserve historical receipts. Invalidate stale grants and sessions. Do not expose private media, credentials or bearer URLs in evidence. A portable export cannot replace a coordinated recovery set.
