# Roadmap

This guide covers upcoming work. The owner can revise priorities, combine
milestones or change scope. Agree on the active scope before starting.
Version numbers indicate direction and do not authorize work or imply release.
Patch releases refine existing capabilities.

Use the outcomes below to discuss completion with the owner. Agree on testing
through [Engineering](ENGINEERING.md#owner-review). Remove completed milestones
after release and record concise user-facing changes in the [changelog](../CHANGELOG.md).
Keep integrations optional.

## 0.1.0 — Projects and private session pages

Manage clients and projects from inquiry through manual booking. Support
agreement and deposit confirmations or explicit booking waivers, an optional
private cover with a focal point and expiring invitations.

**Done when** the photographer can confirm a booking under the
[booking rules](INVARIANTS.md), send or replace an invitation through
`wp_mail()` and copy it once for manual sharing. Both address formats show
the correct cover and stage. Clients can paste the code without JavaScript.
Revoked and expired credentials fail for pages and covers. No photograph
has a public URL.

## 0.2.0 — Proof uploads and viewer

Upload watermarked proofs one at a time, remove private metadata and present
a chapter grid with a full-screen viewer, keyboard controls and swipe navigation.

**Done when** clients can browse their proofs on a phone and desktop. Proofs
contain no location metadata and clients cannot access another project’s media.

## 0.3.0 — Favorites, notes and approval

Let clients choose favorites, track their allowance, add notes and confirm
their selection.

**Done when** submission freezes a numbered revision. Only the photographer
can reopen selections, preserving the previous revision.

## 0.4.0 — Invoices and payments

Add agreement and invoice references, a hosted payment link and payment
amounts. Keep booking waivers separate from payments received.

**Done when** the photographer can reconcile deposits, payments and the
outstanding balance without an API connection. Clients can see the balance
and follow the hosted invoice link.

## 0.5.0 — Delivery and closeout

Prepare an external gallery link, record expiry and authorize publication.
Track separate full-resolution transfers, delivery notices and thank-you messages.

**Done when** the [release conditions](INVARIANTS.md) control disclosure,
the photographer can act on revocations and closeout accounts for every
promised deliverable.

## 1.0.0 — Production readiness

Complete privacy tools, upgrade support and operating guides.

**Done when** one real project reaches closeout using manual handoffs,
personal data export and erasure work, and upgrading from the preceding
milestone preserves project data.

## 1.1.0 — Optional inquiry import

**Done when** an authenticated submission creates one draft per source
response and the photographer decides whether to accept it.

## 1.2.0 — Optional invoice synchronization

**Done when** verified invoice updates reflect payments and refunds once,
preserve manual verification and leave release authority with the photographer.

## 1.3.0 — Optional correspondence

**Done when** the photographer can enable branded messages, reminders and
review requests while retaining the option to handle correspondence manually.
