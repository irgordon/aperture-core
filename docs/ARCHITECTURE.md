# Architecture

Aperture Core is a WordPress plugin for managing photography projects. The
photographer works from one project record. The client returns to one private
session page for instructions, proofing, approval and access to the finished gallery.

## Platform Requirements

- WordPress 7.2 or later and PHP 8.4 or later.
- A database supported by that WordPress installation.
- HTTPS and pretty permalinks.
- A writable directory outside the public web root.
- For the subdomain entry point: DNS and a certificate for `clients.<domain>`.

No design may depend on a particular host, web server, proxy or cache.

## Implementation status

The plugin provides the gallery entrance, installs the [client and project tables](wiki/developers/database.md)
and can create an inquiry for an existing client. Project administration
and private pages are still planned. Session routes return 404.

## Project record

A **project** in the photographer’s dashboard and a **session** in the plugin
refer to the same record. One client can have several projects. Each project
has its own reference, private access and history. See the
[project schema and access decision](adr/0004-project-records-session-lifecycle-and-private-access.md).

- **Planning** covers the client, inquiry source and reference, session type, date and location.
- **Booking** tracks agreement status, confirmation date, invoice ID, replaceable payment link, deposit, total, payments and outstanding balance.
- **Proofing** tracks proof images, selection allowance, notes, approved revision and editing progress.
- **Delivery** tracks the private gallery link, deadlines, release authorization, publication and any separate full-resolution handoff.
- **Closeout** records invitations, delivery notices, thank-you messages and completion.

The [client workflow diagram](notes/ian-gordon-photography-workflow.md#client-workflow)
shows how a project moves from inquiry to closeout.

## Components

| Component | Responsibility |
| --- | --- |
| Router | Match both client entry points |
| Session | Maintain the project record, validate transitions and evaluate booking and release conditions |
| Media | Store and serve private covers and watermarked proofs |
| Portal | Show the next client action and collect selections, notes and approval |
| Admin | Let the photographer manage projects, confirm external work and authorize release |
| Integrations | Optionally import inquiries, verify invoices and send messages |

## External responsibilities

WordPress hosts the public site and inquiry page. The photographer can enter
an inquiry manually, record a signed agreement, verify payments with the
invoice provider and send email independently of any API connection.

The photographer prepares images on a workstation. An external gallery
management service presents the finished collection. Aperture controls when
the client sees the link. The service controls access after disclosure.
The photographer records any separate full-resolution delivery.

## Entry Points

| Route | Subdomain | Main Site |
| --- | --- | --- |
| `portal.home` | `clients.<domain>/` | `<home>/clients/` |
| `session.view` | `/session/{slug}` | `/clients/session/{slug}` |
| `session.cover` | `/session/{slug}/cover` | `/clients/session/{slug}/cover` |
| `session.media` | `/session/{slug}/media/{id}` | `/clients/session/{slug}/media/{id}` |
| `session.action` | `/session/{slug}/action` | `/clients/session/{slug}/action` |

Both entry points resolve to a single WordPress installation without WordPress Multisite. The photographer uses one preferred address in invitations. Both formats remain valid. Unknown session paths return 404. Other unmatched pages on the `clients.` subdomain redirect to the primary site.

## Session Stages

| Stage | Client's Primary Action |
| --- | --- |
| `inquiry` | Await confirmation |
| `proposed` | Review agreement |
| `booking_pending` | Complete any outstanding agreement or deposit requirements |
| `booked` | Review details |
| `proofs_ready` | Select favorites |
| `selection_submitted` | Await review |
| `editing` | Await completion |
| `finals_held` | Pay balance, or await release |
| `delivered` | Open the final gallery and review delivery details |
| `complete` | Optionally leave a review |

The server validates each transition. The stage guides the client’s next
action. Agreement, payment, editing and delivery status remain independent.
For example, a fully paid project can still be in editing. Record a declined
inquiry or cancellation as a project outcome and stop further release.

The [delivery authorization diagram](notes/ian-gordon-photography-workflow.md#delivery-authorization)
shows when to hold delivery and how to resume after resolving a hold.

Authorization, gallery publication and full-resolution delivery are separate
events. The project reaches `delivered` once all promised handoffs are recorded.
While a separate transfer is pending, show the released gallery and identify
what the client should expect next. Closeout follows the photographer’s final review.

## Data and media

- **Database:** The client and session tables use the WordPress site prefix. Assets, selection revisions and payment records are planned for later milestones. Monetary amounts will use integer cents.
- **Private storage:** Client photographs live in a private filesystem path outside the public web root rather than the WordPress Media Library.
- **Uploads:** Proofs are web-sized, watermarked sRGB JPEGs uploaded sequentially, one file per request, with private camera metadata stripped on ingest.
- **Cover framing:** Session covers store a focal point (`0–100` on horizontal and vertical axes) applied via CSS `object-position` rather than server-side cropping.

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
