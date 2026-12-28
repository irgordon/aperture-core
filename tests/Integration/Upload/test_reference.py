"""Generated negative and positive cases for the reference evidence tool."""
from contextlib import redirect_stdout
from hashlib import sha256
import io
import json
import os
from pathlib import Path
from struct import pack
import tempfile
import unittest
from unittest.mock import patch

import reference


def fixture(endian="<", mode="single"):
    """Construct a small directory graph; no pixel data or decoder involved."""
    data = bytearray(512)
    order = b"II" if endian == "<" else b"MM"

    def directory(offset, fields, following=0):
        table = pack(endian + "H", len(fields))
        for tag, kind, count, value in fields:
            fmt = "H" if kind == 3 else "I"
            slot = pack(endian + fmt, value).ljust(4, b"\0")
            table += pack(endian + "HHI", tag, kind, count) + slot
        table += pack(endian + "I", following)
        data[offset:offset + len(table)] = table

    def dims(width=128, height=96):
        return [(256, 3, 1, width), (257, 4, 1, height)]

    data[:8] = pack(endian + "2sHI", order, 42, 8)
    fields = [(254, 4, 1, 0)] + dims()
    if mode == "next":
        directory(8, fields, 128)
        directory(128, dims())
    elif mode == "children":
        directory(8, fields + [(330, 13, 2, 400)])
        data[400:408] = pack(endian + "II", 128, 256)
        directory(128, [(254, 4, 1, 1)] + dims(32, 24))
        directory(256, dims(64, 48))
    elif mode == "cycle":
        directory(8, fields, 8)
    elif mode == "duplicate":
        directory(8, fields + [(256, 3, 1, 128)])
    elif mode == "no_dimensions":
        directory(8, [(254, 4, 1, 0)])
    elif mode == "array_bounds":
        directory(8, fields + [(330, 4, 2, 510)])
    elif mode == "array_count":
        directory(8, fields + [(330, 4, 33, 400)])
    elif mode == "pixels":
        directory(8, [(256, 4, 1, 10_001), (257, 4, 1, 10_000)])
    elif mode == "zero_dimensions":
        directory(8, dims(0, 96))
    elif mode == "zero_child":
        directory(8, fields + [(330, 4, 1, 0)])
    else:
        directory(8, fields)
    return bytes(data)


class ReferenceTests(unittest.TestCase):
    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory()
        self.addCleanup(self.workspace.cleanup)
        self.root = Path(self.workspace.name)
        self.path = self.root / "specimen.tif"

    def inspect(self, data):
        self.path.write_bytes(data)
        return reference.tiff_observation(self.path)

    def refuses(self, data, reason):
        with self.assertRaisesRegex(reference.Refused, "^" + reason + "$"):
            self.inspect(data)

    def test_both_byte_orders(self):
        for endian, order in (("<", "little"), (">", "big")):
            with self.subTest(order=order):
                data = fixture(endian)
                result = self.inspect(data)
                self.assertEqual(result["byte_order"], order)
                self.assertEqual(result["sha256"], sha256(data).hexdigest())
                self.assertEqual(result["aggregate_pixels"], 128 * 96)
                self.assertEqual(result["shape"], "single_directory")
                self.assertEqual(result["admission"], "UNKNOWN")

    def test_next_and_children(self):
        for endian in ("<", ">"):
            with self.subTest(endian=endian):
                result = self.inspect(fixture(endian, "next"))
                self.assertEqual([d["relation"] for d in result["directories"]],
                                 ["primary", "next"])
                self.assertEqual(result["shape"], "multiple_directories")
                children = self.inspect(fixture(endian, "children"))
                self.assertEqual([d["relation"] for d in children["directories"]],
                                 ["primary", "child", "child"])
                self.assertEqual([d["parent"] for d in children["directories"]],
                                 [None, 0, 0])
                self.assertEqual(children["directories"][1]["new_subfile_type"], 1)
                self.assertEqual(children["admission"], "UNKNOWN")

    def test_invalid_graphs_and_fields(self):
        for mode, reason in (("cycle", "repeated_directory"),
                             ("duplicate", "duplicate_tag"),
                             ("no_dimensions", "missing_dimensions"),
                             ("array_bounds", "out_of_bounds"),
                             ("array_count", "field_count"),
                             ("pixels", "pixel_budget"),
                             ("zero_dimensions", "pixel_budget"),
                             ("zero_child", "missing_child")):
            with self.subTest(mode=mode):
                self.refuses(fixture(mode=mode), reason)

    def test_invalid_header_and_bigtiff(self):
        self.refuses(b"II", "file_size")
        self.refuses(b"ZZ" + bytes(6), "byte_order")
        self.refuses(b"II+\0" + bytes(12), "unsupported_tiff_header")

    def test_metadata_and_directory_budget(self):
        with patch.object(reference, "MAX_METADATA", 8):
            self.refuses(fixture(), "metadata_budget")
        with patch.object(reference, "MAX_DIRS", 1):
            self.refuses(fixture(mode="next"), "directory_budget")

    def test_byte_ceiling(self):
        with self.path.open("wb") as out:
            out.truncate(reference.MAX_BYTES + 1)
        with self.assertRaisesRegex(reference.Refused, "^file_size$"):
            reference.tiff_observation(self.path)

    def test_no_links_or_nonregular_files(self):
        self.path.write_bytes(fixture())
        link = self.root / "link.tif"
        link.symlink_to(self.path)
        fifo = self.root / "pipe.tif"
        os.mkfifo(fifo)
        for path in (link, fifo, self.root):
            with self.subTest(path=path.name):
                with self.assertRaisesRegex(reference.Refused, "^object_type$"):
                    reference.tiff_observation(path)

    def test_scratch_mode_and_no_writes(self):
        before = set(self.root.iterdir())
        result = reference.scratch_observation(self.root)
        self.assertEqual(result["mode"], "0700")
        self.assertEqual(result["safe_create_reopen_delete"], "UNKNOWN")
        self.assertEqual(set(self.root.iterdir()), before)
        self.root.chmod(0o755)
        with self.assertRaisesRegex(reference.Refused, "^unsafe_scratch_mode$"):
            reference.scratch_observation(self.root)

    def test_changed_object_refusal(self):
        data = fixture()
        self.path.write_bytes(data)
        read = os.pread

        def changing_read(fd, length, offset):
            result = read(fd, length, offset)
            if length == len(data):
                with self.path.open("ab") as out:
                    out.write(b"x")
            return result

        with patch.object(reference.os, "pread", changing_read):
            with self.assertRaisesRegex(reference.Refused, "^changed_object$"):
                reference.tiff_observation(self.path)

    def test_cli_redacted_and_never_pass(self):
        self.path.write_bytes(fixture())
        for operation, path, outcome in (("tiff", self.path, 0),
                                         ("tiff", self.root / "missing.tif", 1),
                                         ("scratch", self.root, 0)):
            with self.subTest(operation=operation, outcome=outcome):
                output = io.StringIO()
                with redirect_stdout(output):
                    self.assertEqual(reference.main([operation, str(path)]), outcome)
                self.assertNotIn(str(self.root), output.getvalue())
                report = json.loads(output.getvalue())
                self.assertEqual(report["gate"], "UNKNOWN")
                self.assertEqual(report["schema_2"], "BLOCKED")


if __name__ == "__main__":
    unittest.main()
