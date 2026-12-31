# Architecture

Aperture Core is a single WordPress plugin that gives each photography client one evolving session page from initial inquiry through final image delivery.

## Platform Requirements

- WordPress 7.2 or later and PHP 8.4 or later.
- A database supported by that WordPress installation.
- HTTPS and pretty permalinks.
- A writable directory outside the public web root.
- For the subdomain entry point: DNS and a certificate for `clients.<domain>`.

No design may depend on a particular host, web server, proxy or cache.

## Implementation status

The baseline provides the plugin entry point, router and gallery entrance.
Session routes are recognized and return 404 until sessions exist. The remaining
components, stages, links and storage rules describe the intended design.

## Components

| Component | Responsibility |
| --- | --- |
| **Router** | Match client requests across subdomain and path entry points |
| **Session** | Manage clients, session state, selection revisions, ledger entries, and events |
| **Media** | Handle private file storage, sequential uploads, metadata stripping, and authorized streaming |
| **Portal** | Render stage-aware client pages and process client actions |
| **Admin** | Provide photographer screens for session management, uploads, and release authorization |
| **Integrations** | Optional inquiry and invoicing adapters (Google Forms, Square), inactive until configured |

Each component enters the codebase with its first feature. Manual session creation and manual payment recording work with all integrations disabled. Payment card data does not pass through Aperture.

## External Boundaries

Aperture coordinates the client gallery experience while delegating specialized functions to external tools when configured:

| Boundary | Role | Connection to Aperture |
| --- | --- | --- |
| **DNS and TLS** | Domain routing and encryption | Serves both entry points over HTTPS without caching client routes |
| **WordPress Host** | Application and database runtime | Runs WordPress, PHP, and SQL storage alongside a private media directory outside the public web root |
| **Photo Workstation** | Image editing, sizing, and watermarking | Exports web-ready sRGB JPEGs for upload and packages oversized full-resolution deliveries |
| **Inquiry Forms** | Optional lead and questionnaire capture | Sends signed form submissions (such as Google Forms via Apps Script) to Aperture as pending inquiries |
| **Payment Processor** | Optional invoicing and card checkout | Hosts client invoice payments externally (such as Square Invoices) and sends signed payment status webhooks |

## Entry Points

| Route | Subdomain | Main Site |
| --- | --- | --- |
| `portal.home` | `clients.<domain>/` | `<home>/clients/` |
| `session.view` | `/session/{slug}` | `/clients/session/{slug}` |
| `session.media` | `/session/{slug}/media/{id}` | `/clients/session/{slug}/media/{id}` |
| `session.action` | `/session/{slug}/action` | `/clients/session/{slug}/action` |

Both entry points resolve to a single WordPress installation without WordPress Multisite. A studio setting controls which link format appears in outgoing client emails, while both URLs remain valid. Unknown session paths return 404. Other unmatched pages on the `clients.` subdomain redirect to the primary site.

## Session Stages

| Stage | Client's Primary Action |
| --- | --- |
| `inquiry` | Await confirmation |
| `proposed` | Review agreement |
| `booking_pending` | Pay deposit |
| `booked` | Review details |
| `proofs_ready` | Select favorites |
| `selection_submitted` | Await review |
| `editing` | Await completion |
| `finals_held` | Pay balance, or await release |
| `delivered` | Download photographs |
| `complete` | Leave a review |

Stages advance or reopen strictly through server-validated transitions. Clients see only the content and primary action belonging to the active stage.

## Data, Media & Delivery

- **Database:** Custom `{prefix}aperture_*` tables store clients, sessions, assets, selection revisions, and ledger events. Monetary amounts use integer cents.
- **Private storage:** Client photographs live in a private filesystem path outside the public web root rather than the WordPress Media Library.
- **Uploads:** Proofs are web-sized, watermarked sRGB JPEGs uploaded sequentially, one file per request, with private camera metadata stripped on ingest.
- **Cover framing:** Session covers store a focal point (`0–100` on horizontal and vertical axes) applied via CSS `object-position` rather than server-side cropping.
- **Delivery:** Small final sets stream through Aperture behind session authorization; deliverables exceeding host upload or archive limits hand off cleanly to a photographer-managed external transfer.

Non-negotiable operational guarantees live in [`INVARIANTS.md`](INVARIANTS.md).

## Repository Structure

```text
aperture-core/
├── AGENTS.md          # Navigation for AI agents
├── CONTRIBUTING.md    # Contribution rules
├── CHANGELOG.md       # Release history
├── docs/              # Standing documents, adr/, notes/, tools/ and wiki/
├── plugin/            # Packaged as aperture/ in the installable ZIP
├── tests/             # Automated tests
├── tools/             # Packaging and repository checks
└── .github/workflows/ # Checks and release
```
