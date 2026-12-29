from pathlib import Path
import secrets
import os
import sys

from playwright.sync_api import sync_playwright

PACKAGE = Path(__file__).resolve().parents[2] / "dist" / "aperture-core-0.3.0.zip"
PROJECTS = "/wp-admin/admin.php?page=aperture-core"
HEALTH = PROJECTS + "-health"
SETTINGS = PROJECTS + "-settings"
ACTION = "aperture_designate_owner"
POST = "/wp-admin/admin-post.php"


def check(ok, name):
    if not ok:
        raise AssertionError(name)
    print("PASS", name)


def login(page, username, password):
    """Authenticate through WordPress, then verify the browser session and identity."""
    page.set_default_timeout(60000)
    if not page.request.get("/wp-login.php", max_redirects=0).ok:
        raise AssertionError("Login form unavailable")
    response = page.request.post("/wp-login.php", max_redirects=0, form={
        "log": username, "pwd": password, "testcookie": "1", "wp-submit": "Log In",
    })
    if response.status != 302:
        raise AssertionError(f"Login rejected for {username} (HTTP {response.status})")
    profile = page.goto("/wp-admin/profile.php", wait_until="domcontentloaded")
    check(profile.ok and page.locator("#wpadminbar").count() == 1
          and page.locator("#user_login").input_value() == username, "Login " + username)


def run(browser, base, shots=None, lab=None):
    password = secrets.token_urlsafe(26)
    edit_role = os.getenv("APERTURE_TEST_ROLE") == "1"
    previous = os.getenv("APERTURE_PREVIOUS_ZIP")
    baseline = os.getenv("APERTURE_BASELINE_ZIP")
    def local_page():
        page = browser.new_page(base_url=base)
        page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        return page

    owner = local_page()
    owner.set_default_timeout(60000)
    install = owner.request.get("/wp-admin/install.php?step=1")
    if 'name="weblog_title"' not in install.text():
        raise RuntimeError("Requires an empty disposable WordPress site")
    result = owner.request.post("/wp-admin/install.php?step=2", form={
        "weblog_title": "Studio Test", "user_name": "photographer",
        "admin_password": password, "admin_password2": password,
        "admin_email": "owner@example.org", "blog_public": "0",
    })
    check(result.ok and "Success!" in result.text(), "WordPress installed")

    def user(username, role):
        owner.goto("/wp-admin/user-new.php")
        key = "_wpnonce_create-user"
        nonce = owner.locator(f'input[name="{key}"]').input_value()
        response = owner.request.post("/wp-admin/user-new.php", form={
            "action": "createuser", key: nonce, "user_login": username,
            "email": username + "@example.org", "pass1": password,
            "pass2": password, "role": role, "createuser": "Add User"
        })
        check(response.ok and "update=add" in response.url, "Created " + role)
        page = local_page()
        login(page, username, password)
        return page

    def denied(page, path, label):
        response = page.request.get(path)
        private = ("Your studio is set up", "PHP memory limit", "No assigned projects")
        hidden = not any(text in response.text() for text in private)
        check(response.status in (403, 404) and hidden, f"{label} ({response.status})")

    def plugin_action(action):
        owner.goto("/wp-admin/plugins.php")
        owner.locator(f'tr[data-slug="aperture-core"] .{action} a').first.click()
        expected = "deactivate" if action == "activate" else "activate"
        selector = f'tr[data-slug="aperture-core"] .{expected} a'
        owner.locator(selector).first.wait_for(state="attached")
        check(owner.locator(selector).count() == 1, action)

    def screenshot(label):
        if shots:
            owner.wait_for_load_state("load")
            owner.screenshot(animations="disabled", path=str(shots / f"{label}-{base[-2:]}.png"))

    def onboard():
        name = owner.get_by_label("Studio name", exact=True)
        email = owner.get_by_label("Support email", exact=True)
        name.wait_for()
        check(SETTINGS in owner.url and not name.input_value() and not email.input_value(),
              "Owner reaches blank studio onboarding")
        screenshot("onboarding")
        name.fill("<invalid>")
        email.fill("support@example.org")
        owner.get_by_role("button", name="Finish setup").click()
        owner.locator("#aperture-error").wait_for()
        check(owner.locator('[aria-invalid="true"]').get_attribute("name") == "aperture_studio_name" and
              owner.locator('[name="aperture_support_email"]').input_value() == "support@example.org",
              "Studio correction identifies name and keeps support email")
        owner.get_by_role("link", name="Cancel").click()
        owner.goto(SETTINGS)
        name.fill("Light & Lens")
        email.fill("support@example.org")
        owner.get_by_role("button", name="Finish setup").click()
        owner.get_by_role("heading", name="Light & Lens", exact=True).wait_for()
        check(owner.locator('a[href="mailto:support@example.org"]').count() == 1,
              "Projects shows the saved support contact")
        owner.get_by_role("link", name="Edit studio details").click()
        check(name.input_value() == "Light & Lens" and email.input_value() == "support@example.org",
              "Settings reload the saved details")
        fields = owner.locator('form:has(#aperture_studio_name)').evaluate(
            "el => Object.fromEntries(new FormData(el))")
        check(owner.request.post(POST, form={**fields, "_wpnonce": "invalid"}).status == 403,
              "Studio change requires a valid nonce")
        check(owner.request.post(POST, form={**fields, "aperture_studio_name": "   "}).status == 400,
              "Empty studio name refused")
        check(owner.request.post(POST, form={**fields, "aperture_support_email": "invalid"}).status == 400,
              "Invalid support email refused")
        denied(staff, SETTINGS, "Staff denied Studio Settings")
        denied(second, SETTINGS, "Other administrator denied Studio Settings")
        check(staff.request.post(POST, form=fields).status == 403 and
              second.request.post(POST, form=fields).status == 403, "Other accounts cannot save studio settings")
        owner.reload()
        check(name.input_value() == "Light & Lens" and email.input_value() == "support@example.org",
              "Denied and invalid saves preserve details")
        older_tab = fields
        fields = owner.locator('form:has(#aperture_studio_name)').evaluate(
            "el => Object.fromEntries(new FormData(el))")
        name.fill("Light & Lens Studio")
        email.fill("studio@example.org")
        owner.get_by_role("button", name="Save Changes").click()
        owner.get_by_role("heading", name="Light & Lens Studio", exact=True).wait_for()
        check(owner.locator('a[href="mailto:studio@example.org"]').count() == 1,
              "Owner can edit the studio contact")
        check(owner.request.post(POST, form={**fields, "aperture_support_email": " support@example.org "}).status == 400,
              "Padded support address rejected")
        check(owner.request.post(POST, form={**fields, "aperture_studio_name": "Light <b>Lens</b>"}).status == 400,
              "Invalid name refused before cleanup")
        committed = {**fields, "aperture_studio_name": "Light & Lens Studio",
                     "aperture_support_email": "studio@example.org"}
        check("Studio change recorded." in owner.locator("#wpbody-content").inner_text(), "Commit displays saved outcome")
        owner.reload()
        check("Studio change recorded." not in owner.locator("#wpbody-content").inner_text(), "Refresh consumes notice once")
        check("Studio change recorded." not in owner.request.get(PROJECTS + "&saved=1").text(), "URL flag cannot claim success")
        again = owner.request.post(POST, form=committed)
        check(again.ok and "already processed" in again.text() and "Studio change recorded." not in again.text(),
              "Identical studio retry reported separately")
        owner.goto(SETTINGS)
        owner.get_by_role("button", name="Save Changes").click()
        check("No changes were needed." in owner.locator("#wpbody-content").inner_text(), "Unchanged contact reports no change")
        check(owner.request.post(POST, form=fields).status == 409, "Changed studio retry refused")
        check(owner.request.post(POST, form=older_tab).status == 409, "An older open form cannot revert newer settings")
        owner.goto(PROJECTS)
        check(owner.locator('a[href="mailto:studio@example.org"]').count() == 1, "Retry preserves the committed contact")
        screenshot("studio")

    login(owner, "photographer", password)
    owner.goto("/wp-admin/plugin-install.php?tab=upload")
    owner.locator("#pluginzip").set_input_files(previous or baseline or PACKAGE)
    owner.locator("#install-plugin-submit").click()
    owner.goto("/wp-admin/plugins.php")
    check(owner.locator("#activate-aperture-core").count() == 1, "Built ZIP uploaded")
    plugin_action("activate")
    owner.goto(PROJECTS)
    screenshot("setup")
    check(owner.locator('input[name="action"][value="' + ACTION + '"]').count() == 1,
          "Activation asks for explicit designation")
    check(owner.request.get(POST + "?action=" + ACTION).status == 403, "GET refused")
    check(owner.request.post(POST, form={"action": ACTION}).status == 403, "Missing nonce refused")
    check(owner.request.post(POST, form={"action": ACTION, "_wpnonce": "invalid"}).status == 403,
          "Invalid nonce refused")
    second = user("anotheradmin", "administrator")
    staff = user("assistantuser", "aperture_staff")
    unrelated = user("unrelated", "subscriber")
    denied(staff, PROJECTS, "Project screen closed until designation")
    check(staff.request.post(POST, form={"action": ACTION}).status == 403,
          "Staff cannot claim the studio")
    second.goto(PROJECTS)
    second_nonce = second.locator('form:has(input[value="' + ACTION + '"]) input[name="_wpnonce"]').input_value()
    owner.goto(PROJECTS)
    if os.getenv("APERTURE_TEST_GRANT") == "1":
        token = owner.locator('form:has(input[value="' + ACTION + '"]) input[name="_wpnonce"]').input_value()
        failure = owner.request.post(POST, form={"action": ACTION, "_wpnonce": token})
        check(failure.status == 409, "Incomplete grant rejected")
        owner.goto(PROJECTS)
        check("Choose the studio owner" in owner.locator("body").inner_text(), "Setup retry available")
        if not previous:
            denied(second, PROJECTS, "Pending claim stays with first administrator")
    owner.locator('form:has(input[value="' + ACTION + '"]) input[type="submit"]').click()
    if previous:
        owner.locator('#toplevel_page_aperture-core').wait_for()
    else:
        onboard()
    check(owner.locator('#toplevel_page_aperture-core').count() == 1, "Owner designated")
    screenshot("projects")
    check(second.request.post(POST, form={"action": ACTION, "_wpnonce": second_nonce}).status == 403,
          "Stale second administrator form cannot reassign owner")
    denied(second, HEALTH, "Other administrator denied Health")
    denied(second, PROJECTS, "Other administrator denied Projects")
    denied(staff, HEALTH, "Staff denied Health")
    denied(unrelated, PROJECTS, "Subscriber denied Projects")
    denied(unrelated, HEALTH, "Subscriber denied Health")
    staff.goto(PROJECTS)
    check("No assigned projects" in staff.locator("body").inner_text(), "Staff Projects view")
    check(staff.locator('a[href*="aperture-core-health"]').count() == 0, "No Health menu for staff")
    owner.goto(HEALTH)
    text = owner.locator("#wpbody-content").inner_text()
    check(all(value in text for value in ("Studio health", "WordPress", "PHP", "Registered", "imagick")),
          "Owner sees runtime and staff role")
    check("Additional Studio Staff permissions" not in text, "Default role produces no warning")
    screenshot("health")
    plugin_action("deactivate")
    plugin_action("activate")
    if previous or baseline:
        if baseline and lab:
            lab.capture_baseline()
        owner.goto("/wp-admin/plugin-install.php?tab=upload")
        owner.locator("#pluginzip").set_input_files(PACKAGE)
        owner.locator("#install-plugin-submit").click()
        owner.locator(".update-from-upload-overwrite").click()
        owner.goto("/wp-admin/plugins.php")
        row = owner.locator('tr[data-slug="aperture-core"]').first
        check("0.3.0" in row.inner_text() and row.locator(".deactivate").count() == 1, "WordPress replaced the active version")
    if baseline and lab:
        lab.verify_baseline()
    if lab:
        lab.lifecycle(owner, staff)
    if edit_role:
        owner.goto(HEALTH)
        if "APERTURE_EXPECT_LATIN1" in os.environ:
            check(("Limited character support" in owner.locator("#wpbody-content").inner_text()) ==
                  (os.environ["APERTURE_EXPECT_LATIN1"] == "1"), "Health reflects the studio character set")
        warning = owner.locator(".notice-warning.inline").filter(has_text="Additional Studio Staff permissions")
        check(warning.locator("code").inner_text() == "upload_files", "Health names the preserved extra grant")
        screenshot("edited-role")
        staff.goto(PROJECTS)
        check(staff.locator("#menu-media").count() == 1, "Staff retained WordPress media access")
        check("Additional Studio Staff permissions" not in staff.locator("body").inner_text(),
              "Role diagnostic remains private to owner")
    owner.goto(PROJECTS)
    if previous:
        owner.get_by_role("link", name="Continue setup").click()
        onboard()
    check(owner.get_by_role("heading", name="Light & Lens Studio", exact=True).count() == 1 and
          owner.locator('a[href="mailto:studio@example.org"]').count() == 1, "Owner and studio details preserved")
    staff.goto(PROJECTS)
    check("No assigned projects" in staff.locator("body").inner_text(), "Staff access preserved")
    check("studio@example.org" not in staff.locator("body").inner_text() and
          not staff.locator('a[href*="aperture-core-settings"]').count(), "Studio details stay private to the owner")
    denied(staff, HEALTH, "Staff remains restricted")
    check(owner.request.get("/wp-content/plugins/aperture-core/aperture-core.php").body() == b"",
          "Direct entry emits nothing")

    def form(operation):
        return owner.locator(f'form:has(input[name="operation"][value="{operation}"])').first

    def payload(operation):
        return form(operation).evaluate("el => Object.fromEntries(new FormData(el))")

    denied(staff, PROJECTS + "-clients", "Staff denied client directory")
    denied(staff, PROJECTS + "-history", "Staff denied audit history")
    owner.goto(PROJECTS + "-clients")
    client = form("client.created")
    client.locator('[name="name"]').fill("Invalid <name>")
    client.locator('[name="email"]').fill("client@example.org")
    client.locator('button').click()
    error = owner.locator("#aperture-error")
    error.wait_for()
    check("Client name" in error.inner_text() and owner.locator('[name="email"]').input_value() == "client@example.org",
          "Client correction identifies field and retains valid email")
    owner.wait_for_function("document.activeElement.name === 'name'")
    check(owner.locator(':focus').get_attribute('aria-describedby') == "aperture-error", "Error linked to focused field")
    owner.keyboard.press("Control+a")
    owner.keyboard.insert_text("Example Client")
    owner.keyboard.press("Enter")
    draft = form("project.created")
    draft.locator("button").wait_for()
    check("Studio change recorded." in owner.locator("#wpbody-content").inner_text(), "Keyboard correction saved")
    hidden = owner.request.post(POST, form={**payload("project.created"), "title": "Bad client", "client_id": "999999"})
    check(hidden.status == 409 and "form reference is invalid" in hidden.text() and
          "Save corrections" not in hidden.text(), "A missing hidden client requires a new selection")
    draft.locator('[name="title"]').fill("Winter portraits")
    draft.locator('button').click()
    owner.get_by_role("heading", name="Winter portraits", exact=True).wait_for()
    check("Winter portraits" in owner.locator("body").inner_text(), "Draft created")
    staff.goto(PROJECTS)
    check("Winter portraits" not in staff.locator("body").inner_text(), "Unassigned draft hidden")
    edit = payload("project.updated")
    for bad_id in ("01", "-1", " 1", "1e0", "999999"):
        bad = owner.request.post(POST, form={**edit, "client_id": bad_id})
        check(bad.status == 409 and "existing client ID" in bad.text() and
              "aria-invalid" in bad.text(), "Refuse invalid or missing client and identify the field")
    owner.get_by_text("Edit draft", exact=True).click()
    form("project.updated").locator('[name="client_id"]').fill("999999")
    form("project.updated").locator("button").click()
    owner.locator('[name="client_id"][aria-invalid="true"]').wait_for()
    corrected = payload("project.updated")
    check(all(corrected[key] == edit[key] for key in ("version", "request_id", "project_id", "title")) and
          "existing client ID" in error.inner_text(), "Client correction retains the original edit")
    owner.locator('[name="client_id"]').fill(edit["client_id"])
    owner.get_by_role("button", name="Save corrections").click()
    owner.get_by_role("heading", name="Winter portraits", exact=True).wait_for()
    check(int(payload("project.updated")["version"]) == int(edit["version"]) + 1,
          "Only the corrected draft advances the version")
    stale = owner.request.post(POST, form={**edit, "request_id": secrets.token_hex(16)})
    check(stale.status == 409 and "out of date" in stale.text(), "Stale project remains a conflict")
    assign = form("member.assigned")
    assign.locator("select").select_option(index=1)
    assignment = payload("member.assigned")
    for key, value in [("user_id", " 9 "), ("user_id", "0" + assignment["user_id"]),
                       ("project_id", "-1"), ("version", "1.0"), ("request_id", assignment["request_id"] + " "),
                       ("operation", "member.assigned "), ("project_id", assignment["project_id"] + "<b>")]:
        check(owner.request.post(POST, form={**assignment, key: value}).status == 409,
              "Reject malformed " + key + " without mutation")
    for denied_user in (staff, second):
        check(denied_user.request.post(POST, form=assignment).status == 403,
              "Owner form does not delegate authority")
    check(owner.request.post(POST, form={**assignment, "_wpnonce": "invalid"}).status == 403,
          "Assignment requires valid nonce")
    refreshed = owner.request.get(PROJECTS)
    check(refreshed.ok and 'value="member.removed"' not in refreshed.text() and
          'value="member.assigned"' in refreshed.text(), "Rejected attempts leave assignments empty")
    check(payload("member.assigned") == assignment, "Owner submits the exact selected assignment")
    assign.locator("button").click()
    form("member.removed").locator("button").wait_for()
    check(form("member.removed").locator('[name="user_id"]').input_value() == assignment["user_id"],
          "Owner sees the saved assignment")
    staff.goto(PROJECTS)
    details = staff.locator("body").inner_text()
    check("Winter portraits" in details and "Example Client" not in details and "client@example.org" not in details,
          "Assigned helper sees work details only")
    if lab and not previous and not baseline:
        lab.transfer(owner)
    form("member.removed").locator("button").click()
    check(owner.request.post(POST, form=assignment).ok, "Identical assignment retry accepted")
    staff.goto(PROJECTS)
    check("Winter portraits" not in staff.locator("body").inner_text(), "Replay cannot restore a removed assignment")
    check("No activity on this page." in owner.request.get(PROJECTS + "-history&paged=999").text(),
          "Empty history described")
    owner.goto(HEALTH)
    recovery = payload("owner.recovered")
    form("owner.recovered").locator("button").click()
    check(owner.request.post(POST, form=recovery).ok, "Recovery confirmation retry accepted")
    owner.goto(PROJECTS + "-history")
    history = owner.locator("#wpbody-content table").inner_text()
    check(all(history.count(action) == 1 for action in ("client.created", "project.created", "member.assigned",
          "member.removed", "owner.recovered")) and "client@example.org" not in history,
          "One audit event per change, including recovery")

    check(history.count("studio.updated") == 2 and "studio@example.org" not in history and
          "Light & Lens" not in history, "Only changed studio details produce redacted receipts")
    check("workspace.denied" in history and "studio.denied" in history, "Denied mutations leave redacted events")

    if lab:
        lab.regressions(owner, staff, password)
    if edit_role:
        plugin_action("deactivate")
        owner.goto("/wp-admin/plugins.php")
        owner.locator("#activate-aperture-core").click()
        owner.get_by_text("Studio Staff is missing required permissions", exact=False).first.wait_for()
        message = owner.locator("body").inner_text()
        check("(read, aperture_manage_projects)" in message and "upload_files" not in message,
              "Failure names only the missing and disabled requirements")
        owner.goto("/wp-admin/plugins.php")
        check(owner.locator("#activate-aperture-core").count() == 1, "Invalid role blocks activation")


if __name__ == "__main__":
    port = int(sys.argv[1])
    with sync_playwright() as automation:
        chromium = automation.chromium.launch(executable_path=os.getenv("APERTURE_CHROMIUM"))
        try:
            run(chromium, f"http://127.0.0.1:{port}", Path(sys.argv[2]) if len(sys.argv) > 2 else None)
        except Exception:
            if len(sys.argv) > 2:
                for i, context in enumerate(chromium.contexts):
                    context.pages[0].screenshot(path=str(Path(sys.argv[2]) / f"failure-{i}.png"))
            raise
        finally:
            chromium.close()
