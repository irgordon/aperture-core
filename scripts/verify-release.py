#!/usr/bin/env python3
from hashlib import sha256
import json
from pathlib import Path
import re
from shutil import copyfile, copytree
from subprocess import run
import sys
from tempfile import TemporaryDirectory
from xml.etree import ElementTree
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]


def require(condition, message):
    if not condition:
        raise SystemExit(message)


def rebuild(destination):
    destination.mkdir()
    copytree(ROOT / "studio", destination / "studio")
    (destination / "scripts").mkdir()
    for name in ("scripts/build.py",):
        copyfile(ROOT / name, destination / name)
    run([sys.executable, "scripts/build.py"], cwd=destination, check=True)
    packages = list((destination / "dist").glob("*.zip"))
    require(len(packages) == 1, "Expected one built ZIP")
    return packages[0]


def verify_requirements(meta, composer):
    wp, php = "7.2", "8.4"
    require(meta.get("Requires at least") == wp, "WordPress minimum must be " + wp)
    require(meta.get("Requires PHP") == php, "PHP minimum must be " + php)
    rules = ElementTree.parse(ROOT / "docs/engineering/studio-phpcs.xml")
    settings = {node.get("name"): node.get("value") for node in rules.findall("config")}
    require(settings.get("minimum_wp_version") == wp, "PHPCS WordPress minimum differs")
    require(settings.get("testVersion") == php + "-", "PHPCompatibility minimum differs")
    require(composer["require"]["php"] == ">=" + php, "Composer PHP minimum differs")
    require(composer["require-dev"]["php-stubs/wordpress-stubs"] == "^" + wp, "WordPress stubs differ")


def main():
    with TemporaryDirectory() as work:
        first = rebuild(Path(work) / "first")
        second = rebuild(Path(work) / "second")
        candidate = Path(sys.argv[1]) if len(sys.argv) == 2 else ROOT / "dist" / first.name
        require(len(sys.argv) <= 2, "Pass at most one candidate ZIP")
        data = candidate.read_bytes()
        require(data == first.read_bytes() == second.read_bytes(), "Package bytes differ")
        with ZipFile(candidate) as package:
            require(package.testzip() is None, "Corrupt ZIP member")
            root = "aperture-core/"
            source = ROOT / "studio"
            expected = {root + path.relative_to(source).as_posix() for path in source.rglob("*")
                        if path.is_file() and path.suffix in {".php", ".css", ".js"}}
            require(len(expected) == 11, "Review the Studio runtime inventory")
            expected.add(root + "LICENSE")
            require(sorted(package.namelist()) == sorted(expected), "Runtime file list differs")
            for name in expected:
                require(package.read(name) == (source / name[len(root):]).read_bytes(), "Mismatch in " + name)
            header = package.read(root + "aperture.php").decode("utf-8")
            meta = dict(re.findall(r"^ \* ([A-Za-z ]+): +(.+)$", header, re.MULTILINE))
            composer = json.loads((ROOT / "composer.json").read_text(encoding="utf-8"))
            verify_requirements(meta, composer)
            changelog = (ROOT / "CHANGELOG.md").read_text(encoding="utf-8")
            active = re.search(r"^## v?(\d+\.\d+\.\d+)\b", changelog, re.MULTILINE)
            require(active and active[1] == meta.get("Version"), "Active version differs from the changelog")
            license_id = composer["license"]
            require(meta["License"] == license_id == "BSD-3-Clause", "License metadata differs")
            require(meta.get("Update URI") in (None, "false"), "Review the development update policy")
        print("PASS Two clean builds match the candidate, runtime files and release metadata")
        print(sha256(data).hexdigest(), candidate.name)


if __name__ == "__main__":
    main()
