"""Run only on disposable loopback WordPress sites using a new MySQL or MariaDB instance."""
from contextlib import contextmanager
import argparse
import hashlib
import os
import re
from pathlib import Path
import secrets
import shutil
import socket
import subprocess as sp
import tempfile
import time
from zipfile import ZipFile

from playwright.sync_api import sync_playwright
from studio import PACKAGE, PROJECTS, SETTINGS, POST, check, login, run

HERE = Path(__file__).resolve().parent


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
        for fixture in ("edit-staff.php", "deny-first-grant.php", "lab-metrics.php"):
            shutil.copy(HERE / fixture, mu)
        os.environ.update(APERTURE_TEST_GRANT="1", APERTURE_TEST_ROLE="1", APERTURE_EXPECT_LATIN1="1" if self.latin1 else "0")

    def configure(self):
        self.sql(f"GRANT ALL ON {self.db}.* TO 'fixture'@'127.0.0.1'", False)
        settings = {"DB_NAME": self.db, "DB_USER": "fixture", "DB_PASSWORD": self.key,
                    "DB_HOST": "127.0.0.1:" + str(self.db_port), "WP_ENVIRONMENT_TYPE": "local",
                    "FS_METHOD": "direct", "WP_HOME": self.base, "WP_SITEURL": self.base}
        if self.latin1:
            settings.update(DB_CHARSET="latin1", DB_COLLATE="")
        cfg = "<?php\n$table_prefix = 'wp_';\n"
        cfg += "".join(f"define('{k}', '{v}');\n" for k, v in settings.items())
        for key in ("WP_HTTP_BLOCK_EXTERNAL", "DISABLE_WP_CRON", "AUTOMATIC_UPDATER_DISABLED",
                    "APERTURE_TEST_GRANT", "APERTURE_TEST_ROLE", "APERTURE_TEST_LAB"):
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
        args = ["php", "-d", "sendmail_path=/bin/true", "-d", "upload_max_filesize=8M", "-d", "post_max_size=10M",
                "-d", "memory_limit=512M", "-d", "opcache.enable=0",
                "-d", "display_errors=0", "-S", address[0] + ":" + str(address[1]), "-t", str(self.root)]
        with background(args, self.tmp / "php.log") as server:
            wait_ready(server, ready)
            yield

    def verify(self):
        folder = self.root / "wp-content/plugins"
        with ZipFile(self.package) as archive:
            actual = {str(p.relative_to(folder)) for p in (folder / "aperture-core").rglob("*") if p.is_file()}
            check(actual == set(archive.namelist()) and all((folder / n).read_bytes() == archive.read(n)
                  for n in actual), "Installed files match candidate exactly")

    def baseline_state(self):
        receipts = self.sql("SELECT id,action,actor_user_id,reason,HEX(request_id),HEX(input_digest) "
                                     "FROM wp_aperture_audit_events ORDER BY id")
        options = self.sql("SELECT option_name,option_value FROM wp_options WHERE option_name IN "
                                    "('aperture_owner_id','aperture_schema_version','aperture_studio') ORDER BY option_name")
        return receipts, options

    def capture_baseline(self):
        self.before_upgrade = self.baseline_state()
        receipts, options = self.before_upgrade
        check("studio.updated" in receipts and all(key in options for key in
              ("aperture_owner_id", "aperture_schema_version", "aperture_studio")),
              "Populated schema 1 baseline before replacement")

    def verify_baseline(self):
        check(self.baseline_state() == self.before_upgrade,
              "Active upgrade preserves prior receipts, ownership, studio and schema")

    def lifecycle(self, owner, staff):
        self.verify()
        marker = "SELECT option_value FROM wp_options WHERE option_name='aperture_schema_version'"
        if os.getenv("APERTURE_BASELINE_ZIP") or os.getenv("APERTURE_PREVIOUS_ZIP"):
            check(owner.request.get(PROJECTS).ok and self.sql(marker) == "1", "Active replacement keeps schema 1 usable")
            return
        check(self.sql(marker) == "2", "Fresh activation completes schema 2")
        for table in ("upload_sessions", "images", "variants"):
            check(self.sql(f"SELECT COUNT(*) FROM wp_aperture_{table}") == "0", "Empty " + table)
            self.sql(f"RENAME TABLE wp_aperture_{table} TO lab_original_{table}")
        self.sql("UPDATE wp_options SET option_value='0' WHERE option_name='aperture_schema_version'")
        if self.latin1:
            check(self.sql("SELECT COUNT(*) FROM wp_aperture_project_members") == "0", "Disposable member table empty")
            self.sql("RENAME TABLE wp_aperture_project_members TO lab_original_members")
        owner.goto("/wp-admin/")
        retry = owner.locator('form:has(input[value="aperture_retry"])').first
        data = retry.evaluate("el => Object.fromEntries(new FormData(el))")
        check(self.sql(marker) == "0", "Administrator page leaves setup pending")
        check(owner.request.get(POST + "?action=aperture_retry").status == 403, "GET retry denied")
        check(owner.request.post(POST, form={"action": "aperture_retry"}).status == 403,
              "Missing retry nonce denied")
        check(staff.request.post(POST, form=data).status in (400, 403) and self.sql(marker) == "0",
              "Helper cannot resume setup")
        if self.latin1:
            check(not self.sql("SHOW TABLES LIKE 'wp_aperture_project_members'"), "Only an explicit retry may create a missing table")
        for _ in range(2):
            check(owner.request.post(POST, form=data).ok and self.sql(marker) == "2",
                  "Authorized retry leaves verified schema ready")
        if self.latin1:
            check(self.sql("SHOW TABLES LIKE 'wp_aperture_project_members'") == "wp_aperture_project_members",
                  "Retry reconstructs missing empty table during pending setup")
        response = owner.request.post("/wp-admin/index.php", form={"test": "unrelated"})
        self.measure(response, "unrelated", 0, 0)

    def measure(self, response, task, schema, membership):
        values = response.headers.get("x-aperture-lab", "").split(",")
        check(response.ok and len(values) == 5, "Instrumentation active for " + task)
        meta, members, queries, micros, memory = map(int, values)
        print("MEASURE", task, "schema", meta, "membership", members, "queries", queries,
              "microseconds", micros, "peak_bytes", memory)
        check(meta == schema and members == membership, "Query budget for " + task)

    def regressions(self, owner, staff, password):
        self.password = password
        reasons = self.sql("SELECT action,reason FROM wp_aperture_audit_events ORDER BY id")
        for action, reason in (("owner.recovered", "owner.confirmed"), ("workspace.denied", "access.denied"),
                               ("client.created", "change.committed"), ("project.updated", "change.committed"),
                               ("member.assigned", "assignment.changed"), ("member.removed", "assignment.changed")):
            check(action + "\t" + reason in reasons.splitlines(), "Audit reason for " + action)
        check(self.sql("SELECT COUNT(*) FROM wp_aperture_audit_events WHERE action='project.updated'") == "1",
              "Failed edits produce no success receipts")
        self.measure(owner.request.get(PROJECTS), "single", 3, 2)
        for screen in ("clients", "settings", "history"):
            response = owner.request.get(f"{PROJECTS}-{screen}&aperture_lab_fail_read={screen}")
            injected = response.headers.get("x-aperture-lab-read-failed") == "1"
            paused = "Aperture Core paused access." in response.text()
            redacted = "aperture_lab_missing_column" not in response.text()
            check(injected and response.status == 503 and paused and redacted,
                  f"Safe database read failure on {screen}: status={response.status}, "
                  f"injected={injected}, paused={paused}, redacted={redacted}")
        owner.goto(SETTINGS)
        form = owner.locator('form:has(#aperture_studio_name)').evaluate("el => Object.fromEntries(new FormData(el))")
        contact = "SELECT option_value FROM wp_options WHERE option_name='aperture_studio'"
        receipts = "SELECT COUNT(*) FROM wp_aperture_audit_events WHERE action='studio.updated'"
        before = self.sql(contact)
        self.sql("CREATE TRIGGER lab_fail BEFORE INSERT ON wp_aperture_audit_events "
                 "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'")
        try:
            form["aperture_studio_name"] = "Rollback fixture"
            check(owner.request.post(POST, form=form).status == 409, "Required receipt failure rejects save")
            check(self.sql(contact) == before and self.sql(receipts) == "2", "Contact and receipts roll back together")
            owner.reload()
            check(owner.locator("#aperture_studio_name").input_value() == "Light & Lens Studio",
                  "Owner reads prior value after rollback")
        finally:
            self.sql("DROP TRIGGER lab_fail")
        check(owner.request.post(POST, form=form).ok and self.sql(receipts) == "3", "Retry after rollback succeeds once")
        check(owner.request.post(POST, form=form).ok and self.sql(receipts) == "3", "Duplicate cannot commit twice")
        valid = self.sql(contact)
        bad = valid.replace("studio@example.org", "studio.example.org")
        self.sql(f"UPDATE wp_options SET option_value=UNHEX('{bad.encode().hex()}') WHERE option_name='aperture_studio'")
        try:
            check("studio.example.org" not in owner.request.get(PROJECTS).text(), "Invalid stored address withheld")
        finally:
            self.sql(f"UPDATE wp_options SET option_value=UNHEX('{valid.encode().hex()}') WHERE option_name='aperture_studio'")
        owner.goto(PROJECTS + "-clients")
        client = owner.locator('form:has(input[value="client.created"])')
        label = "Eva Fixture" if self.latin1 else "Éva 純"
        client.locator('[name="name"]').fill(label)
        client.locator('[name="email"]').fill("private@example.org")
        client.locator("button").click()
        check(label in owner.locator("#wpbody-content").inner_text(), "Client round trip for selected character set")
        self.pages(owner, staff)
        self.deleted_helper()
        self.snapshot(owner, staff)

        if os.getenv("APERTURE_BASELINE_ZIP"):
            self.upgrade(owner, staff)

    def preserved(self):
        rows = [self.sql(f"SELECT * FROM wp_aperture_{table} ORDER BY id")
                for table in ("clients", "projects", "project_members")]
        rows.append(self.sql("SELECT option_name,HEX(option_value) FROM wp_options WHERE option_name IN "
                             "('aperture_owner_id','aperture_owner_state','aperture_studio','wp_user_roles') ORDER BY option_name"))
        rows.append(self.sql("SELECT user_id,HEX(meta_value) FROM wp_usermeta WHERE meta_key='wp_capabilities' ORDER BY user_id"))
        rows.append(self.baseline_state()[0])
        return rows

    def upgrade(self, owner, staff):
        self.original = self.preserved()
        version = "SELECT option_value FROM wp_options WHERE option_name='aperture_schema_version'"
        marker = "SELECT option_value FROM wp_options WHERE option_name='aperture_schema_upgrade'"
        owner.goto("/wp-admin/")
        retry = owner.locator('form:has(input[value="aperture_retry"])').first
        data = retry.evaluate("el => Object.fromEntries(new FormData(el))")
        check(self.sql(version) == "1" and not self.sql(marker), "Dashboard leaves upgrade optional")
        check(owner.request.post(POST + "?aperture_lab_fail_read=finalize", form=data).status == 409 and
              self.sql(version) == "2" and self.sql(marker) == "1-to-2", "Interrupted finalization retains marker")
        check(not staff.request.get(PROJECTS).ok, "Studio paused while finalization is pending")
        self.sql("RENAME TABLE wp_aperture_variants TO lab_hidden_variants")
        check(owner.request.post(POST, form=data).status == 409 and self.sql(marker) == "1-to-2" and
              not self.sql("SHOW TABLES LIKE 'wp_aperture_variants'"), "Finalization refuses a missing table")
        self.sql("RENAME TABLE lab_hidden_variants TO wp_aperture_variants")
        check(owner.request.post(POST, form=data).ok and not self.sql(marker) and self.sql(version) == "2" and
              self.preserved() == self.original, "Resume preserves studio records, grants and receipts")
        self.visibility(owner, staff)

    def pages(self, owner, staff):
        def series(start, end):
            return "(" + " UNION ALL ".join(f"SELECT {i} AS seq" for i in range(start, end + 1)) + ")"
        self.sql("INSERT INTO wp_aperture_projects(client_id,title,lifecycle,version,created_at,updated_at) "
                 "SELECT 1,CONCAT('Page ',seq),'draft',1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM " + series(1, 19) + " s")
        self.sql("INSERT INTO wp_users (ID,user_login,user_pass,display_name,user_registered) "
                 "SELECT seq,CONCAT('fixture',seq),'!',CONCAT('Helper ',seq),UTC_TIMESTAMP() FROM " + series(100, 204) + " s")
        self.sql("""INSERT INTO wp_usermeta(user_id,meta_key,meta_value)
                  SELECT seq,'wp_capabilities','a:1:{s:14:"aperture_staff";b:1;}' FROM """ + series(100, 204) + " s")
        self.sql("INSERT INTO wp_aperture_project_members(project_id,user_id,created_at) "
                 "SELECT p.id,s.seq,UTC_TIMESTAMP() FROM wp_aperture_projects p CROSS JOIN " + series(100, 120) + " s")
        self.measure(owner.request.get(PROJECTS), "twenty", 3, 2)
        owner.goto(PROJECTS)
        check(owner.locator('input[value="member.removed"]').count() == 400, "Twenty members on each of twenty projects")
        check(owner.locator('select[name="user_id"] option[value="120"]').count() == 0,
              "Off-page assignments excluded from candidates")
        check(owner.locator('select[name="user_id"] option[value="204"]').count() == 0,
              "Candidate page bounded")
        first = owner.locator(".card").filter(has=owner.get_by_role("heading", name="Page 19", exact=True))
        second = owner.locator(".card").filter(has=owner.get_by_role("heading", name="Page 18", exact=True))
        def count(card):
            return card.locator('input[value="member.removed"]').count()
        def follow(card, label):
            with owner.expect_navigation(wait_until="domcontentloaded"):
                card.get_by_role("link", name=label, exact=True).click()
        follow(first, "Next members")
        check(count(first) == 1 and count(second) == 20 and
              first.locator('input[name="user_id"][value="120"]').count() == 1, "Only selected card advances")
        follow(second, "Next members")
        check(count(first) == 1 and count(second) == 1, "Both project page choices persist")
        follow(first, "Next candidates")
        check(count(first) == 1 and count(second) == 1 and
              owner.locator('select[name="user_id"] option[value="204"]').count() == 20,
              "Shared candidate navigation preserves both member pages")
        follow(second, "Previous members")
        check(count(first) == 1 and count(second) == 20 and
              second.locator('option[value="204"]').count() == 1, "Previous preserves the other lists")
        self.measure(owner.request.get(owner.url), "mixed-pages", 3, 2)
        owner.goto(PROJECTS + "&aperture_members=2&aperture_members_99999=2&aperture_members_20=-1")
        check(count(first) == count(second) == 20 and "99999" not in
              first.get_by_role("link", name="Next members").get_attribute("href"),
              "Ignore unscoped and unrelated paging keys")
        self.sql("INSERT INTO wp_aperture_project_members(project_id,user_id,created_at) "
                 "SELECT 20,ID,UTC_TIMESTAMP() FROM wp_users WHERE user_login='assistantuser'")
        self.visibility(owner, staff)

    def transfer(self, owner):
        """Interrupt after the first sync and recover only unconfirmed bytes."""
        profile = self.tmp / "transfer.php"
        sample = (self.root / "wp-content/themes/ipsum/screenshot.jpg").read_bytes()
        chunk = len(sample) // 3
        policy = self.tmp / "policy.xml"
        shutil.copy(HERE / "jpeg-policy.xml", policy)

        def tick(hook="aperture_validate_uploads"):
            # The browser lab disables automatic dispatch. Run the saved event as an anonymous worker.
            execute("php", "-d", "memory_limit=512M", "-r",
                    "define('DOING_CRON',true);require 'wp-load.php';"
                    "$job=wp_get_scheduled_event($argv[1]);if(!$job){exit(2);}"
                    "wp_unschedule_event($job->timestamp,$job->hook,$job->args);"
                    "do_action_ref_array($job->hook,$job->args);", hook,
                    cwd=self.root, env={**os.environ, "MAGICK_CONFIGURE_PATH": str(self.tmp)})
        with tempfile.TemporaryDirectory(dir=Path.home()) as directory:
            root = Path(directory)
            pin = root.stat()
            fixture = f"""<?php
header('X-Aperture-Transfer: configured');
define('APERTURE_PRIVATE_ROOT','{root}');
define('APERTURE_UPLOAD_LAB', [
    'jpeg_policy'=>'{hashlib.sha256(policy.read_bytes()).hexdigest()}',
    'trusted'=>true, 'served'=>['{self.root}'], 'revision'=>'test', 'quota'=>100000000, 'scratch'=>10000000,
    'chunk'=>{chunk}, 'file'=>10000000, 'approval'=>[
        'site'=>WP_SITEURL, 'revision'=>'test', 'uid'=>{os.getuid()}, 'group'=>null,
        'dev'=>{pin.st_dev}, 'ino'=>{pin.st_ino}, 'root_id'=>'{hashlib.sha256(directory.encode()).hexdigest()}'
    ]
]);
"""
            profile.write_text(fixture)
            try:
                page = owner.goto(PROJECTS)
                panel = owner.locator(".aperture-upload").first
                check(page.headers.get("x-aperture-transfer") == "configured", "Fresh disposable profile loaded")
                paused = "Uploads paused." in owner.locator("body").inner_text()
                check(page.ok and panel.count() == 1, f"Disposable uploader rendered (HTTP {page.status}, paused={paused})")
                data = {"name": "sample.jpeg", "mimeType": "image/jpeg", "buffer": sample}
                panel.locator("input").set_input_files(data)
                # Make only the disposable root unwritable after admission, before create().
                fault = self.root / "wp-content/mu-plugins/fail-create.php"
                fault.write_text("""<?php
add_filter('query', static function ($sql) {
    if (str_starts_with($sql, 'INSERT INTO `wp_aperture_upload_sessions`')) {
        chmod(APERTURE_PRIVATE_ROOT, 0500);
    }
    return $sql;
});
""")
                try:
                    with owner.expect_response("**/projects/*/uploads") as failed:
                        panel.locator("[data-start]").click()
                    panel.get_by_text("Transfer paused.", exact=False).wait_for()
                    check(failed.value.status == 503 and root.stat().st_mode & 0o777 == 0o500
                          and self.sql("SELECT COUNT(*) FROM wp_aperture_upload_sessions") == "0",
                          "Failed creation releases the reservation before retry")
                finally:
                    root.chmod(0o700)
                    fault.unlink()
                owner.route("**/chunks/1", lambda route: route.abort())
                with owner.expect_request("**/chunks/1"):
                    panel.locator("[data-start]").click()
                owner.reload()
                owner.unroute("**/chunks/1")
                ref, cursor = self.sql("SELECT LOWER(HEX(upload_ref)),next_index FROM wp_aperture_upload_sessions").split()
                obj, = root.iterdir()
                check(cursor == "1" and obj.read_bytes() == sample[:chunk], "First chunk confirmed before reload")
                # Reproduce a synced append whose cursor has not yet committed.
                lock = hashlib.sha256(("wp_aperture_upload_sessions:" + ref).encode()).hexdigest()
                with sp.Popen([self.cli, *self.client, "-BN", "--unbuffered"], stdin=sp.PIPE, stdout=sp.PIPE) as other:
                    try:
                        other.stdin.write(f"SELECT GET_LOCK('{lock}',0);\n".encode())
                        other.stdin.flush()
                        check(other.stdout.readline().strip() == b"1", "Competing writer holds session lock")
                        with obj.open("ab") as stream:
                            stream.write(sample[chunk:2 * chunk])
                            stream.flush()
                            os.fsync(stream.fileno())
                        url = panel.get_attribute("data-base") + "uploads/" + ref
                        headers = {"X-WP-Nonce": panel.get_attribute("data-nonce"), "Content-Type": "application/octet-stream"}
                        busy = owner.request.put(url + "/chunks/1", headers=headers, data=sample[chunk:2 * chunk])
                        check(busy.status == 409 and busy.json()["code"] == "busy" and obj.stat().st_size == 2 * chunk
                              and self.sql("SELECT next_index FROM wp_aperture_upload_sessions") == "1",
                              "A competing retry cannot truncate an in-flight append or advance the cursor")
                    finally:
                        other.stdin.close()
                sent = []
                def record(request):
                    if request.method == "PUT":
                        sent.append(int(request.url.rsplit("/", 1)[1]))
                owner.on("request", record)
                panel.locator("input").set_input_files(data)
                panel.locator("[data-resume]").click()
                panel.get_by_text("Uploaded. Awaiting validation.", exact=True).wait_for(timeout=15000)
                owner.remove_listener("request", record)
                check(sent == list(range(1, (len(sample) + chunk - 1) // chunk)) and obj.read_bytes() == sample
                      and self.sql("SELECT state FROM wp_aperture_upload_sessions") == "validating"
                      and self.sql("SELECT COUNT(*) FROM wp_aperture_images") == "0",
                      "Reload sends only missing chunks, recovers the interrupted tail and seals without publication")
                self.sql("UPDATE wp_aperture_upload_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE")
                owner.reload()
                row = panel.locator(f'[data-ref="{ref}"]')
                check("Expired" in row.inner_text() and not row.locator("[data-resume]").count(),
                      "Expired reservation stays visible for cancellation only")
                owner.once("dialog", lambda dialog: dialog.accept())
                row.locator("[data-cancel]").click()
                row.wait_for(state="detached")
                check(not obj.exists() and self.sql("SELECT state,reserved_bytes FROM wp_aperture_upload_sessions").split()
                      == ["expired", "0"], "Cancellation reclaims the expired reservation without changing its outcome")

                def upload(name, contents):
                    panel.locator("input").set_input_files({**data, "name": name, "buffer": contents})
                    with owner.expect_response("**/complete") as sealed:
                        panel.locator("[data-start]").click()
                    check(sealed.value.status == 202, name + " sealed for validation")
                    return sealed.value.json()["ref"]

                good = upload("studio.jpg", sample)
                tick()
                check(self.sql("SELECT validation_step FROM wp_aperture_upload_sessions WHERE state='validating'")
                      == "decode" and self.sql("SELECT COUNT(*) FROM wp_aperture_images") == "0",
                      "Integrity alone leaves the JPEG pending")
                tick()
                accepted = panel.locator(f'[data-ref="{good}"]')
                accepted.get_by_text("Accepted", exact=True).wait_for(timeout=20000)
                replay = owner.request.post(url.replace(ref, good) + "/complete",
                                            headers={"X-WP-Nonce": headers["X-WP-Nonce"]},
                                            data={"expected_step": "seal", "expected_attempts": 0})
                check(replay.status == 200 and replay.json()["public_ref"] ==
                      self.sql("SELECT LOWER(HEX(public_ref)) FROM wp_aperture_images")
                      and "Accepted" in accepted.inner_text() and "studio.jpg" in accepted.inner_text()
                      and not accepted.locator("[data-cancel]").count()
                      and self.sql("SELECT LOWER(HEX(sha256)) FROM wp_aperture_variants WHERE status='ready'")
                      == hashlib.sha256(sample).hexdigest()
                      and self.sql("SELECT COUNT(*) FROM wp_aperture_audit_events WHERE action='image.committed'") == "1",
                      "Projects shows the decoded original and its single receipt")
                bad = upload("broken.jpg", sample[:-2])
                tick()
                owner.reload()
                check("Rejected" in panel.locator(f'[data-ref="{bad}"]').inner_text()
                      and self.sql("SELECT COUNT(*) FROM wp_aperture_images") == "1",
                      "A truncated JPEG is rejected without creating another image")
                stale = upload("abandoned.jpg", sample)
                self.sql("UPDATE wp_aperture_upload_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE "
                         "WHERE state='validating'")
                tick("aperture_cleanup_uploads")
                saved, = root.iterdir()
                check(saved.read_bytes() == sample and self.sql("SELECT SUM(reserved_bytes) FROM wp_aperture_upload_sessions")
                      == "0" and self.sql(f"SELECT state FROM wp_aperture_upload_sessions WHERE upload_ref=UNHEX('{stale}')")
                      == "expired", "Daily cleanup releases expired bytes and keeps the accepted original")
            finally:
                profile.unlink()
                owner.goto(PROJECTS)

    def deleted_helper(self):
        self.sql("INSERT INTO wp_aperture_project_members(project_id,user_id,created_at) "
                 "SELECT id,204,UTC_TIMESTAMP() FROM wp_aperture_projects ORDER BY id LIMIT 2")
        before = self.sql("SELECT p.id,p.version FROM wp_aperture_projects p JOIN wp_aperture_project_members m "
                          "ON p.id=m.project_id WHERE m.user_id=204 ORDER BY p.id")
        projects = [tuple(map(int, row.split("\t"))) for row in before.splitlines()]
        check(len(projects) == 2, "Deleted helper fixture has two assigned projects")
        actor = int(self.sql("SELECT ID FROM wp_users WHERE user_login='anotheradmin'"))
        execute("php", "-r", "require 'wp-load.php'; require_once ABSPATH . 'wp-admin/includes/user.php'; "
                f"wp_set_current_user({actor}); "
                "if (is_admin() || !current_user_can('delete_user', 204) || !wp_delete_user(204)) { exit(1); }",
                cwd=self.root)
        receipts = self.sql("SELECT project_id,result_version,actor_user_id,reason,HEX(request_id) "
                            "FROM wp_aperture_audit_events WHERE action='member.removed' AND subject_id=204 "
                            "ORDER BY project_id")
        rows = [row.split("\t") for row in receipts.splitlines()]
        versions = self.sql("SELECT id,version FROM wp_aperture_projects WHERE id IN "
                            f"({','.join(str(project) for project, _ in projects)}) ORDER BY id")
        expected = [(project, version + 1) for project, version in projects]
        check(self.sql("SELECT COUNT(*) FROM wp_users WHERE ID=204") == "0" and
              self.sql("SELECT COUNT(*) FROM wp_aperture_project_members WHERE user_id=204") == "0" and
              [tuple(map(int, row.split("\t"))) for row in versions.splitlines()] == expected and
              [row[:4] for row in rows] == [[str(project), str(version), str(actor), "assignment.changed"]
                                            for project, version in expected] and
              len({row[4] for row in rows}) == 2,
              "Non-admin deletion removes both assignments and commits distinct project receipts")

    def visibility(self, owner, staff):
        owner.goto(SETTINGS)
        check(owner.locator("#aperture_studio_name").input_value() == "Rollback fixture", "Owner contact preserved")
        response = staff.goto(PROJECTS)
        check(response.ok and "wp-login.php" not in staff.url, "Helper reaches Projects with a valid login")
        body = staff.locator("#wpbody-content").inner_text()
        check("Page 19" in body and "Winter portraits" not in body and "Example Client" not in body
              and "studio@example.org" not in body, "Assigned draft visible, revoked draft and client details withheld")

    def snapshot(self, owner, staff):
        self.accounts = [p.context.cookies() for p in (owner, staff)]
        self.dump = sp.check_output([self.dumper, *self.client, "--single-transaction", "--skip-comments", self.db])
        shutil.copytree(self.root, self.tmp / "copy")

    def restore(self, browser):
        self.db = "recovered"
        self.root = self.tmp / "copy"
        self.sql("CREATE DATABASE recovered CHARACTER SET utf8mb4", False)
        sp.run([self.cli, *self.client, self.db], input=self.dump, check=True)
        self.configure()
        if baseline := os.getenv("APERTURE_BASELINE_ZIP"):
            self.package = Path(baseline)
            plugins = self.root / "wp-content/plugins"
            (plugins / "aperture-core").rename(self.tmp / "candidate")
            with ZipFile(self.package) as archive:
                archive.extractall(plugins)
            check(self.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_schema_version'") == "1" and
                  not self.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_schema_upgrade'") and
                  self.preserved() == self.original, "Matching schema 1 backup restored")
        self.sql("DELETE FROM wp_usermeta WHERE meta_key='session_tokens'")
        self.verify()
        check(self.sql("SELECT COUNT(*) FROM wp_aperture_project_members") == "421" and
              self.sql("SELECT COUNT(*) FROM wp_aperture_audit_events WHERE action='studio.updated'") == "3",
              "Membership and receipt counts restored")
        with self.web():
            pages = []
            for username, cookies in zip(("photographer", "assistantuser"), self.accounts):
                page = browser.new_page(base_url=self.base)
                page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(self.base + "/") else route.abort())
                page.context.add_cookies(cookies)
                page.goto(PROJECTS)
                check("wp-login.php" in page.url, "Pre-restore session invalidated for " + username)
                page.context.clear_cookies()
                login(page, username, self.password)
                pages.append(page)
            self.visibility(*pages)
            self.measure(pages[0].request.get(PROJECTS), "restored", 3, 2)
        if os.getenv("APERTURE_PREVIOUS_ZIP"):
            self.reference(pages[0])

    def reference(self, owner):
        previous = Path(os.environ["APERTURE_PREVIOUS_ZIP"])
        if hashlib.sha256(previous.read_bytes()).hexdigest() != "3531ceeb4c82638bbdc7317b365b61f02732f3ae8ca1370725910563ac5aa1f2":
            raise ValueError("Reference measurement requires the archived 0.2.2 package")
        # Use only the temporary restored copy, after all candidate checks.
        plugins = self.root / "wp-content/plugins"
        (plugins / "aperture-core").rename(self.tmp / "tested")
        with ZipFile(previous) as archive:
            archive.extractall(plugins)
        with self.web():
            self.measure(owner.request.post("/wp-admin/index.php", form={"test": "unrelated"}),
                         "reference-unrelated", 3, 0)
            self.measure(owner.request.get(PROJECTS), "reference-twenty", 3, 40)


def verify_php_log(path):
    """Report only diagnostic type, function and source basename from the disposable site."""
    seen = set()
    for line in path.read_text(errors="replace").splitlines():
        level = re.search(r"PHP (Fatal|Warning|Parse|Deprecated)", line)
        if not level:
            continue
        source = re.search(r"/([A-Za-z0-9_.-]+[.]php) on line ([0-9]+)", line)
        function = re.search(r":  ?([A-Za-z_][A-Za-z0-9_]+)\(\)", line)
        location = ":".join(source.groups()) if source else "startup or unknown"
        seen.add((level[1], function[1] if function else "unknown", location))
    for category in sorted(seen)[:10]:
        print("PHP diagnostic:", *category, flush=True)
    check(not seen, "No PHP runtime diagnostics")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("wordpress", type=Path)
    parser.add_argument("--latin1", action="store_true", help="Exercise a blank DB_COLLATE")
    parser.add_argument("--mysql", action="store_true")
    versions = parser.add_mutually_exclusive_group()
    versions.add_argument("--previous", type=Path)
    versions.add_argument("--baseline", type=Path)
    parser.add_argument("--basedir", type=Path, default=Path("/usr"))
    args = parser.parse_args()
    os.environ.pop("APERTURE_BASELINE_ZIP", None)
    if args.baseline:
        if hashlib.sha256(args.baseline.read_bytes()).hexdigest() not in {
                "201443f817db9908b3c6b85f55cc3f9774b3462f999814a5aae5a53475a88335",
                "bed82655f3940beb4e472ff1e1fb66e839f8ced5e046ff110367f66eb7d3206c"}:
            parser.error("Use the unmodified 0.2.3 or 0.2.6 installable ZIP")
        os.environ["APERTURE_BASELINE_ZIP"] = str(args.baseline.resolve(strict=True))
    if args.previous:
        if hashlib.sha256(args.previous.read_bytes()).hexdigest() != "3531ceeb4c82638bbdc7317b365b61f02732f3ae8ca1370725910563ac5aa1f2":
            parser.error("Use the unmodified 0.2.2 installable ZIP")
        os.environ["APERTURE_PREVIOUS_ZIP"] = str(args.previous.resolve(strict=True))
    else:
        os.environ.pop("APERTURE_PREVIOUS_ZIP", None)
    if not args.baseline and not args.previous:
        # Use a private parent, never a shared writable ancestor such as /tmp.
        with tempfile.TemporaryDirectory(dir=Path.home()) as parent:
            root = Path(parent) / "private"
            root.mkdir(mode=0o700)
            (root / ("b" * 64)).symlink_to(HERE / "storage.php")
            (root / ("c" * 64)).mkdir()
            command = ["php", "-d", "display_errors=1", str(HERE / "storage.php"), str(root)]
            result = sp.run(command, input=b"firsttail", capture_output=True)
            check(result.returncode == 0 and not result.stderr and result.stdout == b"OK",
                  "Private streams, recovery, locks, modes, containment and guarded cleanup")
            root.chmod(0o500)
            try:
                execute(*command, "root_unwritable")
            finally:
                root.chmod(0o700)
            root.rename(Path(parent) / "offline")
            execute(*command, "root_missing")
    with tempfile.TemporaryDirectory(prefix="aperture-") as name, sync_playwright() as automation:
        site = Site(Path(name), PACKAGE, args.mysql, args.latin1)
        print("Candidate SHA-256", hashlib.sha256(PACKAGE.read_bytes()).hexdigest())
        server = ["--no-defaults", "--basedir=" + str(args.basedir.resolve()), "--datadir=" + name + "/data"]
        daemon = "mysqld" if args.mysql else "mariadbd"
        if args.mysql:
            server.extend(["--mysqlx=OFF", "--secure-file-priv=NULL"])
            messages = args.basedir.resolve() / "share/mysql-8.4"
            if messages.is_dir():
                server.append("--lc-messages-dir=" + str(messages))
            execute(daemon, *server, "--initialize", stderr=sp.DEVNULL)
        else:
            execute("mariadb-install-db", *server, "--skip-test-db", stderr=sp.DEVNULL)
        with background([daemon, *server, "--socket=", "--bind-address=127.0.0.1", "--skip-name-resolve",
                         "--port=" + str(site.db_port), "--init-file=" + str(site.init),
                         "--pid-file=" + name + "/db.pid"], site.tmp / "db.log") as db:
            wait_ready(db, lambda: execute(site.cli, *site.client, "-BN", "-e", "SELECT 1",
                                           stderr=sp.DEVNULL) == "1")
            print("Database", site.sql("SELECT VERSION()", False), "PHP", execute("php", "-r", "echo PHP_VERSION;"))
            site.install(args.wordpress)
            browser = automation.chromium.launch(executable_path=os.getenv("APERTURE_CHROMIUM"))
            print("Chromium", browser.version)
            try:
                with site.web():
                    run(browser, site.base, lab=site)
                site.restore(browser)
            finally:
                browser.close()
        verify_php_log(site.tmp / "php.log")


if __name__ == "__main__":
    main()
