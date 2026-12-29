# Uploads · Approved design for 0.3.0

See the [roadmap](../product/ROADMAP.md) for status. On a configured disposable site, open Projects, choose a JPEG on a draft and select **Upload or retry**. After a reload select the same file and choose **Resume**. **Awaiting validation** means the transfer finished. Keep Projects open for the result or return later. **Accepted** means the studio has a verified private original. **Rejected** means the file failed validation. Check the source and export a fresh JPEG. Neither result creates a public link or preview.

### Disposable configuration

Use schema 2, a secure browser context, a dedicated private volume and a local or development WordPress environment. The [loopback lab](../../tests/Integration/lab.py) shows the temporary configuration. Set `APERTURE_PRIVATE_ROOT` and inject `APERTURE_UPLOAD_LAB` only after checking writers, ACLs, denied direct access, all served paths, private request buffering and upstream body and rate limits. Use a non-root service account, owner-only permissions and a constant pinned approval. Never regenerate the approval from a live path on each request.

Supply the reviewed `served` roots, `revision`, `trusted` assertion and byte values for `quota`, `scratch`, `file` and `chunk` after reserving overhead. Pin the site URL, revision, UID, null group, canonical root SHA-256, device and inode in `approval`. Change the revision when mappings change. The lab uses generated settings for one disposable site only. No production fallback. Disable the fixture to withdraw access. Keep private bytes and reservations together if a transfer needs recovery.

### Running the JPEG worker

Use the same service account, site configuration and private mount as the web process. Configure a dedicated WP-Cron process with private temporary storage, a finite PHP memory limit and independent process and time limits. Run `wp-cron.php` every minute on the test host. Disable request-driven cron if only that process has the reviewed decoder configuration.

Before starting PHP, point `MAGICK_CONFIGURE_PATH` at the private directory containing the reviewed `policy.xml`. Use the [JPEG lab policy](../../tests/Integration/jpeg-policy.xml) on an isolated site. Verify its effective coder, delegate and resource restrictions on that build and pin its lowercase SHA-256 as `jpeg_policy` in `APERTURE_UPLOAD_LAB`. This profile allows one validation worker per site, one decoder thread, 256 MiB of pixel memory and no mapped or disk cache. A large photo can exceed this budget below the 100 MP ceiling. These are disposable lab settings.

Sealing schedules one check. The first pass verifies every chunk and the JPEG header. A separate job rechecks the bytes and decodes the image before committing it. An hourly event recovers missed work. If the policy or storage checks block work, the photo remains pending until the problem is corrected or the deadline passes.

## Full milestone design

| Situation | Action | What Aperture would keep |
| --- | --- | --- |
| First use | Have the administrator confirm the private folder, decoder policy and host scheduler. Check Health and set the quota. | The location check and limits. The browser never receives the folder path. |
| Start an upload | Open a draft you can access and select a nonempty JPEG, PNG or single-image TIFF. | A private transfer tied to the signed-in account and the draft. |
| Connection drops | Reopen the project, choose Resume and reselect the original if prompted. | Confirmed pieces. The browser checks the file before sending the rest. |
| File differs | Select the original or cancel and start a new transfer. | The prior transfer stays separate so two files cannot be mixed. |
| Progress reaches 100% | Wait for Saved privately. If interrupted, reopen the project to finish the saved check. | A verified original and one activity entry after validation succeeds. |
| Validation stops twice at the same step | Ask the owner to check Health before starting a new upload. | A failure reason. The photo stays unavailable. |
| Cancel | Cancel an unfinished transfer. | Saved originals remain intact. Temporary bytes count toward storage until removed. |
| Access changes | Ask the photographer to review the assignment. | A new assignment requires a new transfer. A helper cannot continue another person's upload. |

An upload expires after 24 hours without a newly confirmed chunk. Sealing starts a separate 24-hour validation deadline. Expiry stops the transfer but leaves its space reserved. In **Projects**, choose **Cancel upload** on an expired transfer to remove the private file and release its reservation. If removal fails, the reservation stays visible for another attempt. Daily WP-Cron cleanup uses the same removal checks as Cancel and retries outstanding removals. It never validates a photo.

A TIFF with an embedded preview may need a flattened export. The [preview rule](../adr/0006-private-uploads.md#decoder-and-tiff-compatibility) remains provisional. For the first comparison, use non-client TIFFs from Lightroom, Photoshop and the studio’s cameras alongside a genuine multipage file. Record the export settings and how the decoder identifies the primary image and any previews before deciding which files to accept.

The file limit is **200 MB (200,000,000 bytes)**. A site or host can lower it. An empty file is refused before it takes up a slot or reserves space. At 80% of the selected quota Health warns the owner. New reservations stop before reaching 95%.

## Maintainer reference

Assess [safe file opening](../adr/0006-private-uploads.md#private-file-opening-prototype) alongside the TIFF comparison before closing 0.3.0. If the hosting setup cannot prevent a link change from redirecting a file operation, keep that location disabled.

The [PHP reference](SYMBOLS.md) remains the inventory of implemented code. The following existing methods would be reused.

| Existing method | Role in the design |
| --- | --- |
| [Setup::access()](../../src/WordPress/Setup.php) | Resolve the signed-in actor, studio owner and effective capabilities. |
| [Access::can_prepare()](../../src/Projects/Access.php) | Apply the owner or current assignment rule. Also check the uploader and stored membership for each session. |
| [Access::can_manage_settings()](../../src/Projects/Access.php) | Restrict the storage check and quota change to the owner. |
| [Schema::ensure() and Schema::require_current()](../../src/WordPress/Schema.php) | Verify the schema before use and recheck the current version under the writer lock. |
| [Database::acquire() and Database::release()](../../src/WordPress/Database.php) | Serialize capacity reservations, progress and commitment with other studio writes. |
| [Audit::append()](../../src/Projects/Audit.php) | Record one successful commitment with the image and project IDs. The session record resolves retries. |

### Design reference

These identifiers describe the approved design. The browser requests sealing. WP-Cron runs the two validation steps.

| Name | Meaning |
| --- | --- |
| `APERTURE_PRIVATE_ROOT` | Administrator-supplied absolute private directory. Never a URL or a browser parameter. |
| `APERTURE_STORAGE_REVISION` | Host operator's revision of the reviewed public mappings. A change invalidates approval. |
| `aperture_local_storage` | Site setting for root identity, approved revision, quota and ceilings. |
| `aperture_schema_upgrade` | The marker `1-to-2` with version 1 permits resuming additions. With version 2, [reverify all seven tables](../adr/0006-private-uploads.md#migration-and-interrupted-finalization) before clearing the marker. |
| `upload_sessions`, `images`, `variants` | Schema 2 table suffixes following the site prefix and `aperture_`. |
| `upload_ref`, `request_id`, `membership_id` | Opaque lookup reference, retry identity and current staff assignment row. None grants access. |
| `total_bytes`, `chunk_bytes`, `next_index`, `reserved_bytes` | Original size, fixed transfer unit, first unconfirmed piece and outstanding reservation. |
| `receiving`, `validating`, `committed`, `cancelled`, `expired`, `rejected` | Stored states. File bytes cannot change once validation begins. |
| `expected_step`, `expected_attempts` | [Completion request](../adr/0006-private-uploads.md#completion-contract) naming the intended step and the last observed start count. The reply reports the saved state, step and count, plus `public_ref` only after commitment. |
| `validation_step`, `validation_attempts` | Current step, either `integrity` or `decode`, and the number of starts recorded before doing that work. Two starts per step. |
| `public_ref` | Unique random 16-byte image reference, independent of the private key and internal ID. Every lookup still requires authorization. |
| `aperture_validate_uploads`, `aperture_recover_uploads` | Check a pending JPEG after sealing or recover work after interruption. |
| `aperture_cleanup_uploads` | Daily WP-Cron cleanup of expired transfers and pending removals. |
| `image.committed` | Owner-visible Activity entry for an accepted original. |

See the [transfer implementation](SYMBOLS.md#isolated-upload-prototype) and [checks](UNIT-TESTS.md).

[Back to the wiki](readme.md)
