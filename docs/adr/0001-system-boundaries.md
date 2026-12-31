# ADR 0001: Client Gallery Focus and External Service Boundaries

Status: Accepted
Date: 2026-12-31

## Context

Photographers need a polished, personal client experience from initial inquiry through proofing, payment, and final photo download. Building custom credit card checkout, complex form builders, and heavy raw/high-resolution image processing inside a WordPress plugin increases security liability, maintenance overhead, and server memory failures without improving the client's experience.

## Decision

1. **Focus Aperture Core on the client gallery and session hub:** Aperture owns the single private session URL, branded gallery presentation, favorite selections, editing notes, approval revisions, and delivery access gates.
2. **Delegate checkout to Square:** Invoices, deposits, balances, and payment card processing stay on Square's hosted infrastructure. Aperture displays clear balance summaries, links clients to Square, and verifies invoice settlement before enabling downloads.
3. **Delegate lead intake to Google Forms and Workspace:** Public inquiry and questionnaire forms run in Google Workspace and forward structured submissions to Aperture as pending inquiries requiring photographer approval.
4. **Keep integrations optional:** Manual session creation and manual payment recording remain built-in so Aperture operates reliably with zero external services enabled.
5. **Prepare heavy media on the workstation:** Lightroom or Photoshop handles raw conversion, color profile export, sharpening, and watermarking so PHP requests stay fast and within memory limits.

## Consequences

- No additional monthly SaaS gallery subscription fees on top of existing studio tools.
- No payment card data touches WordPress.
- Any host meeting the platform requirements is sufficient.
