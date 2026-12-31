# Roadmap

This guide covers upcoming work. The owner can revise priorities, combine
milestones or change scope. Agree on the active scope before starting.
Version numbers indicate direction and do not authorize work or imply release.
Patch releases refine existing capabilities.

Use the outcomes below to discuss completion with the owner. Agree on testing
through [Engineering](ENGINEERING.md#owner-review). Remove completed milestones
after release and record concise user-facing changes in the [changelog](../CHANGELOG.md).
Keep integrations optional.

## 0.1.0: Sessions, private link and cover

- **Requires:** An accepted ADR for the database schema, stage
  transitions and access credential.
- **Build:** `aperture_` tables and migrations; client and session management in
  wp-admin; session stages; private storage; upload of one cover image with focal
  point; expiring, revocable access credential; invitation email.
- **Done when:** the photographer creates a session and sends an invitation; the
  link opens that session's cover and stage on both entry points; a revoked or
  expired credential is refused; no photograph has a public URL.
- **Excludes:** proof galleries, favorites, payments.

## 0.2.0: Proof uploads and viewer

- **Requires:** 0.1.0.
- **Build:** one-file-per-request proof uploads with metadata removal; chapter
  grid; full-screen viewer with keyboard and swipe.
- **Done when:** the client browses all proofs on a phone and a desktop; stored
  proofs carry no location metadata; another session's media is refused.
- **Excludes:** favorites and notes.

## 0.3.0: Favorites, notes and revisions

- **Requires:** 0.2.0.
- **Build:** favorites, per-photo notes, selection progress bar, submission as an
  immutable revision, photographer reopen.
- **Done when:** a submitted revision cannot change, and reopening creates the next one.
- **Excludes:** paying for extra images.

## 0.4.0: Manual payments and delivery

- **Requires:** 0.3.0.
- **Build:** manual payment records in integer cents; final uploads or external
  transfer link; release authorization; download PIN; favorites or full set.
- **Done when:** downloads stay locked until every release condition in
  [Invariants](INVARIANTS.md) holds.
- **Excludes:** Square and Google integration.

## 1.0.0: Production release

- **Requires:** 0.4.0.
- **Build:** WordPress personal data export and erasure; fixes found in use.
- **Done when:** one real session completes from invitation to download on the
  live site; export and erasure work; upgrading from 0.4.x keeps all data.
- **Excludes:** features beyond privacy tools and release readiness.

## 1.1.0: Payment link and intake

- **Requires:** 1.0.0.
- **Build:** balance card with a Square hosted invoice link; signed Google Forms
  intake that creates `inquiry` records and ignores repeated response IDs.
- **Done when:** both work when configured, and every manual workflow works without them.
- **Excludes:** automatic payment status.

## 1.2.0: Payment automation and extra images

- **Requires:** 1.1.0.
- **Build:** verified, deduplicated Square webhooks with server-side invoice
  lookup; priced extra image selections recorded in the revision.
- **Done when:** a verified payment updates the ledger once; an unsigned or
  repeated event changes nothing.

## 1.3.0: Mobile and post-delivery

- **Requires:** 1.2.0.
- **Build:** installable gallery; optional review prompt; print fulfillment hooks.
- **Done when:** a delivered gallery installs on a phone, and the prompt can be turned off.
