"""Local, synthetic browser acceptance. All non-local network requests are blocked.

Run against the README's static preview with Python Playwright and Chromium.
No application credentials or cloud services are used.
"""
import argparse
import base64
import json
import copy
import re
from email.parser import BytesParser
from email.policy import default as email_policy
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Thread
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright


PNG = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII="
)


class SyntheticApi:
    def __init__(self, origin):
        self.origin = origin
        self.requests = []
        self.blocked = []
        self.save_status = 422
        self.document_status = 200
        self.verify_status = 422
        self.last_save = ""
        self.saved = False
        self.actor = 9001
        self.drafts = {}
        self.draft_owners = {}
        self.expired = set()
        self.draft_offline = False
        self.promotion_drop_responses = 0

    def listing(self, listing_id=42):
        media = self.origin + "/api/property-media/"
        return {
            "id": listing_id, "title": "منزل القبول الاصطناعي", "status": "published",
            "review_status": "approved", "type": "house", "purpose": "sale", "price": 1000000,
            "currency": "YER", "governorate": "صنعاء", "address": "عنوان اصطناعي للاختبار",
            "description": "وصف اصطناعي لا يمثل إعلاناً حقيقياً.", "bedrooms": 3, "bathrooms": 2,
            "area_value": 100, "area_unit": "libna_sanaani", "area_m2": 4444,
            "latitude": 15.369, "longitude": 44.191, "tenure_type": "freehold",
            "can_edit": True, "main_image": media + "1?variant=card",
            "listing_input_version": 9, "floors_count": 2, "units_per_floor": [1, 1],
            "has_parking": False, "building_facade": "east",
            "image_urls": [media + str(i) + "?variant=card" for i in range(1, 13)],
            "images": [{"id": i, "url": media + str(i), "variants": {
                v: media + str(i) + "?variant=" + v for v in ("thumb", "card", "preview", "detail")
            }} for i in range(1, 13)],
        }

    def account(self):
        return {"id": self.actor, "name": "حساب القبول الاصطناعي", "account_status": "active",
                "email": "account-review@example.invalid", "roles": [], "permissions": []}

    def handle(self, route):
        request = route.request
        parsed = urlsplit(request.url)
        if parsed.scheme == "blob":
            return route.continue_()
        if f"{parsed.scheme}://{parsed.netloc}" != self.origin:
            self.blocked.append(request.url)
            return route.abort()
        if not parsed.path.startswith("/api/"):
            return route.continue_()
        path = parsed.path[4:]
        query = parse_qs(parsed.query)
        self.requests.append({"method": request.method, "path": path, "query": query,
                              "authorized": bool(request.headers.get("authorization"))})

        def reply(payload, status=200, headers=None):
            route.fulfill(status=status, content_type="application/json", body=json.dumps(payload),
                          headers={"Cache-Control": "no-store", **(headers or {})})

        if path.startswith("/auth/"):
            if path.endswith("/start"):
                return reply({"data": {}})
            if path.endswith("/verify"):
                if self.verify_status != 200:
                    return reply({"errors": {"code": ["رمز اصطناعي غير صحيح."]}}, self.verify_status)
                return reply({"data": {"token": "synthetic-browser-acceptance-only", "user": self.account()}})
            if path.endswith("/me"):
                return reply({"data": {"user": self.account()}})
            return reply({"data": {}})
        if path == "/favorites/ids":
            return reply({"data": []})
        if path == "/favorites":
            return reply({"data": [], "meta": {"current_page": 1, "last_page": 1, "total": 0}})
        if path == "/properties/visible":
            return reply({"data": {"property_ids": [42] if "42" in query.get("ids[]", []) else []}})
        if path == "/account/deletion-overview":
            return reply({"data": {"receivables": [], "page": 1, "last_page": 1}})
        if path == "/notification-preferences":
            return reply({"data": {"messages": True}})
        if path.startswith("/listing-editor-drafts"):
            assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
            if self.draft_offline and request.method != "GET":
                return route.abort("internetdisconnected")
            if path == "/listing-editor-drafts":
                return reply({"data": [value for key, value in self.drafts.items()
                                       if self.draft_owners[key] == self.actor and key not in self.expired],
                              "meta": {"current_page": 1, "last_page": 1}})
            match = re.fullmatch(r"/listing-editor-drafts/([a-f0-9-]{36})(?:/images/([a-f0-9-]{36}))?", path)
            assert match, path
            key, image_key = match.groups()
            if key in self.expired:
                return reply({"message": "انتهت المسودة"}, 410)
            row = self.drafts.get(key)
            if row and self.draft_owners[key] != self.actor:
                return reply({}, 404)
            if image_key:
                if not row:
                    return reply({}, 404)
                if request.method == "GET":
                    if not any(image["key"] == image_key for image in row["images"]):
                        return reply({}, 404)
                    return route.fulfill(status=200, content_type="image/png", body=PNG,
                                         headers={"Cache-Control": "private, no-store"})
                if request.method == "DELETE":
                    body = request.post_data_json
                    if body["expected_revision"] != row["revision"]:
                        return reply({"code": "draft_revision_conflict"}, 409)
                    row["images"] = [image for image in row["images"] if image["key"] != image_key]
                else:
                    fields = self.multipart(request)
                    assert "image" in fields
                    if int(fields["expected_revision"]) != row["revision"]:
                        return reply({"code": "draft_revision_conflict"}, 409)
                    if len(row["images"]) >= 12:
                        return reply({"errors": {"image": ["يمكن رفع 12 صورة على الأكثر"]}}, 422)
                    assert image_key in row["payload"]["image_order"]
                    url = self.origin + "/api" + path
                    row["images"].append({"key": image_key, "url": url, "status": "complete",
                                          "variants": {"card": url + "?variant=card"}})
                row["revision"] += 1
                return reply({"data": row})
            if request.method == "GET":
                return reply({"data": row}) if row else reply({}, 404)
            assert request.method == "PUT", request.method
            body = request.post_data_json
            assert len(body["payload"].get("image_order", [])) <= 12
            if body["expected_revision"] != (row["revision"] if row else 0):
                return reply({"code": "draft_revision_conflict"}, 409)
            row = {"key": key, "revision": (row["revision"] if row else 0) + 1,
                   "property_id": body.get("property_id", row.get("property_id") if row else None),
                   "payload": copy.deepcopy(body["payload"]), "images": row["images"] if row else [],
                   "title": body["payload"].get("fields", {}).get("title", ""), "progress": 25,
                   "first_saved_at": "2026-12-10T00:00:00Z", "updated_at": "2026-12-10T00:00:00Z"}
            self.drafts[key] = row
            self.draft_owners[key] = self.actor
            return reply({"data": row})
        if path.startswith("/property-media/"):
            return route.fulfill(status=200, content_type="image/png", body=PNG,
                                 headers={"Cache-Control": "public, max-age=60"})
        if path.startswith("/listing-documents/"):
            assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
            if self.document_status != 200:
                return reply({}, self.document_status)
            return route.fulfill(status=200, content_type="image/png", body=PNG,
                                 headers={"Cache-Control": "private, no-store"})
        if path.endswith("/proof-documents"):
            return reply({"data": [{"id": 31, "original_name": "مستند اصطناعي"}]})
        if path == "/properties/mine/list":
            number = int(query.get("page", ["1"])[0])
            return reply({"data": [{**self.listing(), "title": f"إعلان الصفحة {number}"}],
                          "meta": {"current_page": number, "last_page": 2, "total": 26}})
        if path == "/properties" and request.method == "POST":
            self.last_save = request.post_data_buffer.decode("utf-8", errors="replace")
            if self.save_status != 200:
                return reply({"errors": {"title": ["عنوان الإعلان يحتاج توضيحًا."]}}, self.save_status)
            self.saved = True
            fields = self.multipart(request)
            if fields.get("editor_draft_key"):
                row = self.drafts[fields["editor_draft_key"]]
                assert int(fields["editor_draft_revision"]) == row["revision"]
                row["property_id"] = 42
                row["revision"] += 1
                aliases = {image["key"]: "property-" + str(index + 1) for index, image in enumerate(row["images"])}
                row["payload"]["promoted_image_keys"] = aliases
                row["payload"]["image_order"] = [aliases.get(key, key) for key in row["payload"]["image_order"]]
                row["images"] = []
            if self.promotion_drop_responses:
                self.promotion_drop_responses -= 1
                return route.abort("internetdisconnected")
            return reply({"data": self.listing()}, 201)
        if path == "/properties":
            term = query.get("search", [""])[0]
            if term == "offline":
                return route.abort("internetdisconnected")
            if term == "forbidden":
                return reply({}, 403)
            if term == "limited":
                return reply({}, 429, {"Retry-After": "50"})
            home_types = query.get("types[]", query.get("type", [])) if query.get("per_page") == ["6"] else []
            rows = [] if term == "empty" or (home_types and "house" not in home_types) else [self.listing()]
            meta = {"total": len(rows), "current_page": 1, "last_page": 1}
            if query.get("representation") == ["markers"]:
                meta["map_contract"] = 1
            return reply({"data": rows, "meta": meta})
        if path == "/properties/99":
            return reply({}, 404)
        if path == "/properties/42":
            return reply({"data": self.listing()})
        return reply({"data": []})

    @staticmethod
    def multipart(request):
        content = ("Content-Type: " + request.headers["content-type"] + "\r\nMIME-Version: 1.0\r\n\r\n").encode() + request.post_data_buffer
        message = BytesParser(policy=email_policy).parsebytes(content)
        return {part.get_param("name", header="content-disposition"): part.get_payload(decode=True).decode("utf-8", errors="replace")
                for part in message.iter_parts()}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--url", default="http://127.0.0.1:8765")
    parser.add_argument("--out", required=True)
    parser.add_argument("--chromium", default="/usr/bin/chromium")
    parser.add_argument("--serve", action="store_true", help="Start an isolated static preview in this test process")
    args = parser.parse_args()
    origin = args.url.rstrip("/")
    if urlsplit(origin).hostname not in {"localhost", "127.0.0.1", "::1"}:
        raise SystemExit("Only a local preview is allowed.")
    output = Path(args.out)
    output.mkdir(parents=True, exist_ok=True)
    results = []
    server = None
    if args.serve:
        class QuietStaticHandler(SimpleHTTPRequestHandler):
            def log_message(self, *args):
                pass
        handler = partial(QuietStaticHandler, directory=str(Path(__file__).resolve().parent.parent / "dist"))
        server = ThreadingHTTPServer((urlsplit(origin).hostname, urlsplit(origin).port or 80), handler)
        Thread(target=server.serve_forever, daemon=True).start()

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True,
                                             args=["--no-sandbox"])
        for name, width, height in [("phone", 390, 844), ("desktop", 1440, 1000)]:
            context = browser.new_context(viewport={"width": width, "height": height}, locale="ar-YE")
            context.add_init_script("window.AQER_API_BASE = " + json.dumps(origin + "/api") + ";")
            api = SyntheticApi(origin)
            context.route("**/*", api.handle)
            page = context.new_page()
            page.on("dialog", lambda dialog: dialog.accept())
            page.set_default_timeout(6000)
            js_errors = []
            page.on("pageerror", lambda error: js_errors.append(str(error)))
            page.goto(origin, wait_until="networkidle")

            def go(route):
                # Follow the public hash router, including catalog query parameters.
                page.evaluate("route => { location.hash = route; }", route)

            def check(label, function):
                try:
                    function()
                    results.append({"viewport": name, "case": label, "passed": True})
                except Exception as error:
                    results.append({"viewport": name, "case": label, "passed": False,
                                    "error": str(error)[:2000]})
                    page.screenshot(path=str(output / f"{name}-failure-{len(results)}.png"), full_page=True)

            def home():
                expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
                assert page.locator("html").get_attribute("dir") == "rtl"
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
                page.screenshot(path=str(output / f"{name}-home.png"), full_page=True)

            def phone_home_filters():
                types = page.locator("#home-types")
                expect(page.locator("#home-feed .home-directory")).to_be_hidden()
                villa = types.get_by_role("button", name="فلل")
                house = types.get_by_role("button", name="منازل")
                villa.click()
                expect(villa).to_have_attribute("aria-pressed", "true")
                expect(page.locator("#home-uat-feed")).to_have_attribute("data-home-state", "empty")
                expect(page.locator("#home-uat-feed").get_by_role("button", name="تغيير المنطقة")).to_be_visible()
                house.click()
                expect(house).to_have_attribute("aria-pressed", "true")
                expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
                assert any(r["path"] == "/properties" and r["query"].get("types[]") == ["house", "villa"]
                           and r["query"].get("governorate") == ["صنعاء"] and not r["authorized"] for r in api.requests)
                field = page.get_by_role("searchbox", name="ابحث عن عقار أو منطقة")
                field.fill("صنعاء")
                field.press("Enter")
                expect(page.locator("[data-live-content='list']")).to_contain_text("منزل القبول الاصطناعي")
                assert urlsplit(page.url).fragment.startswith("server-catalog?")
                assert any(r["path"] == "/properties" and r["query"].get("search") == ["صنعاء"]
                           and r["query"].get("types[]") == ["house", "villa"] for r in api.requests)
                go("home")
                villa.click()
                house.click()
                expect(house).to_have_attribute("aria-pressed", "false")
                expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")

            def phone_creation_menu():
                go("home")
                nav = page.locator("#bottom-nav")
                menu = nav.locator(".nav-create")
                summary = menu.locator("summary")
                summary.click()
                expect(menu.get_by_role("link", name="تعبئة يدوي")).to_be_visible()
                page.keyboard.press("Escape")
                expect(menu.get_by_role("link", name="تعبئة يدوي")).to_be_hidden()
                for label, target in [("تعبئة يدوي", "listing-create"), ("ذكاء اصطناعي", "listing-create-assisted")]:
                    summary.click()
                    menu.get_by_role("link", name=label).click()
                    expect(page.locator("#other-view")).to_contain_text("سجّل الدخول للمتابعة")
                    assert urlsplit(page.url).fragment == target
                    go("home")
                    expect(summary).to_be_visible()

            def phone_assisted_editor():
                go("home")
                menu = page.locator("#bottom-nav .nav-create")
                menu.locator("summary").click()
                menu.get_by_role("link", name="ذكاء اصطناعي").click()
                expect(page.locator("[data-listing-assistant][open]")).to_be_visible()
                go("home")
                menu.locator("summary").click()
                menu.get_by_role("link", name="تعبئة يدوي").click()
                expect(page.locator("[data-listing-assistant]")).to_be_visible()
                expect(page.locator("[data-listing-assistant][open]")).to_have_count(0)
                go("account")

            def gallery():
                go("server-catalog")
                expect(page.locator("[data-live-content='list']")).to_contain_text("منزل القبول الاصطناعي")
                page.locator("[data-live-content='list'] .live-card a[data-web-detail='live-property/42']").first.click()
                expect(page.locator(".live-thumbnails button")).to_have_count(12)
                expect(page.locator(".live-photo-stage img")).to_have_attribute("src", origin + "/api/property-media/1?variant=detail")
                page.locator("[data-web-action='live-photo/42/11']").click()
                expect(page.locator(".live-photo-stage img")).to_have_attribute("src", origin + "/api/property-media/12?variant=detail")
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
                page.screenshot(path=str(output / f"{name}-gallery.png"), full_page=True)

            def search():
                go("server-catalog")
                page.locator(".catalog-filter").evaluate("element => element.open = true")
                page.locator("[name='search']").fill("فيلا TEST")
                page.locator("[name='min_price']").fill("100")
                page.locator(".catalog-filter .filter-actions button[type='submit']").click()
                expect(page.locator("[data-live-content='list']")).to_contain_text("منزل القبول الاصطناعي")
                assert any(r["query"].get("search") == ["فيلا test"] and r["query"].get("min_price") == ["100"] for r in api.requests)

            def error_state(term, text):
                go("server-catalog?search=" + term)
                expect(page.locator("[data-live-content='list']")).to_contain_text(text)

            def missing():
                go("live-property/99")
                expect(page.locator("[data-live-content='99']")).to_contain_text("غير متاح حاليًا")

            def account_guest():
                go("account")
                account = page.locator(".account-dashboard")
                expect(account).to_have_attribute("data-account-state", "guest")
                expect(account.locator(".account-panel h2")).to_have_text(["تصفّح العقارات"])
                expect(account.get_by_role("link", name="المفضلة")).to_have_attribute("href", "#favorites-account")
                expect(account.get_by_role("link", name="تسجيل الدخول أو إنشاء حساب")).to_have_attribute("href", "#login")
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")

            def account_signed_in():
                go("register")
                account = page.locator(".account-dashboard")
                expect(account).to_have_attribute("data-account-state", "signed-in")
                assert urlsplit(page.url).fragment == "account"
                expect(account.locator(".account-panel h2")).to_have_text([
                    "تصفّح العقارات", "الحساب والتفضيلات", "الخدمات والدعم",
                ])
                expect(account.locator(".account-link strong")).to_have_text([
                    "البحث الذكي", "المفضلة", "شوهد مؤخرًا", "الملف الشخصي", "الأمان والخصوصية",
                    "تفضيلات الإشعارات", "المظهر", "مدفوعاتي", "المساعدة والدعم",
                ])
                expect(account.locator(".account-profile-caption")).to_have_text("account-review@example.invalid")
                expect(account.get_by_text("السياسات والمعلومات القانونية")).to_have_count(0)
                expect(account.get_by_role("button", name="تسجيل الخروج")).to_be_visible()
                first, second = [account.locator(".account-panel").nth(index).bounding_box() for index in (0, 1)]
                assert (first["x"] > second["x"]) if name == "desktop" else (first["y"] < second["y"])
                theme = page.locator("html").get_attribute("data-theme")
                for mode in ("light", "dark"):
                    page.evaluate("theme => { document.documentElement.dataset.theme = theme; }", mode)
                    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
                    colors = account.locator(".account-panel-rows").first.evaluate("""element => [
                        getComputedStyle(element).backgroundColor,
                        getComputedStyle(element.querySelector('.account-link')).color,
                    ]""")
                    assert colors[0] == ("rgb(25, 42, 53)" if mode == "dark" else "rgb(255, 255, 255)")
                    assert colors[1] != colors[0]
                    page.screenshot(path=str(output / f"{name}-account-{mode}.png"), full_page=True)
                page.evaluate("theme => { document.documentElement.dataset.theme = theme; }", theme)

            def account_destinations():
                account = page.locator(".account-dashboard")
                go("account")
                account.get_by_role("button", name="البحث الذكي").click()
                expect(page.locator("#panel #smart-text")).to_be_visible()
                page.locator("#close-panel").click()
                for label, route, content in [
                    ("المفضلة", "favorites-account", "لا توجد إعلانات متاحة في مفضلة حسابك."),
                    ("شوهد مؤخرًا", "recent", "منزل القبول الاصطناعي"),
                    ("الملف الشخصي", "account-profile", "احفظ البيانات"),
                    ("الأمان والخصوصية", "account-privacy", "الحسابات المحظورة"),
                    ("تفضيلات الإشعارات", "notification-preferences", "احفظ التفضيلات"),
                    ("المظهر", "appearance", "احفظ المظهر"),
                    ("مدفوعاتي", "payments-live", "لا توجد مدفوعات مسجّلة في حسابك."),
                    ("المساعدة والدعم", "help-assistant", "كيف نساعدك؟"),
                ]:
                    go("account")
                    account.get_by_role("link", name=label).click()
                    expect(page.locator("#other-view").get_by_text(content, exact=True).first).to_be_visible()
                    assert urlsplit(page.url).fragment == route
                    expect(page.locator("#other-view").get_by_text("تعذّر فتح الصفحة", exact=True)).to_have_count(0)

            def auth():
                go("login")
                contact = page.locator("[name='contact']")
                expect(contact).to_have_attribute("type", "tel")
                expect(page.locator(".auth-whatsapp-mark")).to_be_visible()
                assert page.locator(".auth-whatsapp-mark").evaluate(
                    "element => getComputedStyle(element).maskImage.includes('/assets/whatsapp.svg')"
                )
                contact.focus()
                assert contact.evaluate("""input => {
                    const field = input.closest('.auth-phone-box');
                    return getComputedStyle(input).outlineStyle === 'none'
                        && parseFloat(getComputedStyle(field).borderRadius) >= 12
                        && getComputedStyle(field).boxShadow !== 'none';
                }""")
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
                page.screenshot(path=str(output / f"{name}-auth.png"), full_page=True)
                theme = page.locator("html").get_attribute("data-theme")
                page.evaluate("document.documentElement.dataset.theme = 'dark'")
                assert contact.evaluate("el => getComputedStyle(el).backgroundColor === 'rgba(0, 0, 0, 0)'")
                page.screenshot(path=str(output / f"{name}-auth-dark.png"), full_page=True)
                page.evaluate("""theme => {
                    if (theme === null) delete document.documentElement.dataset.theme;
                    else document.documentElement.dataset.theme = theme;
                }""", theme)
                page.locator("[data-web-action='auth-method/email']").click()
                expect(contact).to_have_attribute("type", "email")
                expect(page.locator("[data-web-action='auth-method/email']")).to_have_attribute("aria-pressed", "true")
                expect(page.get_by_role("button", name="إرسال رمز البريد")).to_be_visible()
                expect(page.get_by_role("link", name="متابعة التصفح")).to_have_attribute("href", "#home")
                page.locator("[data-web-action='auth-method/whatsapp']").click()
                contact.fill("+967700000099")
                page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                expect(page.locator("[name='code']")).to_be_visible()
                page.locator("[name='code']").fill("123456")
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                expect(page.locator(".auth-feedback")).to_contain_text("الرمز غير صحيح")
                api.verify_status = 200
                page.locator("[name='code']").fill("123456")
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")
                assert page.evaluate("window.AqerAuth.signedIn()")

            def advance_to(step):
                next_step = page.locator("[data-listing-next]")
                progress = page.locator("[data-listing-progress]")
                current = int(progress.inner_text().split("/")[0])
                for target in range(current + 1, step + 1):
                    next_step.click()
                    expect(progress).to_have_text(f"{target}/4")

            def fill_new_listing(title, filename):
                go("listing-create")
                editor = page.locator("[data-web-form='platform:listing-save']")
                editor.locator("[name='title']").fill(title)
                editor.locator("[name='purpose']").select_option("sale")
                editor.locator("[name='type']").select_option("house")
                editor.locator("[name='tenure_type']").select_option("freehold")
                advance_to(2)
                for key, value in {"address": "عنوان اصطناعي", "governorate": "صنعاء", "latitude": "15.3", "longitude": "44.2"}.items():
                    editor.locator(f"[name='{key}']").fill(value)
                advance_to(3)
                for key, value in {"area_value": "100", "bedrooms": "3", "bathrooms": "2", "description": "وصف اصطناعي"}.items():
                    editor.locator(f"[name='{key}']").fill(value)
                editor.locator("[name='area_unit']").select_option("sqm")
                editor.locator("[name='has_parking']").select_option("0")
                editor.locator("[name='building_facade']").select_option("east")
                editor.locator("[data-listing-step='specifications'] summary").click()
                editor.locator("[name='floors_count']").fill("2")
                editor.locator("[name='units_per_floor']").fill("1,1")
                editor.locator("[name='images']").set_input_files({"name": filename, "mimeType": "image/png", "buffer": PNG})
                advance_to(4)
                editor.locator("[name='price']").fill("1000")
                editor.locator("[name='currency']").select_option("YER")
                return editor

            def upload():
                title = "عنوان يحفظ بعد الخطأ"
                fill_new_listing(title, "synthetic.png")
                page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                expect(page.locator("[data-platform-status]")).to_contain_text("عنوان الإعلان يحتاج توضيحًا")
                expect(page.locator("[name='title']")).to_have_value(title)
                assert page.locator("[name='images']").evaluate("element => element.files.length") == 1
                assert 'name="editor_draft_key"' in api.last_save
                assert 'name="images[]"' not in api.last_save
                assert any(request["method"] == "POST" and "/images/" in request["path"] for request in api.requests)
                page.screenshot(path=str(output / f"{name}-validation.png"), full_page=True)
                api.save_status = 200
                advance_to(4)
                page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                expect(page.locator("[data-platform-page='platform/listing-status/42']")).to_contain_text("منزل القبول الاصطناعي")
                assert api.saved

            def documents():
                go("platform/listing-status/42")
                selector = "[data-web-action='platform:view-proof/31']"
                expect(page.locator(selector)).to_be_visible()
                page.locator(selector).click()
                expect(page.locator("#panel .admin-secure-media")).to_be_visible()
                assert page.locator("#panel .admin-secure-media").get_attribute("src").startswith("blob:")
                page.locator("#close-panel").click()
                api.document_status = 403
                page.locator(selector).click()
                expect(page.locator("[data-platform-status]")).to_contain_text("صلاحية حسابك")
                assert page.evaluate("window.AqerAuth.signedIn()")
                api.document_status = 401
                page.locator(selector).click()
                expect(page.locator("#other-view")).to_contain_text("سجّل الدخول")
                assert not page.evaluate("window.AqerAuth.signedIn()")

            def paging():
                # A new synthetic login after the document's expired session.
                go("login")
                page.locator("[name='contact']").fill("+967700000099")
                page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                page.locator("[name='code']").fill("123456")
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")
                go("account-listings")
                expect(page.locator("[data-platform-body]")).to_contain_text("إعلان الصفحة 1")
                page.locator("[data-web-action='platform:listings-next']").click()
                expect(page.locator("[data-platform-body]")).to_contain_text("إعلان الصفحة 2")
                assert any(r["path"] == "/properties/mine/list" and r["query"].get("view") == ["workspace"]
                           and r["query"].get("page") == ["2"] for r in api.requests)
                expect(page.locator(".account-listing-row .account-photo")).to_have_attribute("src", re.compile(r"^blob:"))
                assert any(r["path"] == "/property-media/1" and r["authorized"] for r in api.requests)

            draft_key = None

            def empty_replacement():
                fixture_key = "55555555-5555-4555-8555-555555555555"
                api.drafts[fixture_key] = {"key": fixture_key, "revision": 4, "property_id": 42,
                    "title": "مسودة مرتبطة مصورة", "progress": 100, "images": [],
                    "payload": {"editor_version": 11, "draft_kind": "saved", "media_version": 1,
                                "type": "house", "purpose": "sale", "currency": "YER",
                                "fields": {"title": "مسودة مرتبطة مصورة"},
                                "image_order": ["property-" + str(i) for i in range(1, 13)]}}
                api.draft_owners[fixture_key] = api.actor
                go("platform/account-draft/" + fixture_key)
                expect(page.locator("[name='title']")).to_have_value("مسودة مرتبطة مصورة")
                advance_to(3)
                page.locator("[name='replace_images']").check()
                advance_to(4)
                writes_before = len([row for row in api.requests if row["method"] in ("PUT", "POST", "DELETE")])
                page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                expect(page.locator("[data-platform-status]")).to_contain_text("اختر الصور البديلة")
                assert api.drafts[fixture_key]["revision"] == 4
                assert len(api.drafts[fixture_key]["payload"]["image_order"]) == 12
                assert writes_before == len([row for row in api.requests if row["method"] in ("PUT", "POST", "DELETE")])

            def capacity_replacement():
                fixture_key = "66666666-6666-4666-8666-666666666666"
                keys = [f"{index + 20:08d}-1111-4111-8111-111111111111" for index in range(12)]
                api.drafts[fixture_key] = {"key": fixture_key, "revision": 4, "property_id": 42,
                    "title": "اثنتا عشرة صورة محفوظة", "progress": 100,
                    "images": [{"key": key, "url": origin + "/api/listing-editor-drafts/" + fixture_key + "/images/" + key} for key in keys],
                    "payload": {"editor_version": 11, "draft_kind": "saved", "media_version": 1,
                                "type": "house", "purpose": "sale", "currency": "YER",
                                "fields": {"title": "اثنتا عشرة صورة محفوظة"}, "image_order": keys}}
                api.draft_owners[fixture_key] = api.actor
                go("platform/account-draft/" + fixture_key)
                expect(page.locator("[name='title']")).to_have_value("اثنتا عشرة صورة محفوظة")
                advance_to(3)
                page.locator("[name='images']").set_input_files({"name": "replacement.png", "mimeType": "image/png", "buffer": PNG})
                page.locator(f"[data-draft-remove='{keys[0]}']").click()
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("لا تتسع المسودة")
                page.locator("[data-draft-op='restart']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("تحتاج الصور المحفوظة")
                assert page.evaluate("location.hash.split('/').at(-1)") == fixture_key
                assert len(api.drafts[fixture_key]["images"]) == 12
                page.locator("[name='replace_images']").check()
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("لا تتسع المسودة")
                assert len(api.drafts[fixture_key]["images"]) == 12
                assert api.drafts[fixture_key]["revision"] == 4
                page.locator("[data-draft-op='restart']").click()
                page.wait_for_function("previous => location.hash.startsWith('#platform/account-draft/') && location.hash.split('/').at(-1) !== previous && document.querySelector('[data-draft-photos] img')?.src.startsWith('blob:')", arg=fixture_key)
                fork = api.drafts[page.evaluate("location.hash.split('/').at(-1)")]
                assert fork["property_id"] == 42
                assert len(fork["images"]) == 1
                assert len(api.drafts[fixture_key]["images"]) == 12
                assert not any(row["method"] == "DELETE" and fixture_key in row["path"] for row in api.requests)

            def shared_draft():
                nonlocal draft_key
                go("listing-create")
                editor = page.locator("[data-web-form='platform:listing-save']")
                editor.locator("[name='title']").fill("مسودة مشتركة اصطناعية")
                editor.locator("[name='images']").set_input_files({"name": "partial.png", "mimeType": "image/png", "buffer": PNG})
                editor.locator("[name='proof_documents']").set_input_files({"name": "proof.png", "mimeType": "image/png", "buffer": PNG})
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("حُفظت مسودة الحساب")
                draft_key = next(key for key, row in api.drafts.items() if row["title"] == "مسودة مشتركة اصطناعية")
                assert api.drafts[draft_key]["revision"] == 2
                assert api.drafts[draft_key]["payload"]["proof_needs_reselection"] is True
                go("account-drafts")
                expect(page.locator("[data-platform-body]")).to_contain_text("مسودة مشتركة اصطناعية")
                page.locator(f"[data-web-detail='platform/account-draft/{draft_key}']").click()
                expect(page.locator("[name='title']")).to_have_value("مسودة مشتركة اصطناعية")
                expect(page.locator("[data-draft-photos] img")).to_have_attribute("src", re.compile(r"^blob:"))
                expect(page.locator("[data-draft-feedback]")).to_contain_text("أعد اختيار المستندات")
                assert page.locator("[name='proof_documents']").evaluate("element => element.files.length") == 0

            def offline_draft():
                page.locator("[name='title']").fill("تعديل أثناء ضعف الشبكة")
                page.locator("[name='images']").set_input_files({"name": "offline.png", "mimeType": "image/png", "buffer": PNG})
                api.draft_offline = True
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("تعذّر")
                expect(page.locator("[name='title']")).to_have_value("تعديل أثناء ضعف الشبكة")
                assert page.locator("[name='images']").evaluate("element => element.files.length") == 1
                api.draft_offline = False
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("حُفظت مسودة الحساب")
                assert api.drafts[draft_key]["title"] == "تعديل أثناء ضعف الشبكة"
                assert len(api.drafts[draft_key]["images"]) == 2

            def draft_conflict():
                api.drafts[draft_key]["revision"] += 1
                api.drafts[draft_key]["title"] = "تعديل الجهاز الآخر"
                api.drafts[draft_key]["payload"]["fields"]["title"] = "تعديل الجهاز الآخر"
                api.drafts[draft_key]["payload"]["checkpoint_key"] = "99999999-9999-4999-8999-999999999999"
                page.locator("[name='title']").fill("إدخال محلي يجب ألا يضيع")
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-resolution]")).to_be_visible()
                expect(page.locator("[name='title']")).to_have_value("إدخال محلي يجب ألا يضيع")
                assert api.drafts[draft_key]["title"] == "تعديل الجهاز الآخر"
                page.locator("[data-draft-op='inspect']").click()
                expect(page.locator("[data-draft-latest]")).to_contain_text("تعديل الجهاز الآخر")
                expect(page.locator("[name='title']")).to_have_value("إدخال محلي يجب ألا يضيع")
                page.locator("[data-draft-op='restore']").click()
                expect(page.locator("[name='title']")).to_have_value("تعديل الجهاز الآخر")

            def draft_expiry():
                nonlocal draft_key
                api.expired.add(draft_key)
                page.locator("[name='title']").fill("نسخة مستقلة بعد انتهاء المسودة")
                page.locator("[name='images']").set_input_files({"name": "fresh.png", "mimeType": "image/png", "buffer": PNG})
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("انتهت مدة المسودة")
                expect(page.locator("[name='title']")).to_have_value("نسخة مستقلة بعد انتهاء المسودة")
                page.locator("[data-draft-op='restart']").click()
                expect(page.locator("[name='title']")).to_have_value("نسخة مستقلة بعد انتهاء المسودة")
                page.wait_for_function("previous => location.hash.startsWith('#platform/account-draft/') && location.hash.split('/').at(-1) !== previous && document.querySelector('[data-draft-photos] img')?.src.startsWith('blob:')", arg=draft_key)
                new_key = page.evaluate("location.hash.split('/').at(-1)")
                assert new_key != draft_key
                assert api.drafts[new_key]["property_id"] is None
                assert len(api.drafts[new_key]["images"]) == 1
                draft_key = new_key

            def failed_expiry_fork():
                for retry in ("manual", "regular"):
                    fixture_key = "77777777-7777-4777-8777-" + ("777777777777" if retry == "manual" else "888888888888")
                    title = "نسخة مستقلة بعد تعثر " + retry
                    api.drafts[fixture_key] = {"key": fixture_key, "revision": 3, "property_id": 42,
                        "title": title, "progress": 100, "images": [],
                        "payload": {"editor_version": 11, "draft_kind": "saved", "media_version": 1,
                                    "type": "house", "purpose": "sale", "currency": "YER",
                                    "fields": {"title": title}, "image_order": []}}
                    api.draft_owners[fixture_key] = api.actor
                    go("platform/account-draft/" + fixture_key)
                    expect(page.locator("[name='title']")).to_have_value(title)
                    api.expired.add(fixture_key)
                    page.locator("[data-draft-op='save']").click()
                    expect(page.locator("[data-draft-feedback]")).to_contain_text("انتهت مدة المسودة")
                    api.draft_offline = True
                    page.locator("[data-draft-op='restart']").click()
                    expect(page.locator("[data-draft-feedback]")).to_contain_text("تعذّر")
                    assert page.evaluate("location.hash.split('/').at(-1)") == fixture_key
                    property_writes = len([r for r in api.requests if r["method"] == "POST" and r["path"].startswith("/properties")])
                    api.draft_offline = False
                    if retry == "manual":
                        page.locator("[data-draft-op='save']").click()
                    else:
                        advance_to(4)
                        page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                    page.wait_for_function("old => location.hash.startsWith('#platform/account-draft/') && location.hash.split('/').at(-1) !== old", arg=fixture_key)
                    expect(page.locator("[name='title']")).to_have_value(title)
                    new_key = page.evaluate("location.hash.split('/').at(-1)")
                    assert api.drafts[new_key]["property_id"] is None
                    assert api.drafts[fixture_key]["property_id"] == 42
                    assert property_writes == len([r for r in api.requests if r["method"] == "POST" and r["path"].startswith("/properties")])

            def repeated_lost_promotion():
                title = "ترقية صورتها لا تتكرر"
                editor = fill_new_listing(title, "promoted.png")
                api.save_status = 200
                api.promotion_drop_responses = 2
                for remaining in (1, 0):
                    page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                    expect(page.locator("[data-platform-status]")).to_contain_text("تعذّر")
                    assert api.promotion_drop_responses == remaining
                    assert editor.locator("[name='images']").evaluate("e => e.files.length") == 1
                key = next(key for key, row in api.drafts.items() if row["title"] == title)
                page.locator("[data-draft-op='save']").click()
                expect(page.locator("[data-draft-feedback]")).to_contain_text("حُفظت مسودة الحساب")
                assert api.drafts[key]["payload"]["image_order"] == ["property-1"]
                assert len([r for r in api.requests if r["method"] == "POST" and key + "/images/" in r["path"]]) == 1

            def account_switch():
                go("account-listings")
                expect(page.locator(".account-listing-row .account-photo")).to_have_attribute("src", re.compile(r"^blob:"))
                page.evaluate("window.previousAccountPhoto = document.querySelector('.account-listing-row .account-photo')")
                go("platform/listing-status/42")
                api.document_status = 200
                page.locator("[data-web-action='platform:view-proof/31']").click()
                expect(page.locator("#panel .admin-secure-media")).to_be_visible()
                page.evaluate("window.AqerAuth.action('auth-logout')")
                expect(page.locator("#panel")).not_to_be_visible()
                assert page.evaluate("!window.previousAccountPhoto.getAttribute('src')")
                api.actor = 9002
                go("login")
                page.locator("[name='contact']").fill("+967700000088")
                page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                page.locator("[name='code']").fill("123456")
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")
                assert page.evaluate("window.AqerAuth.accountId()") == 9002
                go("account-drafts")
                expect(page.locator("[data-platform-body]")).to_contain_text("لا توجد نتائج")
                assert "نسخة مستقلة بعد انتهاء المسودة" not in page.locator("#other-view").inner_text()
                go("platform/account-draft/" + draft_key)
                expect(page.locator("#other-view")).to_contain_text("غير متاح")

            def secure_reload():
                assert page.evaluate("JSON.stringify([localStorage, sessionStorage]).includes('synthetic-browser-acceptance-only')") is False
                result = page.evaluate("window.AqerAuth.refresh()")
                assert result["restored"] is True
                page.reload(wait_until="networkidle")
                assert page.evaluate("window.AqerAuth.signedIn()") is False
                expect(page.locator("#other-view")).to_contain_text("سجّل الدخول")
                assert page.evaluate("JSON.stringify([localStorage, sessionStorage]).includes('نسخة مستقلة بعد انتهاء المسودة')") is False

            check("home RTL and responsive width", home)
            if name == "phone":
                check("mobile home carries selected types into browse and search", phone_home_filters)
                check("mobile listing choices use the existing guest login gate", phone_creation_menu)
            check("public catalog and all twelve detail images", gallery)
            check("search sends normalized query and filters", search)
            check("empty results", lambda: error_state("empty", "لا توجد عقارات"))
            check("403 access denial", lambda: error_state("forbidden", "صلاحية حسابك"))
            check("429 Retry-After", lambda: error_state("limited", "50"))
            check("offline error with retry", lambda: error_state("offline", "أعد المحاولة"))
            check("404 unavailable property", missing)
            check("account guest browse, theme and entry routes", account_guest)
            check("synthetic OTP rejection and login", auth)
            check("account signed-in grouping, themes and registration link replacement", account_signed_in)
            check("every account option opens functional content or a specific empty state", account_destinations)
            if name == "phone":
                check("mobile manual and assisted choices open the same authorized editor", phone_assisted_editor)
            check("multipart upload and preserved work after 422", upload)
            check("private document and 403 versus 401", documents)
            check("workspace listings second page", paging)
            check("empty replacement cannot write a checkpoint or delete current property photos", empty_replacement)
            check("full draft replacement requires safe separate copy and preserves original photos", capacity_replacement)
            check("shared partial draft restores fields, private photo and proof reselection", shared_draft)
            check("offline checkpoint retains fields and selected file then retries", offline_draft)
            check("draft conflict preserves local work and requires explicit reviewed restore", draft_conflict)
            check("expired draft creates an explicit independent copy with reselected media", draft_expiry)
            check("failed expired-draft copy retries cannot write to the old property", failed_expiry_fork)
            check("two lost promotion responses never duplicate the selected image", repeated_lost_promotion)
            check("account switch purges private photo and document and isolates drafts", account_switch)
            check("safe memory-session refresh and reload without persisted credentials", secure_reload)
            results.append({"viewport": name, "case": "no uncaught JavaScript errors", "passed": not js_errors, "errors": js_errors})
            (output / f"{name}-requests.json").write_text(json.dumps({"requests": api.requests, "blocked_external": api.blocked},
                                                                     ensure_ascii=False, indent=2))
            context.close()
        browser.close()
    (output / "browser-results.json").write_text(json.dumps(results, ensure_ascii=False, indent=2))
    if server:
        server.shutdown()
        server.server_close()
    for result in results:
        print(("PASS" if result["passed"] else "FAIL"), result["viewport"], result["case"], result.get("error", "")[:300])
    print(json.dumps({"passed": sum(r["passed"] for r in results), "failed": sum(not r["passed"] for r in results),
                      "total": len(results)}))
    raise SystemExit(0 if all(result["passed"] for result in results) else 1)


if __name__ == "__main__":
    main()
