# ADR 0014 addendum: reference evidence tooling

December 28, 2026 · [PHP file identity experiment](0014-php-reopen.md) ·
[Kickoff gates](0014-kickoff-addendum.md) · [Upload design](0006-private-uploads.md)

The owner authorized lab tooling corrections and a bounded real-specimen decoder.
This addendum grants no storage, schema 2, endpoint or upload admission authority.
The reference-host and representative-export gates remain UNKNOWN.

## Collect the reference-host record

On the isolated intended Linux reference host, identify the actual PHP worker
account (effective UID, GID and supplementary groups), pool configuration and
filesystem namespace. Use that same unprivileged service account for the scratch
probe and the generated create/reopen/remove exercises. Verify the UID against
the running worker or its authoritative service configuration, not the CLI
login account. Substitute the verified numeric service UID and canonical
absolute path in:

```sh
python3 -B tests/Integration/Upload/reference.py scratch /private/disposable/scratch --service-uid 1234
```

Run only on a disposable, operator-provisioned private directory. The probe
refuses a mismatched UID, root, noncanonical paths (including links, trailing
slashes and linked ancestors), wrong owner, non-0700 mode and unavailable
space. It records the expected and effective IDs and groups. This is not
verification of FPM identity, ancestor trust, ACLs, mount policy or web access.
No file is created or deleted by the probe. Do not infer containment from a
successful observation or use it on live production storage.

### Criteria for operator review

Record the exact host and service configuration privately. For every item,
retain a dated result and evidence; a missing mapping, writer or result is
UNKNOWN. These are entry criteria, not proof of production readiness.

| Check | Evidence required to pass |
| --- | --- |
| Intended service and filesystem | Identify the worker account and groups, namespace, actual filesystem/mount and canonical private root and scratch. Record owner, mode, ACLs, security labels and available capacity. Run the probe under the verified worker identity. Refuse mismatched or uncertain identity or location. |
| Public access and execution | Inventory all document roots, virtual hosts, aliases, symlinks, proxy routes, cache/CDN mappings, directory listings and script handlers. Place a unique harmless generated canary in the disposable private root. From an unauthenticated client, probe GET, HEAD and ranged GET against every applicable mapped route and alias, following redirects only within approved test destinations. Require denial (403 or 404, no canary bytes, no listing, script execution, redirect or public fallback). Confirm with the effective configuration and logs; a guessed URL or one 404 alone does not pass. |
| All writers and containment | Inventory every identity able to create, replace, rename or unlink the root, scratch, ancestor entries or files, including same-UID services, groups, ACL grants, mount administrators, scheduled jobs, deployment, backup and maintenance agents. Inspect the actual paths and mount boundaries (for example, use `namei`, `stat`, `getfacl` and `findmnt` on the isolated host) and service configurations. Pass only if every such writer is identified, trusted and constrained from substituting entries during an operation, or a separately approved adapter supplies that guarantee. Unknown or untrusted writers block. |
| Storage operations | Under the intended service identity, use harmless generated fixtures to demonstrate exclusive creation, synchronization, identity-checked reopen, denial of substitutions and safe removal. A successful delete is not proof of race safety. The writer and ancestor guarantees above must hold throughout; a failed or unverified guarantee blocks. Never delete a client or live asset. |
| Effective decoder policy | Record the actual service build and effective policy: allowed/denied coders, delegates, indirect reads, network, cache, time, threads and scratch. Run bounded positive and negative probes under that identity. A lab container policy or PHP CLI extension alone does not pass. |

## Collect representative TIFF evidence

Use untouched non-client images exported straight from Lightroom, Photoshop and
a representative camera workflow, plus a verified true multipage TIFF. Choose
non-sensitive subjects and export settings at the source. Do not rewrite,
strip metadata, convert or resave an export after creation: that may change its
directory relationships. This clarifies the earlier sanitized-specimen wording
in the upload design and kickoff; redact the evidence report, not the specimen.
Record exporter/version/settings and how the multipage sample was verified.
Keep original specimens and private paths outside GitHub.

For a directory inventory alone, run as a non-root user with trusted ancestors:

```sh
python3 -B tests/Integration/Upload/reference.py tiff /private/exports/sample.tif
```

For a paired directory and full-decoder observation, use the isolated lab
container. Build the existing image from the repository root.

```sh
docker build -t aperture-lab - < .github/ci/Upload.Dockerfile

docker run --rm --network none --read-only --cap-drop ALL \
  --security-opt no-new-privileges --memory 2g --memory-swap 2g \
  --cpus 1 --pids-limit 64 --tmpfs /tmp:rw,noexec,nosuid,nodev,size=256m,mode=1777 \
  --mount "type=bind,src=$PWD/tests/Integration/Upload,dst=/lab,readonly" \
  --mount "type=bind,src=/private/exports/sample.tif,dst=/specimen.tif,readonly" \
  aperture-lab python3 -B /lab/reference_decoder.py /specimen.tif
```

Use a canonical, trusted source path on the host; Docker resolves host mount
paths before the in-container check. Give the container access only to the lab
code and one non-client specimen. The specimen must be readable by the image's
unprivileged UID 65534. Do not change production file permissions to run this.
The command requires non-root, no effective capabilities, no new privileges,
only loopback networking, read-only container root and a cgroup v2 memory
ceiling at most 2 GiB. Unsupported or unverified isolation refuses the request.

The command inventories classic TIFF image directories in both byte orders.
It records dimensions, subfile flags, compression, bits per sample,
photometric interpretation and samples per pixel as numeric TIFF tags or null
when absent. It does not treat a directory as a page or infer absent defaults.
It stages an exact private copy from the checked descriptor, records its
digest, and uses the existing PHP TIFF coder to compare ping and full-decode
frames. It verifies the staged bytes again after decoding. The input mount is
read-only. No decoded image, raw metadata text or filename is emitted.
The decoder's observed versions, limits, frame sizes, elapsed time and peak
RSS are retained when successful; failures use stable redacted reasons.

Both commands enforce 200,000,000 bytes, 100 million aggregate directory pixels,
32 directories, 512 tags per directory and 256 KiB of inspected metadata.
The decoder additionally enforces 32,768 pixels per side, 32 frames, 100 million
aggregate ping pixels, a 1 GiB ImageMagick memory ceiling with no map or disk
cache, one thread, a 30-second CPU/time ceiling, 45-second child wall timeout,
64 MiB PHP memory, a 2 GiB address-space ceiling and bounded diagnostic output.
It reuses the lab TIFF-only policy with those reference limits, not the
512-pixel synthetic profile. The GIF policy control must be denied; changed
effective limits refuse before decoding. These are lab measurement ceilings,
not a production policy. Never install the lab policy on the studio host.

Two 61 MP pages exceed the cumulative budget and are expected to return
`pixel_budget` before decoding. Retain that refusal, or use smaller original
multipage exports whose total is within the budget to compare frames. A
structure within budget can still exceed decoder memory, side, time or other
limits and be refused. Unsupported BigTIFF, unsupported fields and ambiguous
results belong in the record.

**The TIFF gate stays UNKNOWN until each retained sample has both a directory
inventory and a frame count from the isolated decoder, run under recorded
resource limits, or a recorded refusal with its reason.** If a container is
killed before JSON is emitted, retain the operator-observed termination and
limits as a refusal, not a pass. Refusals alone do not establish that the
required representative formats have been characterized. Compare both
observations and settings before proposing admission rules. The provisional
unambiguous single-still-image rule remains unchanged.

JSON is evidence only: `OBSERVED` exits zero, `REFUSED` exits nonzero, and both
leave gate UNKNOWN and schema 2 BLOCKED. Review the output privately before
sharing. No client images, original specimens, metadata text, private paths or
credentials belong in source or CI.

## Verification and decision

The existing synthetic suite and its policy mismatch controls remain in CI.
The reference unit suite adds focused canonical-path and image-tag checks
and extends existing scratch tests for the service UID. The reference decoder
self-test reuses the existing generated single and multipage TIFFs; neither is
representative-export evidence. See [test summaries](../wiki/UNIT-TESTS.md).

Review the host and export evidence under ADR 0014, select storage, and obtain
explicit owner implementation approval before schema or upload runtime changes.
The installed plugin, schema 1, dependency set, version header and changelog
remain unchanged. Revert these lab changes independently of the plugin.
