# Ian Gordon Photography — Client workflow

This is the studio’s planned operating procedure. The [changelog](../../CHANGELOG.md)
lists released capabilities. The [roadmap](../ROADMAP.md) tracks upcoming work.

[Open the full-size workflow diagram](aperture-workflow.svg)

![Eight steps from inquiry through booking, proofing, release and closeout. Dashed arrows show optional automation.](aperture-workflow.svg)

## Working manually

The diagram follows the client’s eight steps. The checklist below includes
the studio’s work between booking and proofing.

1. **Inquiry.** Embed Google Forms on the WordPress inquiry page. Keep the
   response in Google Sheets. Review availability and copy the inquiry into
   an Aperture draft with its response reference.
2. **Proposal.** Reply personally through Gmail. Confirm the proposed date
   and send the private session invitation. Use the same address throughout
   the project.
3. **Booking.** Send the Square contract and invoice. Save the contract
   reference, invoice ID and hosted link. Confirm the session date
   with the client. Verify the signature and deposit in Square before booking.
4. **Photography.** Send instructions through Gmail. After the shoot, export
   watermarked sRGB proofs from Lightroom or Photoshop within the
   [hosting limits](host-x10premium.md). Keep masters on studio storage.
5. **Approval.** Publish proofs in Aperture. The client selects favorites,
   leaves notes and confirms the selection. Edit against the approved revision.
   Show the remaining balance and Square invoice link on the session page.
6. **Release review.** Prepare a private collection with the external gallery
   management service. Match every final to the approved revision. Check the
   signed contract, full payment and any holds directly in Square. Confirm
   the [release conditions](../INVARIANTS.md) before authorizing either handoff.
7. **Delivery.** Reveal the gallery link on the session page and notify the
   client. If full-resolution files are promised, verify the available download
   size. When a separate transfer is needed, send a restricted Google Drive
   link to the client’s confirmed email address through Gmail. Record delivery
   separately from gallery publication.
8. **Closeout.** Confirm every promised handoff. Send a personal thank-you,
   download deadlines and an optional review request. Retain a separate copy
   of the finished images and set reminders for any manual access removal.

## Access and operating costs

If payment is reversed or access is withdrawn, hide the portal link, revoke
the gallery and any transfer access at their respective services, then record
confirmation. Track the portal deadline and provider expiry separately.

Aim for $0 in additional monthly subscriptions. Check storage, download size,
expiry controls and Workspace sharing permissions before promising delivery.
Payment processing fees remain separate. Chase handles banking outside Aperture.

## Optional automation

Google Apps Script can later import one draft per form response. Square
webhooks can prompt Aperture to retrieve the current invoice. Keep inquiry
acceptance and final release with Ian. Automate correspondence only after
the manual workflow is established.
