"""Check tracked source, local documentation links and generated artifacts."""
import ast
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

print(f"PASS {len(files)} tracked files and {links} local document links")
