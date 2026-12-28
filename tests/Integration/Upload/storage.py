"""Linux experiment with generated names and files in a disposable directory only."""
from contextlib import contextmanager
import errno
import fcntl
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess

HERE = Path(__file__).resolve().parent


class Refused(Exception):
    pass


def require(condition, reason):
    if not condition:
        raise Refused(reason)


def identity(info):
    return info.st_dev, info.st_ino


def private(info, mode):
    require(stat.S_IFMT(info.st_mode) == stat.S_IFMT(mode), "object type")
    require(info.st_uid == os.geteuid() and info.st_mode == mode, "permissions")
    if stat.S_ISREG(mode):
        require(info.st_nlink == 1, "link count")


@contextmanager
def entry(parent, name, flags):
    require(name not in ("", ".", "..") and "/" not in name, "component")
    try:
        fd = os.open(name, flags | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC,
                     0o600, dir_fd=parent)
    except OSError as error:
        if error.errno not in (errno.ELOOP, errno.ENOTDIR, errno.EEXIST, errno.ENOENT):
            raise
        raise Refused(errno.errorcode[error.errno]) from None
    try:
        yield fd
    finally:
        os.close(fd)


@contextmanager
def checked_parent(anchor, pins):
    with entry(anchor, "root", os.O_DIRECTORY) as root:
        check_dir(root, pins[0])
        with entry(root, "parts", os.O_DIRECTORY) as folder:
            check_dir(folder, pins[1])
            yield folder


def check_dir(fd, expected):
    info = os.fstat(fd)
    private(info, stat.S_IFDIR | 0o700)
    require(identity(info) == expected, "directory identity")


def invoke(fd, step):
    result = subprocess.run(["php", str(HERE / "stream.php"), step], timeout=5,
                            stdin=fd if step == "read" else subprocess.DEVNULL,
                            stdout=subprocess.DEVNULL if step == "read" else fd,
                            stderr=subprocess.PIPE)
    require(not result.stderr, "PHP diagnostics")
    return result.returncode


def exercise(base, workspace):
    root = base / "root"
    parts = root / "parts"
    parts.mkdir(parents=True)
    other = base / "other"
    other.mkdir()
    key = secrets.token_hex(32)
    file = parts / key
    sentinel = other / key
    sentinel.write_bytes(b"unchanged")
    pins = [identity(p.stat()) for p in (root, parts)]
    outcomes = {}

    def deny(name, action, allowed):
        try:
            action()
        except Refused as error:
            require(str(error) in allowed, name)
            outcomes[name] = str(error)
            return
        raise Refused("unexpected success: " + name)

    with entry(workspace, base.name, os.O_DIRECTORY) as anchor:
        check_dir(anchor, identity(base.stat()))

        approved_revision = "lab-a"

        def operate(step, expected=None, name=key, revision=approved_revision, blocked=False):
            require(revision == approved_revision, "mapping revision")
            require(re.fullmatch("[a-f0-9]{64}", name), "key")
            flags = {"create": os.O_CREAT | os.O_EXCL | os.O_RDWR,
                     "append": os.O_RDWR, "read": os.O_RDONLY}[step]
            with checked_parent(anchor, pins) as parent:
                with entry(parent, name, flags) as fd:
                    info = os.fstat(fd)
                    private(info, stat.S_IFREG | 0o600)
                    if step != "create":
                        require(identity(info) == expected, "file identity")
                    require(invoke(fd, step) == (3 if blocked else 0), "PHP " + step)
                    return identity(info)

        require(os.fstatvfs(anchor).f_bavail > 0, "no working space")
        saved = operate("create")
        outcomes["exclusive_create"] = "0600"
        deny("duplicate", lambda: operate("create"), {"EEXIST"})
        deny("wrong_key", lambda: operate("read", saved, "../other"), {"key"})
        deny("no_revision", lambda: operate("read", saved, revision=None), {"mapping revision"})
        deny("revised_mapping", lambda: operate("append", saved, revision="lab-b"), {"mapping revision"})
        with file.open("rb") as held:
            fcntl.flock(held, fcntl.LOCK_EX | fcntl.LOCK_NB)
            operate("append", saved, blocked=True)
            require(file.read_bytes() == b"first", "lock conflict")
            outcomes["lock_contention"] = "refused"
        operate("append", saved)
        operate("read", saved)
        outcomes["write_sync_reopen"] = "matched"

        def reopen():
            operate("append", saved)

        for component in (root, parts, file):
            backup = component.with_name("held")
            label = "root" if component == root else "parent" if component == parts else "leaf"
            component.rename(backup)
            component.symlink_to(sentinel if component == file else other)
            for step in ("create", "append", "read"):
                deny(label + "_symlink_" + step, lambda: operate(step, saved),
                     {"ENOTDIR", "ELOOP"} if component != file else
                     ({"EEXIST"} if step == "create" else {"ELOOP"}))
            component.unlink()
            if component == file:
                component.write_bytes(b"second")
                deny("replaced_leaf", reopen, {"file identity"})
                component.unlink()
            else:
                component.mkdir()
                deny("replaced_" + label, reopen, {"directory identity"})
                component.rmdir()
            backup.rename(component)

        with checked_parent(anchor, pins) as parent:
            with entry(parent, key, os.O_RDONLY) as reader:
                held = parts / "held"
                file.rename(held)
                file.symlink_to(sentinel)
                require(invoke(reader, "read") == 0, "descriptor changed")
                outcomes["substitution_after_open"] = "original bytes"
                file.unlink()
                held.rename(file)

        alias = other / "alias"
        os.link(file, alias)
        deny("hard_link", reopen, {"link count"})
        alias.unlink()
        file.rename(parts / "held")
        os.mkfifo(file, mode=0o600)
        deny("nonregular", lambda: operate("read", saved), {"object type"})
        file.unlink()
        (parts / "held").rename(file)
        file.chmod(0o640)
        deny("broad_permissions", reopen, {"permissions"})
        file.chmod(0o600)
        require(sentinel.read_bytes() == b"unchanged" and file.read_bytes() == b"firstsecond",
                "unexpected bytes")
        with checked_parent(anchor, pins) as parent:
            require(identity(os.stat(key, dir_fd=parent, follow_symlinks=False)) == saved,
                    "wrong cleanup fixture")
            os.unlink(key, dir_fd=parent)
        require(not file.exists(), "cleanup")
        outcomes["isolated_cleanup"] = "removed"
    return outcomes
