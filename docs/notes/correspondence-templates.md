# Ian Gordon Photography — Client Correspondence

Use these plain-text messages in Gmail alongside the [studio workflow](ian-gordon-photography-workflow.md).
Replace the placeholders, include the time zone on dates and deadlines, and
remove any lines that do not apply. Check the [changelog](../../CHANGELOG.md)
before directing a client to a feature on their session page. Proofing through
delivery is planned copy for the [roadmap](../ROADMAP.md).

Send the Aperture invitation separately before the first message that links
to the project. Use the preferred session address without `#access=` for
`{session_url}`. Clients on another device can enter the key from their
invitation. Regenerating the invitation invalidates the previous key and
signs out existing browsers.

## Initial Inquiry Response

Use at `inquiry` while checking availability.

```text
Subject: Thank You for Reaching Out — {studio_name}

Hi {first_name},

Thank you for getting in touch about {session_type_or_idea}. I’d love to hear a little more about what you have in mind.

I’m checking availability for {requested_timeframe} and will follow up within {response_window} with a few options. If you have a location in mind or a date that works especially well, please let me know.

Talk soon,
{photographer_name}
{studio_name}
```

## Session Proposal

Use at `proposed`. Include the dates, package and price in the email.
Tailor the booking steps to the agreement and deposit requirements.

```text
Subject: Your Session Proposal — {project_title}

Hi {first_name},

I’d love to photograph {project_title}. Here’s what I have in mind.

Available dates: {date_options}
Package: {package_details}
Session fee: {session_fee}

You can review your session details on your private page:
{session_url}

Please reply with the date you prefer or any changes you’d like to discuss. To reserve your date, {booking_steps}. I’ll send a confirmation once everything is in place.

Warmly,
{photographer_name}
{studio_name}
```

## Booking Confirmed

Send only at `booked`. Omit the location line if the location is still open.

```text
Subject: You’re on the Calendar — {project_title}

Hi {first_name},

Your session is confirmed! I’m looking forward to working with you.

Date and time: {session_date}
Location: {session_location}

You can review the details anytime on your private session page:
{session_url}

If you have questions about outfits, timing or how to prepare, just reply to this email.

Warmly,
{photographer_name}
{studio_name}
```

## Proofing Gallery Ready

Use at `proofs_ready` once the client can select favorites, leave notes
and submit their choices. Confirm the included count before sending.

```text
Subject: Your Proofs Are Ready — {project_title}

Hi {first_name},

It was wonderful photographing you. Your proof gallery is ready to view:
{session_url}

Your session includes {included_count} finished photographs. Tap the heart on your favorites, add any retouching or cropping notes to individual images, then submit your selections when you’re ready.

These are lightly adjusted, watermarked proofs. I’ll finish the color and retouching on your approved selections.

Enjoy looking through them,
{photographer_name}
{studio_name}
```

## Selections Received

Optional acknowledgment at `selection_submitted` while the picks await review.

```text
Subject: Selections Received — {project_title}

Hi {first_name},

Thank you for sending your favorites. I’ve received your {selected_count} selections and will review them along with any notes you left. I’ll be in touch if I have any questions.

Warmly,
{photographer_name}
{studio_name}
```

## Editing Underway

Send at `editing` once work has begun on the approved revision.

```text
Subject: Editing Is Underway — {project_title}

Hi {first_name},

I’ve started the final edits on your {selected_count} photographs. I expect to have them ready {turnaround_window}.

You can revisit your selections on your session page:
{session_url}

I’ll send you a note as soon as your finished photographs are ready.

Warmly,
{photographer_name}
{studio_name}
```

## Gallery Ready

Send after the authorized gallery link is visible. Verify the
[release conditions](../INVARIANTS.md) for each handoff. Check the file
sizes the external gallery management service actually offers. Give the
portal display deadline and the provider’s expiry separately.

```text
Subject: Your Finished Photographs Are Ready — {project_title}

Hi {first_name},

Your finished photographs are ready to view. Open your session page and follow the gallery link:
{session_url}

The link will appear on your session page through {portal_display_until}. The gallery itself closes {gallery_expiry}.

{download_details}

Thank you for trusting me with these photographs. It’s been a pleasure working together.

Warmly,
{photographer_name}
{studio_name}
```

Choose the applicable wording for `{download_details}`.

- **Full resolution available in the gallery** — “You can download your full-resolution files directly from the gallery. Please save a backup before the gallery closes.”
- **Separate transfer promised** — “I’ll send your full-resolution files in a separate email {transfer_timeframe}. That email will include the download deadline.”

## Full-Resolution Transfer

Use only for a separate, authorized transfer. Restrict the link to the
confirmed client address, verify the transfer deadline and record the
handoff separately. Mark the project `delivered` once every promised
handoff is recorded.

```text
Subject: Your Full-Resolution Files — {project_title}

Hi {first_name},

Here’s the separate download link for your full-resolution photographs:
{transfer_url}

Please sign in with the email address that received this message. The download link expires {transfer_expiry}. Please save the files and a backup before then.

Your gallery remains available through {gallery_expiry}. If you have trouble opening the files, reply here and I’ll help.

Warmly,
{photographer_name}
{studio_name}
```
