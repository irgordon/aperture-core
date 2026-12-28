# ADR 0012 addendum · Manual development packages

December 28, 2026 · [Development checks](0012-development-ci.md) · [Manual build](../../.github/workflows/build.yml)

## Decision and scope

The owner approved a downloadable development ZIP and checksum for 30 days. This extends the evidence-only policy for an explicit manual build on main. Pull requests, scheduled checks and manual CI runs keep the ZIP on the runner. Main pushes still retain the commit and checksum for 14 days.

Run **Actions → Build Plugin → Run workflow** on **main**. The [reusable workflow](../../.github/workflows/ci.yml) at that same revision must pass every development check. A fresh runner checks the source commit, rebuilds the plugin, verifies its contents and compares its SHA-256 with the tested digest. Reject an unexpected filename, multiple ZIPs or a missing or mismatched checksum. The artifact name identifies the source revision, run and attempt.

## Verification and rollback

Anyone signed into GitHub with read access to the public repository can [download the artifact](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts). Extract the outer archive. Check SOURCE_COMMIT against the workflow revision and run `sha256sum --check --strict SHA256SUMS.txt` in the extracted directory. Compare the digest with the build log. The inner ZIP is the plugin. These checks establish consistency with the tested commit. They provide no independent signature.

No release, deployment, schema change or production approval follows. To stop further delivery, disable Build Plugin and revert this change. An existing artifact remains downloadable until it expires or an owner removes it. Copies already downloaded cannot be recalled.
