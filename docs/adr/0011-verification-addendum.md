# ADR 0011 addendum · Storage and TIFF experiments

December 27, 2026 · [Scope](0011-upload-prerequisites.md) · [Measured results and input hashes](evidence/v0.3.0-prerequisites.json)

**Hold schema 2.** The isolated tests demonstrate how to preserve an opened file and why a TIFF frame count cannot decide admission. The intended PHP service, storage mappings and representative exports have not been verified. No upload route, migration, user permission or image record exists in this change.

## What ran

The unprivileged Linux CLI lab used ext4, Python 3.12.16, PHP 8.4.29, Fileinfo, Imagick 3.8.0 and ImageMagick 7.1.1-43 Q16. Two runs agreed after excluding timings and peak memory. The ledger retains one measured run. All images and file contents were generated locally. No client input, credentials, database or web requests were involved.

| Check | Observation | Result and boundary |
| --- | --- | --- |
| SEC-009, SEC-013 · File access | 24 outcomes across create, reopen, refusal and cleanup | PASS in the disposable harness only. The intended service and production cleanup are UNKNOWN. |
| SEC-001, SEC-008, SEC-019 · TIFF | Five known layouts and six invalid structures produced the expected classifications | PASS for the generated subset. Real export compatibility is UNKNOWN. |
| SEC-007, SEC-013 · Decoder | A GIF was denied by policy. Changed dimension limits stopped the probe before reading images. The requested time limit was initially reported as zero. | Host policy remains unverified. The CLI set and checked a five-second limit before the probe. A separate eight-second process timeout bounded the run. |
| SEC-006, SEC-014 · Host and release | No target service, public mapping inventory, private buffering or execution-policy evidence | UNKNOWN. Hold table work and keep uploads unavailable. |

### File opening

[The driver](../../tests/Integration/Upload/storage.py) creates a private test tree. From its trusted workspace descriptor it opens one component at a time. Each directory uses a directory handle and a no-follow flag. Each step compares owner, mode and the pinned device and inode. The random leaf uses exclusive creation with mode 0600. Reopens do not truncate. Before passing a handle to PHP the driver checks regular type, mode, ownership, link count and saved identity.

The [CLI stream probe](../../tests/Integration/Upload/stream.php) takes a nonblocking lock on an inherited stream, checks the expected length, writes two fixed parts on separate opens, flushes and syncs each write, then reads the exact bytes on a fresh handle. Another lock holder prevented the append. Substituted directories, a substituted leaf, hard links, a FIFO, changed permissions, bad keys and mismatched or missing test revisions were refused. Replacing a name after opening did not change the bytes read through the original descriptor.

The [Linux open manual](https://man7.org/linux/man-pages/man2/open.2.html) limits no-follow protection to the last component. Each lookup here has only one component. [PHP exclusive creation](https://www.php.net/manual/en/function.fopen.php) alone cannot establish the same guarantees for parent lookup and writable reopen. The Python process owns opening in this experiment. Do not start it from WordPress or install it as a plugin dependency.

This experiment assumes a trusted workspace and exclusive control over entries. It does not establish resistance to concurrent directory moves, hard-link changes, inode reuse, mount changes, retargeted deployment links or replacement during removal. The final unlink removes disposable data only. The revision test uses two fixed values. It cannot verify a server mapping. No production storage adapter is selected.

### TIFF comparison

The [generator and bounded reader](../../tests/Integration/Upload/tiff.py) cover only the lab's little-endian, uncompressed, 8-bit grayscale TIFF subset. An image directory describes a separate image. A child directory may describe another representation of a parent. See the [libtiff directory guide](https://libtiff.gitlab.io/libtiff/multi_page.html). The [PHP probe](../../tests/Integration/Upload/decoder.php) compares Fileinfo, header dimensions and the ordered results from TIFF-specific inspection and decoding. It records all reported frames. It never treats the decoder's current position as the primary image.

| Generated file | Directories | Reported frames | Lab selection |
| --- | --- | --- | --- |
| Single still | One 128 × 96 | 1 | Image 0 |
| Two-page document | Two 128 × 96 pages | 2 | Refuse |
| Reduced image in main sequence | 128 × 96 and 32 × 24 | 2 | Refuse |
| Reduced child | 128 × 96 with 32 × 24 child | 1 | Refuse |
| Unmarked full-size child | 128 × 96 with 128 × 96 child | 1 | Refuse |

The two child cases would have looked like single stills from the frame count alone. In the reduced main sequence case the initial probe also left the cursor on the smaller frame. The final check compares the ordered list. Require a flattened, single-image export while ambiguity remains. No preview exception is justified.

The independent reader stops at 1 MiB, four directories, 16 fields per directory, 512 pixels per side and 262,144 aggregate pixels. It rejected a short header, incomplete strip, oversized file, directory cycle, excessive tag count and excessive width before decoding. The lab fully decodes only the known, generated comparison set to measure decoder behavior. This reader is unsuitable for arbitrary files. Peak memory is the whole PHP process in KiB. Timings include probe and decode, exclude startup and cannot set host limits.

The [lab policy](../../tests/Integration/Upload/policy.xml) restricts image reading to TIFF and requests one thread, bounded memory and zero mapped or disk cache. The [policy guide](https://imagemagick.org/security-policy/) describes the individual controls. Never install this lab policy on the studio host. The effective time discrepancy and missing operator evidence preclude claiming a policy pass.

## Repeat on an isolated Linux machine

Use the versions above with util-linux, PHP CLI on PATH and a private scratch directory outside served paths. Run as an unprivileged account from the repository root. The [runner](../../tests/Integration/Upload/run.py) creates and removes its own temporary tree. It accepts no file paths or photos. The output contains no working paths.

```sh
python3 -B tests/Integration/Upload/run.py
python3 scripts/verify-release.py
```

A zero exit means the synthetic checks completed. Read the host and schema results separately. If the policy, codec or filesystem differs, review the discrepancy before using any result. Keep the original evidence and write any new results separately.

## Review and handoff

- **Source identity.** Adopted baseline ZIP SHA-256 `f185ebbbf4b49feeccd20f5190de1bed382b9b79a25f97068e0cb1bbd2168a51`. The [baseline record](0010-baseline-addendum.md) identifies the unchanged runtime. The lock hash and dependency inventory remain those of [v0.2.3](evidence/v0.2.3.json).
- **Engineering checks.** PHP syntax and WPCS covered 26 PHP files. PHPStan at maximum level, PHPUnit with 71 tests and 194 assertions, strict Composer validation, the locked advisory check and the focused credential scan passed. The isolated CLI uses native JSON encoding because WordPress is absent. A one-line exception identifies the exact WPCS warning in decoder.php. No project rule or runtime changed. These checks do not establish full secret scanning, automated taint analysis, WordPress integration on the intended host or independent owner review.
- **Host operator.** Identify the actual PHP service account, filesystem, trusted writers, web roots, aliases, mounts, proxy mappings, private scratch and execution restrictions. Demonstrate containment across creation, writable reopen and deletion under that identity. Confirm effective decoder policy including time, supported codecs and negative probes. An unsupported or unknown guarantee stops the operation.
- **Studio owner.** Compare sanitized non-client Lightroom, Photoshop and camera exports with a true multipage document. Record exporter version, settings, directory relationships, reported frames, chosen primary or refusal and cost. Keep the provisional rule pending review.
- **Engineering.** Review the storage option against [ADR 0006](0006-private-uploads.md). Resolve any new dependency separately. Keep the [migration and recovery prerequisites](0011-upload-prerequisites.md#integration-constraints) in place. UP-1, UP-2 and OP-2 remain open.
