# Changelog

## v1.0.0 · Studio

The first complete [Studio snapshot](https://github.com/irgordon/aperture-core/tree/8a1a04b4d392ca068fa9f1911e142fa524c0321d/studio) was imported on December 29, 2026. Its 11 runtime files comprise the WordPress entry point, uninstall handler, six PHP classes and three browser assets. The license and README accompanied the source.

Original supplied ZIP SHA-256 — `02c04481d687ba9462e6e51f33a557b235ca1671863305e72f9182d2af99665b`.

### Photographer workflow

- Review private proofs and matched finals side by side in WordPress. Open photographs in the lightbox and filter the gallery by client selection, comments or missing finals.
- Upload proofs one at a time from a batch, with progress and cancellation for each file. Use **Check & Retry** on the same page to verify an interrupted upload before saving another copy. Studio checks the configured size limit, WordPress upload limit and available memory.
- Studio owners can remove up to 50 unapproved proofs at a time. Studio skips proofs with client activity, attached finals or release references. It deletes files only after confirming the database change.
- Drop edited finals into **Match Finals** and review matches to approved proofs before uploading. Studio matches unique filename stems regardless of case or extension. Assign ambiguous or unmatched files manually and confirm replacements.
- If another tab changes a match while a batch is waiting, Studio stops that file and asks you to refresh. Other files continue uploading one at a time.
- Review the matched finals, ZIP filenames, sizes, access period and download allowance before releasing or restoring a gallery. Studio asks for another review if the delivery changes.
- Select **Workstation-prepared JPEG** to upload sRGB exports with orientation and any proof watermark already applied. Studio strips photo metadata while retaining compressed image bytes and a validated RGB profile. The upload form shows the effective per-file limit.
- Private ZIP inputs and completed archives must each be under 12 MiB. ZIP creation reads files from disk, stores JPEGs without recompression and reserves 32 MiB of headroom when the host reports free space.
- Owners can choose **Fulfill Manually** for an approved round that clears the payment and hold checks. Studio saves the ordered work list, offers a copyable Lightroom filename list and emails the owner after commit. The client sees a delivery preparation message.
- Exhausted galleries show their used allowance. Extending expiry is unavailable once the client has used all downloads.
- Preview the current proofing round from **Proofs & Invite** before sending a link. Owners and assigned staff can review watermarked proofs, pricing, selections and comments without starting a client session.
- Owners can check the invitation expiry and revoke proofing access on all devices without issuing a replacement or interrupting paid downloads.

### Installation, authorization and transactions

The [installation](docs/adr/0016-studio-install-integrity.md), [authorization](docs/adr/0019-studio-authorization.md) and [transaction](docs/adr/0020-studio-transactions.md) changes retain the nine-table schema. The build now packages Studio directly from the same 11 runtime paths.

- Check private media against asset and release records before disposable uninstall. Both cold runs and the local HTTPS walkthrough found no temporary or orphan files. [ADR 0020](docs/adr/0020-studio-transactions.md) records the local results and outstanding production host checks, including MySQL 8, persistent caching and abrupt worker termination.

- Save each photograph independently. If one fails, Studio keeps earlier uploads and continues the batch. Check the project before retrying an upload whose outcome could not be confirmed.
- Reject stale upload forms after proofing reopens. Finals must match a selected proof in the current approval.

- Issue only one delivery link when release or restoration requests overlap. A changed final or balance during ZIP preparation requires a fresh review.
- Protect the last download allowance across simultaneous file and ZIP requests. Reopening proofing retires previous access in the same transaction.

- Record each submitted manual payment form once. Open a fresh form for another installment.
- Reject refunds above the settled balance and require a new review if the ledger changes before a hold is cleared.
- Keep existing delivery active during a partial refund hold. A full refund revokes delivery together with the ledger entry.

- Prevent competing setup requests from granting Studio access to two owners. The recorded owner can repair missing Studio capabilities on reactivation.
- Freeze proof selections at approval and send the owner notification only after the approval and its receipt commit together.

- Block proofs, finals and ZIPs stored under the wrong project or media category. A mismatch between the release manifest and the final image leaves the download allowance intact.
- Show private invitation and delivery links only when issued. Copy the link before leaving the confirmation page. Invitation email continues as before.
- Reject missing or linked private files before spending a download. Record when a transfer starts, since a client can disconnect before it finishes.

- Require a session-specific form token for verification codes, selections, comments, approvals, downloads and sign-out. Rejected requests leave download allowances intact.
- Limit each private session to the invitation or delivery link that opened it. A revoked link loses access on the next request. A delivery link opens only its own release.
- Keep verification codes separate across devices. Resending or locking a code on one device leaves other devices able to finish verification.
- Correct the count of approvals and payments retained during client erasure.
- Reopen a valid invitation or release-bound link to start a new session after updating. Studio owners must replace older download links that lack a release ID.
- Require secure connections for private galleries, downloads and Studio administration.
- Restrict staff to assigned projects. Reserve setup, payments, settings and restoration of revoked deliveries for the designated studio owner after the initial claim.
- Reject forms submitted for a different project, proof or release. Reopen the project to refresh an older form.
