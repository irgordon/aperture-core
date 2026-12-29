# Studio guide · 0.3.0

Use this development build on a disposable single WordPress site with test accounts. Use non-client samples. You can create clients, open drafts, assign helpers and inspect activity. See [JPEG transfers](UPLOADS.md) for the opt-in lab. Proofing, billing, invitations and delivery remain outside this build.

**Update WordPress first.** Aperture Core 0.3.0 requires one WordPress site running version 7.2 or newer and PHP 8.3 or newer. These steps apply to a fresh installation and to replacement of an earlier build.

## Install or update

1. Back up the database, plugin files, settings and media together. Confirm you can restore them. Use a single WordPress installation with the [required database and runtime](../engineering/IMPLEMENTATION.md).
2. Update WordPress and PHP on the test copy if needed. Verify the existing owner before replacing a plugin. If an established studio has lost its owner setting, restore the trusted mapping. Never clear ownership to reopen setup.
3. Check the SHA-256 checksum of `aperture-core-0.3.0.zip` against the matching CI build digest. In **Plugins → Add Plugin → Upload Plugin**, upload the plugin ZIP. Choose **Replace current with uploaded** for an update. Activate if inactive. The source ZIP is for development.
4. Open WordPress administration as the site administrator. If setup pauses, check the notice. For a busy update, wait and try again. For a database mismatch, inspect the backup and resolve the discrepancy before using **Retry studio setup**. Never delete a table or lower the version to force a retry.
5. On a new installation, open **Aperture Core → Projects** promptly. Check the login, then choose **Make this account the studio owner**. Only that administrator can resume an interrupted claim.

**Database upgrade.** Replacing an active plugin keeps a verified schema 1 studio available. Activation starts the upgrade immediately. On an active site, an administrator can select **Upgrade studio database** after verifying a matching backup. The upgrade adds three empty tables. If interrupted, studio access pauses until **Retry studio setup** completes verification. To return to 0.2.6, restore its matching database, plugin, files and configuration together. See the [migration decisions and constraints](../adr/0006-schema-2-addendum.md).

After replacing the plugin, reload any open studio forms. If the site cannot save a contact, ask the administrator to verify that the WordPress options table uses InnoDB. Avoid changing the database engine without a verified backup and a separate migration plan.

## Set up your studio

After you confirm ownership, WordPress opens **Set up your studio**. If the studio already has an owner, that person can open **Aperture Core → Projects → Continue setup** or **Aperture Core → Studio Settings**. Closing the form keeps your ownership and records intact.

1. Enter the **Studio name** you want to see on Projects.
2. Enter a **Support email** that you check for client questions.
3. Choose **Finish setup**. Projects shows the saved name and a link to the email address.

To make a change, select **Edit studio details** on Projects or open **Studio Settings**. Update the fields and choose **Save Changes**. Both fields are required. Only the owner can see or change them. The support address is separate from the WordPress administrator email.

## Retry an interrupted installation

If an earlier installation stopped at “paused access” during activation, keep the database and settings in place. Have the administrator check the cause. If the character set or collation was blank, replace the plugin with 0.3.0 on a supported site and activate it again. On an active site, use **Retry studio setup** if prompted. Confirm that Projects opens and any existing owner and clients are still present.

If the notice says the existing tables use a different collation, stop. The collation controls how the database compares text. Ask the administrator to compare the original WordPress settings and database defaults with the current values. Restore the verified settings before retrying. This patch does not convert stored text or change which characters a site can save.

## Check how names are stored

Open **Aperture Core → Health** as the studio owner. A **Limited character support** warning means the studio tables use `latin1`. Some names cannot be stored accurately. Pause entry of affected names and ask the administrator to back up the site and test a conversion to `utf8mb4` on an isolated copy. Changing the WordPress setting alone does not convert existing records. Aperture Core does not run a conversion.

## Start a project

Open **Clients**. Save a name and email address. Different clients can share an address, so check the client number as well. Enter a project title on the correct client card and choose **Create draft**. You can work alone without creating a staff account.

In **Projects**, open **Edit draft** to update the title or client. Use the number shown next to the client's name in **Clients**. A stale form needs a reload before you retry. Review **Activity** when a save is uncertain.

## Add or remove a helper

Create a separate user with the **Studio Staff** role in WordPress **Users**. Select the helper by name on the draft and choose **Assign staff**. The helper sees only assigned draft titles and project numbers. **Remove assignment** takes effect on their next request. The client directory, activity and Health remain private to the owner.

Starting with 0.2.6, deleting the WordPress account also removes its project assignments and records each removal in Activity. If a missing account still appears by number, choose **Remove assignment** on that project. Ask the administrator to review the server log if cleanup did not finish.

Studio Staff requires `read` and `aperture_manage_projects`. Health lists extra enabled permissions such as `upload_files`. Review those grants with the administrator. The plugin preserves them. Restore any missing required permission before reactivation.

## Recover owner access

If you lose access, ask your site administrator to restore your original WordPress account. Sign in again and confirm recovery in Aperture Core. This version cannot transfer ownership to another account.

The administrator must verify your identity and end old sessions. Restore a lost account or mapping from a matching backup. The original owner needs the WordPress administration permissions and all four individual studio grants. On **Health**, choose **Confirm account recovery**. The confirmation records an event in **Activity**. It cannot reset a password, grant privileges or replace the owner.

## Preserve your work

Deactivation keeps records, options, capabilities and files. For a failed update, stop writes and restore the matching site snapshot if a verified retry cannot recover the installation. See [ADR 0004](../adr/0004-schema.md) for the recovery procedure and [restore results](../adr/0004-schema.md#backup-restoration).

## Review staff and activity

Use **Next members** and **Previous members** to review assigned people in groups of 20. Each project keeps its own place. The candidate list is shared across projects. Use **Next candidates** and **Previous candidates** for eligible account pages of up to 100. Assignment changes still require the owner’s project and settings permissions.

Activity records a changed studio contact without the name or address. An older form cannot overwrite a newer contact. Repeating a committed save adds no extra receipt. A denied settings or workspace write may appear once per account and action in each minute. Refresh the form after a conflict.

[Back to the wiki](readme.md)
