#!/usr/bin/env python3
import hashlib
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SLUG = "aperture-core"
SOURCE = ROOT / "studio"
RUNTIME = (
    "aperture.php",
    "uninstall.php",
    "assets/admin.css",
    "assets/admin.js",
    "assets/portal.css",
    "includes/class-admin.php",
    "includes/class-media.php",
    "includes/class-portal.php",
    "includes/class-privacy.php",
    "includes/class-schema.php",
    "includes/class-security.php",
    "LICENSE",
)


def build():
    header = (SOURCE / "aperture.php").read_text(encoding="utf-8")
    version = re.search(r"^ \* Version:  *(\d+\.\d+\.\d+)$", header, re.MULTILINE)
    if not version:
        raise ValueError("Missing semantic plugin version")
    dest = ROOT / "dist" / f"{SLUG}-{version[1]}.zip"
    dest.parent.mkdir(exist_ok=True)
    files = {}
    for filename in RUNTIME:
        item = SOURCE / filename
        if item.resolve() != item or not item.is_file():
            raise ValueError(f"Missing or linked file: {filename}")
        files[f"{SLUG}/{filename}"] = item.read_bytes()

    with zipfile.ZipFile(dest, "w") as package:
        for name, content in sorted(files.items()):
            info = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            package.writestr(info, content)

    with zipfile.ZipFile(dest) as package:
        if package.testzip() or {n: package.read(n) for n in package.namelist()} != files:
            raise ValueError("Release verification failed")
    digest = hashlib.sha256(dest.read_bytes()).hexdigest()
    line = f"{digest}  {dest.name}\n"
    dest.with_suffix(".zip.sha256").write_bytes(line.encode("ascii"))
    print(line, end="")


if __name__ == "__main__":
    build()
