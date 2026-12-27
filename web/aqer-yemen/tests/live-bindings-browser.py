"""Synthetic route acceptance on desktop and phone, with all external requests blocked.

Run: python web/aqer-yemen/tests/live-bindings-browser.py --out /tmp/aqer-routes
The fixture reuses the existing browser test's public listing. It performs no cloud action.
"""
import argparse
import importlib.util
import json
import sys
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Thread
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

SOURCE = Path(__file__).with_name("browser-acceptance.py")
sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("aqer_browser_fixture", SOURCE)
FIXTURE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(FIXTURE)


class RouteApi(FIXTURE.SyntheticApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.verify_status = 200
        self.favorite = False
        self.smart = "success"
        self.public_offline = False
        self.favorite_pages = False
        self.searches = []
        self.save_search_status = 200

    def handle(self, route):
        request = route.request
        parsed = urlsplit(request.url)
        if f"{parsed.scheme}://{parsed.netloc}" != self.origin or not parsed.path.startswith("/api/"):
            return super().handle(route)
        path = parsed.path[4:]
        custom = path.startswith("/saved-searches") or path in {"/favorites/ids", "/favorites", "/properties/42/favorite", "/messages/threads",
                          "/notifications", "/ai/search", "/listing-editor-drafts", "/developments", "/brokers"}
        if path == "/properties" and self.public_offline:
            self.requests.append({"method": request.method, "path": path, "query": parse_qs(parsed.query)})
            return route.abort("internetdisconnected")
        if not custom:
            return super().handle(route)
        record = {"method": request.method, "path": path, "query": parse_qs(parsed.query)}
        self.requests.append(record)

        def reply(payload, status=200):
            route.fulfill(status=status, content_type="application/json", body=json.dumps(payload),
                          headers={"Cache-Control": "no-store"})

        if path.startswith("/saved-searches") or path in {"/favorites/ids", "/favorites", "/properties/42/favorite", "/messages/threads",
                                                       "/notifications", "/listing-editor-drafts"}:
            assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
        if path.startswith("/saved-searches"):
            if request.method == "GET":
                return reply({"data": self.searches})
            if request.method == "DELETE":
                self.searches = [row for row in self.searches if row["id"] != int(path.split("/")[-1])]
                return reply({"message": "تم حذف البحث المحفوظ."})
            body = request.post_data_json
            record["body"] = body
            if self.save_search_status != 200:
                return reply({"errors": {"name": ["راجع اسم البحث الاصطناعي."]}}, self.save_search_status)
            if request.method == "POST":
                row = {"id": 501, "name": body["name"], "filters": body["filters"],
                       "alert_frequency": body["alert_frequency"], "is_active": True, "matching_count": 1}
                self.searches.append(row)
                return reply({"data": row}, 201)
            row = next(row for row in self.searches if row["id"] == int(path.split("/")[-1]))
            row.update(body)
            return reply({"data": row})
        if path == "/favorites/ids":
            return reply({"data": {"property_ids": [42] if self.favorite else []}})
        if path == "/favorites":
            if self.favorite_pages:
                page = int(parse_qs(parsed.query).get("page", ["1"])[0])
                return reply({"data": [{"property": {**self.listing(41 + page), "title": f"عقار صفحة المفضلة {page}"}}],
                              "meta": {"current_page": page, "last_page": 2, "total": 21}})
            return reply({"data": [{"property": self.listing()}] if self.favorite else [],
                          "meta": {"current_page": 1, "last_page": 1, "total": int(self.favorite)}})
        if path == "/properties/42/favorite":
            if request.method in {"PUT", "DELETE"}:
                self.favorite = request.method == "PUT"
            return reply({"data": {"property_id": 42, "is_favorited": self.favorite}})
        if path == "/messages/threads":
            if record["query"].get("unread_only") == ["1"]:
                return reply({"data": []})
            return reply({"data": [{"id": 71, "title": "محادثة الحساب الاصطناعية", "last_message": {"body": "رسالة من الخادم الاصطناعي"}}]})
        if path == "/notifications":
            return reply({"data": [{"id": 81, "title": "إشعار الحساب الاصطناعي", "body": "تنبيه من الخادم الاصطناعي", "read_at": None}]})
        if path == "/listing-editor-drafts":
            return reply({"data": [], "meta": {"current_page": 1, "last_page": 1, "total": 0}})
        if path == "/developments":
            return reply({"data": [{"id": 51, "name": "مشروع من الخادم الاصطناعي", "governorate": "صنعاء"}]})
        if path == "/brokers":
            return reply({"data": [{"id": 61, "name": "معلن من الخادم الاصطناعي", "governorate": "صنعاء"}],
                          "meta": {"current_page": 1, "last_page": 1, "total": 1}})
        if path == "/ai/search":
            body = request.post_data_json
            record["body"] = body
            assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
            assert body["filters"] == {}
            if self.smart == "error":
                return reply({}, 503)
            filters = {"unrecognized_rule": True} if self.smart == "unsupported" else {
                "types": ["apartment", "villa"], "purpose": "sale", "search": "صنعاء", "max_price": 2000000,
                "has_parking": False, "min_bedrooms": 8, "min_area_m2": 80}
            return reply({"data": {"revision": body["revision"], "filters": filters}})


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True)
    parser.add_argument("--port", type=int, default=8774)
    parser.add_argument("--chromium", default="/usr/bin/chromium")
    args = parser.parse_args()
    output = Path(args.out)
    output.mkdir(parents=True, exist_ok=True)
    origin = f"http://127.0.0.1:{args.port}"

    class QuietStaticHandler(SimpleHTTPRequestHandler):
        def log_message(self, *args):
            pass

    handler = partial(QuietStaticHandler, directory=str(SOURCE.parent.parent / "dist"))
    server = ThreadingHTTPServer(("127.0.0.1", args.port), handler)
    Thread(target=server.serve_forever, daemon=True).start()
    results = []
    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=["--no-sandbox"])
            for name, width, height in [("phone", 390, 844), ("desktop", 1440, 1000)]:
                context = browser.new_context(viewport={"width": width, "height": height}, locale="ar-YE")
                context.add_init_script("window.AQER_API_BASE = " + json.dumps(origin + "/api") + ";")
                api = RouteApi(origin)
                context.route("**/*", api.handle)
                page = context.new_page()
                page.set_default_timeout(6500)
                errors = []
                page.on("pageerror", lambda error: errors.append(str(error)))
                page.goto(origin, wait_until="networkidle")

                def go(route):
                    page.evaluate("route => { if (location.hash === '#' + route) window.aqUI.refresh(); else location.hash = route; }", route)

                def check(label, callback):
                    try:
                        callback()
                        results.append({"viewport": name, "case": label, "passed": True})
                    except Exception as error:
                        results.append({"viewport": name, "case": label, "passed": False, "error": str(error)[:2000]})
                        page.screenshot(path=str(output / f"{name}-{len(results)}-failure.png"), full_page=True)
                    print(("PASS" if results[-1]["passed"] else "FAIL"), name, label, results[-1].get("error", "")[:300], flush=True)

                def home():
                    go("home")
                    expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
                    expect(page.locator("#demo-note")).to_be_hidden()
                    expect(page.locator("#home-feed .android-broker-card, #home-feed .android-card")).to_have_count(0)
                    assert any(r["path"] == "/properties" and r["query"].get("governorate") == ["صنعاء"] for r in api.requests)
                    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")

                def categories():
                    go("categories")
                    expect(page.locator("[data-live-content]")).to_contain_text("منزل القبول الاصطناعي")
                    page.locator("[data-purpose='بيع']").click()
                    page.locator("[data-type='شقق']").click()
                    expect(page.locator("[data-live-content]")).to_contain_text("منزل القبول الاصطناعي")
                    assert any(r["path"] == "/properties" and r["query"].get("type") == ["apartment"]
                               and r["query"].get("purpose") == ["sale"] for r in api.requests)

                def search_and_map():
                    go("search")
                    expect(page.locator(".catalog-filter")).to_be_visible()
                    if not page.locator(".catalog-filter").evaluate("element => element.open"):
                        page.locator(".catalog-filter > summary").click()
                    expect(page.locator("[data-web-form='live-search']")).to_be_visible()
                    page.locator("[name='search']").fill("حدة")
                    page.locator("[name='governorate']").select_option("عدن")
                    page.locator(".catalog-filter .filter-actions button[type='submit']").click()
                    expect(page.locator("[data-live-content]")).to_contain_text("منزل القبول الاصطناعي")
                    page.locator("[data-web-action='live-mode/map']").click()
                    expect(page.locator(".leaflet-container")).to_be_visible()
                    assert any(r["path"] == "/properties" and r["query"].get("search") == ["حدة"]
                               and r["query"].get("governorate") == ["عدن"] for r in api.requests)

                def guest_routes():
                    for route in ["messages", "notifications", "saved", "saved-searches"]:
                        go(route)
                        expect(page.locator("#other-view")).to_contain_text("سجّل الدخول للمتابعة")
                        expect(page.locator("#other-view")).not_to_contain_text("أهلًا بك في معاينة")
                    assert not any(r["path"] in {"/messages/threads", "/notifications", "/favorites", "/saved-searches"} for r in api.requests)

                def guest_favorite():
                    go("server-catalog")
                    page.locator("#other-view [data-web-action='live-saved/42']").click()
                    expect(page.locator("[data-web-form='auth-start']")).to_be_visible()
                    assert not api.favorite
                    assert not page.evaluate("localStorage.getItem('aqer.web.live-saved.1')")

                def login():
                    go("login")
                    page.locator("[name='contact']").fill("+967700000099")
                    page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                    page.locator("[name='code']").fill("123456")
                    page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                    expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")

                def private_routes():
                    go("messages")
                    expect(page.locator("#other-view")).to_contain_text("محادثة الحساب الاصطناعية")
                    unread = page.get_by_role("button", name="غير المقروء فقط")
                    unread.click()
                    expect(unread).to_have_attribute("aria-pressed", "true")
                    expect(page.locator(".inbox-empty")).to_contain_text("ما عندك رسائل غير مقروءة")
                    assert any(r["path"] == "/messages/threads" and r["query"].get("unread_only") == ["1"] for r in api.requests)
                    page.get_by_role("button", name="كل الحالات").click()
                    expect(page.locator("#other-view")).to_contain_text("محادثة الحساب الاصطناعية")
                    go("notifications")
                    expect(page.locator("#other-view")).to_contain_text("إشعار الحساب الاصطناعي")
                    go("admin")
                    expect(page.locator("#other-view")).to_contain_text("حسابك لا يملك صلاحية")
                    assert not any(r["path"].startswith("/admin/") for r in api.requests)

                def favorite():
                    go("server-catalog")
                    button = page.locator("#other-view [data-web-action='live-saved/42']")
                    button.click()
                    expect(button).to_have_attribute("aria-pressed", "true")
                    go("saved")
                    expect(page.locator("#other-view")).to_contain_text("منزل القبول الاصطناعي")
                    go("server-catalog")
                    button = page.locator("#other-view [data-web-action='live-saved/42']")
                    expect(button).to_have_attribute("aria-pressed", "true")
                    button.click()
                    expect(button).to_have_attribute("aria-pressed", "false")
                    assert [r["method"] for r in api.requests if r["path"] == "/properties/42/favorite"] == ["GET", "PUT", "GET", "DELETE"]
                    assert not page.evaluate("localStorage.getItem('aqer.web.live-saved.1')")

                def publications():
                    go("projects")
                    expect(page.locator("#other-view")).to_contain_text("مشروع من الخادم الاصطناعي")
                    go("brokers")
                    expect(page.locator("#other-view")).to_contain_text("معلن من الخادم الاصطناعي")

                def smart():
                    go("home")
                    page.locator("#home [data-smart]:visible, #quick-search:visible").first.click()
                    page.locator("#smart-text").fill("شقة للبيع في صنعاء بأقل من مليوني ريال")
                    api.smart = "error"
                    page.locator("#smart-form button[type='submit']").click()
                    expect(page.locator("[data-smart-status]")).to_contain_text("احتفظنا بوصفك")
                    expect(page.locator("#smart-text")).to_have_value("شقة للبيع في صنعاء بأقل من مليوني ريال")
                    api.smart = "unsupported"
                    page.locator("#smart-form button[type='submit']").click()
                    expect(page.locator("[data-smart-status]")).to_contain_text("غير متاحة")
                    api.smart = "success"
                    page.locator("#smart-form button[type='submit']").click()
                    expect(page.locator("#panel")).not_to_be_visible()
                    expect(page.locator("[data-live-content]")).to_contain_text("منزل القبول الاصطناعي")
                    assert any(r["path"] == "/properties" and r["query"].get("max_price") == ["2000000"]
                               and r["query"].get("types[]") == ["apartment", "villa"]
                               and r["query"].get("has_parking") == ["0"] and r["query"].get("min_bedrooms") == ["8"] for r in api.requests)

                def favorite_paging():
                    api.favorite_pages = True
                    try:
                        go("favorites-account")
                        expect(page.locator("#other-view")).to_contain_text("عقار صفحة المفضلة 1")
                        page.locator("[data-web-action='platform:favorites-next']").click()
                        expect(page.locator("#other-view")).to_contain_text("عقار صفحة المفضلة 2")
                        expect(page.locator("[data-web-action='platform:favorites-next']")).to_have_count(0)
                        page.locator("[data-web-action='platform:favorites-prev']").click()
                        expect(page.locator("#other-view")).to_contain_text("عقار صفحة المفضلة 1")
                        assert any(r["path"] == "/favorites" and r["query"].get("page") == ["2"] for r in api.requests)
                    finally:
                        api.favorite_pages = False

                def advanced_search_save():
                    go("server-catalog?type=apartment&purpose=sale")
                    expect(page.locator(".catalog-filter")).to_be_visible()
                    if not page.locator(".catalog-filter").evaluate("element => element.open"):
                        page.locator(".catalog-filter summary").first.click()
                    page.locator(".catalog-filter details summary").click()
                    page.locator("[name='types'][value='apartment']").check()
                    page.locator("[name='types'][value='villa']").check()
                    page.locator("[name='has_parking']").select_option("0")
                    page.locator("[name='min_bedrooms']").fill("8")
                    page.locator("[name='min_area_m2']").fill("80")
                    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
                    assert page.locator(".catalog-filter").evaluate("element => element.scrollWidth <= element.clientWidth + 2")
                    page.screenshot(path=str(output / f"{name}-advanced-filters.png"), full_page=True)
                    page.locator(".catalog-filter .filter-actions button[type='submit']").click()
                    expect(page.locator("[data-live-content]")).to_contain_text("منزل القبول الاصطناعي")
                    page.locator("[data-web-action='live-save-search']").click()
                    expect(page.locator("[data-web-form='platform:save-account-search']")).to_be_visible()
                    page.locator("[name='name']").fill("بحث القبول المحفوظ")
                    api.save_search_status = 422
                    page.locator("[data-web-form='platform:save-account-search'] button[type='submit']").click()
                    expect(page.locator("[data-platform-status]")).to_contain_text("راجع اسم البحث")
                    expect(page.locator("[name='name']")).to_have_value("بحث القبول المحفوظ")
                    api.save_search_status = 200
                    page.locator("[data-web-form='platform:save-account-search'] button[type='submit']").click()
                    expect(page.locator("#other-view")).to_contain_text("بحث القبول المحفوظ")
                    assert len(api.searches) == 1
                    saved = api.searches[0]
                    assert saved["filters"]["types"] == ["apartment", "villa"]
                    assert saved["filters"]["has_parking"] is False
                    assert saved["filters"]["min_bedrooms"] == 8 and saved["filters"]["min_area_m2"] == 80
                    assert saved["alert_frequency"] == "off" and "sort" not in saved["filters"]
                    assert not page.evaluate("localStorage.getItem('aqer.web.saved-searches')")

                def saved_search_edit_delete():
                    go("saved-searches")
                    page.locator("[data-web-detail='platform/saved-search/501']").click()
                    page.locator("[name='name']").fill("بحث أعيدت تسميته")
                    page.locator("[data-web-form='platform:rename-search'] button[type='submit']").click()
                    expect(page.locator("[data-platform-status]")).to_contain_text("حُفظ اسم البحث")
                    page.locator("[data-web-action='platform:edit-search-filters']").click()
                    expect(page.locator("#other-view")).to_contain_text("تعديل شروط البحث")
                    if not page.locator(".catalog-filter").evaluate("element => element.open"):
                        page.locator(".catalog-filter > summary").click()
                    page.locator("[name='max_price']").fill("4000000")
                    page.locator(".catalog-filter .filter-actions button[type='submit']").click()
                    page.locator("[data-web-action='live-save-search']").click()
                    expect(page.locator("#other-view")).to_contain_text("تحديث البحث")
                    page.locator("[data-web-form='platform:save-account-search'] button[type='submit']").click()
                    expect(page.locator("#other-view")).to_contain_text("بحث أعيدت تسميته")
                    assert api.searches[0]["filters"]["max_price"] == 4000000
                    assert api.searches[0]["filters"]["types"] == ["apartment", "villa"]
                    page.locator("[data-web-detail='platform/saved-search/501']").click()
                    page.locator("[data-web-form='platform:delete-search'] [name='confirm']").check()
                    page.locator("[data-web-form='platform:delete-search'] button[type='submit']").click()
                    expect(page.locator("#other-view")).to_contain_text("لا توجد بحوث محفوظة")
                    assert not api.searches

                def no_legacy_records():
                    for route in ["property/1", "project/1", "broker/1", "thread/listing-1", "record/broker-finance/1"]:
                        go(route)
                        expect(page.locator("#other-view")).to_contain_text("معاينة")
                        expect(page.locator("#other-view")).not_to_contain_text("مرحبًا، أقدر أوضح")
                    go("market")
                    expect(page.locator("#other-view")).to_contain_text("غير متاحة")
                    expect(page.locator("#other-view table")).to_have_count(0)

                def drafts_and_logout():
                    go("services")
                    page.locator("#other-view [data-view='account-drafts']").click()
                    expect(page.get_by_role("heading", name="مسودات حسابك المشتركة")).to_be_visible()
                    assert any(r["path"] == "/listing-editor-drafts" for r in api.requests)
                    go("messages")
                    expect(page.locator("#other-view")).to_contain_text("محادثة الحساب الاصطناعية")
                    page.evaluate("window.aqUI.open('مستند اختبار', '<p>PRIVATE_MODAL_SENTINEL</p>'); window.AqerAuth.action('auth-logout');")
                    expect(page.locator("#panel")).not_to_be_visible()
                    expect(page.locator("#other-view")).not_to_contain_text("محادثة الحساب الاصطناعية")
                    expect(page.locator("#other-view")).to_contain_text("سجّل الدخول للمتابعة")

                check("home uses API and preserves RTL responsive layout", home)
                check("category and purpose strip filters API listings", categories)
                check("search and map share actual API filters", search_and_map)
                check("guest message alert and favorite routes require login", guest_routes)
                check("guest favorite action opens real login", guest_favorite)
                check("synthetic login", login)
                check("account messages alerts and admin permissions", private_routes)
                check("favorite status PUT DELETE and account collection", favorite)
                check("projects and brokers open existing API routes", publications)
                check("smart search retains input on failure and uses server criteria", smart)
                check("favorites paginate beyond the first twenty records", favorite_paging)
                check("advanced filters and account saved search preserve input after 422", advanced_search_save)
                check("saved search rename criteria edit and delete use existing API", saved_search_edit_delete)
                check("legacy fixture routes and price indicators stay unavailable", no_legacy_records)
                check("account drafts route and immediate private DOM logout purge", drafts_and_logout)
                results.append({"viewport": name, "case": "no uncaught JavaScript errors", "passed": not errors, "errors": errors})
                (output / f"{name}-route-requests.json").write_text(json.dumps({"requests": api.requests, "blocked_external": api.blocked}, ensure_ascii=False, indent=2))
                page.screenshot(path=str(output / f"{name}-route-final.png"), full_page=True)
                context.close()

            context = browser.new_context()
            context.add_init_script("window.AQER_PREVIEW=true; window.AQER_API_BASE=" + json.dumps(origin + "/api") + ";")
            api = RouteApi(origin)
            context.route("**/*", api.handle)
            page = context.new_page()
            page.goto(origin, wait_until="networkidle")
            try:
                expect(page.locator("#demo-note")).to_be_visible()
                expect(page.locator("#home-feed")).to_contain_text("المعاينة")
                results.append({"viewport": "explicit-local-preview", "case": "preserved preview is explicitly marked", "passed": True})
            except Exception as error:
                results.append({"viewport": "explicit-local-preview", "case": "preserved preview is explicitly marked", "passed": False, "error": str(error)[:2000]})
            context.close()
            browser.close()
    finally:
        server.shutdown()
        server.server_close()
    (output / "route-results.json").write_text(json.dumps(results, ensure_ascii=False, indent=2))
    for result in results:
        print(("PASS" if result["passed"] else "FAIL"), result["viewport"], result["case"], result.get("error", "")[:300])
    print(json.dumps({"passed": sum(r["passed"] for r in results), "failed": sum(not r["passed"] for r in results), "total": len(results)}))
    raise SystemExit(0 if all(result["passed"] for result in results) else 1)


if __name__ == "__main__":
    main()
