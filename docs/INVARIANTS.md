# Invariants

These rules apply to manual work and optional integrations alike.

1. **Session isolation.** A credential grants access only to its project and authorized media.
2. **Private media.** Store all photographs held by Aperture outside public web directories. Serve them through authenticated PHP responses with private `no-store` headers.
3. **Booking.** The photographer must accept the project, confirm the date and either verify or explicitly waive each booking requirement (agreement and deposit). Waivers apply only to booking. They never count as a signature or payment for release.
4. **Immutable selections.** Submission freezes proof IDs and versions, notes, selection allowance and submission time. Only the photographer can reopen selections. Reopening starts a new revision and invalidates prior release authorization.
5. **Independent payment verification.** Record payment only after the photographer checks the invoice directly or a verified server-side lookup confirms it. Browser redirects never update payment or authorize delivery. Card data stays outside Aperture.
6. **Release authorization.** Use one decision for gallery disclosure and full-resolution handoff. All conditions must hold together.
   - The client and project match, and client access is active and unrevoked.
   - The agreement is signed and the current selection revision is approved.
   - Editing is complete and the photographer confirms that the finals match the approved proofs.
   - The balance is settled with no unresolved refund, dispute or payment hold.
   - The intended delivery destination is ready, private and within its access period.
   - The photographer has explicitly authorized release for this revision.
7. **Delivery and closeout.** Record gallery publication and any promised full-resolution handoff separately. Close the project only after confirming all agreed deliverables.
8. **Non-destructive lifecycle.** Deactivation preserves tables, settings and photographs. Uninstall removes them only with explicit opt-in.
