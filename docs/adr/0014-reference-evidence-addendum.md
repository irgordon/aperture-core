# ADR 0014 addendum: reference evidence tooling

This addendum implements an evidence collector for the existing upload decision.
It does not authorize schema 2, storage selection, endpoints, or upload admission.
The reference-host and representative-export gates remain UNKNOWN.

## Read-only probes

Run as an unprivileged user on an isolated Linux reference system, using trusted
operator-selected paths with trusted ancestors. Do not run as root or point the
probe at client material, shared or attacker-writable directories, or live
production storage. Use private, sanitized, non-client specimen copies.

```sh
python3 -B tests/Integration/Upload/reference.py scratch /private/disposable/scratch
python3 -B tests/Integration/Upload/reference.py tiff /private/sanitized/sample.tif
```

The scratch observation checks the selected existing directory's owner, mode
0700 and available space. It neither creates files nor proves containment.
Effective web mappings, trusted writers, service identity, decoder policy and
safe create/reopen/delete remain UNKNOWN. A final-component symlink is refused;
ancestor trust, ACLs, mount policy, and web/PHP service access must be verified
separately. Do not infer FPM behavior from CLI execution.

The TIFF observation inventories classic TIFF image directory relationships
in both byte orders, including dimensions and subfile flags. It does not decode
pixels, establish page count, validate compression, inspect all tags, or admit an
upload. BigTIFF and unsupported or over-budget structures are refused. Bounded
observations use a 200,000,000-byte file ceiling, 100 million cumulative pixels,
32 image directories, 512 tags per directory and 256 KiB of directory metadata.
These are lab ceilings, not approved production admission rules.

The JSON includes a content digest and structural facts without filenames or
metadata text. Treat results as private until reviewed. Do not commit samples,
private paths, or client information. A successful observation exits zero but
still reports gate UNKNOWN and schema 2 BLOCKED. A refusal exits nonzero.

## Evidence still required

- Record the actual reference-host mapping, identity, containment, permissions,
  decoder configuration, and safe storage operations under the intended service.
- Record exporter/version/settings for non-client Lightroom, Photoshop and camera
  TIFFs and a verified true multipage TIFF; compare directory graphs with frame
  observations from the isolated decoder. A directory does not necessarily
  represent a page. Record unsupported/ambiguous cases, not presumed passes.
- Review both evidence sets under ADR 0014, select storage, and obtain owner
  implementation approval before schema or upload runtime changes.

## Verification

Ten generated unit tests exercise byte orders, directory relationships,
adversarial structures and ceilings, unsafe objects, changing files, and
redacted UNKNOWN/BLOCKED output. CI executes these tests in the existing
non-root, network-disabled synthetic upload experiment container before its
original runner. Generated fixtures are not representative-export evidence.

The installed plugin, schema 1, version header and simple changelog do not
change in this increment.
