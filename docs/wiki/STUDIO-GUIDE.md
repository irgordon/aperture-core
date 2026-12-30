# Aperture Studio · Test a client project

Use a disposable, single-site WordPress installation with sample photographs, test accounts and a local mail catcher. Studio 1.0.0 supports private proofing, manual payments and controlled delivery. [The roadmap](../product/ROADMAP.md) describes future features. Production hosting remains unverified.

## Set up your studio

1. Check [the requirements](../engineering/IMPLEMENTATION.md#1-deployment-and-compatibility). Use WordPress 7.2 or newer, PHP 8.4.0 or newer, trusted HTTPS and a writable private directory outside all public mappings.
2. Use the reviewed Studio package or the contents of [studio/](../../studio/) in a dedicated `wp-content/plugins/aperture-core/` directory. Confirm the plugin entry point is `aperture.php`. Keep the legacy root plugin and its data separate. Back up an existing site before any change.
3. Activate as the intended owner. Open **Aperture Core**. Confirm the designated account, complete any available owner claim and enter the studio name, support email and watermark. Choose private storage and complete setup. A second administrator cannot take over a claimed studio.
4. Open **Aperture Core → Settings & Health**. Verify the configured storage and check that WordPress mail reaches the test mailbox. Reload old forms after changing builds.

## Start a project

Choose **Aperture Core → Add New Project**. Enter a test client, price and included image count. Enable the optional email code to exercise verification. Open the project under **All Projects**. The owner can assign staff to a project. Assignment alone grants no payment or delivery rights.

Upload pre-sized JPEG or PNG proofs. TIFF requires compatible Imagick support. The default file limit is 10 MiB and the image limit is 25 million pixels. PHP or server limits may be lower. Each photograph succeeds or fails independently. Check the saved photographs before retrying failed or uncertain uploads.

## Review and approve

Publish the invitation. The issuing page shows the private link once. Open the emailed invitation in a separate client browser profile and continue over HTTPS. Enter the code from the test mailbox if requested. Select proofs, add a comment and approve the selection. Confirm the saved round, price and owner notification.

## Match finals and deliver

1. Upload a clean final for each approved proof. Studio 1.0.0 packages the latest matching finals. Manual manifest curation is proposed for P1.
2. Record payment when required. Use a fresh form for each actual payment. A partial refund keeps existing delivery available but blocks new releases, restoration and extensions until the owner reviews the latest ledger. A full refund revokes delivery.
3. Create the release and copy the private link from the issuing page. Open it in a separate client profile. Check a single final and the ZIP. Each successful transfer start consumes one allowance.
4. Revoke delivery or reopen proofing on the test project. Confirm that old download access fails. Reopening begins a new round and preserves the earlier approval. Only the owner can restore eligible revoked delivery.

## Retry an interrupted installation

Stop if Studio reports an incomplete installation, unknown schema or legacy data. Preserve the database, settings, plugin and private media together. Ask the operator to follow [installation and recovery](../engineering/IMPLEMENTATION.md#7-installation-upgrades-and-removal). Never clear ownership or a pending marker to bypass a refusal. Studio 1.0.0 does not automatically repair an interrupted install.

The [earlier 0.3.0 guide](https://github.com/irgordon/aperture-core/blob/71be48439e9e80682263954d3529773b34ea2517/docs/wiki/STUDIO-GUIDE.md) applies only to the legacy plugin.
