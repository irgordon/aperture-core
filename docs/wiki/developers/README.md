# Developing Aperture Core

Start with the [architecture](../../ARCHITECTURE.md), [invariants](../../INVARIANTS.md)
and [coding standards](../../CODING.md). Agree on the change with the owner.

The plugin starts in `plugin/aperture.php`. Follow `Plugin::boot()` to the router
and `plugin/templates/portal.php` for the entrance. The route table check lives
in `tests/test-router.php`. It exercises path matching independently of WordPress.

See the [SQL schema](database.md) for the installed tables, indexes and project reference transaction.

See the [tool guide](../../tools/README.md) for commands and
[Engineering](../../ENGINEERING.md) for scope, test approval and release decisions.
