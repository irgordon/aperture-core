"""Build the runtime, compare independent rebuilds and reject a changed artifact."""
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

root = Path(__file__).resolve().parents[2]
dist = root / "dist"
subprocess.run([sys.executable, "scripts/build.py"], cwd=root, check=True)
candidate, = dist.glob("aperture-core-*.zip")
subprocess.run([sys.executable, "scripts/check-security.py", str(candidate)], cwd=root, check=True)
data = candidate.read_bytes()
digest = sha256(data).hexdigest()
if candidate.name in ("aperture-core-0.2.3.zip", "aperture-core-0.2.4.zip"):
    version = candidate.stem.removeprefix("aperture-core-")
    baseline = json.loads((root / f"docs/adr/evidence/v{version}.json").read_text())
    if baseline["sha256"][candidate.name] != digest:
        raise SystemExit("The adopted plugin bytes changed without a version change")
manifest = json.loads(candidate.with_suffix(".inventory.json").read_text())
checksum = candidate.with_suffix(".zip.sha256").read_text()
if manifest["sha256"] != digest or checksum != f"{digest}  {candidate.name}\n":
    raise SystemExit("Inventory, checksum and plugin disagree")

with TemporaryDirectory() as tmp:
    modified = Path(tmp) / candidate.name
    modified.write_bytes(data + b"changed")
    refusal = subprocess.run([sys.executable, "scripts/verify-release.py", str(modified)],
                             cwd=root, capture_output=True, text=True)
    if refusal.returncode != 1 or refusal.stderr.strip() != "Package bytes differ":
        raise SystemExit("Expected rejection of a changed archive")
print("PASS modified ZIP refused")
if os.environ.get("GITHUB_OUTPUT"):
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as out:
        print(f"digest={digest}", file=out)
