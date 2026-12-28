# ADR 0014 · PHP file identity experiment

December 28, 2026 · [Original experiment](0011-verification-addendum.md) · [Storage requirements](0006-private-uploads.md)

## Decision

Keep schema 2 blocked. Test only generated files in a disposable private workspace. PHP must open the existing file without creation or truncation, acquire a nonblocking exclusive lock, and compare device, inode, type, permissions, owner, link count and expected size before any write. Recheck the handle after syncing.

**Trusted writers** are authorized root-level administrators and the designated PHP service account, including all code executing under that account. No untrusted identity may modify file contents, or create, replace, rename or delete entries within private storage or its containing directories. Trusted writers must not substitute entries during an operation.

**Handle and path use.** Each write must use the handle that was identity-checked and locked for that operation, without reopening by path. Read-only decoding and controlled cleanup may use server-generated private paths only when the trusted-writer and containment guarantees are established. Maintain the required locks and identity checks. Any uncertainty blocks the operation.

The owner approved these clarifications on December 28, 2026. They grant no implementation authority.

This addresses only the tested reopen cases. A device and inode can be reused after deletion. A lock cannot constrain writers that ignore it. Even exclusive creation can land in a substituted parent. A path-based deletion can target a replacement after inspection. Neither risk is accepted. Do not create or delete client assets until the reference host proves that untrusted writers cannot replace those entries throughout the operation, or a separately approved adapter provides the missing guarantees. No Python dependency enters the plugin.

## Evidence still required

1. The operator must identify the PHP service account, actual filesystem, all writers, public roots and aliases, private storage and scratch permissions, execution policy and effective ImageMagick limits. Verify creation, reopen, deletion and denial of direct access there. A hosted CI runner cannot establish this.
2. Use non-client Lightroom, Photoshop and camera exports and a genuine multipage TIFF. Record exporter settings, directory relationships, decoded frames, resource use and the expected admission or refusal. Keep originals, metadata and private paths outside GitHub.
3. Bring both records and the storage decision to the owner for explicit implementation approval. UP-1, UP-2 and OP-2 remain open. No REST, table or upload code follows automatically.

Remove the lab experiment to revert. It has no runtime or data migration effect.

## Local observation

Run `php tests/Integration/Upload/reopen.php` as an unprivileged CLI user. The [PHP probe](../../tests/Integration/Upload/reopen.php) passed on Linux with PHP 8.4.29. The same-size second file, altered device, wrong size, contention and repeated offset were refused. Both original byte strings were unchanged after the initial refusals. One successful append produced the expected eleven bytes. The original handles stay open for this test, so it cannot prove safety after inode reuse or across independent requests.

The container suite also runs the probe. PHP creates its own temporary files and reopens their names using `r+b`. Two line-specific WPCS annotations permit native open and close in this CLI fixture because those operations are under test. Production rules and plugin packaging stay unchanged. Loading Imagick in the WordPress jobs demonstrates extension availability only.
