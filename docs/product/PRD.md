# Aperture Core · Product requirements

## Purpose

A photographer needs to deliver a private shoot without manually tracking photo selections, approval emails and payment receipts across different tools. Aperture Core keeps those records with the project on the studio's WordPress site. The owner can finish a job from start to archive without creating a staff account.

## People and access

| Action | Studio owner | Studio staff | Invited client |
| --- | --- | --- | --- |
| Set up the studio, manage staff or see all clients | Yes | No | No |
| Create a project, set terms or change the client | Yes | No | No |
| View project details | All | Assigned projects, work details only | Own portal only |
| Upload images, prepare proofs and match finals | Yes | Assigned projects | No |
| Publish proofs, invite the client or reopen proofing | Yes | No | No |
| Select, comment and confirm approval as the client | No | No | Own active proofing round |
| Pay an outstanding balance through hosted checkout | No | No | Own balance only |
| Reconcile money, record offline payment or restore revoked access | Yes | No | No |
| Release, extend or revoke delivery | Yes | Assigned projects with delivery permission | No |
| Retrieve the released files as the client | No | No | Valid session and grant only |
| Archive, export studio data or change retention | Yes | No | No |

The owner is also the primary photographer. Staff is one optional WordPress role for a photographer or assistant. Assignment alone never authorizes delivery. Staff see whether release is allowed without seeing amounts, payment events or credentials. Each client uses an invitation, with no WordPress account. A client with two projects needs access to each one separately.

## The owner’s workflow

1. **Set up once.** Check the host. Choose private storage, a watermark, sender, access defaults and retention. Configure credentials only for services in use. Run a test with sample images.
2. **Open a project.** Choose one client. Set a price and currency, payment terms, selection allowance, any extra charge, deadline and expiry. Optionally assign a staff member.
3. **Prepare proofs.** Upload JPEG, PNG or TIFF originals. Resume interrupted files. Review proof quality and failed jobs before sending the invitation.
4. **Collect approval.** The client selects and comments. Show the reviewed selection and price together. Save the exact approved revision and notify the owner. Reopening starts a new round and preserves the old approval.
5. **Finish the job.** Edit outside WordPress and match a finished image to each approved selection. Check the balance. If no payment is required, record that term explicitly.
6. **Release and archive.** Review the intended recipient, file count, expiry and any blockers. Confirm release. Inspect retrieval history, extend or revoke access if needed, then archive. Archiving ends new access and retains records under the studio policy.

## The client’s workflow

Open the invitation and choose **Continue**. Browse a watermarked gallery, view a larger proof, select images and leave comments. See the saved count and any additional charges before confirming approval. Pay a balance when required. After release, verify the session, enter a one-time code if requested and download individual files or a ZIP.

| When something goes wrong | What the person sees or can do |
| --- | --- |
| Invitation expired or was revoked | Request help without revealing whether another project exists. A request cannot restore revoked access. |
| Selections have changed since review | Reload the current selection and price, then confirm again. |
| Payment pending or failed | Show the actual status. Offer another attempt only when it cannot duplicate an unsettled charge. |
| Final missing or payment outstanding | Tell the owner which condition blocks release. Staff see only the action they can take. |
| Transfer interrupted | Retry within the grant limits. Request a replacement when a single-use grant is spent. |

## Interface

The default WordPress landing screen is **Projects**. It shows work awaiting review, approvals and failed jobs. Owners also see outstanding balances, system warnings and a shortcut to create a project. Avoid a separate analytics dashboard.

| View | Purpose |
| --- | --- |
| Projects | Search and filter only accessible projects by client and status. Show the next action. |
| Project detail | Keep uploads, proofs, selections, comments, timeline, finals and delivery together. Restrict payments and sensitive audit information to the owner. |
| Uploads | Show progress, retry and cancel inside the project. Flag failures on Projects. |
| Settings and Health | Owner controls for storage, watermark, identity, payments, email, assignments, retention and access. Show queue, disk, webhook and host checks. |
| Client portal | Access, gallery, viewer, selection review, approval, checkout and downloads. Use the studio logo, accessible colors and keyboard controls. |

Show loading, empty, saved and error states where relevant. Ask for confirmation before destructive actions. Save selections as the client works. Never convert an autosave into approval.

## Version 1.0.0 scope

- Owner-only operation, optional staff, projects, clients, activity history and email notifications.
- Resumable uploads, private local storage or S3 with CloudFront, watermarked proofs, selections, comments and preserved approval records.
- Stripe and PayPal as supported checkout choices, audited manual payment and no-payment projects. Setup can use just one method.
- Controlled release, optional one-time codes, limited downloads, ZIPs, health checks and stalled-job recovery.
- Studio export, WordPress personal data export and erasure, manual plugin updates and owner-facing version notices where a feed is available.

**Outside version 1.0.0** are Cloudinary, ImageKit, Square, Authorize.net, Amazon Pay, RAW uploads and a backup API. They have no installation or database requirements. Booking, contracts, editing, print fulfillment, storefronts, public portfolios, multisite and hosting other studios are outside the product.

## Acceptance criteria

Each row describes a test to perform before claiming support. The [implementation plan](../engineering/IMPLEMENTATION.md) defines the environment and measurements.

| ID | Expected result |
| --- | --- |
| SO-1 | One owner completes a local-storage job from setup to archive without staff, cloud storage credentials or a checkout account. |
| SO-2 | The owner can complete the same job with a helper. Removing the assignment blocks the helper's next project request. |
| UP-1 | A reload or network failure resumes an upload without resending confirmed chunks. |
| UP-2 | A bad checksum, disallowed format or oversized image is rejected before an image becomes usable. |
| PR-1 | Proof responses never expose originals or finals, including through thumbnail links. |
| PR-2 | Every proof is watermarked. Proofs and downloads contain no location or device metadata. |
| PR-3 | Concurrent or repeated approval produces one snapshot of the confirmed selection and price. |
| PR-4 | Reopening preserves prior approvals. Old finals and links cannot authorize the new revision. |
| PY-1 | Replayed or out-of-order events cannot apply the same payment twice or undo a later refund. |
| PY-2 | Returning from checkout never marks the project paid. Wrong amounts, currencies or projects cannot satisfy the balance. |
| PY-3 | A full refund or dispute revokes further delivery. A partial refund leaves existing access unchanged and blocks release or extension until owner review. |
| PY-4 | Only the owner can record a manual payment. A reason, amount, currency, actor and time are recorded. |
| DL-1 | Early payment, missing finals, a stale approval or a missing release action cannot grant access. |
| DL-2 | New requests with expired, revoked or consumed single-use grants fail, including concurrent redemption. |
| DL-3 | Loading an emailed link without acting consumes nothing. |
| DL-4 | An old ZIP or grant cannot retrieve files added to a later release. |
| AC-1 | Changing project or image IDs cannot reveal another project to a client or unassigned staff member. Lists and searches obey the same rule. |
| AC-2 | Default staff cannot change settings, assign projects, reconcile payments, publish proofs or release files. Delivery permission works only on an assigned project. |
| AC-3 | Expired codes, reused codes and a sixth attempt fail. Requesting a new link cannot lift a revocation. |
| OP-1 | Updates and deactivation preserve records and media. Interrupted migrations resume safely. |
| OP-2 | Unsupported requirements produce a clear notice. Publicly accessible local storage cannot be selected. |
| OP-3 | A release ZIP installs and upgrades from either allowed source. The owner stops installation if the checksum differs. No automatic replacement occurs. |
| OP-4 | A restored test copy recovers approval history and private media. A previous revocation still blocks access. |
| OP-5 | Studio export omits secrets. Privacy erasure removes eligible data and preserves required, pseudonymized history. |
| UX-1 | Core client and admin journeys meet the accessibility and performance targets in the implementation plan. |
