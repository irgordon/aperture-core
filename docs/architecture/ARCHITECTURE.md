# Aperture Core · Architecture

One WordPress site holds one studio's projects. The photographer opens a project, uploads images and invites a client. The invitation gives the client access to that project alone. The plugin keeps the records, checks access and releases the finished files. It has no separate application server, studio directory or central account service.

This document defines the responsibilities and boundaries of the product. The [product requirements](../product/PRD.md) and [roadmap](../product/ROADMAP.md) define the intended workflows and initial release scope. Detailed schemas, state machines, format policies and migration contracts require approved ADRs and engineering specifications. Consult the [studio guide](../wiki/STUDIO-GUIDE.md) for available operations.

## Current implementation and proposed changes

The [Studio entry point](../../studio/aperture.php) loads the [nine-table 1.0.0 schema](../../studio/includes/class-schema.php). [ADR 0019](../adr/0019-studio-authorization.md) and [ADR 0020](../adr/0020-studio-transactions.md) describe current access and transaction behavior. The remaining sections describe the product target. Studio currently processes files synchronously and stores the release manifest in JSON.

[ADR 0018](../adr/ADR-0018.md) and the [schema specification](../adr/SCHEMA_EVOLUTION_SPEC.md) propose normalized release items in P1, background jobs, chunks and leases in P2, and a separate public catalog in P3. These structures await approval and verification.

## Security responsibilities

WordPress establishes the owner or staff account and effective capabilities. Aperture Core resolves the stored owner, assignment or client grant, checks the requested operation and controls all state changes. A client uses a project-bound session. The portal, any Aperture Pro interface and the photography theme may present authorized results only. They cannot grant access, choose a storage path, authorize a price or confirm a payment. This boundary creates no dependency on a separate plugin.

Storage must enforce containment, private access and object integrity. The host controls effective web mappings, file execution, decoder policy and service identities. The release process verifies the exact candidate. Follow the [security invariants](../governance/SECURITY.md#mandatory-security-invariants) across each handoff. Code with unrestricted access to the PHP process remains a trusted part of the deployment.

## One installation

| Part | Responsibility |
| --- | --- |
| WordPress admin | Projects, project detail, settings and health. Use native WordPress accounts for the owner and optional staff. |
| Client portal | Render a private gallery and downloads on the same site. Use a project-bound session for the invited client. |
| PHP in the plugin | Check access, validate commands, decide state changes and record history. Use WordPress entry points with authorization at every boundary. |
| WordPress database | Use options for studio settings. Use transactional tables for projects, approvals, payment records, access and audit history. |
| Private files | Store private files outside the web root. Keep a location and checksum for each file. |
| Public portfolio | Manage independent sanitized public derivatives, publication authority, collections and theme rendering. Never expose private files. |
| Scheduled work | Use bounded scheduled work for cleanup. Use a durable queue for image processing, mail and ZIP packaging. The host must trigger work even on quiet days. |

The initial production release uses local storage and recorded offline payments. Integrated payment gateways and cloud object storage are outside that release scope. The release host distributes software only and receives no gallery or client records.

## Code boundaries

The plugin separates the following logical responsibilities; the labels describe responsibility, not a prescribed file layout. A module boundary does not require a separate plugin or service.

| Module | Owns |
| --- | --- |
| WordPress | Startup, activation, upgrades, hooks, capability registration, settings, admin screens, REST entry points and portal templates |
| Projects | Clients, project assignments, terms, the workflow rules, audit writes and release eligibility |
| Media | Upload sessions, validation, storage operations, proof generation and final file matching |
| Proofing | Selections, comments, price review and immutable approvals |
| Payments | Money owed, manual receipts, refunds and disputes |
| Delivery | Invitations, sessions, codes, versioned manifests, grant checks, resumable streaming and ZIPs |
| Portfolio | Public derivative catalog, collection management, publication authority and theme rendering |

Register scheduled tasks with WordPress and handle each task in the group that owns the work. Collect job failures, queue age, storage warnings and payment status on Health. Keep the workflow rules usable in PHP tests without WordPress. Keep deferred integrations outside the initial release.

### Who can act

The owner is the designated WordPress user for the studio and holds all four plugin capabilities. The owner needs no project assignment. A staff member needs both permission for the requested action and an assignment to the specific project. The portal uses neither staff accounts nor WordPress admin cookies for client authorization.

Look up the parent project from the stored resource before checking a request. For example, a file request must authorize the project that owns the file, even if the browser supplies a different project number. Apply the same rule to searches, counts, exports, queued actions and REST responses. The [security policy](../governance/SECURITY.md) defines enforcement.

## Administrative changes

The controller reads the original form values, verifies request integrity and checks the actor. Core validates each operation against its field contract. A positive identifier must survive an exact decimal round trip. Only display fields may undergo documented text normalization. Escape stored values where the interface renders them.

A site writer lock serializes changes. Check the stored parent and current authority again inside the protected operation. Save a changed studio contact and its redacted receipt together. Keep failed access events distinct from successful receipts. Restrict membership and candidate lookups to bounded result sets. A list page never decides whether a person may act.

## From upload to approval

1. The owner creates a project for one client and sets the terms. The project stores its agreed values so a later change to studio defaults cannot change a quote.
2. The owner or assigned staff starts an upload session. The browser sends numbered chunks and keeps the resume reference locally. The server tracks accepted chunks, verifies the assembled file and saves the original privately.
3. A job reads a private original, applies orientation, resizes, removes sensitive metadata, adds the watermark and writes proof and thumbnail variants. A failed job stays visible and cannot accidentally publish the original.
4. The owner reviews the gallery and explicitly opens proofing. Only then can the client exchange an invitation for a session. Proof requests resolve to the correct revision's watermarked variants.
5. The client saves selections and comments. Approval checks the current revision, selected images, limit and displayed price. A changed review requires fresh confirmation. Commit one immutable snapshot per approved revision.
6. The photographer edits outside the plugin. The owner or assigned staff uploads finished files and matches them to the approved images. Prepare clean delivery copies without unnecessary loss of fidelity, verify checksums and flag missing or unmatched images. The administrator explicitly curates the final manifest.

### Three independent decisions

| Record | Possible values | Question it answers |
| --- | --- | --- |
| Project | Draft → Preparing → Proofing → Approved → Editing → Ready → Delivered → Archived | Where is the work? |
| Payment | Not Required, Unpaid, Partially Paid, Paid, Refunded, Disputed | Has the financial obligation been satisfied? |
| Delivery | Not Ready, Ready, Available, Expired, Revoked | May the client request files now? |

**Ready** means the final set matches the current approval and has passed file checks. **Delivered** records a release by the studio. Keep the client's actual retrieval times separately. Payment or delivery status can change after release without rewriting history.

## The release decision

A payment event can update the balance and show that release is possible. Only the owner or an assigned staff member with delivery permission can confirm release. The same check runs for admin forms and REST requests.

1. Reload the project and authorization under a transaction. Reject a stale screen, an unauthorized actor, a repeated request with changed data or an archived project.
2. Require a current approval, ready files covering the authorized delivery scope, the correct recipient and valid expiry and use limits. Intentional partial deliveries and complimentary additions require explicit authority. Reject unresolved review holds.
3. Require **Paid** or an explicit **Not Required** term. A browser return, pending charge or payment for another project never satisfies the check.
4. Freeze an immutable versioned release manifest listing authorized scope, recipient, exact file revisions and content digests. Prepare and verify the archive before activation. Recheck authorization and payment in the activation transaction; update release access, grant and audit together. Send notification only after commit. Replacement activation supersedes prior access without mutating prior history; preparation failure does not invalidate a usable release.
5. At each retrieval, verify the session, grant, current release, access status and any code requirement again. Reserve limited download uses atomically and reuse an authorized resume lease. Serve only the requested file in the manifest or the ZIP built from that manifest.

**A client pays on Tuesday while editing is underway.** Payment becomes Paid. Delivery stays Not Ready. On Thursday the last final passes its checks and the set becomes Ready. Access starts only after the studio confirms release.

### Changes after approval

| Event | Required behavior |
| --- | --- |
| Owner reopens proofing | End existing delivery access, preserve the prior snapshot, start a new revision and recalculate the amount due against payments already received. Require fresh approval and release. |
| Owner prepares a retouch replacement | Preserve a usable release until the verified authorized replacement activates, unless independently revoked. Retain approval and paid entitlement when scope is unchanged; changed scope or price requires updated authority. |
| Full refund or open dispute | Revoke new delivery access immediately in the same transaction as the payment change. Record the reason. |
| Partial refund | Flag owner review and block new releases and extensions. Leave existing access unchanged unless the owner revokes it. |
| Expiry, explicit revocation or archive | Stop new retrievals and new signed links. An extension can renew an expired grant after eligibility checks. Only the owner can reverse revocation, with an audit entry and a new eligibility check. Archived work stays closed. |
| Client email changes | Invalidate prior invitations, sessions and grants. Confirm the new recipient and issue fresh access deliberately. |

A downloaded copy cannot be recalled. Enforce revocation on subsequent protected requests, including resumed transfers.

## Storage and payment choices

**Storage.** Keep upload handling independent of the destination. A small internal storage interface covers private writes, reads, existence checks, authorized transfers and cleanup. Use streams or multipart transfer. Batch lookups for a page of proofs when supported. Changing the default affects new files only. Do not rewrite existing keys, copy old galleries or remove provider credentials while referenced files still depend on them.

**Payment.** Each obligation has a fixed amount in minor units and currency. Apply audited manual receipts and adjustments to the verified project obligation. Require payment clearance or explicit authorized entitlement before release. Browser values cannot authorize payment.

## Public portfolio boundary

A separate public catalog stores publication-authorized, sanitized derivatives. Admin previews remain private until authorized publication. A collection controls visibility and ordering; effective asset exposure depends on authorized published membership. Withdrawal removes applicable exposure and invalidates controlled caches, while retaining unrelated authorized references. The shortcode, dynamic block and PHP renderer query only approved public content. The theme controls surrounding presentation and cannot grant access. Detailed storage layout and publication state transitions require an approved implementation specification.

## Reliability without another service

Use an InnoDB transaction and a check against the last saved project revision to prevent two requests from making conflicting decisions. Record the new state, reason, actor, time and request identifier together. After rechecking access, a repeated command with the same identifier and input returns the prior result without issuing another grant. Reject an identifier reused with different input.

Record pending work durably with the change, then enqueue it after commit. A scheduled check recovers pending work missed between commit and enqueue. Use a stable job key, bounded retries and a visible failure state. Recheck current access before sending a delayed invitation or release email. A mail failure cannot repeat approval or release.

The [implementation guide](../engineering/IMPLEMENTATION.md) describes hosting, data records, limits and recovery. Apply the [governance rules](../governance/GOVERNANCE.md) before changing persistent contracts or dependencies.
