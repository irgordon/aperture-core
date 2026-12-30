# Aperture Core · MacBook development handoff

29 December 2026 · Ian Gordon · P0.02 through Step 4

**Resume on the MacBook at Step 5.** First confirm the host, working copy and previous test results. The cloud session has already published Steps 1–4. The new machine's checkout, toolchain, GitHub permissions and test results are unverified.

## 1. Start with the published branch

- [Repository](https://github.com/irgordon/aperture-core) · [Working branch](https://github.com/irgordon/aperture-core/tree/p0/studio-authorization) · [Review the delta](https://github.com/irgordon/aperture-core/compare/development/studio...p0/studio-authorization)
- Verified remote head `288c3b199f1b13fa2c89d9fd8a3c359a1c915302`. Base `development/studio` at `175bce032e081654bd4a0c426e4f51bdc332b21c` includes PR #16 installation integrity. GitHub comparison showed five commits ahead, zero behind and eleven changed files.
- The published history groups changes by directory. All eleven Git blob IDs matched the tested files. The cloud snapshot's `c86e3b4` is a local ID. Do not apply the old patch series on top of the published branch.
- The last push left the feature branch unmerged. Check current PR and CI status on GitHub. Keep main and the legacy plugin isolated. Work in `studio/`.

Run the first checks from the selected local workspace. Confirm macOS on Apple silicon and identify the actual checkout. Avoid sharing credentials or unrelated local paths in logs.

```sh
uname -sm
pwd
git status --short --branch
git remote -v
git worktree list
```

If no checkout exists, clone into a new directory with `git clone --branch p0/studio-authorization https://github.com/irgordon/aperture-core.git`. In an existing checkout, confirm the repository and preserve local edits. Fetch origin, inspect divergence and use a separate worktree if needed. Never reset or force-push to match this note.

```sh
git fetch origin
git rev-parse origin/p0/studio-authorization
git log --oneline origin/development/studio..origin/p0/studio-authorization
git diff --stat origin/development/studio...origin/p0/studio-authorization
```

Switch to the working branch when safe and verify HEAD. If the remote has advanced, review intervening changes first. Read applicable AGENTS.md, docs/governance/GOVERNANCE.md, docs/governance/SECURITY.md, docs/product/ROADMAP.md, CHANGELOG.md, ADR 0016 and the three docs/adr/0019*.md files. Treat architecture proposals as future work unless implemented and verified.

## 2. Reproduce the baseline before editing

The prior disposable Linux fixture ran WordPress 7.2, PHP 8.4.27 and MariaDB 11.8.9. PHP 8.4+ is the supported floor. PHP 8.3 only tests refusal. Schema 1.0.0 remains at nine tables. No production site, browser TLS, live mail, Mac runtime or remote CI result is established by the cloud run.

| Check | Step 4 evidence |
| --- | --- |
| Installation and HTTP workflow | 206 named checks passed, including all 184 from Step 3 |
| Denial audit | 92 rejected requests across four groups, included in the checks |
| PHP syntax | 8 of 8 files passed |
| PHPCS 3.13.6 | 0 errors, 228 existing warnings |
| PHPStan 2.4.1 maximum | 787 existing findings, down from 789 |
| Regression comparison | Zero new findings by file, method, rule, message and occurrence count |

Use the companion evidence ZIP for reports and file hashes. From the repository root, run `shasum -a 256 -c /path/to/changed-files.sha256` on the unchanged head. Use the repository's Composer dependencies and WordPress stubs. Check PHP CLI extensions, including GD with JPEG support, mysqli and ZIP. Confirm `mariadb-install-db`, `mariadbd` and `mariadb` resolve. Use a Python environment with httpx, lxml, Pillow and NumPy. Inspect tests/Integration/lab.py and studio_install.py before running. Use only the disposable database created by the harness. It deliberately tests denied CREATE and DROP privileges and destructive uninstall.

Set WORDPRESS_ZIP to an official WordPress 7.2 archive, MARIADB_BASEDIR to the local MariaDB installation and PHP83 to a separate PHP 8.3 executable. If a negative fixture is unavailable, omit its optional flag and report the missing coverage. Do not claim an equivalent full run.

```sh
find studio -name '*.php' -exec php -l {} \;
vendor/bin/phpcs --standard=docs/engineering/studio-phpcs.xml --report=json studio > /tmp/aperture-phpcs.json
vendor/bin/phpstan analyse -c docs/engineering/studio-phpstan.neon --no-progress --memory-limit=768M --error-format=json studio > /tmp/aperture-phpstan.json
python3 tests/Integration/studio_install.py --wordpress "$WORDPRESS_ZIP" --db-basedir "$MARIADB_BASEDIR" --unsupported-php "$PHP83"
```

Run independently and inspect each result. Existing static findings can cause nonzero exits. Keep WPCS and PHPStan maximum intact. Report any tool version drift separately. The workflow covers onboarding, a synthetic 6.26 MiB JPEG, a 1,800 px proof, invitation, client selection and approval, matched final, payment gate, individual and ZIP download, revocation, reactivation and uninstall.

## 3. Preserve the completed authorization rules

1. Shared transport and generic audited denials. HTTPS is required. The disposable HTTP exception requires explicit local loopback configuration. Respect the paused-schema no-write rule and redacted fallback logging.
2. All 15 admin POST handlers and Studio screens enforce the designated owner, assignment, capabilities and scoped nonces. Another WordPress administrator has no automatic Studio ownership.
3. Sessions bind to their original grant and exact delivery release. Each request rechecks eligibility. OTP challenges are isolated per session. Privacy erasure revokes all four token purposes. Unbound delivery links need replacement.
4. Seven authenticated native forms submit a session-derived CSRF value by field or header. A cookie alone fails. Reject ambiguous sources. Exchange uses read-only GET, same-origin POST and clean 303 redirect. Step 3 sessions must reopen a valid link. No portal JavaScript is required.

## 4. Next increment · P0.02 Step 5

Start with link issuance, then private media and allowance handling. Reuse the existing classes and HTTP harness. Keep each diff independently reviewable.

| Area | Current code and acceptance target |
| --- | --- |
| One-time presentation, AUTH-22 | In studio/includes/class-admin.php trace render_project_detail, handle_publish_invite, handle_release_project, handle_manage_release and create_release. Remove reads and writes of ap_inv_link_* and ap_dl_link_* including restoration. Present a link once in an authorized, private, no-store POST response with no-referrer and a safe return link. Preserve intended mail delivery. Subsequent views show status and explicit replacement controls. Keep the grant reusable according to Step 3. |
| Harness | tests/Integration/studio_install.py currently reads ap_dl_link_1_1. Parse the issued link from the authenticated response. Check invitation, delivery and restoration. Assert no raw link in options, transient/cache writes, redirects, audit or later project views. Do not print secrets. |
| Containment | Review Security::resolve_contained_path, Media::stream_private_file and build_release_zip. Existing reads already verify canonical containment. Check directory creation before writes, link traversal, invalid keys and the gap between checking a path and opening it. Require a verified regular file. Test missing files, symlink escapes and valid proof, final and ZIP responses using synthetic data. |
| Download allowance | In Portal::gate_download, claim_download, handle_download_file and handle_download_zip, preserve release, project, revision, manifest, POST, origin and CSRF checks. The current code claims before Media opens the file. Verify availability before spending an allowance and stream the verified handle. Deny safely without disclosing paths. Distinguish a started transfer from confirmed completion. |

Repeat the full suite and compare static findings. Update CHANGELOG.md, ADR 0019 addenda and the wiki index with decisions, measured results and limits. Keep ROADMAP.md and schema unchanged for this increment. Report the diff and outstanding work before any merge or deployment.

## 5. Product direction

Ian Gordon Photography needs an installable single-studio plugin. P0.03 covers transactional state changes and failure cleanup. P1 prioritizes visual upload and preview, client gallery curation, approval, explicit admin ZIP selection and versioned delivery. P2 scales media and archive jobs. P3 provides an independent theme-agnostic portfolio for the photography website. P4 covers engineering and operational readiness. P5 requires staging, recovery rehearsal and owner approval. Preserve the roadmap sequence and keep 1.1.0 migration work out of P0.02.
