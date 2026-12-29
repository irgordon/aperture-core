# Aperture Core · Product requirements

## Purpose

A photographer needs to deliver a private shoot without manually tracking photo selections, approval emails and payment receipts across different tools. Aperture Core keeps those records with the project on the studio's WordPress site. The owner can finish a job from start to archive without creating a staff account, and maintain a separate public portfolio without editing theme code. The [production roadmap](ROADMAP.md) defines the release priorities, supported envelope and mandatory acceptance criteria.

## People and access

| Action | Studio owner | Studio staff | Invited client |
| --- | --- | --- | --- |
| Set up the studio, manage staff or see all clients | Yes | No | No |
| Create a project, set terms or change the client | Yes | No | No |
| View project details | All | Assigned projects, work details only | Own portal only |
| Upload images, prepare proofs and match finals | Yes | Assigned projects | No |
| Publish proofs, invite the client or reopen proofing | Yes | No | No |
| Select, comment and confirm approval as the client | No | No | Own active proofing round |
| View payment and delivery eligibility | Yes | Assigned project, eligibility only | Own balance only |
| Manage and publish public portfolio collections | Yes | No | No |
| Reconcile money, record offline payment or restore revoked access | Yes | No | No |
| Release, extend or revoke delivery | Yes | Assigned projects with delivery permission | No |
| Retrieve the released files as the client | No | No | Valid session and grant only |
| Archive, export studio data or change retention | Yes | No | No |

The owner is also the primary photographer. Staff is one optional WordPress role for a photographer or assistant. Assignment alone never authorizes delivery. Staff see whether release is allowed without seeing amounts, payment events or credentials. Each client uses an invitation, with no WordPress account. A client with two projects needs access to each one separately.

## The owner’s workflow

1. **Set up once.** Check the host. Choose private storage, a watermark, sender, access defaults and retention. Configure local storage and email settings. Run a test with sample images.
2. **Open a project.** Choose one client. Set a price and currency, payment terms, selection allowance, any extra charge, deadline and expiry. Optionally assign a staff member.
3. **Prepare proofs.** Upload supported originals. Resume interrupted files. Inspect protected thumbnails and full-image previews, curate the gallery, and review proof quality and failed jobs before sending the invitation.
4. **Collect approval.** The client selects and comments. Show the reviewed selection and price together. Save the exact approved revision and notify the owner. Reopening starts a new round and preserves the old approval.
5. **Finish the job.** Edit outside WordPress and visually match finished images to approved selections. Explicitly select delivery files and review the exact archive manifest, missing finals, and balance. If no payment is required, record that term explicitly.
6. **Release and archive.** Review the intended recipient, file count, expiry and any blockers. Freeze the manifest, verify the prepared archive and confirm release. Inspect retrieval history, extend or revoke access if needed, and issue an immutable replacement release for authorized rework. Archive when complete. Archiving ends new access and retains records under the studio policy.

## The client’s workflow

Open the invitation and choose **Continue**. Browse a watermarked gallery, view a larger proof, select images and leave comments. See the saved count and any additional charges before confirming approval. Arrange payment with the studio when required; the owner records payment. After release, verify the session, enter a one-time code if requested and download individual files or a ZIP.

| When something goes wrong | What the person sees or can do |
| --- | --- |
| Invitation expired or was revoked | Request help without revealing whether another project exists. A request cannot restore revoked access. |
| Selections have changed since review | Reload the current selection and price, then confirm again. |
| Payment outstanding or under review | Show the actual status without granting access. Refer the client to the studio. |
| Final missing or payment outstanding | Tell the owner which condition blocks release. Staff see only the action they can take. |
| Transfer interrupted | Resume within the authorized download lease (24 hours by default, capped by release/grant expiry) without consuming an additional allowance. |

## Public portfolio workflow

The owner uploads dedicated photographs or explicitly authorizes eligible private photographs for publication. Generate separate sanitized public derivatives, arrange collections, preview, publish, and unpublish. Manage titles, captions, alternative text, covers and layout from wp-admin. Display collections through a shortcode, Gutenberg block or PHP rendering API in classic and block themes. Public views never expose private project media or client records. Publication withdrawal invalidates controlled exposure and caches; separately authorized shared collection membership may remain.

## Interface

The default WordPress landing screen is **Projects**. It shows work awaiting review, approvals and failed jobs. Owners also see outstanding balances, system warnings and a shortcut to create a project. Avoid a separate analytics dashboard.

| View | Purpose |
| --- | --- |
| Projects | Search and filter only accessible projects by client and status. Show the next action. |
| Project detail | Keep uploads, protected previews, proof curation, selections, comments, timeline, final matching, explicit ZIP manifest and versioned delivery together. Restrict payments and sensitive audit information to the owner. |
| Uploads | Show progress, retry and cancel inside the project. Flag failures on Projects. |
| Settings and Health | Owner controls for storage, watermark, identity, payments, email, assignments, retention and access. Show queue, decoder/color, disk and host checks. |
| Portfolio | Create, arrange, preview, publish and withdraw public collections independently of client galleries. |
| Client portal | Access, gallery, viewer, selection review, approval, payment status and downloads. Use the studio logo, accessible colors and keyboard controls. |

Show loading, empty, saved and error states where relevant. Ask for confirmation before destructive actions. Save selections as the client works. Never convert an autosave into approval.

## Version 1.0.0 scope

- Owner-only operation, optional staff, projects, clients, activity history and email notifications.
- Resumable uploads, private local storage, watermarked and color-managed proofs, visual curation, selections, comments and preserved approval records.
- Audited manual payment and no-payment projects; entitlement-controlled delivery.
- Explicit immutable manifests and versioned releases, optional one-time codes, limited resumable downloads, professional ZIPs, health checks and stalled-job recovery.
- Public portfolio management with independent publication authorization, sanitized derivatives and theme-independent rendering.
- Studio export, WordPress personal data export and erasure, manual plugin updates and owner-facing version notices where a feed is available.

**Outside the initial production release:** integrated payment gateways, subscriptions, cloud object storage, Lightroom integration, AI culling, native mobile applications and RAW delivery. Booking, contracts, editing, print fulfillment, storefronts and hosting other studios are outside the product.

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
| PY-1 | Repeated or conflicting manual payment operations cannot apply the same payment twice or undo a later refund. |
| PY-2 | Browser claims cannot mark a project paid. Wrong amounts, currencies or projects cannot satisfy the balance. |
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
| UX-1 | Core client and admin journeys meet the accessibility and performance requirements in the roadmap. |
| DL-5 | The exact curated archive manifest is frozen; an authorized retouch replacement preserves prior history and does not require redundant payment. |
| DL-6 | Interrupted large archive delivery resumes within the authorized lease without consuming another allowance; revoked or expired access fails. |
| PF-1 | Public collections are editable from wp-admin and render in Ian Gordon Photography and another supported theme. |
| PF-2 | Publication and withdrawal expose only authorized public derivatives, preserve private boundaries and invalidate controlled caches. |
| PR-5 | Validated color-managed proofs and public derivatives preserve expected appearance; delivered finals retain intended color, orientation and image fidelity without sensitive metadata. |
