#!/usr/bin/env python3
import hashlib
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SLUG = "aperture-core"
RUNTIME = (
    "LICENSE",
    "aperture-core.php",
    "src/Requirements.php",
    "src/Storage/Provider.php",
    "src/Storage/Storage_Error.php",
    "src/Storage/File_Identity.php",
    "src/Storage/Local.php",
    "src/Projects/Access.php",
    "src/Projects/FieldError.php",
    "src/Projects/Change.php",
    "src/Projects/Audit.php",
    "src/Projects/Records.php",
    "src/WordPress/Database.php",
    "src/WordPress/Schema.php",
    "src/WordPress/Memberships.php",
    "src/WordPress/Feedback.php",
    "src/WordPress/Workspace.php",
    "src/WordPress/Setup.php",
    "src/WordPress/Studio.php",
    "src/WordPress/Admin.php",
    "src/Upload/Chunk_Plan.php",
    "src/Upload/Request_Fields.php",
    "src/Upload/Session_Rules.php",
    "src/Upload/Host.php",
    "src/Upload/Sessions.php",
    "src/Upload/Uploads.php",
    "src/Upload/Jpeg.php",
    "src/Upload/Cron.php",
    "src/Upload/upload.js",
)


def build():
    header = (ROOT / f"{SLUG}.php").read_text(encoding="utf-8")
    version = re.search(r"^ \* Version: (\d+\.\d+\.\d+)$", header, re.MULTILINE)
    if not version:
        raise ValueError("Missing semantic plugin version")
    dest = ROOT / "dist" / f"{SLUG}-{version[1]}.zip"
    dest.parent.mkdir(exist_ok=True)
    files = {}
    for filename in RUNTIME:
        item = ROOT / filename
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
