"""Fail on new Studio diagnostics against the approved P0 tree."""
from collections import Counter
from pathlib import Path
import json
import subprocess
import tempfile

root = Path.cwd()
def findings(command, source):
    run = subprocess.run([*command, str(source)], capture_output=True, text=True)
    if run.returncode not in (0, 1, 2, 3):
        raise SystemExit(run.stderr or run.stdout)
    report = json.loads(run.stdout)
    if report.get("errors") or report["totals"]["errors"]:
        raise SystemExit(report.get("errors") or report["totals"])
    return Counter((Path(f).name, m.get("identifier", m.get("source")), m["message"].replace(str(source), "studio"))
                   for f, info in report["files"].items() for m in info["messages"])

with tempfile.TemporaryDirectory() as tmp:
    ref = Path(tmp) / "studio"
    archive = subprocess.check_output(["git", "archive", "531327b193b35162ccf4820b24d8e60cc4d70d24", "studio"])
    subprocess.run(["tar", "-xf", "-", "-C", tmp], input=archive, check=True)
    for cmd in (
        ["vendor/bin/phpcs", "-q", "--standard=docs/engineering/studio-phpcs.xml", "--report=json"],
        ["vendor/bin/phpstan", "analyse", "-c", "docs/engineering/studio-phpstan.neon",
         "--no-progress", "--memory-limit=768M", "--error-format=json"],
    ):
        baseline = findings(cmd, ref)
        current = findings(cmd, root / "studio")
        print(cmd[0], sum(current.values()), "findings")
        if current - baseline:
            raise SystemExit(str(current - baseline))
