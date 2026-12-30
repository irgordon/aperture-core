"""Run only on disposable loopback WordPress sites using a new MySQL or MariaDB instance."""
from contextlib import contextmanager
import secrets
from pathlib import Path
import shutil
import socket
import subprocess as sp
import tempfile
import time
from zipfile import ZipFile

MAIL_SINK = "sendmail_path=" + (shutil.which("true") or "/bin/true")


def execute(*args, **kw):
    return sp.run(args, check=True, stdout=sp.PIPE, **kw).stdout.decode().strip()


@contextmanager
def background(args, log):
    with log.open("ab") as stream:
        job = sp.Popen(args, stdout=stream, stderr=stream)
        try:
            yield job
        finally:
            job.terminate()
            job.wait(timeout=30)


def wait_ready(job, probe):
    for _ in range(200):
        if job.poll() is not None:
            raise RuntimeError("Service exited during startup. Check local database and PHP prerequisites.")
        try:
            if probe():
                return
        except (OSError, sp.CalledProcessError):
            pass
        time.sleep(0.1)
    raise RuntimeError("Service startup timed out")


def available_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class Site:
    def __init__(self, tmp, package, mysql, latin1):
        self.latin1 = latin1
        self.cli = "mysql" if mysql else "mariadb"
        self.dumper = "mysqldump" if mysql else "mariadb-dump"
        self.tmp = tmp
        self.root = tmp / "wordpress"
        self.db_port = available_port()
        pwd = secrets.token_hex(24)
        self.init = tmp / "init.sql"
        self.init.write_text(f"CREATE USER 'lab'@'127.0.0.1' IDENTIFIED BY '{pwd}';\n"
                             "GRANT ALL ON *.* TO 'lab'@'127.0.0.1' WITH GRANT OPTION;\n")
        client = tmp / "client.cnf"
        client.write_text(f"[client]\nuser=lab\npassword={pwd}\n")
        self.client = ["--defaults-file=" + str(client), "--protocol=tcp", "-h127.0.0.1", "-P" + str(self.db_port)]
        self.port = available_port()
        while self.db_port == self.port:
            self.port = available_port()
        self.base = f"http://127.0.0.1:{self.port}"
        self.package = package
        self.db = "studio"
        self.key = secrets.token_hex(24)

    def sql(self, statement, db=True):
        return execute(self.cli, *self.client, "-BN", *([self.db] if db else []), input=statement.encode())

    def install(self, wordpress):
        with ZipFile(wordpress) as archive:
            if any(not n.startswith("wordpress/") or ".." in Path(n).parts for n in archive.namelist()):
                raise ValueError("Use the official WordPress ZIP")
            archive.extractall(self.tmp)
        self.sql("CREATE DATABASE studio CHARACTER SET utf8mb4", False)
        self.sql(f"CREATE USER 'fixture'@'127.0.0.1' IDENTIFIED BY '{self.key}'", False)
        self.configure()
        mu = self.root / "wp-content/mu-plugins"
        mu.mkdir(exist_ok=True)

    def configure(self):
        self.sql(f"GRANT ALL ON {self.db}.* TO 'fixture'@'127.0.0.1'", False)
        settings = {"DB_NAME": self.db, "DB_USER": "fixture", "DB_PASSWORD": self.key,
                    "DB_HOST": "127.0.0.1:" + str(self.db_port), "WP_ENVIRONMENT_TYPE": "local",
                    "FS_METHOD": "direct", "WP_HOME": self.base, "WP_SITEURL": self.base}
        if self.latin1:
            settings.update(DB_CHARSET="latin1", DB_COLLATE="")
        cfg = "<?php\n$table_prefix = 'wp_';\n"
        cfg += "".join(f"define('{k}', '{v}');\n" for k, v in settings.items())
        for key in ("WP_HTTP_BLOCK_EXTERNAL", "DISABLE_WP_CRON", "AUTOMATIC_UPDATER_DISABLED"):
            cfg += f"define('{key}', true);\n"
        cfg += "if (is_file(dirname(__DIR__) . '/transfer.php')) { require dirname(__DIR__) . '/transfer.php'; }\n"
        cfg += "require_once __DIR__ . '/wp-settings.php';\n"
        (self.root / "wp-config.php").write_text(cfg)

    @contextmanager
    def web(self):
        address = ("127.0.0.1", self.port)
        def ready():
            with socket.create_connection(address, timeout=.3):
                return True
        args = ["php", "-d", MAIL_SINK, "-d", "upload_max_filesize=8M", "-d", "post_max_size=10M",
                "-d", "memory_limit=512M", "-d", "opcache.enable=0",
                "-d", "display_errors=0", "-S", address[0] + ":" + str(address[1]), "-t", str(self.root)]
        with background(args, self.tmp / "php.log") as server:
            wait_ready(server, ready)
            yield
