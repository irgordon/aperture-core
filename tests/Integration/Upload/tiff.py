"""Tiny uncompressed grayscale TIFFs with known directory layouts, never customer input."""
from base64 import b64decode
from hashlib import sha256
import json
import os
from pathlib import Path
from struct import pack, unpack_from
import subprocess

HERE = Path(__file__).resolve().parent
FULL = (128, 96)
SMALL = (32, 24)
CASES = {
    "single": [(FULL, 0)],
    "pages": [(FULL, 2), (FULL, 2)],
    "reduced_next": [(FULL, 0), (SMALL, 1)],
    "reduced_child": [(FULL, 0), (SMALL, 1)],
    "unmarked_child": [(FULL, 0), (FULL, 0)],
}


def generate(name, pages):
    child = name.endswith("_child")
    offsets = [8, 256]
    result = bytearray(512)
    result[:8] = pack("<2sHI", b"II", 42, offsets[0])
    for index, ((width, height), kind) in enumerate(pages):
        tags = [(254, 4, kind), (256, 4, width), (257, 4, height),
                (258, 3, 8), (259, 3, 1), (262, 3, 1), (273, 4, len(result)),
                (277, 3, 1), (278, 4, height), (279, 4, width * height)]
        if child and not index:
            tags.append((330, 4, offsets[1]))
        link = offsets[1] if not child and not index and len(pages) == 2 else 0
        entries = b"".join(pack("<HHII", tag, typ, 1, value) for tag, typ, value in tags)
        directory = pack("<H", len(tags)) + entries + pack("<I", link)
        offset = offsets[index]
        result[offset:offset + len(directory)] = directory
        result.extend(bytes([45 + index * 120]) * (width * height))
    return bytes(result)


def inspect(data):
    """Bounded independent check of only the lab writer's classic TIFF subset."""
    if not 8 <= len(data) <= 1048576 or data[:4] != b"II*\0":
        raise ValueError("header")
    pending = [(unpack_from("<I", data, 4)[0], "main")]
    seen, result, pixels = set(), [], 0
    while pending:
        offset, relation = pending.pop()
        if offset in seen or len(seen) >= 4 or not 8 <= offset <= len(data) - 6:
            raise ValueError("directory")
        seen.add(offset)
        count = unpack_from("<H", data, offset)[0]
        end = offset + 2 + count * 12
        if not 1 <= count <= 16 or end + 4 > len(data):
            raise ValueError("entries")
        fields = {}
        for pos in range(offset + 2, end, 12):
            tag, typ, size, value = unpack_from("<HHII", data, pos)
            if typ not in (3, 4) or size != 1 or tag in fields:
                raise ValueError("tag")
            fields[tag] = value
        if not {254, 256, 257, 273, 279} <= fields.keys():
            raise ValueError("missing tag")
        width, height = fields[256], fields[257]
        pixels += width * height
        if min(width, height) < 1 or max(width, height) > 512 or pixels > 262144:
            raise ValueError("dimensions")
        if fields[279] != width * height or fields[273] + fields[279] > len(data):
            raise ValueError("strip")
        result.append([relation, width, height, fields[254]])
        following = unpack_from("<I", data, end)[0]
        if following:
            pending.append((following, "next"))
        if 330 in fields:
            pending.append((fields[330], "child"))
    return result


def run_php(base, policy):
    env = dict(os.environ, MAGICK_CONFIGURE_PATH=str(policy), MAGICK_TEMPORARY_PATH=str(base),
               TMPDIR=str(base), LC_ALL="C")
    return subprocess.run(["php", "-d", "memory_limit=64M", str(HERE / "decoder.php")],
                          cwd=base, env=env, capture_output=True, timeout=8)


def exercise(base):
    control = base / "control.gif"
    control.write_bytes(b64decode("R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="))
    path = base / "fixture.tif"
    observations = {}
    runtime = None
    for name, pages in CASES.items():
        data = generate(name, pages)
        directories = inspect(data)
        if [(tuple(d[1:3]), d[3]) for d in directories] != pages:
            raise RuntimeError("fixture layout")
        path.write_bytes(data)
        run = run_php(base, HERE)
        if run.returncode or run.stderr:
            raise RuntimeError("decoder lab refused case " + name + " code " + str(run.returncode))
        details = json.loads(run.stdout)
        result = details.pop("result")
        if runtime is not None and runtime != details:
            raise RuntimeError("runtime changed")
        runtime = details
        if path.read_bytes() != data or result["ping"] != len(result["decode"]):
            raise RuntimeError("content or frame count changed")
        expected = [list(dims) for dims, kind in pages]
        if result["decode"] != expected and not (name.endswith("_child") and result["decode"] == expected[:1]):
            raise RuntimeError("unexpected frames")
        single = len(directories) == 1 and directories[0][3] == 0 and result["ping"] == 1
        if single != (name == "single"):
            raise RuntimeError("ambiguous selection")
        observations[name] = dict(result, directories=directories, sha256=sha256(data).hexdigest(),
                                  primary=0 if single else None, bytes=len(data))
    modified = base / "different-policy"
    modified.mkdir()
    config = (HERE / "policy.xml").read_text()
    (modified / "policy.xml").write_text(config.replace('value="512"', 'value="256"'))
    mismatch = run_php(base, modified)
    if mismatch.returncode != 3 or mismatch.stdout or mismatch.stderr:
        raise RuntimeError("unexpected policy outcome")
    return {"runtime": runtime, "changed_limits": "refused before image read", "cases": observations}
