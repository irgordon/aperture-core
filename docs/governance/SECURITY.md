# Aperture Core · Security policy

A client who opens a proof should see a watermarked preview from their shoot. An assistant who uploads a final should never receive the owner's payment credentials. Every entry point must enforce those boundaries even when someone bypasses the screen and calls the underlying endpoint.

## Mandatory security invariants

These rules apply when the relevant operation exists. A design requirement does not establish that a feature ships or that a check passed. The [roadmap](../product/ROADMAP.md) controls initial production scope; provider and remote-storage safeguards apply only if such integrations are separately approved. Use the [Studio verification record](../adr/0020-studio-transactions.md) for baseline evidence and the [review gates](../engineering/SECURITY-GATES.md) to decide readiness.

| ID | Rule | Required demonstration |
| --- | --- | --- |
| SEC-001 | Treat input, stored values and provider data as untrusted. | Reject malformed structured values before changing them. Check stored fields at each new boundary and escape in context. |
| SEC-002 | Authorize every protected read and write. | Check the current actor, operation and stored resource on direct requests, retries and delayed work. |
| SEC-003 | Deny by default. | A missing grant, owner mapping, scope or policy decision yields no protected data or mutation. |
| SEC-004 | Identity alone grants no ownership. | Two accounts with the same role cannot use each other’s assignments or client grants. |
| SEC-005 | Nonces never confer authority. | A valid nonce with inadequate rights fails. Sensitive retries have separate replay protection. |
| SEC-006 | Private assets have no unrestricted public URL. | Check originals, derivatives, archives and temporary data against all serving paths. |
| SEC-007 | Uploaded bytes cannot execute as code. | Confirm non-executable storage and constrained image processing with the effective host policy. |
| SEC-008 | Only validated content enters the asset catalog. | Interrupted or rejected transfers have no ready variant. Commit only the same verified object. |
| SEC-009 | Client paths never select storage. | Generate keys on the server, verify the root and guarantee containment through opening and removal. |
| SEC-010 | The server decides price, payment and entitlement. | Ignore browser payment claims. Match an approved obligation to a verified event or audited manual receipt. |
| SEC-011 | Record sensitive actions and material denials. | Confirm a durable, redacted outcome and one receipt for each committed business operation. |
| SEC-012 | Exclude secrets from source, packages and logs. | Inspect build inputs, output, traces, health views, exports and diagnostic records. |
| SEC-013 | A failed or indeterminate check stops the affected operation. | Unavailable policy, storage, lock or state prevents use. Safe diagnostics remain available. |
| SEC-014 | Mandatory checks must pass before release. | Record results tied to the exact candidate and block failed, missing or skipped mandatory checks. |
| SEC-015 | Presentation cannot change authority. | The same policy applies without the UI and across themes, Pro, REST, jobs and forms. |
| SEC-016 | Shared caches must never serve private content. | Verify private responses and errors through every cache with two separate identities. |
| SEC-017 | Incomplete uploads stay private and expire automatically. | Expiry ends access even when cleanup is delayed. Reclaim only verified, unreferenced terminal objects. |
| SEC-018 | Revocation stops subsequent protected requests. | Check the next request, replay, queued work and final commit after grant removal. Require mediation where a bearer link would outlive revocation. |
| SEC-019 | Bound all expensive work. | Enforce limits on requests, queries, bytes, concurrent work, time, pixels, memory, retries and cleanup. |
| SEC-020 | Demonstrate restoration. | Recover a matching isolated copy and verify preserved data, permissions and revocations before reopening. |
| SEC-021 | Public publication is independently authorized. | Verify draft, publication, shared collection membership and withdrawal; no private media or client details are exposed through public rendering. |
| SEC-022 | Frozen delivery contents and entitlement are immutable. | Verify exact manifest and hashes, replacement activation, preserved history and refusal of unauthorized additions. |
| SEC-023 | Download resume cannot bypass authorization or allowances. | Reserve an allowance atomically, reuse the bound lease for authorized resume, and deny subsequent requests after revocation or expiry. |

## Enforcement boundaries

- **Requests.** Use the [field rules](../engineering/CODING_STYLE.md#2-security-non-negotiable). Authenticate early, validate the target, resolve its stored relationships and authorize before disclosure or mutation. Repeat critical decisions under the applicable lock. Enforce scope before database counts and pagination. Keep GET status reads free of workflow side effects. Document lifecycle setup separately.
- **Private responses.** Send private, no-store instructions for protected responses including metadata and errors. Exclude them from shared caches. A signed reference is still sensitive. Bind any private application cache to the site, actor, resource and current permission state. Invalidate on change and recheck access on retrieval.
- **Outbound requests.** No arbitrary URL fetch, remote image import or user-defined Health probe. For approved providers, restrict HTTPS origins, ports and destinations, verify TLS, disable redirects unless each hop is independently approved, and restrict resolved destinations and network egress. Block internal, loopback, link-local and metadata destinations. Bound time, redirects, response bytes and retries. Never forward credentials across origins. See [OWASP guidance](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html).
- **Data exchange.** Never pass untrusted data to PHP object deserialization, including through a convenience wrapper. Use bounded, typed formats with an explicit schema. Verify signatures over the required original bytes. Validate decoded records and stored option shapes before use. See [PHP guidance](https://www.php.net/manual/en/function.unserialize.php).
- **Audit.** Use UTC time, action, actor or system identity, minimal subject reference, outcome, stable reason and correlation identifier. Keep successful mutation receipts distinct from rate-limited operational denial logs. Exclude raw requests, contact details, names, tokens, private paths and media. A required business receipt must succeed with its change or the action must remain unreleased pending reconciliation. Protect logs against unauthorized reads and edits. Set retention and alert ownership.
- **Private ingestion.** Follow [the Studio ingestion and recovery rules](../adr/0020-studio-transactions.md). An incomplete file is private working data even when it remains in place. Only the final transaction can admit it to the catalog. Check the actual initiating account, client association and current membership record on every relevant request. Never let a new membership revive an old session. Preserve original bytes privately. Sanitize metadata on generated copies.

## Who can act

Use individual WordPress accounts for the owner and helpers. On initial setup, a site administrator designates the owner. Grant the four capabilities below to that account. Record the owner user ID in site options. Provision one optional `aperture_staff` role with WordPress `read` and `aperture_manage_projects`. Add delivery permission to a named user only when the owner chooses. The plugin never adds WordPress administration or general media-library privileges to this role. A permission added by a site administrator or another plugin remains effective in WordPress. Review each addition on Health. Restrict media access to people who need it.

Activation requires both default grants and preserves site additions. The owner sees missing requirements and extra enabled role permissions. Check individual user overrides separately. Delivery requires a named account grant as well as the effective capability and project access. Membership in a role with additional permissions cannot establish ownership.

| Capability | Default holder | Enforcement |
| --- | --- | --- |
| `aperture_manage_projects` | Owner and staff | Owner can create and manage any project. Staff can prepare images, read work details and match finals only on assignments. Owner identity is also required to change terms, assign staff, publish, reopen or archive. |
| `aperture_manage_payments` | Owner | Require owner identity and capability for money, reconciliation, financial history and manual receipts. |
| `aperture_manage_delivery` | Owner | Require project access as well. Staff with this extra grant may release, extend or revoke only assigned work. Only the owner may restore revoked access. |
| `aperture_manage_settings` | Owner | Require owner identity and capability for setup, staff grants, provider secrets, privacy settings, full exports and health details. Check native WordPress permissions for privileged WordPress actions too. |

Check the requested capability with `current_user_can()` and enforce ownership or assignment server-side. Role labels only set defaults. For staff delivery require both project and delivery capabilities plus the assignment. Never accept a client-provided owner ID, client ID, amount or project association as authorization.

- Filter records before pagination, counts, search, exports and notifications. Never load a whole client directory into a staff browser.
- Resolve each image, chunk, approval, grant and ZIP to its actual project. Check permissions on every read and write, including administrative screens and REST callbacks. Do not let cached responses cross identities.
- Removing an assignment or extra permission takes effect on the next request. Recheck delayed human-directed actions before processing them. Do not let a stale upload session bypass removal.
- Changing owner requires the current owner and WordPress user-management permission, an explicit confirmation and an audit entry. If the account is lost, recover access through the site administrator's trusted recovery process. Never promote the first staff user automatically.

WordPress administrators with control of plugins, the database or server remain trusted operators. The plugin cannot protect keys or files from arbitrary PHP running on a compromised host.

## Studio details

Require the designated owner and `aperture_manage_settings` for both the form and its Projects summary. Check access on every save, require POST and verify the form nonce. Recheck the grant under the site writer lock. Verify the submitted contact revision before changing the name and support email together. Keep the change and its redacted receipt in the same transaction. Deny a changed retry. A retry of an already committed request cannot restore an old contact. Escape names, input values and email links for their individual contexts. Exclude contact details from notices and audit text. A settings change cannot change ownership, credentials or the site administrator email.

## Threats and verification

| Risk | Required safeguard | Test |
| --- | --- | --- |
| Another client or staff member guesses a resource ID | Check the stored project and actor, including on searches and previews | AC-1, AC-2 |
| A mail scanner opens a link or a link is forwarded | Explicit exchange, session binding, expiry, limited attempts and optional code | DL-2, DL-3, AC-3 |
| A proof reveals an original or location | Private storage, derivative allowlist, watermark and metadata removal | PR-1, PR-2 |
| Upload consumes server resources or carries false content | Type, size, pixel, memory, chunk and checksum checks | UP-1, UP-2 |
| A payment is forged, duplicated or reversed | Owner authorization, operation replay checks, ledger validation and revocation | PY-1 through PY-4 |
| Old approvals or ZIPs grant new access | Revision-bound snapshots and exact release manifests | PR-3, PR-4, DL-4 |
| A backup or export exposes credentials | Separate encryption key, redaction and secret-free exports | OP-4, OP-5 |

Test identifiers refer to the [product requirements](../product/PRD.md).

## Private media and uploads

Keep private files, temporary chunks, working copies and generated archives outside public paths. Reject a local destination inside the web root or reachable through an alias. A deny rule alone is insufficient. Keep S3 private and restrict origin access. Never register originals or finals as public media attachments.

Allow JPEG, PNG and TIFF only. Verify content, dimensions, pixel count, resource budgets, upload ownership and chunk boundaries before decoding. Generate storage keys server-side and enforce the configured root after resolving paths. Reject SVG, RAW and mismatched content. Clean abandoned sessions without deleting committed files.

Proofing can serve only watermarked proofs and thumbnails. Use short-lived signed proof links after authorization. Local links resolve to the plugin's authenticated streaming endpoint. Strip location and device metadata from previews and delivery copies, including ZIP contents. Preserve originals unchanged. Keep sensitive pages and streams out of shared caches.

## Public portfolio

Owner-authorized publication requires explicit selection of eligible media and verified publication rights. Generate separate sanitized, color-managed public derivatives; stage before publication; never serve private source files, tokens, paths or client details through public views. Only an enabled asset with a visible membership in an authorized published collection may have controlled public exposure. Withdrawal invalidates the relevant publication association and controlled caches; shared derivatives remain public only for other authorized references, and global withdrawal removes all. Protect draft previews; render unavailable collections without privileged details. Audit publication transitions and fail safely on inconsistent state. Previously downloaded or independently cached copies cannot be recalled.

## Client sessions and delivery

1. Generate unpredictable invitation, session and download secrets. Store only their cryptographic hashes. Bind each to its purpose, project, intended client and expiry. Bind downloads to the recipient email, release and matching client session.
2. Loading a link does not consume it or create access. Require an explicit action over HTTPS. Remove the secret from the visible URL after exchange. Prevent token leakage through logs, analytics and referrers.
3. Use cookies with `Secure`, `HttpOnly` and an appropriate `SameSite` value. Protect client writes with a session-bound anti-forgery token. For WordPress staff requests use the [REST authentication rules](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) and [WordPress nonces](https://developer.wordpress.org/plugins/security/nonces/). A nonce cannot substitute for authorization.
4. On a new device require a fresh link or verified one-time code. Store a protected code verifier, enforce ten-minute expiry, five attempts and one successful use. Throttle issue and verification. Limit link requests, uploads, downloads and retries too.
5. Recheck authorization before every new transfer. Make single-use redemption atomic. Stream local files and any immediately revocable or single-use cloud files through the plugin. The later cloud design describes signed links lasting up to five minutes by default, capped by remaining grant life. An issued bearer link can remain usable until expiry. Keep that mode disabled for immediate revocation. Before introducing any weaker revocation contract, require an explicit owner decision and reconcile SEC-018.
6. Bind each verified ZIP to one immutable, explicitly curated release manifest. A replacement cannot alter an issued manifest or expand entitlement without authorization. Verify the replacement before activation and supersession; preserve audit history.
7. Reserve a limited download allowance atomically for an expiring unpredictable lease bound to the client, session/grant, release and immutable archive. Authorized HEAD and Range requests may reuse the lease, with a 24-hour default resume window capped by release authorization and expiry. Check revocation, expiry and authorization on each request; do not use browser fingerprints or cumulative bytes as authority. Deny by default if a required record or capability cannot be verified.

## Money and secrets

Studio 1.0.0 uses manual ledger entries. [ADR 0020](../adr/0020-studio-transactions.md) covers operation replay, refunds and current-ledger review. Provider controls below apply only if a future integration is separately approved.

Verify each payment notification using the provider's documented method and the unmodified request where required. Validate project, obligation, transaction, amount and currency. Record the verified event durably before acknowledgment. Deduplicate by provider and event ID. Reconcile out-of-order events before applying them. An unverified checkout return cannot authorize payment. Keep payment card entry with the provider.

An owner recording a manual receipt must confirm the amount, currency, date and reason. Keep the actor and timestamp. Use an audited correction for errors. Full refunds and disputes stop new access. A partial refund leaves existing access unchanged and requires owner review before another release or extension.

Encrypt each provider credential using authenticated encryption through libsodium before writing WordPress options. The site owner supplies `APERTURE_ENCRYPTION_KEY` outside the database, separate from WordPress salts. With no key, prevent credential storage and affected integrations. Local storage with manual payment remains usable without provider credentials.

Keep a key identifier with each ciphertext. Verify re-encryption before removing an old key. A lost key requires the owner to re-enter affected credentials. Exclude tokens, links, codes, keys, sensitive payloads and file paths from logs, traces, health pages and exports.

## Request handling and retention

Validate types, bounds and allowed values before any text cleanup. Prepare dynamic SQL and escape output at the point of use. Apply the [coding rules](../engineering/CODING_STYLE.md). Keep the raw bytes required for payment signature checks separate from sanitized business fields.

Set retention periods for media, client data, logs and expired access records during setup. Register WordPress [personal data export](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/) and [erasure](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser-to-your-plugin/) handlers. Remove eligible identifiers while preserving required financial records. Keep identity mappings separate from approval and audit facts so erasure can pseudonymize retained history without rewriting what the client approved.

## Maintenance and private reporting

Follow the [active build requirements](../wiki/readme.md) on a single WordPress site. Stop before plugin schema changes on an unsupported host. Follow the [runtime policy](GOVERNANCE.md#supported-environment). Apply WordPress, PHP and dependency security updates separately. Archived builds receive no fixes.

Report suspected issues directly to the owner through a private channel. Do not use public issues or upload real client files. Record the affected version, impact and a minimal reproduction using synthetic data. The owner should acknowledge within 48 hours and outline remediation within five business days. Select a working private contact before distributing outside the studio. No contact address is assumed.
