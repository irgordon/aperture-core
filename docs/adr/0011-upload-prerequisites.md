# ADR 0011 · Private upload prerequisites

December 27, 2026 · v0.3.0 development · [Adopted baseline](0010-baseline-addendum.md)

## Owner direction and scope

The owner directed development to start. Begin with the two engineering experiments required by [ADR 0006](0006-private-uploads.md#private-file-opening-prototype) and the [stage checks](../engineering/SECURITY-GATES.md#5-before-and-during-030). Run isolated tests with generated data. Keep the live site, public interfaces, dependencies and schema unchanged. The design decision and its original approval scope remain historical records.

## Decision

1. Compare PHP stream operations with a local operating system that can open a single name relative to an already open directory. Test exclusive creation, writable and read-only reopen, identity, locks, sync and refusal of substituted components. Never pass a client path to either process.
2. Compare the structure of generated TIFFs with the images PHP reports. Retain a strict single-image rule. Record the cases that still require representative non-client exports.
3. Keep both experiments outside the plugin. A lab result cannot approve a production storage adapter, codec policy or dependency. If host containment is uncertain, stop before any table addition. Leave safe administration available.

## Integration constraints

[ADR 0009](0009-security-hardening.md) settled the padded input question. The [change tests](../../tests/Unit/ChangeTest.php) reject trailing space on a request ID. Preserve exact typed JSON fields and raw chunk bodies separately from the text form parser.

Projects will resolve the stored project, client and exact membership row using the existing site database connection. Bind the current WordPress identity through Setup and apply [Access](../../src/Projects/Access.php). Repeat the lookup under the writer lock before accepting progress or committing. The [editor list](../../src/WordPress/Memberships.php) cannot supply that decision. The resolver remains to be implemented. A removed and re-added assignment must never revive a session.

Keep activation and authorized setup retry as the only migration triggers. Before migration, repeat the blank-collation check and rehearse restoration of matching database, configuration, plugin and private files on disposable copies. Stop writes on uncertain state and preserve evidence. Follow [the recovery plan](0006-private-uploads.md#6-implementation-boundaries-and-rollback).

See the [verification addendum](0011-verification-addendum.md) for the outcome and outstanding host evidence.

## Reversal

Discard the laboratory workspace to return to the adopted source. There is no data conversion. UP-1, UP-2 and OP-2 remain open. No production use or distribution is authorized.
