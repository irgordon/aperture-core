"""Observe real TIFF frames in the isolated reference lab, never inside WordPress."""
import argparse
from base64 import b64decode
from hashlib import file_digest
import json
import os
from pathlib import Path
import resource
import subprocess
import tempfile
from xml.etree import ElementTree

import reference

HERE = Path(__file__).resolve().parent
MAX_SIDE = 32768
MEMORY = 1_073_741_824
PROCESS_MEMORY = 2_147_483_648
CPU_SECONDS = 30
WALL_SECONDS = 45
OUTPUT_BYTES = 65536

REASONS = {2: "decoder_environment", 3: "decoder_limits", 4: "decoder_time_limit",
           5: "decoder_policy", 6: "decoder_mime", 7: "decoder_header",
           8: "decoder_probe", 9: "decoder_format", 10: "decoder_frame_mismatch",
           11: "decoder_usage"}


def isolation():
    """Require the supported Linux, non-root, offline, constrained OCI lab."""
    reference.require(os.geteuid() != 0, "privileged_account")
    status = dict(line.split(":", 1) for line in
                  Path("/proc/self/status").read_text().splitlines() if ":" in line)
    reference.require(status.get("NoNewPrivs", "").strip() == "1"
                      and int(status.get("CapEff", "1").strip(), 16) == 0,
                      "sandbox_privileges")
    reference.require(set(os.listdir("/sys/class/net")) == {"lo"}, "sandbox_network")
    reference.require(os.statvfs("/").f_flag & os.ST_RDONLY, "sandbox_root_writable")
    ceiling = Path("/sys/fs/cgroup/memory.max").read_text().strip()
    reference.require(ceiling.isdigit() and 0 < int(ceiling) <= PROCESS_MEMORY,
                      "sandbox_memory")
    return int(ceiling)


def write_policy(directory):
    """Reuse the existing TIFF-only deny policy; alter only the lab resource profile."""
    tree = ElementTree.parse(HERE / "policy.xml")
    limits = {"width": str(MAX_SIDE), "height": str(MAX_SIDE), "area": str(reference.MAX_PIXELS),
              "list-length": str(reference.MAX_DIRS), "memory": "1024MiB",
              "time": str(CPU_SECONDS)}
    seen = set()
    for item in tree.getroot().findall("policy"):
        name = item.get("name")
        if item.get("domain") == "resource" and name in limits:
            item.set("value", limits[name])
            seen.add(name)
    reference.require(seen == limits.keys(), "policy_profile")
    tree.write(directory / "policy.xml", encoding="utf-8", xml_declaration=True)


def process_limits():
    resource.setrlimit(resource.RLIMIT_AS, (PROCESS_MEMORY, PROCESS_MEMORY))
    resource.setrlimit(resource.RLIMIT_CPU, (CPU_SECONDS, CPU_SECONDS))
    resource.setrlimit(resource.RLIMIT_FSIZE, (OUTPUT_BYTES, OUTPUT_BYTES))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def decode(workspace):
    config = workspace / "config"
    config.mkdir(mode=0o700)
    write_policy(config)
    (workspace / "control.gif").write_bytes(
        b64decode("R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="))
    env = {"PATH": "/usr/bin:/bin", "HOME": str(workspace), "LC_ALL": "C",
           "MAGICK_CONFIGURE_PATH": str(config), "MAGICK_TEMPORARY_PATH": str(workspace),
           "TMPDIR": str(workspace)}
    with tempfile.TemporaryFile(dir=workspace) as out, tempfile.TemporaryFile(dir=workspace) as err:
        try:
            process = subprocess.run(
                ["php", "-d", "memory_limit=64M", "-d", "display_errors=stderr",
                 str(HERE / "decoder.php"), "--reference"],
                cwd=workspace, env=env, stdin=subprocess.DEVNULL, stdout=out, stderr=err,
                timeout=WALL_SECONDS, preexec_fn=process_limits)
        except subprocess.TimeoutExpired:
            raise reference.Refused("decoder_timeout") from None
        reference.require(process.returncode == 0,
                          REASONS.get(process.returncode, "decoder_failed"))
        reference.require(err.tell() == 0, "decoder_diagnostics")
        out.seek(0)
        try:
            result = json.loads(out.read(OUTPUT_BYTES))
            frames = result["result"]["decode"]
            reference.require(result["result"]["ping"] == len(frames)
                              and 1 <= len(frames) <= reference.MAX_DIRS,
                              "decoder_frame_mismatch")
        except (ValueError, KeyError, TypeError):
            raise reference.Refused("decoder_output") from None
        return result


def report(path):
    result = {"scope": "isolated CLI reference observations", "gate": "UNKNOWN",
              "schema_2": "BLOCKED", "operation": "decode",
              "requested_limits": {"bytes": reference.MAX_BYTES, "pixels": reference.MAX_PIXELS,
                                   "frames": reference.MAX_DIRS, "side": MAX_SIDE,
                                   "image_memory_bytes": MEMORY, "map_bytes": 0, "disk_bytes": 0,
                                   "threads": 1, "process_address_bytes": PROCESS_MEMORY,
                                   "cpu_seconds": CPU_SECONDS, "wall_seconds": WALL_SECONDS}}
    try:
        result["container_memory_bytes"] = isolation()
        with tempfile.TemporaryDirectory(prefix="aperture-reference-") as name:
            workspace = Path(name)
            staged = workspace / "fixture.tif"
            with reference.opened(path) as (fd, info), staged.open("xb") as copy:
                observation = reference.inventory(fd, info, copy)
            staged.chmod(0o400)
            result["observation"] = observation
            reference.require(all(max(row["width"], row["height"]) <= MAX_SIDE
                                  for row in observation["directories"]), "dimension_budget")
            details = decode(workspace)
            with staged.open("rb") as source:
                reference.require(file_digest(source, "sha256").hexdigest() == observation["sha256"],
                                  "changed_snapshot")
            observation["decoder_frames"] = details["result"]["decode"]
            result["decoder"] = details
        result["result"] = "OBSERVED"
    except reference.Refused as error:
        result.update(result="REFUSED", reason=str(error))
    except (OSError, subprocess.SubprocessError, ValueError):
        result.update(result="REFUSED", reason="lab_error")
    return result


def self_test():
    """Reuse the existing single and true multipage generated TIFF fixtures."""
    import tiff
    with tempfile.TemporaryDirectory(prefix="aperture-reference-test-") as name:
        specimen = Path(name) / "sample.tif"
        for case in ("single", "pages"):
            data = tiff.generate(case, tiff.CASES[case])
            specimen.write_bytes(data)
            observed = report(str(specimen))
            expected = [list(dims) for dims, _ in tiff.CASES[case]]
            if (observed["result"] != "OBSERVED"
                    or observed["observation"]["decoder_frames"] != expected
                    or observed["gate"] != "UNKNOWN" or observed["schema_2"] != "BLOCKED"
                    or specimen.read_bytes() != data):
                raise SystemExit("Reference decoder fixture refused: " + observed.get("reason", "comparison"))
    print("PASS isolated reference decoder: single and multipage generated TIFFs")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("path", nargs="?", help="Canonical absolute non-client TIFF specimen")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test and args.path is None:
        self_test()
        return 0
    if args.path is None or args.self_test:
        parser.error("provide one specimen path or --self-test")
    result = report(args.path)
    print(json.dumps(result, indent=2, sort_keys=True))
    return 0 if result["result"] == "OBSERVED" else 1


if __name__ == "__main__":
    raise SystemExit(main())
