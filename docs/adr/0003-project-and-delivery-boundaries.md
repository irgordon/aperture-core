# ADR 0003 — Project management and final delivery

**Accepted** · 2026-12-31

Supersedes the project scope, provider choices and final delivery assumptions
in [ADR 0001](0001-system-boundaries.md). The
[routing decision](0002-dual-entry-client-routing.md) remains in effect.

## Context

A photographer needs one record of what a client approved, what they paid
and what they were promised. A client may pay before editing finishes or
receive a gallery before the full-resolution files arrive. A single project
stage cannot establish that every obligation is complete.

Hosting final exports and building download archives in WordPress would also
tie delivery to the host’s upload, memory and execution limits.

## Decision

Use one project record, represented internally by the session. Aperture owns
the private client page, proofing, selection revisions and release decision.
Keep agreement, payment, editing and fulfillment status independent.

Start with manual handoffs. The photographer can record an inquiry, confirm
a signed agreement, check an invoice and send correspondence without an API.
Optional integrations can supply evidence. Only the photographer authorizes release.

Use an external gallery management service for the finished collection.
Record any separate full-resolution delivery against the same project.
Apply the [release conditions](../INVARIANTS.md) to both handoffs.

## Consequences

The first production release needs no native final-file hosting, download
PINs or server-generated archives. The photographer must verify that the
external collection matches the approved selection, check the available
download resolution and manage access with the provider after disclosure.

Aperture can hide a link immediately. The photographer must confirm revocation
with the provider and record it separately. Closing a project requires
confirmation that every promised deliverable was supplied.
