"""Print a redacted result for the isolated upload experiments. Never enable uploads."""
from hashlib import sha256
import json
import os
from pathlib import Path
import platform
import subprocess
import tempfile

import storage
import tiff

HERE = Path(__file__).resolve().parent


def invalid_layouts():
    data = tiff.generate("single", tiff.CASES["single"])
    cases = {"short_header": data[:6], "short_strip": data[:-1],
             "over_limit": data + bytes(1048576)}
    for name, offset, raw in (("cycle", 130, b"\x08\0\0\0"),
                               ("too_many_tags", 8, b"\x11\0"),
                               ("over_width", 30, b"\x01\x02\0\0")):
        cases[name] = data[:offset] + raw + data[offset + len(raw):]
    refused = {}
    for key, sample in cases.items():
        try:
            tiff.inspect(sample)
        except ValueError as error:
            refused[key] = str(error)
        else:
            raise ValueError("bad specimen passed")
    return refused


def main():
    if os.geteuid() == 0 or platform.system() != "Linux":
        raise SystemExit("Use an unprivileged Linux lab account.")
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix="aperture-lab-") as scratch:
        workspace = Path(scratch).resolve(strict=True)
        base = workspace / "storage"
        base.mkdir()
        decoder = workspace / "decoder"
        decoder.mkdir()
        anchor = os.open(workspace, os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            storage_checks = storage.exercise(base, anchor)
        finally:
            os.close(anchor)
        result = subprocess.run(["php", str(HERE / "reopen.php")], check=True, timeout=5, capture_output=True)
        if result.stderr or not result.stdout.startswith(b"PASS PHP reopen"):
            raise ValueError("PHP reopen probe incomplete")
        invalid = invalid_layouts()
        observed = tiff.exercise(decoder)
        filesystem = subprocess.check_output(
            ["findmnt", "-n", "-o", "FSTYPE", "-T", workspace], text=True, timeout=3).strip()
    files = ("run.py", "storage.py", "stream.php", "reopen.php", "policy.xml", "tiff.py", "decoder.php")
    print(json.dumps({
        "scope": "synthetic CLI experiments only",
        "platform": [platform.system(), platform.release(), platform.machine(), filesystem],
        "python": platform.python_version(),
        "inputs": {name: sha256((HERE / name).read_bytes()).hexdigest() for name in files},
        "storage": storage_checks,
        "php_reopen": result.stdout.decode().strip(),
        "invalid_layouts": invalid,
        "tiff": observed,
        "intended_host": "UNKNOWN",
        "representative_exports": "UNKNOWN",
        "schema_work": "BLOCKED"
    }, indent=2))


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, ValueError, storage.Refused, subprocess.SubprocessError):
        raise SystemExit("Upload experiment incomplete. Keep storage disabled.") from None
