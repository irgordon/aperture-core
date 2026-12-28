# ADR 0009 · Focused security hardening

**December 27, 2026 · 0.2.2 · Owner requested build · No publication or deployment**

## Context

The [assessment](0009-assessment-addendum.md) identified structured fields that passed through display text cleanup, an unbounded membership query and an option save without a business receipt. The owner requested a focused patch. Client uploads and schema changes remain outside this work.

## Decision

- Validate unslashed HTTP scalars before any cleanup. Reject a padded machine value even if an earlier parser accepted it. Continue trimming exterior spaces on human names. Store the same contact option shape and add a random request identifier and a keyed snapshot of the saved option to the internal settings form. Check the snapshot under lock before a new change. A retry of a committed request still returns its prior outcome. Reload open tabs after upgrading.
- Use the site writer lock and a single InnoDB transaction for a changed studio option and its redacted event. Verify the options engine before writing. Unchanged values do not create another event. A replay of a committed change cannot overwrite later contact details. Invalidate option caches after the transaction. No new table, option format, capability or endpoint.
- Record denied workspace and settings mutations for authenticated users after ownership is established. Coalesce repeats per actor, action and UTC minute using the unique receipt key. A failed denial log must leave access denied. Keep names, emails, raw requests and private paths out of events.
- Page existing members by user ID and candidate accounts in stable order. A membership check on the server remains authoritative. Keep owner and settings permission checks ahead of these queries.
- Maintain enduring rules in governance and architecture. Use the [wiki](../wiki/readme.md) for navigation and the [release addendum](0009-release-addendum.md) for compatibility, versioning and evidence.

## Consequences

A form that relied on silent repairs can be rejected. A nontransactional options table blocks a contact change. Studio contact writes use the existing checked options persistence path so no option hook can publish a successful result before commit. The studio owner must use a supported database and an independently verified backup. The operational denial record counts one entry per time bucket.

## Rollback and recovery

Stop edits and retain an independently protected backup. Restore the previous matching plugin on a compatible site only after owner review. No table rollback or option conversion is needed. Preserve new audit rows. Recheck owner and staff access, contact details and history before reopening. If database state is uncertain, reconcile against the matching backup first.
