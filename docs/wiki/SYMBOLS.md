# PHP reference

## Studio transaction boundary

[Admin](../../studio/includes/class-admin.php) uses `lock_financial_state()` for manual entries and hold reviews. It takes the project lock and reads the current approval before calling `compute_financial_state()` for the ledger, balance and eligibility. The same evaluator supplies the payment screen and release preflight. `lock_delivery()` locks releases before grants. `retire_delivery()` revokes them under those locks. `release_plan()` matches the stored approval to its current finals. [Media](../../studio/includes/class-media.php) stages the ZIP and verifies its identity during promotion. `archive_unreferenced()` checks for an uncertain write before compensation. `Media::ingest_upload()` stages a pair of exclusive files per photograph. `accepts_upload()` rechecks the locked round and approval. `upload_unreferenced()` and `finish_upload_file()` govern recovery and descriptor-bound cleanup. `finish_financial_action()` runs after the transaction ends.

[Security](../../studio/includes/class-security.php) owns the transaction outcome, live connection checks, site owner lock and required receipts. [Portal](../../studio/includes/class-portal.php) shares the locked proofing project and invitation checks across autosaves and approvals. See [ADR 0020](../adr/0020-studio-transactions.md) for the order of operations.

[Schema](../../studio/includes/class-schema.php) defines the nine current tables and installation markers. [ADR 0018](../adr/ADR-0018.md) describes future fields. The proposed tables and service names are absent from Studio 1.0.0.
