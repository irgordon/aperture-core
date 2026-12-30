# ADR 0008 · Studio onboarding

**December 27, 2026 · Owner direction · Aperture Core 0.2.1**

## Decision

Keep the [explicit owner claim](0004-schema.md#owner-recovery-and-first-setup). After a successful claim, open the studio form. Require a studio name and support email. A returning owner can complete or edit the same details in Studio Settings. Keep existing projects available while the form is incomplete.

The owner deferred portal URL fields until the built-in portal exists. Collect only working settings. Use standard WordPress admin markup and styles. Show the saved studio details to the owner on Projects. The support email is a contact link. It does not change site administration, send mail or confer access.

## Storage and recovery

Use one site option, `aperture_studio`, with `name` and `support_email`. Keep it out of autoload. Verify the current owner and settings permission before reading or saving. Use POST, a dedicated nonce, server-side validation and the studio writer lock for updates. Reject invalid submissions without overwriting the previous values. Keep contact information out of URLs, notices and audit text.

This change adds no table and keeps schema 1. A skipped form or failed save never undoes or reopens ownership. Keep the option on deactivation. If recovery is needed, restore the matching database and site files. Removing this screen does not require deleting studio data.

## Verification

On December 27, both [WordPress 7.2 browser runs](0007-wordpress-minimum.md#verification) passed all 64 checks per run, including setup, access and existing project workflows. A new owner reached the form after claiming the studio. An existing owner followed **Continue setup** after an in-place ZIP replacement. Both paths showed the saved contact on Projects and reloaded the edited values. The fresh site also retained the contact across deactivation and reactivation.

The form rejected a blank name, an invalid email and an invalid request token. Staff and a second administrator could neither open the settings page nor submit changes. Rejected requests preserved the saved values. See the [individual results](evidence/v0.2.1.json) and [test scope](../wiki/UNIT-TESTS.md#studio-onboarding). The checks covered the email link only. The plugin sends no message.

## Future direction

The owner requested a [guided setup](https://github.com/irgordon/aperture-core/blob/c1d65df31c4fe22b1113254eacbf1c8da95bf6c3/docs/product/ROADMAP.md#guided-studio-setup--future-phase) for a later phase. It will start with a welcome message, show the system requirements check and guide the owner through setup one step at a time. The current form stays on one screen. A future stepper must reuse the existing checks and continue to respect the saved owner and studio details.
