"""Local, synthetic browser acceptance. All non-local network requests are blocked.

Run against the README's static preview with Python Playwright and Chromium.
No application credentials or cloud services are used.
"""
import argparse
import base64
import json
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
            "image_urls": [media + str(i) + "?variant=card" for i in range(1, 13)],
            "images": [{"id": i, "url": media + str(i), "variants": {
                v: media + str(i) + "?variant=" + v for v in ("thumb", "card", "preview", "detail")
            }} for i in range(1, 13)],
        }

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
        self.requests.append({"method": request.method, "path": path, "query": query})

        def reply(payload, status=200, headers=None):
            route.fulfill(status=status, content_type="application/json", body=json.dumps(payload),
                          headers={"Cache-Control": "no-store", **(headers or {})})

        if path.startswith("/auth/"):
            if path.endswith("/start"):
                return reply({"data": {}})
            if path.endswith("/verify"):
                if self.verify_status != 200:
                    return reply({"errors": {"code": ["رمز اصطناعي غير صحيح."]}}, self.verify_status)
                return reply({"data": {"token": "synthetic-browser-acceptance-only", "user": {
                    "id": 9001, "name": "حساب القبول الاصطناعي", "account_status": "active",
                    "roles": [], "permissions": [],
                }}})
            return reply({"data": {}})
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
            return reply({"data": self.listing()}, 201)
        if path == "/properties":
            term = query.get("search", [""])[0]
            if term == "offline":
                return route.abort("internetdisconnected")
            if term == "forbidden":
                return reply({}, 403)
            if term == "limited":
                return reply({}, 429, {"Retry-After": "50"})
            rows = [] if term == "empty" else [self.listing()]
            return reply({"data": rows, "meta": {"total": len(rows), "current_page": 1, "last_page": 1}})
        if path == "/properties/99":
            return reply({}, 404)
        if path == "/properties/42":
            return reply({"data": self.listing()})
        return reply({"data": []})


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
                page.locator("[data-web-form='live-search'] button[type='submit']").click()
                expect(page.locator("[data-live-content='list']")).to_contain_text("منزل القبول الاصطناعي")
                assert any(r["query"].get("search") == ["فيلا test"] and r["query"].get("min_price") == ["100"] for r in api.requests)

            def error_state(term, text):
                go("server-catalog?search=" + term)
                expect(page.locator("[data-live-content='list']")).to_contain_text(text)

            def missing():
                go("live-property/99")
                expect(page.locator("[data-live-content='99']")).to_contain_text("غير متاح حاليًا")

            def auth():
                go("login")
                page.locator("[name='contact']").fill("+967700000099")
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

            def upload():
                go("listing-create")
                expect(page.locator("[name='title']")).to_be_visible()
                values = {"title": "عنوان يحفظ بعد الخطأ", "address": "عنوان اصطناعي", "price": "1000",
                          "description": "وصف اصطناعي", "latitude": "15.3", "longitude": "44.2"}
                editor = page.locator("[data-web-form='platform:listing-save']")
                for key, value in values.items():
                    editor.locator(f"[name='{key}']").fill(value)
                editor.locator("[name='type']").select_option("house")
                editor.locator("[name='governorate']").select_option(label="صنعاء")
                editor.locator("[name='images']").set_input_files({"name": "synthetic.png", "mimeType": "image/png", "buffer": PNG})
                page.locator("[data-web-form='platform:listing-save'] button[type='submit']").click()
                expect(page.locator("[data-platform-status]")).to_contain_text("عنوان الإعلان يحتاج توضيحًا")
                expect(page.locator("[name='title']")).to_have_value(values["title"])
                assert page.locator("[name='images']").evaluate("element => element.files.length") == 1
                assert 'name="images[]"' in api.last_save
                page.screenshot(path=str(output / f"{name}-validation.png"), full_page=True)
                api.save_status = 200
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
                expect(page.locator("[data-platform-body]")).to_contain_text("سجّل الدخول")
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

            check("home RTL and responsive width", home)
            check("public catalog and all twelve detail images", gallery)
            check("search sends normalized query and filters", search)
            check("empty results", lambda: error_state("empty", "لا توجد عقارات"))
            check("403 access denial", lambda: error_state("forbidden", "صلاحية حسابك"))
            check("429 Retry-After", lambda: error_state("limited", "٥٠"))
            check("offline error with retry", lambda: error_state("offline", "أعد المحاولة"))
            check("404 unavailable property", missing)
            check("synthetic OTP rejection and login", auth)
            check("multipart upload and preserved work after 422", upload)
            check("private document and 403 versus 401", documents)
            check("workspace listings second page", paging)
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
