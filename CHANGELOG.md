# Changelog

Version history. See the [decision records](docs/wiki/readme.md#decision-records) for architectural decisions, engineering details and verification evidence.

## Unreleased · Studio

- Check private media against asset and release records before disposable uninstall. Both cold runs and the local HTTPS walkthrough found no temporary or orphan files. [ADR 0020](docs/adr/0020-studio-transactions.md) records the local results and outstanding production host checks, including MySQL 8, persistent caching and abrupt worker termination.

- Save each photograph independently. If one fails, Studio keeps earlier uploads and continues the batch. Check the project before retrying an upload whose outcome could not be confirmed.
- Reject stale upload forms after proofing reopens. Finals must match a selected proof in the current approval.

- Issue only one delivery link when release or restoration requests overlap. A changed final or balance during ZIP preparation requires a fresh review.
- Protect the last download allowance across simultaneous file and ZIP requests. Reopening proofing retires previous access in the same transaction.

- Record each submitted manual payment form once. Open a fresh form for another installment.
- Reject refunds above the settled balance and require a new review if the ledger changes before a hold is cleared.
- Keep existing delivery active during a partial refund hold. A full refund revokes delivery together with the ledger entry.

- Prevent competing setup requests from granting Studio access to two owners. The recorded owner can repair missing Studio capabilities on reactivation.
- Freeze proof selections at approval and send the owner notification only after the approval and its receipt commit together.

- Block proofs, finals and ZIPs stored under the wrong project or media category. A mismatch between the release manifest and the final image leaves the download allowance intact.
- Show private invitation and delivery links only when issued. Copy the link before leaving the confirmation page. Invitation email continues as before.
- Reject missing or linked private files before spending a download. Record when a transfer starts, since a client can disconnect before it finishes.

- Require a session-specific form token for verification codes, selections, comments, approvals, downloads and sign-out. Rejected requests leave download allowances intact.
- Limit each private session to the invitation or delivery link that opened it. A revoked link loses access on the next request. A delivery link opens only its own release.
- Keep verification codes separate across devices. Resending or locking a code on one device leaves other devices able to finish verification.
- Correct the count of approvals and payments retained during client erasure.
- Reopen a valid invitation or release-bound link to start a new session after updating. Studio owners must replace older download links that lack a release ID.
- Require secure connections for private galleries, downloads and Studio administration.
- Restrict staff to assigned projects. Reserve setup, payments, settings and restoration of revoked deliveries for the designated studio owner after the initial claim.
- Reject forms submitted for a different project, proof or release. Reopen the project to refresh an older form.

## 0.3.0 · December 29, 2026

- Add private local storage and resumable JPEG transfers on configured test sites. Images await validation.

## 0.2.7 · December 28, 2026

- Administrators can upgrade the studio database and resume an interrupted upgrade. Photo uploads remain unavailable.

## 0.2.6 · December 28, 2026

- Remove project assignments when a WordPress account is deleted and record the removals in Activity.

## 0.2.5 · December 28, 2026

- Clients, Studio Settings and Activity now explain database read failures, as Projects does.

## 0.2.4 · December 28, 2026

- Improved draft client ID feedback and independent project member paging.
- Corrected audit reasons. [ADR 0013](docs/adr/0013-studio-patch.md)

## 0.2.3 · December 27, 2026

- Improved setup recovery, database query efficiency and form feedback. [ADR 0010](docs/adr/0010-stabilization.md)

## 0.2.2 · December 27, 2026

- Strengthened input validation, stale form handling, audit receipts and member paging. [ADR 0009](docs/adr/0009-security-hardening.md)

## 0.2.1 · December 27, 2026

- **Breaking change:** Requires WordPress 7.2 or newer; PHP 8.3 remains the minimum. Back up the site and update WordPress before replacing the plugin. [ADR 0007](docs/adr/0007-wordpress-minimum.md)
- Added studio onboarding, editable studio settings and an encoding warning. [ADR 0008](docs/adr/0008-studio-onboarding.md)

## 0.2.0 · December 27, 2026

- Defined the private storage and resumable upload design. No installable build corresponds to this version. [ADR 0006](docs/adr/0006-private-uploads.md)

## 0.1.1 · December 27, 2026

- Fixed activation with missing database character set or collation settings while preserving schema 1. [Encoding addendum](docs/adr/0004-encoding-addendum.md)

## 0.1.0 · December 26, 2026

- Added studio tables, client and draft editing, staff assignments, owner recovery and audit receipts. [ADR 0004](docs/adr/0004-schema.md)
- Adopted BSD 3-Clause for the project's source and consolidated documentation. [ADR 0005](docs/adr/0005-source-and-documentation.md)

## 0.0.2 · December 26, 2026

- Preserved existing staff role grants during reactivation and improved Health diagnostics.
- Included GPL-2.0-or-later licensing for this version. [ADR 0003](docs/adr/0003-staff-role.md)

## 0.0.1 · December 26, 2026

- Added compatibility checks, owner designation, the Studio Staff role, access controls and automated checks. [ADR 0002](docs/adr/0002-foundation.md)

## 0.0.0 · December 26, 2026

- Established the single-studio product scope, architecture and governance. Documentation only. [ADR 0001](docs/adr/0001-single-studio.md)
