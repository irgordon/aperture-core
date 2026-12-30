"""Check tracked source, local documentation links and fixture declarations."""
import ast
import hashlib
import json
from pathlib import Path
import re
import subprocess
from urllib.parse import unquote

ROOT = Path(__file__).resolve().parents[2]
files = subprocess.check_output(["git", "ls-files", "-z"], cwd=ROOT).decode().split("\0")[:-1]
tracked = {ROOT / name for name in files}
forbidden = {"vendor", ".cache", "dist", "node_modules", "__pycache__", ".venv"}
links = 0
for path in sorted(tracked):
    name = path.relative_to(ROOT)
    if path.is_symlink() or not path.is_file() or forbidden.intersection(name.parts):
        raise SystemExit(f"Unexpected tracked path: {name}")
    if str(name) == "docs/handoff/Aperture-Studio-Baseline.zip" and hashlib.sha256(path.read_bytes()).hexdigest() == "f3f21b167b3069cdf12e9f61b5e53f64182c6af6f8110231d9828a18b0f5cc53":
        continue
    if path.name.startswith(".env") or path.name == "wp-config.php" or path.suffix.lower() in {
        ".zip", ".sql", ".log", ".key", ".pem", ".pyc", ".tiff", ".tif", ".cr2", ".nef"
    }:
        raise SystemExit(f"Local or generated input: {name}")
    if path.suffix == ".py":
        ast.parse(path.read_text(), filename=str(name))
    if path.suffix == ".json" or path.name == "composer.lock":
        json.loads(path.read_text())
    if path.suffix != ".md":
        continue
    for url in re.findall(r'\]\(([^)\s]+)\)', path.read_text()):
        ref = unquote(url.split("#")[0])
        if not ref or re.match(r"^[a-z]+:", ref):
            continue
        target = (path.parent / ref).resolve()
        if target not in tracked and not any(target in item.parents for item in tracked):
            raise SystemExit(f"Broken local link: {name} -> {ref}")
        links += 1

lock = ROOT / ".github/ci/browser-linux-py312.txt"
wheels = [line.split()[0] for line in lock.read_text().splitlines()]
if wheels != (ROOT / "tests/Integration/requirements.txt").read_text().splitlines():
    raise SystemExit("Browser tool versions differ from integration requirements")
print(f"PASS {len(files)} tracked files and {links} local document links")
