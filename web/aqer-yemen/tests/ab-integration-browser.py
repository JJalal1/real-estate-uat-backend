#!/usr/bin/env python3
"""Exercise the site against a synthetic, different-origin HTTPS API."""

import argparse
import json
import ssl
import subprocess
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from email import message_from_bytes, policy
from functools import partial
from http.server import BaseHTTPRequestHandler, SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from tempfile import TemporaryDirectory
from threading import Thread
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


DIST = Path(__file__).resolve().parents[1] / "dist"
DRAFT = "e5555555-5555-4555-8555-555555555555"
COOKIE = "__Host-aqer_web_session"
SECRET = "synthetic-otp-bearer-"
PROOF = "d" * 64


def owner_property():
    return {
        "id": 7705, "title": "إعلان قديم", "description": "وصف محفوظ", "address": "صنعاء، حدة",
        "latitude": 15.3694, "longitude": 44.191, "type": "apartment", "purpose": "sale",
        "price": 1000000, "currency": "YER", "tenure_type": "freehold", "status": "draft",
        "floor_number": "8", "unit_number": "2", "review_status": "draft", "is_owner": True,
        "can_edit": True, "listing_input_version": 7, "area_value": 140, "area_unit": "sqm",
        "bedrooms": 3, "bathrooms": 2, "building_facade": "north", "has_parking": False,
        "contact_phone": "+967771234567", "images": [{"id": 7706}], "can_submit": False,
    }


class Fixture:
    def __init__(self):
        self.calls = []
        self.cookies = False
        self.active_actor = 0
        self.registration_terms = None
        self.expire = False
        self.csrf_error = False
        self.actor = 1
        self.sai_version = 2
        self.property = owner_property()
        self.draft = {"key": DRAFT, "revision": 1, "property_id": 7705, "images": [],
                      "payload": {"editor_version": 11, "type": "apartment", "purpose": "sale",
                                  "fields": {"title": "عنوان مسودة", "floor_number": "الثامن"},
                                  "image_order": ["property-7706"]}}
        self.search = {"id": 17, "name": "بحث المزرعة", "alert_frequency": "off",
                       "filters": {"type": "farm", "farm_crop_type": 0, "farm_water_source": 0, "spotlight": False}}
        self.can_moderate = False
        self.can_read_conversation = False
        self.opened_private_evidence = False
        self.violation_attempts = 0
        self.private_appeal_visible = False

    def user(self, actor):
        return {"id": actor, "name": "حساب اصطناعي " + str(actor), "roles": ["support_agent"],
                "permissions": ["support.handle_reports", "listings.moderate", "content.moderate", "conversations.review_private"]}

    def session(self, actor):
        return {"user": self.user(actor), "web_session": {"transport": "http_only_cookie",
                "csrf_token": PROOF, "expires_at": (datetime.now(timezone.utc) + timedelta(hours=1)).isoformat()}}

    def reply(self, request, payload):
        headers = {}
        connection = request["headers"]
        method, path, query = request["method"], request["path"], request["query"]
        bearer = connection.get("authorization") == SECRET_HEADER(self.actor)
        cookie = self.cookies and (COOKIE + "=local-session-" + str(self.active_actor)) in connection.get("cookie", "")
        signed = bearer or cookie and bool(self.active_actor) and not self.expire
        data = {}
        status = 200
        if path == "/api/auth/registration-terms":
            if self.registration_terms is None:
                return 200, {"data": None}, headers
            origin = self.api_origin
            data = {"id": self.registration_terms * 64,
                    "url": f"{origin}/legal/terms/{self.registration_terms}",
                    "privacy_url": origin + "/legal/privacy/current"}
        elif path == "/api/auth/whatsapp/start" and payload.get("intent") == "continue" and self.registration_terms:
            if not payload.get("terms_accepted") or not payload.get("age_confirmed"):
                return 422, {"code": "registration_terms_required"}, headers
            if payload.get("terms_id") != self.registration_terms * 64:
                return 409, {"code": "registration_terms_changed"}, headers
        elif path == "/api/auth/whatsapp/verify":
            if self.registration_terms:
                assert payload.get("terms_id") == self.registration_terms * 64
                assert payload.get("terms_locale") == "ar" and payload.get("terms_accepted") and payload.get("age_confirmed")
            data = {"token": SECRET + str(self.actor), "user": self.user(self.actor)}
        elif path == "/api/auth/web-session":
            assert self.cookies and bearer and connection.get("origin") == self.origin
            self.active_actor = self.actor
            self.expire = False
            data = self.session(self.active_actor)
            headers["Set-Cookie"] = f"{COOKIE}=local-session-{self.active_actor}; Path=/; Secure; HttpOnly; SameSite=Strict"
        elif path == "/api/auth/me":
            if not signed:
                return 401, {"message": "Expired"}, headers
            data = self.session(self.active_actor) if cookie else {"user": self.user(self.actor)}
        elif path == "/api/auth/logout":
            if not signed:
                return 401, {"message": "Expired"}, headers
            assert bearer or connection.get("x-aqer-csrf-token") == PROOF
            self.active_actor = 0
            return 200, {"message": "Logged out."}, headers
        elif path == "/api/properties" and query == "per_page=17":
            return 429, {"message": "Limited"}, {"Retry-After": "45"}
        elif path == "/api/ai/search":
            data = {"filters": {**payload["filters"], "has_section_elevator": False},
                    "revision": payload["revision"], "changed": True}
        elif path == "/api/properties/7705":
            assert signed
            if method == "POST":
                data = {**self.property, "listing_input_version": 9}
            else:
                data = self.property
        elif path == "/api/properties/7705/sai-management":
            assert signed
            data = {"sai_management": {"sai_policy_version": self.sai_version}}
        elif path == "/api/properties/7705/proof-documents":
            assert signed
            data = []
        elif path == f"/api/listing-editor-drafts/{DRAFT}":
            assert signed
            if method == "PUT":
                assert payload["expected_revision"] == self.draft["revision"]
                self.draft = {**self.draft, "revision": self.draft["revision"] + 1, "payload": payload["payload"]}
            data = self.draft
        elif path.startswith("/api/saved-searches"):
            if not signed:
                return 401, {"message": "Expired"}, headers
            if cookie and method != "GET" and (self.csrf_error or connection.get("x-aqer-csrf-token") != PROOF):
                return 419, {"code": "WEB_SESSION_CSRF_INVALID"}, headers
            if method == "PATCH":
                self.search = {**self.search, **payload}
                data = self.search
            elif method == "GET":
                data = [self.search]
        elif path == "/api/admin/workspace/tasks/31/reports":
            assert signed
            data = {
                "target": {"id": 11, "name": "حساب البلاغ"}, "status": "in_progress", "total_reports": 3,
                "permissions": {"decide": True, "listing": self.can_moderate, "account": False,
                                "conversation": self.can_read_conversation},
                "reports": [
                    {"id": 44, "type": "listing", "reason": "incorrect", "can_confirm_violation": self.can_moderate,
                     "property": {"id": 123, "title": "الإعلان المشمول", "belongs_to_target": True}},
                    {"id": 45, "type": "conversation_thread", "conversation_report_id": 81,
                     "can_confirm_violation": self.can_read_conversation and self.opened_private_evidence},
                    {"id": 46, "type": "comment", "evidence": {"type": "comment", "target_id": 741, "body": "نص محفوظ"}},
                ],
                "actions": [{"id": 61, "scope": "listing", "reason": "سبب نافذ", "property_id": 123, "effective": True}],
            }
        elif path == "/api/admin/messages/reports/81/content":
            assert signed and self.can_read_conversation
            if query == "purpose=report_review&appeal_case_id=52":
                assert self.private_appeal_visible
                data = {"evidence": {"mode": "message", "message_id": 80},
                        "messages": [{"id": 80, "body": "رسالة اصطناعية محل الاعتراض"}]}
            else:
                assert query == "purpose=report_review"
                self.opened_private_evidence = True
                data = {"messages": [{"body": "دليل خاص مصرح", "created_at": "2026-12-10T00:00:00Z"}]}
        elif path == "/api/admin/support/cases/52":
            assert signed
            data = {"id": 52, "kind": "support_ticket", "target_type": "moderation_appeal", "status": "in_progress",
                    "subject": "اعتراض اصطناعي", "messages": []}
            if self.private_appeal_visible:
                data["target_preview"] = {"private_message": {"conversation_report_id": 81, "appeal_case_id": 52}}
        elif path == "/api/admin/workspace/tasks/31/report-decision":
            assert signed
            if payload.get("action") == "confirm_violation":
                self.violation_attempts += 1
                data = {"saved": self.violation_attempts > 1}
            else:
                data = {"saved": True}
        elif path.startswith("/api/admin/community/comments/741/"):
            assert signed
            data = {"id": 741, "status": "hidden" if path.endswith("/hide") else "visible"}
        elif path == "/api/properties":
            return 200, {"data": [], "meta": {"last_page": 1, "total": 0}}, headers
        return status, {"data": data}, headers


def SECRET_HEADER(actor):
    return "Bearer " + SECRET + str(actor)


class Api(BaseHTTPRequestHandler):
    def log_message(self, *_args):
        pass

    def respond(self):
        fixture = self.server.fixture
        headers = {key.lower(): value for key, value in self.headers.items()}
        path = urlsplit(self.path)
        origin = headers.get("origin")
        call = {"method": self.command, "path": path.path, "query": path.query, "headers": headers}
        fixture.calls.append(call)
        length = int(headers.get("content-length", 0))
        raw = self.rfile.read(length) if length else b""
        body = {}
        if raw and headers.get("content-type", "").startswith("application/json"):
            body = json.loads(raw)
        elif raw and headers.get("content-type", "").startswith("multipart/form-data"):
            mime = ("Content-Type: " + headers["content-type"] + "\r\n\r\n").encode() + raw
            body = {part.get_param("name", header="content-disposition"): part.get_payload(decode=True).decode()
                    for part in message_from_bytes(mime, policy=policy.default).iter_parts()}
        call["body"] = body
        if self.command == "OPTIONS":
            status, response, extra = 204 if origin == fixture.origin else 403, {}, {}
        else:
            status, response, extra = fixture.reply(call, body)
        self.send_response(status)
        if origin == fixture.origin:
            self.send_header("Access-Control-Allow-Origin", fixture.origin)
            self.send_header("Access-Control-Allow-Methods", "GET, POST, PUT, PATCH, DELETE, OPTIONS")
            self.send_header("Access-Control-Allow-Headers",
                             "Authorization, Content-Type, X-Aqer-CSRF-Token, X-Aqari-UGC, X-Aqari-AI-Operation")
            self.send_header("Access-Control-Expose-Headers", "Retry-After, X-Request-ID")
            if fixture.cookies:
                self.send_header("Access-Control-Allow-Credentials", "true")
        self.send_header("Vary", "Origin")
        self.send_header("X-Request-ID", f"ab-{status}")
        self.send_header("Cache-Control", "private, no-store")
        self.send_header("Content-Type", "application/json")
        for key, value in extra.items():
            self.send_header(key, value)
        self.end_headers()
        if status != 204:
            self.wfile.write(json.dumps(response).encode())

    do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = do_OPTIONS = respond


class Static(SimpleHTTPRequestHandler):
    def log_message(self, *_args):
        pass


@contextmanager
def local_servers(fixture_factory=Fixture):
    with TemporaryDirectory(prefix="aqer-ab-test-") as directory:
        key, cert = (str(Path(directory) / name) for name in ("local.key", "local.crt"))
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=localhost", "-keyout", key, "-out", cert], check=True, capture_output=True)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert, key)
        fixture = fixture_factory()
        with ThreadingHTTPServer(("127.0.0.1", 0), partial(Static, directory=DIST)) as site, \
                ThreadingHTTPServer(("127.0.0.1", 0), Api) as api:
            for server in (site, api):
                server.socket = tls.wrap_socket(server.socket, server_side=True)
                Thread(target=server.serve_forever, daemon=True).start()
            fixture.origin = f"https://127.0.0.1:{site.server_port}"
            fixture.api_origin = f"https://127.0.0.1:{api.server_port}"
            api.fixture = fixture
            try:
                yield fixture, f"https://127.0.0.1:{api.server_port}"
            finally:
                for server in (site, api):
                    server.shutdown()


def setup(browser, fixture, api, width, *, cookie=False, lookalike=False):
    context = browser.new_context(ignore_https_errors=True, viewport={"width": width, "height": 844}, locale="ar-YE")
    origin = fixture.origin.replace("127.0.0.1", "localhost") if lookalike else fixture.origin
    candidate = {"enabled": cookie, "siteOrigin": fixture.origin, "apiOrigin": api}
    context.add_init_script(f"window.AQER_API_BASE={json.dumps(api + '/api')}; window.AQER_WEB_SESSION={json.dumps(candidate)};")
    page = context.new_page()
    page.goto(origin + "/#login")
    return context, page, origin


def sign_in(page, actor=1):
    page.evaluate("location.hash = 'login'")
    page.locator('[name="contact"]').fill("+96770000000" + str(actor))
    page.locator('[data-web-form="auth-start"] button[type="submit"]').click()
    page.locator('[name="code"]').fill("123456")
    page.locator('[data-web-form="auth-verify"] button[type="submit"]').click()
    page.wait_for_function("account => AqerAuth.accountId() === account", arg=actor)


def call(page, path, options):
    return page.evaluate("""async ({path, options}) => {
        try { return {ok: true, result: await AqerAuth.request(path, options)}; }
        catch (error) { return {ok: false, status: error.status, retry: error.retryAfterSeconds, request: error.requestId}; }
    }""", {"path": path, "options": options})


def suite(browser, fixture, api, width, check):
    context, page, _ = setup(browser, fixture, api, width)
    assert not page.evaluate("AqerApi.webSession")
    assert not any(row["path"] == "/api/auth/me" for row in fixture.calls)
    sign_in(page)
    for path, method in [("/saved-searches/17", "PATCH"), ("/saved-searches/18", "DELETE"), ("/listing-editor-drafts/" + DRAFT, "PUT")]:
        body = {"payload": fixture.draft["payload"], "expected_revision": fixture.draft["revision"]} if method == "PUT" else None
        assert call(page, path, {"authorized": True, "method": method, "body": body})["ok"]
        preflights = [row for row in fixture.calls if row["path"] == "/api" + path and row["method"] == "OPTIONS"]
        assert preflights, (path, method, [(row["method"], row["path"], row["headers"].get("origin")) for row in fixture.calls])
        preflight = preflights[-1]
        assert preflight["headers"]["access-control-request-method"] == method
        assert "authorization" in preflight["headers"]["access-control-request-headers"]
    assert call(page, "/properties?per_page=17", {}) == {"ok": False, "status": 429, "retry": 45, "request": "ab-429"}
    page.reload()
    assert page.evaluate("AqerAuth.accountId()") == 0
    check("bearer-preflights-headers-default-off")
    context.close()

    denied, other, _ = setup(browser, fixture, api, width, cookie=True, lookalike=True)
    assert not other.evaluate("AqerApi.webSession")
    from_index = len(fixture.calls)
    assert other.evaluate("""async api => {
        try { await fetch(api + '/api/saved-searches/17',{method:'PATCH',headers:{Authorization:'Bearer synthetic'}}); return false; }
        catch (error) { return error instanceof TypeError; }
    }""", api)
    assert all(row["method"] != "PATCH" for row in fixture.calls[from_index:])
    check("cors-origin-must-match-exactly")
    denied.close()

    fixture.cookies = True
    context, page, origin = setup(browser, fixture, api, width, cookie=True)
    assert page.evaluate("AqerApi.webSession")
    sign_in(page)
    bridge = [row for row in fixture.calls if row["path"] == "/api/auth/web-session" and row["method"] == "POST"]
    assert len(bridge) == 1 and bridge[0]["headers"]["origin"] == origin
    cookie = next(item for item in context.cookies() if item["name"] == COOKIE)
    assert cookie["httpOnly"] and cookie["secure"] and cookie["sameSite"] == "Strict" and cookie["path"] == "/"
    assert COOKIE not in page.evaluate("document.cookie")
    page.reload()
    page.wait_for_function("AqerAuth.accountId() === 1")
    restored = [row for row in fixture.calls if row["path"] == "/api/auth/me" and row["method"] == "GET"][-1]
    assert "authorization" not in restored["headers"] and COOKIE in restored["headers"]["cookie"]
    check("cookie-bridge-and-reload")

    fixture.csrf_error = True
    options = {"authorized": True, "method": "PATCH", "body": {"name": "اسم ملتزم"}}
    assert call(page, "/saved-searches/17", options)["status"] == 419
    count = len(fixture.calls)
    assert call(page, "/saved-searches/17", options)["status"] == 419
    assert len(fixture.calls) == count
    fixture.csrf_error = False
    assert page.evaluate("AqerAuth.refresh()")["restored"]
    assert call(page, "/saved-searches/17", options)["ok"]
    sent = [row for row in fixture.calls if row["path"] == "/api/saved-searches/17" and row["method"] == "PATCH"][-1]
    assert sent["headers"]["x-aqer-csrf-token"] == PROOF and "authorization" not in sent["headers"]
    check("csrf-revalidate-without-replaying-write")

    page.evaluate("key => location.hash = 'platform/account-draft/' + key", DRAFT)
    editor = page.locator('[data-web-form="platform:listing-save"]')
    expect(editor.locator('[name="floor_number"]')).to_have_value("8")
    editor.locator('[name="title"]').fill("عنوان جديد لدور محفوظ")
    editor.locator('[name="upgrade_listing_input"]').check()
    editor.locator('button[type="submit"]').click()
    page.wait_for_url("**/#platform/listing-status/7705")
    checkpoint = [row for row in fixture.calls if row["path"].endswith(DRAFT) and row["method"] == "PUT"][-1]["body"]
    promoted = [row for row in fixture.calls if row["path"] == "/api/properties/7705" and row["method"] == "POST"][-1]["body"]
    assert checkpoint["property_id"] == 7705 and checkpoint["payload"]["image_order"] == ["property-7706"]
    assert checkpoint["payload"]["fields"]["floor_number"] == "8"
    assert promoted["floor_number"] == "8" and promoted["listing_input_version"] == "9" and promoted["editor_draft_key"] == DRAFT
    assert int(promoted["editor_draft_revision"]) == fixture.draft["revision"]
    check("owned-historic-draft-and-full-promotion")

    page.evaluate("location.hash = 'platform/saved-search/17'")
    repair = page.locator('[data-web-form="platform:repair-search-enums"]')
    repair.locator('[name=farm_crop_type]').select_option("fruit")
    repair.locator('[name=farm_water_source]').select_option("well")
    repair.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("حُفظت الشروط")
    assert fixture.search["filters"] == {"type": "farm", "farm_crop_type": "fruit", "farm_water_source": "well", "spotlight": False}
    check("corrupt-enum-explicit-repair")

    page.evaluate("location.hash = 'server-catalog?types%5B%5D=apartment&types%5B%5D=office&max_price=50000000&governorate=صنعاء'")
    page.get_by_role("button", name="حسّن البحث بالوصف").click()
    page.locator("#smart-text").fill("بدون مصعد")
    page.locator('#smart-form [type=submit]').click()
    page.wait_for_url("**/*has_section_elevator=0*")
    ai = [row["body"] for row in fixture.calls if row["path"] == "/api/ai/search"][-1]
    assert ai["filters"]["max_price"] == 50000000 and ai["filters"]["governorate"] == "صنعاء"
    check("smart-search-keeps-location-budget-and-false")

    page.evaluate("location.hash = 'platform/admin-report-case/31'")
    decision = page.locator('[data-web-form="platform:report-decision"]')
    expect(decision.locator('option[value=ban_listing]')).to_have_count(0)
    expect(page.locator('[data-web-action="platform:evidence/45"]')).to_have_count(0)
    listing_confirmation = page.locator('[data-web-form="platform:confirm-violation/44"]')
    private_confirmation = page.locator('[data-web-form="platform:confirm-violation/45"]')
    expect(listing_confirmation).to_have_count(0)
    expect(private_confirmation).to_have_count(0)
    fixture.can_moderate = fixture.can_read_conversation = True
    page.reload()
    expect(decision.locator('option[value=ban_listing]')).to_have_count(1)
    expect(listing_confirmation).to_have_count(1)
    expect(private_confirmation).to_have_count(0)
    page.locator('[data-web-action="platform:evidence/45"]').click()
    expect(page.locator("#panel")).to_contain_text("دليل خاص مصرح")
    page.keyboard.press("Escape")
    expect(private_confirmation).to_have_count(1)
    private_confirmation.locator("xpath=..").locator("summary").click()
    private_confirmation.locator('[name=severity]').select_option("serious")
    private_confirmation.locator('[name=reason]').fill("سبب اصطناعي لمخالفة راجعها الموظف")
    private_confirmation.locator('[name=confirm]').check()
    private_confirmation.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("تعذّر تأكيد قرار البلاغ")
    private_confirmation.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("سُجّل إثبات المخالفة")
    decisions = [row["body"] for row in fixture.calls
                 if row["path"].endswith("/report-decision") and row["body"].get("action") == "confirm_violation"]
    assert len(decisions) == 2 and decisions[0] == decisions[1]
    assert decisions[0]["case_id"] == 45 and decisions[0]["severity"] == "serious"
    assert set(decisions[0]) == {"action", "case_id", "severity", "reason", "client_key"}
    check("staff-violation-confirmation-keeps-case-and-retry-key")
    decision.locator("xpath=..").locator("summary").click()
    decision.locator('[name=action]').select_option("suspend_listing")
    decision.locator('[name=property_id]').select_option("123")
    decision.locator('[name=reason]').fill("سبب مراجعة اصطناعي")
    decision.locator('[name=expires_at]').fill("2027-01-01T11:00")
    decision.locator('[name=confirm]').check()
    decision.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("سُجّل قرار البلاغ")
    hide = page.locator('[data-web-form="platform:hide-content/46"]')
    hide.locator("xpath=..").locator("summary").click()
    hide.locator('[name=reason]').fill("سبب إخفاء اصطناعي")
    hide.locator('[name=confirm]').check()
    hide.locator('button[type=submit]').click()
    expect(page.locator('details:has([data-web-form="platform:unhide-content/46"]) > summary')).to_be_visible()
    check("staff-permissions-evidence-and-content-receipt")

    page.evaluate("location.hash = 'platform/admin-support-case/52'")
    expect(page.get_by_role("heading", name="اعتراض اصطناعي")).to_be_visible()
    appeal_evidence = page.locator('[data-web-action="platform:appeal-private-message"]')
    expect(appeal_evidence).to_have_count(0)
    fixture.private_appeal_visible = True
    page.reload()
    appeal_evidence.click()
    expect(page.locator("#panel")).to_contain_text("رسالة اصطناعية محل الاعتراض")
    expect(page.locator("#panel")).not_to_contain_text("دليل خاص مصرح")
    page.keyboard.press("Escape")
    check("independent-private-appeal-reads-the-exact-matched-message")

    page.evaluate("location.hash = 'listing-create'")
    editor.locator('[name=title]').fill("إدخال بقي من الجلسة المنتهية")
    editor.locator('[name=images]').set_input_files({"name": "synthetic.png", "mimeType": "image/png", "buffer": b"synthetic"})
    fixture.expire = True
    assert call(page, "/saved-searches", {"authorized": True})["status"] == 401
    assert page.evaluate("AqerAuth.accountId()") == 0
    sign_in(page)
    page.evaluate("location.hash = 'listing-create'")
    page.get_by_role("button", name="استعد المدخلات وراجعها").click()
    expect(editor.locator('[name=title]')).to_have_value("إدخال بقي من الجلسة المنتهية")
    assert editor.locator('[name=images]').evaluate("input => input.files.length") == 1
    check("expired-listing-input-returned-only-after-same-account-login")

    another = context.new_page()
    another.goto(origin + "/#login")
    another.wait_for_function("AqerAuth.accountId() === 1")
    page.evaluate("location.hash = 'login'")
    context.set_offline(True)
    page.locator('[data-web-action="auth-logout"]').click()
    expect(page.locator(".auth-card")).to_contain_text("تعذّر تأكيد إغلاقها")
    another.wait_for_function("AqerAuth.accountId() === 0")
    context.set_offline(False)
    page.reload()
    assert not page.evaluate("AqerAuth.signedIn()")
    expect(page.locator(".auth-card")).to_contain_text("تأكيد تسجيل الخروج")
    page.locator('[data-web-action="auth-finish-logout"]').click()
    expect(page.locator(".auth-card")).to_contain_text("تم تسجيل الخروج")
    fixture.actor = 2
    sign_in(page, 2)
    assert page.evaluate("localStorage.getItem('aqer.web.logout-pending')") is None
    storage = page.evaluate("JSON.stringify([Object.entries(localStorage),Object.entries(sessionStorage)])")
    assert all(value not in storage for value in (SECRET, PROOF, COOKIE, "إدخال بقي"))
    check("offline-logout-reload-and-tab-isolation-without-secrets")
    context.close()

    fixture.registration_terms = "a"
    context, page, _ = setup(browser, fixture, api, width)
    page.evaluate("location.hash = 'register'")
    form = page.locator('[data-web-form="auth-start"]')
    terms = form.locator('[name="terms_accepted"]')
    age = form.locator('[name="age_confirmed"]')
    expect(terms).to_be_visible()
    expect(terms).not_to_be_checked()
    expect(age).not_to_be_checked()
    expect(page.get_by_role("link", name="سياسة الخصوصية")).to_have_attribute("href", api + "/legal/privacy/current")
    form.locator('[name="name"]').fill("حساب تجريبي لاختبار الشروط")
    form.locator('[name="contact"]').fill("+967700000009")
    assert not form.evaluate("form => form.checkValidity()")
    terms.check()
    age.check()
    fixture.registration_terms = "b"
    with page.expect_response(lambda r: r.url.endswith("/api/auth/whatsapp/start") and r.status == 409):
        form.locator('button[type="submit"]').click()
    expect(page.get_by_role("link", name="اتفاقية المستخدم")).to_have_attribute("href", api + "/legal/terms/b")
    expect(terms).not_to_be_checked()
    expect(age).not_to_be_checked()
    expect(form.locator('[name="contact"]')).to_have_value("+967700000009")
    terms.check()
    age.check()
    form.locator('button[type="submit"]').click()
    page.locator('[name="code"]').fill("123456")
    page.locator('[data-web-form="auth-verify"] button[type="submit"]').click()
    page.wait_for_function("AqerAuth.signedIn()")
    expect(page.locator(".account-dashboard")).to_have_attribute("data-account-state", "signed-in")
    assert urlsplit(page.url).fragment == "account"
    check("registration-explicit-consent-and-version-conflict")
    context.close()


class MemberRestrictionFixture(Fixture):
    def __init__(self):
        super().__init__()
        self.automatic_suspension = False
        self.appeal = None
        self.proof_submitted = False

    def user(self, actor):
        result = {**super().user(actor), "account_status": "active"}
        if self.automatic_suspension:
            result.update(temporary_account_suspension_id=62, automatic_account_suspension=True)
        return result

    def reply(self, request, payload):
        method, path = request["method"], request["path"]
        if path == "/api/messages/threads/45/messages":
            assert request["headers"].get("authorization") == SECRET_HEADER(self.actor)
            assert payload["body"] == "نص المحادثة المحفوظ"
            return 403, {"code": "ACCOUNT_MODERATED", "scope": "messaging", "notice_id": 61,
                         "expires_at": "2027-01-10T00:00:00Z"}, {}
        if path == "/api/messages/threads/45":
            return 200, {"data": {"thread": {"title": "محادثة اختبار"}, "messages": []}}, {}
        if path == "/api/support/moderation/61":
            assert request["headers"].get("authorization") == SECRET_HEADER(self.actor)
            return 200, {"data": {"title": "قرار الرسائل", "automatic": True, "scope": "messaging",
                                  "can_request_review": self.appeal is None, "appeal": self.appeal}}, {}
        if path == "/api/support/moderation/61/appeal":
            assert method == "POST" and payload["body"] == "سبب الاعتراض الاصطناعي"
            self.appeal = {"reference": "SUP-61", "status": "open"}
            return 200, {"data": self.appeal}, {}
        if path == "/api/support/moderation/62":
            assert request["headers"].get("authorization") == SECRET_HEADER(self.actor)
            self.automatic_suspension = False
            return 200, {"data": {"title": "قرار الحساب بعد الانتهاء", "automatic": True, "scope": "account",
                                  "active_account_suspension": False, "expired": True}}, {}
        if path == "/api/support/cases/mine":
            return 200, {"data": {"cases": [{"id": 57, "title": "حالة دعم مملوكة للحساب"}]}}, {}
        if path == "/api/finance/account":
            return 200, {"data": {"receivables": [{"id": 63, "reference": "DUE-63"}]}}, {}
        if path == "/api/finance/receivables/63":
            return 200, {"data": {"receivable": {"id": 63, "reference": "DUE-63", "status": "open"},
                                   "payments": [{"id": 64, "reference": "PAY-64",
                                                 "status": "proof_submitted" if self.proof_submitted else "waiting_payment"}]}}, {}
        if path == "/api/finance/payments/mine" and self.automatic_suspension:
            return 403, {"code": "ACCOUNT_PAYMENT_ONLY"}, {}
        if path == "/api/finance/payments/64/proof":
            assert method == "POST" and payload["proof"] == "synthetic"
            self.proof_submitted = True
            return 200, {"data": {"id": 64}}, {}
        if path == "/api/account/deletion-overview":
            return 200, {"data": {"receivables": [{"id": 63, "reference": "DUE-63", "remaining_amount": 20,
                                                   "currency": "YER", "status": "open"}]}}, {}
        return super().reply(request, payload)


def member_restriction_suite(browser, fixture, api, width, check):
    context, page, _ = setup(browser, fixture, api, width)
    sign_in(page)
    page.evaluate("location.hash = 'platform/message/45'")
    form = page.locator('[data-web-form="platform:send-message"]')
    form.locator('[name=body]').fill("نص المحادثة المحفوظ")
    form.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("قيد على إرسال الرسائل")
    expect(form.locator('[name=body]')).to_have_value("نص المحادثة المحفوظ")
    page.get_by_role("link", name="عرض القرار والاعتراض").click()
    expect(page.locator('[data-platform-body]')).to_contain_text("قرار الرسائل")
    expect(page.locator('[data-platform-body]')).to_contain_text("إرسال الرسائل")
    appeal = page.locator('[data-web-form="platform:moderation-appeal"]')
    appeal.locator('[name=body]').fill("سبب الاعتراض الاصطناعي")
    appeal.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-body]')).to_contain_text("SUP-61")
    assert page.evaluate("AqerAuth.accountId()") == 1
    context.close()
    check("scoped-restriction-preserves-input-and-opens-appeal")

    fixture.automatic_suspension = True
    context, page, _ = setup(browser, fixture, api, width)
    sign_in(page)
    card = page.locator('.auth-card')
    expect(card.get_by_role("link", name="عرض القرار والاعتراض")).to_have_attribute("href", "#platform/moderation-notice/62")
    card.get_by_role("link", name="طلباتي لدى الدعم").click()
    expect(page.locator('[data-platform-body]')).to_contain_text("حالة دعم مملوكة للحساب")
    page.evaluate("location.hash = 'account-privacy'")
    expect(page.get_by_role("button", name="حذف الحساب نهائيًا")).to_be_visible()
    page.evaluate("location.hash = 'platform/payment-proof/66-63'")
    expect(page.locator('[data-platform-body]')).to_contain_text("العملية غير موجودة")
    expect(page.locator('[data-web-form="platform:upload-proof"]')).to_have_count(0)
    page.evaluate("location.hash = 'account-privacy'")
    page.get_by_role("link", name="التفاصيل والسداد").click()
    page.get_by_role("link", name="متابعة إثبات السداد · PAY-64").click()
    proof = page.locator('[data-web-form="platform:upload-proof"]')
    proof.locator('[name=proof]').set_input_files({"name": "synthetic.png", "mimeType": "image/png", "buffer": b"synthetic"})
    proof.locator('button[type=submit]').click()
    expect(page.locator('[data-platform-status]')).to_contain_text("أُرسل الإثبات للمراجعة")
    expect(proof).to_have_count(0)
    assert not any(row["path"] == "/api/finance/payments/mine" for row in fixture.calls)
    page.evaluate("location.hash = 'platform/moderation-notice/62'")
    expect(page.locator('[data-platform-body]')).to_contain_text("قرار الحساب بعد الانتهاء")
    expect(page.locator('[data-platform-body]')).to_contain_text("انتهت مدة الإجراء")
    page.wait_for_function("AqerAuth.account()?.automaticSuspensionId === null")
    assert page.evaluate("AqerAuth.signedIn()")
    context.close()
    check("automatic-suspension-keeps-support-erasure-and-protected-debt-proof")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", required=True, type=Path)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    results = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True,
            args=["--no-sandbox", "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        for width in (390, 1280):
            with local_servers() as (fixture, api):
                def check(name):
                    results.append({"width": width, "case": name})
                    print(f"PASS {width} {name}", flush=True)
                suite(browser, fixture, api, width, check)
            with local_servers(MemberRestrictionFixture) as (fixture, api):
                member_restriction_suite(browser, fixture, api, width, check)
        browser.close()
    (args.out / "results.json").write_text(json.dumps(results, indent=2) + "\n")
    print(f"{len(results)}/{len(results)} integration browser cases passed")


if __name__ == "__main__":
    main()
