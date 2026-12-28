"""Read-only reference-host and TIFF observations; never an admission decision."""
import argparse
from contextlib import contextmanager
from hashlib import sha256
import json
import os
import stat
from struct import unpack

MAX_BYTES = 200_000_000
MAX_PIXELS = 100_000_000
MAX_DIRS = 32
MAX_TAGS = 512
MAX_METADATA = 262_144


class Refused(Exception):
    """A fixed, redacted reason."""


def require(ok, reason):
    if not ok:
        raise Refused(reason)


def identity(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_uid,
            info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


@contextmanager
def opened(path, directory=False):
    require(os.geteuid() != 0, "privileged_account")
    path = os.fspath(path)
    # Preserve the spelling supplied by the caller; a trailing slash can follow a link.
    require(path == os.path.realpath(path, strict=True), "noncanonical_path")
    before = os.lstat(path)
    matches = stat.S_ISDIR if directory else stat.S_ISREG
    require(matches(before.st_mode), "object_type")
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC
    if directory:
        flags |= os.O_DIRECTORY
    fd = os.open(path, flags)
    try:
        after = os.fstat(fd)
        require(matches(after.st_mode) and identity(before) == identity(after),
                "changed_object")
        require(path == os.path.realpath(path, strict=True), "noncanonical_path")
        yield fd, after
    finally:
        os.close(fd)


def scratch_observation(path, service_uid):
    """Inspect an existing operator-selected scratch directory without writing."""
    require(service_uid is not None and service_uid > 0 and service_uid == os.geteuid(),
            "wrong_service_uid")
    with opened(path, directory=True) as (fd, info):
        require(info.st_uid == os.geteuid(), "wrong_scratch_owner")
        require(stat.S_IMODE(info.st_mode) == 0o700, "unsafe_scratch_mode")
        space = os.fstatvfs(fd)
        require(space.f_bavail > 0, "no_scratch_space")
        return {"owned_by_probe": True, "mode": "0700",
                "available_bytes": space.f_bavail * space.f_frsize,
                "expected_service_uid": service_uid, "effective_uid": os.geteuid(),
                "effective_gid": os.getegid(), "groups": sorted(os.getgroups()),
                "service_identity": "UNKNOWN", "public_mappings": "UNKNOWN",
                "trusted_writers": "UNKNOWN", "effective_decoder_policy": "UNKNOWN",
                "safe_create_reopen_delete": "UNKNOWN"}


class DirectoryReader:
    """Read classic TIFF image directories with an independent metadata budget."""

    def __init__(self, fd, size):
        self.fd = fd
        self.size = size
        self.remaining = MAX_METADATA
        self.endian = "<"

    def read(self, offset, length):
        require(0 <= offset <= self.size and 0 < length <= self.size - offset,
                "out_of_bounds")
        require(length <= self.remaining, "metadata_budget")
        self.remaining -= length
        data = os.pread(self.fd, length, offset)
        require(len(data) == length, "short_read")
        return data

    def values(self, field_type, count, raw, *, offsets=False, bits=False):
        widths = {3: 2, 4: 4, 13: 4} if offsets else {3: 2, 4: 4}
        require(field_type in widths and (not bits or field_type == 3), "field_type")
        require(1 <= count <= (MAX_DIRS if offsets or bits else 1), "field_count")
        width = widths[field_type]
        # SubIFD pointers must be LONG or IFD; image dimensions may be SHORT.
        require(not offsets or width == 4, "offset_type")
        length = width * count
        if length > 4:
            pointer, = unpack(self.endian + "I", raw)
            require(pointer >= 8 and pointer % 2 == 0, "field_offset")
            raw = self.read(pointer, length)
        return unpack(self.endian + str(count) + ("H" if width == 2 else "I"),
                      raw[:length])

    def inspect(self):
        header = self.read(0, 8)
        require(header[:2] in (b"II", b"MM"), "byte_order")
        self.endian = "<" if header[:2] == b"II" else ">"
        magic, first = unpack(self.endian + "HI", header[2:])
        require(magic == 42, "unsupported_tiff_header")
        require(first != 0, "missing_directory")
        pending = [(first, None, "primary")]
        seen, rows, pixels = set(), [], 0
        while pending:
            offset, parent, relation = pending.pop()
            require(offset not in seen, "repeated_directory")
            require(len(seen) < MAX_DIRS, "directory_budget")
            require(offset >= 8 and offset % 2 == 0, "directory_offset")
            seen.add(offset)
            count, = unpack(self.endian + "H", self.read(offset, 2))
            require(1 <= count <= MAX_TAGS, "tag_budget")
            raw = self.read(offset + 2, count * 12 + 4)
            fields, tags = {}, set()
            for pos in range(0, count * 12, 12):
                tag, kind, length = unpack(self.endian + "HHI", raw[pos:pos + 8])
                require(tag not in tags, "duplicate_tag")
                tags.add(tag)
                if tag in (254, 255, 256, 257, 258, 259, 262, 277, 330):
                    fields[tag] = self.values(kind, length, raw[pos + 8:pos + 12],
                                              offsets=tag == 330, bits=tag == 258)
            require(256 in fields and 257 in fields, "missing_dimensions")
            width, height = fields[256][0], fields[257][0]
            require(width > 0 and height > 0 and width <= (MAX_PIXELS - pixels) // height,
                    "pixel_budget")
            pixels += width * height
            index = len(rows)
            rows.append({"relation": relation, "parent": parent, "width": width,
                         "height": height, "new_subfile_type": fields.get(254, (None,))[0],
                         "subfile_type": fields.get(255, (None,))[0],
                         "bits_per_sample": list(fields[258]) if 258 in fields else None,
                         "compression": fields.get(259, (None,))[0],
                         "photometric_interpretation": fields.get(262, (None,))[0],
                         "samples_per_pixel": fields.get(277, (None,))[0]})
            following, = unpack(self.endian + "I", raw[-4:])
            children = fields.get(330, ())
            require(all(children), "missing_child")
            if following:
                pending.append((following, index, "next"))
            pending.extend((child, index, "child") for child in reversed(children))
            require(len(seen) + len(pending) <= MAX_DIRS, "directory_budget")
        return {"byte_order": "little" if self.endian == "<" else "big",
                "directories": rows, "aggregate_pixels": pixels,
                "metadata_bytes_read": MAX_METADATA - self.remaining,
                "shape": "single_directory" if len(rows) == 1 else "multiple_directories"}


def inventory(fd, info, snapshot=None):
    """Inventory and hash the same open object; optionally stage an exact private copy."""
    require(8 <= info.st_size <= MAX_BYTES, "file_size")
    result = DirectoryReader(fd, info.st_size).inspect()
    digest = sha256()
    for offset in range(0, info.st_size, 1_048_576):
        length = min(1_048_576, info.st_size - offset)
        data = os.pread(fd, length, offset)
        require(len(data) == length, "short_read")
        digest.update(data)
        if snapshot is not None:
            require(snapshot.write(data) == len(data), "short_write")
    require(identity(info) == identity(os.fstat(fd)), "changed_object")
    result.update(bytes=info.st_size, sha256=digest.hexdigest(),
                  decoder_frames="UNKNOWN", admission="UNKNOWN")
    return result


def tiff_observation(path):
    """Inventory selected non-client exports without decoding or metadata text."""
    with opened(path) as (fd, info):
        return inventory(fd, info)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("operation", choices=("scratch", "tiff"))
    parser.add_argument("path", help="Canonical absolute private scratch or untouched non-client TIFF")
    parser.add_argument("--service-uid", type=int, help="Operator-verified effective PHP service UID (scratch)")
    args = parser.parse_args(argv)
    report = {"scope": "read-only CLI observations", "gate": "UNKNOWN",
              "schema_2": "BLOCKED", "operation": args.operation}
    try:
        if args.operation == "scratch":
            report["observation"] = scratch_observation(args.path, args.service_uid)
        else:
            require(args.service_uid is None, "unexpected_service_uid")
            report["observation"] = tiff_observation(args.path)
    except Refused as error:
        report.update(result="REFUSED", reason=str(error))
    except OSError:
        report.update(result="REFUSED", reason="io_error")
    else:
        report["result"] = "OBSERVED"
    print(json.dumps(report, indent=2, sort_keys=True))
    return 0 if report["result"] == "OBSERVED" else 1


if __name__ == "__main__":
    raise SystemExit(main())
