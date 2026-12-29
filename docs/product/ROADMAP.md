# Aperture Core · Release roadmap

The [PRD](PRD.md) defines what 1.0.0 must do. Versions below 1.0.0 are development builds, not for client work, and follow the [compatibility policy](../adr/0009-release-addendum.md#versioning-and-distribution). A phase closes when its listed tests pass and the [governance review](../governance/GOVERNANCE.md) is recorded. Dates are not set.

## Path to 1.0.0

**[0.2.4 is the development baseline for 0.3.0](../adr/0013-studio-patch.md).** See the [changelog](../../CHANGELOG.md) for earlier versions. The [OP-1 approval](../adr/0004-schema.md#historical-op-1-closure) applies only to the original development baseline.

Read the [pre-implementation assessment](../adr/0009-assessment-addendum.md) and [stage checks](../engineering/SECURITY-GATES.md#5-before-and-during-030) before extending the current form and access rules. Use the strict field contract for any new upload handler. No acceptance criterion closes through this review.

Development has started on 0.3.0. Private uploads add a feature and new tables, so the [minor release rule](../adr/0009-release-addendum.md#versioning-and-distribution) applies. See the [initial engineering results and open checks](../adr/0011-verification-addendum.md). Proof processing follows once the studio can store and verify private originals.

| Version | Scope | Acceptance checks | Decision record needed first |
| --- | --- | --- | --- |
| [0.2.2](../adr/0009-security-hardening.md) | Harden input, audit and bounded administration | [Release evidence](../adr/0009-release-addendum.md). No new PRD closures. | Security patch on the existing schema |
| [0.2.3](../adr/0010-stabilization.md) | Engineering stabilization | [Verification](../adr/0010-verification-addendum.md) | No new product milestone |
| [0.2.4](../adr/0013-studio-patch.md) | Draft corrections and member lists | [Private file checks](../adr/0014-php-reopen.md) remain separate | No schema change |
| 0.3.0 | Private local storage, resumable upload and validation on schema 2 | UP-1, UP-2, OP-2 remain open | [Design](../adr/0006-private-uploads.md) and [storage interface, protocol and assumptions](../adr/0015-storage-upload-protocol.md). |
| 0.4.0 | Action Scheduler, watermarked proofs, image limits measured on the reference host | PR-1, PR-2 | Action Scheduler dependency |
| 0.5.0 | Invitations, client sessions, portal, selections, comments, approval | PR-3, PR-4, DL-3, AC-1, AC-3 | Token and session design |
| 0.6.0 | Manual payment, finals, release, download grants | SO-1, DL-1, DL-2, DL-4, PY-4 | Release manifest and grants |
| 0.7.0 | Staff workflows, ZIPs, expiry, revocation, queue recovery | SO-2, AC-2 | None expected |
| 0.8.0 | Stripe and PayPal | PY-1, PY-2, PY-3 | Payment integrations and encryption |
| 0.9.0 | S3 with CloudFront | Rerun PR-1 and DL-2 on S3 | AWS SDK and PHP-Scoper |
| 0.10.0 | Export, privacy erasure, recovery rehearsal, update notices, release candidate | OP-3, OP-4, OP-5 | Export format and update feed |
| 1.0.0 | Run full acceptance on a single WordPress site at the [supported minimums](../governance/GOVERNANCE.md#supported-environment) and on the maintained studio configuration. Complete the security review. | All, including UX-1 | None |

Check portal accessibility from the first portal screen in 0.5.0. Repeat those checks for UX-1 at 1.0.0.

## Guided studio setup · Future phase

Extend the [studio form](../adr/0008-studio-onboarding.md) into a stepper in a future phase. The release number is open.

1. **Welcome.** Introduce Aperture Core and explain what the owner will need to finish setup.
2. **Check system requirements.** Show each requirement alongside the site’s actual value. Explain how to resolve any blocking issue and let the owner check again.
3. **Set up the studio.** Show the current step and guide the owner through the available settings. Preserve confirmed ownership and saved details when the owner returns.

Use the existing compatibility checks and native WordPress admin controls. Keep the activation safeguards in place. Add portal URL settings only when the built-in portal can use them.

## Forecast

Forecasts are direction only. Follow the [versioning rules](../adr/0009-release-addendum.md#versioning-and-distribution) for subsequent releases.

### 2.0.0 · Recovery and extensibility
- Backup API: start, list, verify and restore, with resumable jobs and pluggable destinations. Design it against the export records from 0.10.0.
- Versioned public contracts for storage and payment drivers.
- Candidate drivers: Cloudinary, ImageKit, Square, Authorize.net, Amazon Pay.
- Raised PHP and WordPress minimums.

### 3.0.0 · Studio integrations
- A versioned public REST API and signed outbound events for the studio's other tools.
- RAW files stored and delivered without development or editing.
- Redesign of client portal extension points, informed by 1.x and 2.x use.

Booking, contracts, print fulfillment, storefronts and multiple studios remain outside the product unless the owner changes the PRD and records the decision.
