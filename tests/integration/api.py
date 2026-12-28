"""Authenticated API and UI regression tests. Only run against the disposable fixture."""
import io
import os
import time
import zipfile
import xml.etree.ElementTree as ET
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from urllib.parse import urlparse

import requests
from playwright.sync_api import sync_playwright

BASE = os.environ["WORKTRACKER_TEST_URL"].rstrip("/")
assert urlparse(BASE).hostname == "127.0.0.1", "Only the loopback CI fixture is supported"
API = BASE + "/index.php/apps/worktracker/api/"
PROXY = os.environ.get("WORKTRACKER_ZAP_PROXY")
PASSWORD = "integration-only"
START = (int(time.time()) // 86400 - 2) * 86400 + 8 * 3600
END = START + 8 * 3600
RANGE = f"?from={START-3600}&to={END+3600}"
NAME = "<img src=x onerror=alert(1)> synthetic project"


class Client:
    def __init__(self, browser, uid, app_page=True):
        self.context = browser.new_context()
        self.page = self.context.new_page()
        self.page.goto(BASE + "/index.php/login")
        self.page.locator('input[name="user"]').fill(uid)
        self.page.locator('input[name="password"]').fill(PASSWORD)
        self.page.locator('button[type="submit"], input[type="submit"]').first.click()
        self.page.wait_for_function("() => window.OC && OC.currentUser === " + repr(uid), timeout=60000)
        if app_page:
            self.page.goto(BASE + "/index.php/apps/worktracker/")
        self.page.wait_for_function("() => window.OC && !!OC.requestToken")
        self.token = self.page.evaluate("OC.requestToken")
        self.session = requests.Session()
        self.session.trust_env = False
        for cookie in self.context.cookies():
            self.session.cookies.set(cookie["name"], cookie["value"], path=cookie["path"])
        if PROXY:
            self.session.proxies = {"http": PROXY}
        self.uid = uid

    def call(self, method, path, body=None, expected=200, token=True):
        headers = {"Accept": "application/json"}
        if token:
            headers["requesttoken"] = self.token
        response = self.session.request(method, API + path, json=body, headers=headers,
                                        timeout=60, allow_redirects=False)
        allowed = expected if isinstance(expected, tuple) else (expected,)
        assert response.status_code in allowed, (
            self.uid, method, path, response.status_code, response.text[:300])
        return response

    def json(self, method, path, body=None, expected=200):
        return self.call(method, path, body, expected).json()


def booking(kind, start, end, **extra):
    return {"type": kind, "start_ts": start, "end_ts": end, **extra}


def run(browser):
    alice, bob, admin = [Client(browser, uid) for uid in ("wt_alice", "wt_bob", "admin")]
    anonymous = requests.Session()
    anonymous.trust_env = False
    if PROXY:
        anonymous.proxies = {"http": PROXY}
    for path in ("status", "projects", "entries" + RANGE, "export.csv" + RANGE, "export.xlsx" + RANGE):
        response = anonymous.get(API + path, allow_redirects=False, timeout=30)
        assert response.status_code in (302, 303, 401, 403, 412), (path, response.status_code)
    alice.call("POST", "work/start", {}, expected=(401, 403, 412), token=False)
    assert not alice.json("GET", "status")["work_running"]
    print("PASS anonymous access and CSRF")

    if os.environ.get("WORKTRACKER_UPGRADE") == "1":
        existing = alice.json("GET", "entries?from=1700000000&to=1700100000")
        assert any(e["type"] == "work" and e["start_ts"] == 1700000040 for e in existing)
        print("PASS upgrade preserves historical work entry")

    private = alice.json("POST", "projects", {"name": NAME, "wbs": "TEST-001"}, 201)["id"]
    assert private not in [int(p["id"]) for p in bob.json("GET", "projects")]
    bob.call("POST", f"projects/{private}/start", {}, expected=400)
    bob.call("PUT", f"projects/{private}", {"name": "unauthorized"}, expected=400)
    bob.call("DELETE", f"projects/{private}", expected=400)
    alice.call("POST", "projects", {"name": "unauthorized global", "is_global": True}, expected=400)
    global_id = admin.json("POST", "projects", {"name": "Global fixture", "is_global": True}, 201)["id"]
    assert global_id in [int(p["id"]) for p in alice.json("GET", "projects")]
    bob.call("PUT", f"projects/{global_id}", {"name": "unauthorized"}, expected=400)
    bob.call("DELETE", f"projects/{global_id}", expected=400)
    admin.call("PUT", f"projects/{private}", {"name": "admin cannot edit private"}, expected=400)
    alice.json("PUT", f"projects/{private}", {"name": NAME, "shared_with": ["wt_bob"]})
    assert private in [int(p["id"]) for p in bob.json("GET", "projects")]
    bob.call("PUT", f"projects/{private}", {"name": "recipient cannot edit"}, expected=400)
    alice.call("PUT", f"projects/{private}", {"name": NAME, "shared_with": ["not-a-fixture-user"]}, expected=400)
    assert private in [int(p["id"]) for p in bob.json("GET", "projects")]
    print("PASS private, shared, global project permissions and invalid share atomicity")

    work = alice.json("POST", "entries", booking("work", START+17, END+22), 201)["id"]
    pause = alice.json("POST", "entries", booking("pause", START+3600, START+4200), 201)["id"]
    project = alice.json("POST", "entries", booking("project", START+4200, START+4800, project_id=private), 201)["id"]
    alice.call("POST", "entries", booking("project", START+3900, START+4500, project_id=private), expected=400)
    alice.call("POST", "entries", booking("work", START+60, END), expected=400)
    alice.json("PUT", f"entries/project/{project}", booking("project", START+4200, START+4860, project_id=private))
    alice.call("PUT", f"entries/work/{work}", booking("work", START+4500, END), expected=400)
    bob.call("PUT", f"entries/work/{work}", booking("work", START, END), expected=400)
    bob.call("DELETE", f"entries/pause/{pause}", expected=400)
    assert bob.json("GET", "entries" + RANGE + "&user_id=wt_alice") == []
    assert admin.json("GET", "entries" + RANGE) == []
    entries = alice.json("GET", "entries" + RANGE)
    assert len(entries) == 3 and all(e["start_ts"] % 60 == 0 and e["end_ts"] % 60 == 0 for e in entries)
    assert next(e for e in entries if e["type"] == "work")["start_ts"] == START
    bob_work = bob.json("POST", "entries", booking("work", START, END, user_id="wt_alice"), 201)["id"]
    assert len(alice.json("GET", "entries" + RANGE)) == 3
    bob_project = bob.json("POST", "entries", booking("project", START, START+600, project_id=private), 201)["id"]
    alice.json("PUT", f"projects/{private}", {"name": NAME, "shared_with": []})
    assert private not in [int(p["id"]) for p in bob.json("GET", "projects")]
    bob.json("PUT", f"entries/project/{bob_project}", booking("project", START, START+660, project_id=private))
    bob.call("POST", "entries", booking("project", START+660, START+1200, project_id=private), expected=400)
    print("PASS minute precision, overlap/self-edit, isolation, revocation/history")

    csv = alice.call("GET", "export.csv" + RANGE)
    assert csv.headers["Content-Type"].startswith("text/csv") and NAME in csv.text
    assert "no-store" in csv.headers["Cache-Control"]
    assert NAME not in admin.call("GET", "export.csv" + RANGE).text
    xlsx = alice.call("GET", "export.xlsx" + RANGE)
    assert xlsx.headers["Content-Type"].startswith("application/vnd.openxmlformats")
    with zipfile.ZipFile(io.BytesIO(xlsx.content)) as archive:
        sheet = archive.read("xl/worksheets/sheet1.xml")
        ET.fromstring(sheet)
        assert b"&lt;img" in sheet and b"<f>" not in sheet
    print("PASS CSV/XLSX raw downloads, isolation and XML escaping")

    alice.json("POST", "work/start", {})
    alice.json("POST", f"projects/{global_id}/start", {})
    assert int(alice.json("GET", "status")["active_project_id"]) == global_id
    alice.json("POST", "pause/start", {})
    status = alice.json("GET", "status")
    assert status["pause_running"] and status["active_project_id"] is None
    alice.json("POST", "pause/stop", {})
    alice.json("POST", "work/stop", {})
    assert not alice.json("GET", "status")["work_running"]
    # Separate HTTP connections with the same authenticated session.
    with ThreadPoolExecutor(max_workers=2) as pool:
        def start_once(_):
            return requests.post(API+"work/start", cookies=alice.session.cookies,
                                 headers={"requesttoken": alice.token, "Accept": "application/json"},
                                 json={}, timeout=60).status_code
        statuses = list(pool.map(start_once, range(2)))
        assert sorted(statuses) == [200, 400], statuses
    alice.json("POST", "work/stop", {})
    admin.json("DELETE", f"projects/{global_id}")
    bob.call("POST", f"projects/{global_id}/start", {}, expected=400)
    print("PASS live transitions, concurrent start and archive")

    # Render the app in the actual browser and assert untrusted names remain text.
    alice.page.reload()
    alice.page.get_by_text(NAME, exact=True).first.wait_for(timeout=60000)
    assert alice.page.locator("#worktracker-main-content img[onerror]").count() == 0
    alice.page.goto(BASE + "/index.php/settings/user/additional")
    alice.page.locator('[data-settings-scope="personal"]').get_by_text(NAME, exact=True).wait_for(timeout=60000)
    alice.page.get_by_text("Über diese App", exact=True).wait_for()
    admin.page.goto(BASE + "/index.php/settings/admin/additional")
    admin.page.locator('[data-settings-scope="admin"]').get_by_text("Global fixture", exact=False).wait_for(timeout=60000)
    print("PASS native settings, rendering and DOM injection regression")
    Path("reports").mkdir(exist_ok=True)
    alice.page.goto(BASE + "/index.php/apps/worktracker/")
    for scheme in ("light", "dark"):
        alice.page.emulate_media(color_scheme=scheme)
        alice.page.reload()
        alice.page.get_by_text(NAME, exact=True).first.wait_for(timeout=60000)
        alice.page.screenshot(path=f"reports/worktracker-{scheme}.png", full_page=True, animations="disabled")
    alice.page.set_viewport_size({"width": 390, "height": 844})
    alice.page.screenshot(path="reports/worktracker-mobile.png", full_page=True, animations="disabled")

    alice.json("DELETE", f"entries/project/{project}")
    alice.json("DELETE", f"entries/pause/{pause}")
    alice.json("DELETE", f"entries/work/{work}")
    assert alice.json("GET", "entries" + RANGE) == []
    bob.json("DELETE", f"entries/project/{bob_project}")
    bob.json("DELETE", f"entries/work/{bob_work}")
    print("PASS delete and dependent data cleanup")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    try:
        if os.environ.get("WORKTRACKER_ACCOUNT_CHECK") == "1":
            retired = Client(browser, "wt_retired", app_page=False)
            retired.call("GET", "entries" + RANGE, expected=403)
            retired.call("POST", "work/start", {}, expected=403)
            print("PASS deleted/recreated UID denied without deleting records")
        else:
            run(browser)
    finally:
        browser.close()
