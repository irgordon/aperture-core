#!/usr/bin/env python3
"""Check the local source and release, and inventory build and runtime inputs."""
import hashlib
import json
from pathlib import Path
import re
from subprocess import run
import sys
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
IGNORED = {".git", "vendor", "node_modules", ".cache", "dist", "__pycache__"}
PATTERNS = {
    "private key": rb"-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----",
    "cloud key": rb"\b(?:AKIA|ASIA)[A-Z2-7]{16}\b",
    "provider token": rb"\b(?:gh[pousr]_|github_pat_|sk_live_|rk_live_|xox[baprs]-)[a-zA-Z0-9_-]{16,}",
    "embedded credential": rb"https?://[^/\s:@]+:[^/\s@]+@",
    "literal secret": rb"""(?i)\b(?:password|api_key|client_secret|secret_key|access_token|auth_token|db_password|aperture_encryption_key)\b(?:['"]\s*,|['"]?\s*(?:=>|=|:))\s*['"][^'"\r\n]{8,}['"]""",
}


def require(ok, reason):
    if not ok:
        raise SystemExit(reason)


def scan(name, data):
    for label, pattern in PATTERNS.items():
        if re.search(pattern, data):
            raise SystemExit(f"Review {label} in {name}. Value withheld.")


def digest(data):
    return hashlib.sha256(data).hexdigest()


def inventory():
    manifest = json.loads((ROOT / "composer.json").read_text())
    lock = json.loads((ROOT / "composer.lock").read_text())
    installed = json.loads((ROOT / "vendor/composer/installed.json").read_text())["packages"]
    packages = lock["packages-dev"]
    require(not lock["packages"], "Review the runtime dependency and packaging policy")
    require(set(manifest["require"]) == {"php"}, "Review required platform components")
    require(not (ROOT / "package.json").exists(), "Include the frontend lock and audit")
    direct = set(manifest["require-dev"])
    names = {p["name"] for p in packages}
    require(direct <= names and len(names) == len(packages), "Missing or duplicate build inputs")

    def identity(package):
        return package["name"], package["version"], package["dist"]["reference"]

    require(sorted(map(identity, packages)) == sorted(map(identity, installed)), "Installed metadata differs from lock")
    result = []
    for package in sorted(packages, key=identity):
        name, version, ref = identity(package)
        url = package["dist"]["url"]
        require(re.fullmatch(r"[0-9a-f]{40}", ref), "Unpinned dependency " + name)
        require(url.startswith("https://api.github.com/repos/") and url.endswith("/zipball/" + ref),
                "Unreviewed source for " + name)
        require(package.get("license"), "Missing license for " + name)
        result.append({"name": name, "version": version, "direct": name in direct,
                       "licenses": package["license"], "distribution": url, "reference": ref,
                       "requires": sorted(set(package.get("require", {})) & names)})
    return result


def main():
    require(len(sys.argv) == 2, "Pass one candidate plugin ZIP")
    candidate = Path(sys.argv[1]).resolve()
    run([sys.executable, str(ROOT / "scripts/verify-release.py"), str(candidate)], check=True)
    build = inventory()
    for path in ROOT.rglob("*"):
        relative = path.relative_to(ROOT)
        if relative.parts[0] in IGNORED or "__pycache__" in relative.parts:
            continue
        require(not path.is_symlink(), "Unexpected source link " + str(relative))
        if path.is_file():
            require(not path.name.startswith(".env") and path.suffix not in {".pem", ".key", ".sql"},
                    "Review private source material " + str(relative))
            scan(relative, path.read_bytes())
    files = {}
    with ZipFile(candidate) as archive:
        for path in sorted(archive.namelist()):
            data = archive.read(path)
            scan(path, data)
            files[path] = digest(data)
    report = {"artifact": candidate.name, "sha256": digest(candidate.read_bytes()),
              "runtime": {"component": "aperture-core", "license": "BSD-3-Clause",
                          "third_party_packages": [], "files_sha256": files},
              "composer_lock_sha256": digest((ROOT / "composer.lock").read_bytes()),
              "development_only": build}
    output = candidate.with_suffix(".inventory.json")
    output.write_text(json.dumps(report, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    print(f"PASS {len(files)} packaged files and {len(build)} locked build components")
    print("PASS focused secret patterns. Run advisory and full security reviews separately.")


if __name__ == "__main__":
    main()
