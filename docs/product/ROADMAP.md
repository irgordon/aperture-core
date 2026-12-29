# Aperture Studio Roadmap

**Product:** Aperture Core  
**Development track:** `development/studio`  
**Scope:** Single-studio production release  
**Approval:** Final owner approval for the P0–P5 roadmap, 2026-12-29

This roadmap governs development on `development/studio`. Each phase requires evidence that its exit criteria are met. Production release and deployment require separate owner authorization.

## 1. Product objective

Deliver a secure, installable WordPress plugin that enables photographers to manage client projects, review photographs, publish private client galleries, approve and deliver finished images, and maintain a public portfolio from the WordPress administration interface.

Aperture Studio MUST support the complete photography workflow without requiring changes to plugin source code or manual updates to theme gallery content. Ian Gordon Photography is the target deployment; the product remains theme-agnostic.

### Development principles

| Principle | Requirement |
| --- | --- |
| Usability | Every functional increment MUST deliver a photographer-verifiable outcome. |
| Security | Private client content MUST remain private by default. |
| Fidelity | Image processing MUST preserve intended photographic quality and color. |
| Integrity | Approved delivery snapshots MUST remain immutable. |
| Portability | Portfolio functionality MUST remain independent of the WordPress theme. |
| Engineering | Every mandatory release gate MUST pass. FAIL or UNKNOWN blocks production. |

Normative product requirements and acceptance criteria are defined here. Architecture decisions, implementation specifications, schema definitions, migration plans and test evidence belong in their respective ADRs, engineering addenda and release records.

## 2. Platform and product scope

| Requirement | Production target |
| --- | --- |
| PHP | 8.4.0 or newer |
| WordPress | 7.2 or newer |
| Database | Validated MySQL or MariaDB with InnoDB |
| Operating model | Single studio with authorized owner and staff |
| Storage | Protected private originals, proofs, finals and archives; separate public derivatives |
| Payment | Manual payment recording and entitlement-controlled delivery |
| Installation | WordPress dashboard installation using a verified plugin ZIP |
| Themes | Classic and block themes, including Ian Gordon Photography |

Supported versions and hosting configurations MUST be verified. Unsupported environments MUST fail safely with actionable diagnostic information. The product MUST NOT claim compatibility or capacity without evidence.

## 3. Required workflows

### Private client workflow

1. Create a client and project; assign authorized staff.
2. Upload photographs, monitor processing and resolve failed uploads.
3. Review protected thumbnails and full-image previews; curate the proof gallery.
4. Preview and publish the private gallery; issue a client invitation.
5. Allow the client to review, select, comment on and approve photographs.
6. Upload edited finals; visually match them with approved proofs.
7. Explicitly select delivery files, review the archive manifest and resolve missing or unauthorized selections.
8. Verify payment and entitlement; freeze the delivery manifest, prepare and verify the ZIP, then authorize release.
9. Deliver the archive through secure client access with expiry, download allowances, resume and revocation.
10. Prepare a new immutable release when a retouched photograph or an authorized additional photograph is needed.

The private workflow MUST support an entire client session within WordPress. Client records and private media MUST remain isolated by project and role.

### Public portfolio workflow

1. Upload portfolio photographs or explicitly authorize eligible private photographs for public use.
2. Generate sanitized, color-managed public derivatives independently of client media.
3. Create collections; select and arrange images, covers, titles, captions and alternative text.
4. Preview and publish a collection.
5. Display it in a WordPress theme using a shortcode, block or PHP rendering API.
6. Edit, reorder, unpublish or withdraw photographs and collections from the administration interface.

Publishing a portfolio photograph MUST NOT expose private originals, proofs, delivery files, credentials or client details. Unpublishing MUST withdraw the applicable public exposure and invalidate controlled caches. Where an image remains authorized in another published collection, its separate publication MAY remain intact. Global withdrawal MUST remove all controlled public exposure. The system cannot recall copies already saved by external parties.

## 4. Delivery priorities

| Phase | Outcome |
| --- | --- |
| P0 | Secure and reliable installation, authorization and data integrity |
| P1 | Complete visual client and studio workflow with versioned delivery |
| P2 | Professional image processing, background operations and reliable large transfers |
| P3 | Theme-agnostic public portfolio management |
| P4 | Engineering compliance, hosting validation and operational readiness |
| P5 | Verified production package and authorized deployment |

### P0 — Core integrity and security

Complete these increments in order. Run the proof-to-delivery regression suite after each increment.

| Increment | Required outcome |
| --- | --- |
| P0.01 — Installation and schema integrity | Enforce platform requirements. Verify clean activation and reactivation with populated records. Pause safely on incompatible or incomplete schemas and preserve data on ordinary uninstall. |
| P0.02 — Authorization and client access | Enforce project assignments and role permissions. Bind each client session to the correct project and grant. Require HTTPS and protect state changes against CSRF. Deny access across projects and after revocation. |
| P0.03 — Transactions and cleanup | Prevent duplicate approvals, owner claims, releases and download charges under concurrent requests. Clean up incomplete uploads and archives without losing valid records or exposing private files. |

Start a read-only inspection of the target host during P0. Record unverified capabilities as UNKNOWN in the host evidence. Before P1.1, document the host constraints and resolve any that block the visual upload and preview workflow.

Automate installation, authorization and proof-to-delivery regression tests.

**Exit:** A disposable WordPress installation activates safely, preserves populated data, completes the core client workflow, and denies unauthorized, concurrent or invalid operations as specified.

### P1 — Complete visual client and studio workflow

**P1.1 — Photograph management**

- Batch drag-and-drop upload, individual file progress and actionable errors.
- Protected thumbnail grid, full-image lightbox, selection, ordering and deletion.
- Validate file type, image dimensions, status and integrity; permit safe retries.

**P1.2 — Private gallery management**

- Create, preview, publish, unpublish and revoke private galleries.
- Configure invitations, access expiry and project-specific client access.
- Provide responsive client image viewing, favorites, comments and approval.
- Preserve approved selection and price snapshots.

**P1.3 — Final selection and delivery**

- Upload and visually match edited finals to approved proofs.
- Explicitly curate the delivery file list and preview the exact filenames and contents of the archive.
- Detect missing finals, duplicate archive names, unauthorized assets and outstanding balances.
- Prevent silent omission of paid photographs. Authorized partial deliveries MUST be explicit.
- Preserve completed delivery history and issue versioned replacement releases without mutating frozen manifests.
- Permit a one-for-one replacement within paid scope without a redundant payment. Additional photographs require updated authorization and entitlement or an explicitly recorded complimentary grant.
- Verify archive readiness, entitlement and authorization before activating a release. A failed replacement MUST NOT invalidate a usable authorized release.

**Exit:** The photographer completes a moderate multi-image project through the browser, previews and selects the exact final files for delivery, and issues a retouched replacement while preserving the earlier delivery record.

### P2 — Professional media processing

| Media requirement | Target on validated hosts |
| --- | --- |
| JPEG upload | Up to 64 MiB per image |
| TIFF upload | Up to 256 MiB per image when format support is verified |
| Image resolution | Up to 100 MP |
| Proof derivative | Maximum dimension 1,800 px |
| ZIP delivery | Up to 2 GiB |
| Download resume | Default 24-hour window, bounded by release authorization and expiry |

A 3 MiB photograph is a representative small input, not an artificial minimum. Accept smaller valid photographs.

- Support resumable uploads with progress, cancellation, retry and recovery.
- Process high-resolution images and build archives without exhausting request, memory or storage limits.
- Provide reliable background jobs with observable status, safe retries and cleanup.
- Protect originals without modifying their uploaded bytes.
- Produce correctly oriented sRGB proofs and public derivatives; watermark proofs and remove sensitive metadata.
- Preserve the intended color profile, pixel fidelity and orientation of delivered finals without unnecessary lossy re-encoding. Preserve minimal sanitized orientation information when needed. Reject unsupported processing rather than silently reducing quality or leaking sensitive metadata.
- Advertise TIFF and color-managed operation only after representative format and profile tests pass.
- Provide efficient archive preparation and secure resumable downloads. A legitimate resumed transfer MUST NOT consume additional allowances within the authorized resume window. Revoke subsequent access promptly.
- Provide explicit resource and format diagnostics when the host cannot satisfy the requested operation.

**Exit:** A representative high-resolution photography session is uploaded, processed, reviewed and delivered reliably within the validated host envelope, including interrupted uploads and large archive resumes.

### P3 — Public portfolio and theme integration

**P3.1 — Public media catalog**

- Manage independent public assets, publication authorization and sanitized derivatives.
- Keep draft previews protected and allow explicit global withdrawal.

**P3.2 — Collection management**

- Create, edit, preview, publish and unpublish collections.
- Configure covers, ordering, visibility, responsive layouts, pagination, titles and captions.
- Support accessible lightboxes and alternative text; require appropriate alternative text for meaningful images before publishing.
- Keep publication state, public exposure and controlled caches consistent. Unavailable collections MUST render cleanly without private details.

**P3.3 — Theme integration**

- Provide a WordPress shortcode, Gutenberg block and PHP rendering API.
- Let the theme control the surrounding presentation while Aperture manages media and publication state.
- Validate integration in the Ian Gordon Photography theme and an independent WordPress theme.

**Exit:** The photographer can manage and modify the public portfolio from wp-admin and see those changes in both themes without editing gallery content in theme files.

### P4 — Engineering and operational readiness

- Achieve zero PHP syntax errors, zero PHPCS errors and zero unresolved maximum-level PHPStan findings; resolve or document remaining warnings.
- Pass unit, integration, browser E2E, security and accessibility verification. Assess WCAG 2.2 AA and resolve release-blocking findings.
- Validate platform support, decoder and color capability, storage, scheduling, job recovery, download resumption and cache behavior on supported hosts.
- Verify supported schema upgrades, data preservation, backup restoration and recovery procedures.
- Ensure the Health interface reports actionable operating constraints and degraded capabilities.
- Document installation, administration, hosting, supported formats, limits, retention and recovery.

**Exit:** All mandatory engineering and operational requirements pass with reproducible evidence against the release candidate.

### P5 — Production release and deployment

- Generate a clean, reproducible WordPress installation ZIP with checksums, dependency inventory and build provenance.
- Verify dashboard-based clean installation, supported upgrades, activation and recovery on a disposable environment.
- Rehearse a full client project and public portfolio update on a staging copy of Ian Gordon Photography.
- Confirm production host prerequisites, release documentation and tested rollback procedures.
- Obtain owner authorization before production release or deployment.

**Exit:** The verified package completes every mandatory release acceptance scenario, and the owner authorizes production use.

## 5. Mandatory production acceptance criteria

Use synthetic or explicitly authorized non-client test photographs. Exercise real browser journeys alongside HTTP, database and file integrity assertions. Test the delivered package, not only source code.

| ID | Scenario | Passing outcome |
| --- | --- | --- |
| AC-01 | Platform floor and clean installation | Dashboard ZIP installation succeeds on supported runtimes; below-floor environments refuse unsafe initialization. |
| AC-02 | Repeat activation and schema verification | Populated data remain intact; required schema structures pass inspection. |
| AC-03 | Interrupted or incompatible installation | Activation, runtime and destructive uninstall fail safely; incompatible data remain untouched. |
| AC-04 | Authorization boundaries | Invalid roles, cross-project access, CSRF, wrong sessions and expired/revoked grants are denied. |
| AC-05 | Multi-image client session | A representative 50-image batch uploads, processes and displays protected previews with per-file status. |
| AC-06 | Interrupted uploads | Resume, retry and cancellation succeed without inconsistent records or abandoned staging files. |
| AC-07 | Private gallery | Invited client views and approves photographs; unauthorized visitors are denied. |
| AC-08 | Admin delivery curation | Explicitly selected authorized finals appear in the exact manifest; missing paid photographs are identified. |
| AC-09 | Payment and scope | Unpaid or unauthorized expansion is blocked; paid and explicitly authorized complimentary entitlements pass. |
| AC-10 | ZIP integrity | Archive entries and file digests match the frozen manifest; no incomplete archive becomes downloadable. |
| AC-11 | Concurrency and revocation | Duplicate operations, stale workers and competing requests cannot bypass limits or publish inconsistent state. |
| AC-12 | Color fidelity and metadata | Adobe RGB and Display P3 proofs/public derivatives correctly convert to profiled sRGB; qualifying JPEG finals retain ICC, compressed image fidelity and correct orientation, without sensitive metadata. TIFF claims require separate validation. |
| AC-13 | Retouch revision | Issue a paid replacement without redundant payment; the superseded release is denied; its manifest remains intact. |
| AC-14 | Large archive resume | Interrupt and resume a large download within the authorized window; full archive digest matches and resumed chunks consume no additional allowance. Expired or revoked access fails safely. |
| AC-15 | Degraded host or low disk | Insufficient resources and unsupported decoders produce actionable messages, no corruption and no orphaned partial artifacts. |
| AC-16 | Background job recovery | Recover an interrupted job; stale or duplicate workers cannot finalize unauthorized results. |
| AC-17 | Public portfolio editing | Create, arrange, publish and update collections through wp-admin; render in both tested themes through supported integration methods. |
| AC-18 | Unpublish and shared publication | Withdraw applicable public access, invalidate controlled caches, retain separately authorized exposure where appropriate and render unpublished collections safely. |
| AC-19 | Backup, restore and migration | Restore consistent database and media state and rehearse supported upgrade and recovery paths. |
| AC-20 | Release package and staging | Verified ZIP installs cleanly; complete project and portfolio workflows pass on staging, with accessibility and operational gates satisfied. |

All mandatory results MUST be PASS before production authorization.

## 6. Execution and governance

P0 is the prerequisite for feature development. After P0 passes its applicable gates, P1–P3 functional work MAY proceed concurrently with static compliance, CI and migration readiness. P3 MAY overlap with P2 where dependencies permit; no publication or media feature may bypass its applicable safety and fidelity requirements.

- Every increment MUST preserve the verified end-to-end workflow, introduce no new unresolved static analysis findings and satisfy its applicable security, integrity and regression gates.
- New code MUST meet maximum-level PHPStan and WPCS requirements. Track outstanding findings explicitly; do not weaken rulesets or conceal findings.
- Each schema-changing increment MUST include and verify its Studio upgrade and recovery path before integration. Full supported legacy migration rehearsals MAY proceed alongside functional development.
- Tests and evidence MUST accompany each increment; release evidence MUST identify the exact tested commit and package.
- Technical choices and dependencies MUST be recorded in approved ADRs and engineering specifications before their affected implementation. This roadmap does not authorize a particular table layout or migration strategy.
- Production deployment requires all P0–P5 acceptance gates and explicit owner authorization.

## 7. Out of scope for the initial production release

- Multistudio tenancy.
- Integrated online payment gateways or subscriptions.
- Cloud object storage integrations.
- Lightroom synchronization.
- AI-assisted culling.
- Native mobile applications.
- RAW delivery.

## 8. Definition of production ready

A photographer can install Aperture Studio, manage a real client session, upload and review photographs, publish a private gallery, approve and deliver the exact authorized finished images, and maintain a separate public portfolio without editing plugin or theme code. The verified package satisfies every mandatory release requirement and is approved for deployment.
