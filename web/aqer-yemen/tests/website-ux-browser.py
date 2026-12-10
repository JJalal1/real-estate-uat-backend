"""Targeted site UI regressions and matched local cold-open measurements."""

import argparse
import importlib.util
import json
import sys
from contextlib import contextmanager
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from statistics import median
from threading import Thread
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
SITE = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location(
    "aqer_live_fixtures", Path(__file__).with_name("live-bindings-browser.py")
)
FIXTURES = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(FIXTURES)


class QuietHandler(SimpleHTTPRequestHandler):
    def log_message(self, *_args):
        pass


@contextmanager
def serve(site):
    handler = partial(QuietHandler, directory=str(site / "dist"))
    server = ThreadingHTTPServer(("127.0.0.1", 0), handler)
    Thread(target=server.serve_forever, daemon=True).start()
    try:
        yield f"http://127.0.0.1:{server.server_port}"
    finally:
        server.shutdown()
        server.server_close()


class UxApi(FIXTURES.RouteApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.role = None
        self.tile_error = True
        self.tile_requests = 0
        self.leaflet_error = False
        self.hold_checkpoint = False
        self.checkpoint_request = None
        self.reject_listing = False
        self.cover_id = 2
        self.offer_cover_variant = True
        self.thumbnail_error = False

    def listing(self, listing_id=42):
        data = super().listing(listing_id)
        data["main_image"] = f"{self.origin}/api/property-media/{self.cover_id}?variant=card"
        if not self.offer_cover_variant:
            next(row for row in data["images"] if row["id"] == self.cover_id)["variants"].pop("thumb")
        return data

    def handle(self, route):
        request = route.request
        url = urlsplit(request.url)
        if url.hostname == "tile.openstreetmap.org":
            self.tile_requests += 1
            if self.tile_error:
                return route.abort("failed")
            return route.fulfill(content_type="image/png", body=FIXTURES.FIXTURE.PNG)
        if f"{url.scheme}://{url.netloc}" != self.origin:
            return super().handle(route)
        address = url.path
        if self.leaflet_error and address == "/vendor/leaflet/leaflet.js":
            return route.abort("failed")
        if self.thumbnail_error and address.startswith("/api/property-media/") and url.query == "variant=thumb":
            return route.abort("failed")
        if self.role and address in {"/api/auth/whatsapp/verify", "/api/auth/me"}:
            user = {
                "id": self.actor, "name": "حساب الدعم الاصطناعي",
                "account_status": "active", "roles": [self.role], "permissions": [],
            }
            return route.fulfill(json={"data": {
                "user": user, "token": "synthetic-browser-acceptance-only",
            }})
        if address == "/api/admin/workspace/dashboard":
            return route.fulfill(json={"data": {"counts": {"inbox": 1}}})
        if self.hold_checkpoint and request.method == "PUT" and address.startswith("/api/listing-editor-drafts/"):
            self.hold_checkpoint = False
            self.checkpoint_request = route
            return None
        if self.reject_listing and request.method == "POST" and address == "/api/properties/42":
            return route.fulfill(status=422, json={"errors": {
                "title": ["راجع العنوان الاصطناعي."],
                "address": ["راجع عنوان الموقع الاصطناعي."],
            }})
        return super().handle(route)

    def complete_checkpoint(self):
        assert self.checkpoint_request is not None
        pending = self.checkpoint_request
        self.checkpoint_request = None
        return super().handle(pending)


def make_context(browser, origin, width, height, api):
    context = browser.new_context(
        viewport={"width": width, "height": height}, locale="ar-YE", service_workers="block"
    )
    context.route("**/*", api.handle)
    context.add_init_script("window.AQER_API_BASE=" + json.dumps(origin + "/api"))
    return context


def go(page, origin, fragment):
    page.goto(f"{origin}/#{fragment}", wait_until="domcontentloaded")


def login(page, origin, account_name="حساب القبول الاصطناعي"):
    go(page, origin, "login")
    page.locator("[name='contact']").fill("+967700000099")
    page.locator("[data-web-form='auth-start'] button").click()
    page.locator("[name='code']").fill("123456")
    page.locator("[data-web-form='auth-verify'] button").click()
    expect(page.locator(".auth-card")).to_contain_text(account_name)


def support_header(page, api):
    api.role = "support_agent"
    login(page, api.origin, "حساب الدعم الاصطناعي")
    go(page, api.origin, "admin-support")
    search = page.locator(".admin-search > summary")
    identity = page.locator(".admin-identity")
    expect(search).to_have_accessible_name("انتقل إلى صفحة")
    expect(identity).to_have_accessible_name("حسابي، حساب الدعم الاصطناعي")
    expect(identity.locator("img")).to_be_visible()
    for control in (search, identity):
        box = control.bounding_box()
        assert box is not None
        if page.viewport_size["width"] == 320:
            assert box["width"] >= 44 and box["height"] >= 44, box
    search.focus()
    page.keyboard.press("Enter")
    field = page.get_by_role("searchbox", name="ابحث في أقسام الإدارة")
    expect(field).to_be_focused()
    popup = page.locator(".admin-search-popup").bounding_box()
    assert popup["x"] >= 0 and popup["x"] + popup["width"] <= page.viewport_size["width"]
    page.keyboard.press("Escape")
    expect(search).to_be_focused()
    expect(field).to_be_hidden()
    identity.click()
    expect(page.locator('[data-platform-page="admin-account"]')).to_be_visible()


def map_retry(page, api):
    go(page, api.origin, "server-catalog?type=house&mode=map")
    notice = page.locator(".map-feedback")
    pin = page.locator(".leaflet-marker-icon").first
    expect(notice).to_contain_text("تعذّر تحميل خلفية الخريطة")
    expect(pin).to_be_visible()
    expect(page.locator(".live-map-list")).to_contain_text("منزل القبول الاصطناعي")
    previous_pin = pin.element_handle()
    previous_requests = api.tile_requests
    api.tile_error = False
    notice.get_by_role("button", name="إعادة المحاولة").click()
    expect(notice).to_be_hidden()
    expect(page.locator(".leaflet-tile-loaded").first).to_be_visible()
    assert previous_pin.evaluate("node=>node.isConnected")
    assert api.tile_requests > previous_requests


def map_list(page, api):
    go(page, api.origin, "server-catalog?type=house&mode=map")
    notice = page.locator(".map-feedback")
    expect(notice).to_contain_text("تعذّر تحميل خلفية الخريطة")
    api.public_offline = True
    previous_requests = len([r for r in api.requests if r["path"] == "/properties"])
    notice.get_by_role("button", name="عرض القائمة").click()
    expect(page.locator(".live-list-mode")).to_contain_text("منزل القبول الاصطناعي")
    page.wait_for_function(
        "url => document.querySelector('.live-card-media img')?.currentSrc === url",
        arg=f"{api.origin}/api/property-media/2?variant=thumb",
    )
    assert "type=house" in page.url and "mode=list" in page.url
    assert len([r for r in api.requests if r["path"] == "/properties"]) == previous_requests


def map_library_retry(page, api):
    api.leaflet_error = True
    go(page, api.origin, "server-catalog?type=house&mode=map")
    expect(page.locator(".map-feedback")).to_contain_text("تعذّر تحميل الخريطة الآن")
    expect(page.locator(".live-map-list")).to_contain_text("منزل القبول الاصطناعي")
    api.leaflet_error = False
    api.tile_error = False
    page.locator(".map-feedback").get_by_role("button", name="إعادة المحاولة").click()
    expect(page.locator(".leaflet-tile-loaded").first).to_be_visible()


def draft_feedback(page, api):
    login(page, api.origin)
    go(page, api.origin, "listing-create")
    title = page.locator("[name='title']")
    title.fill("مسودة مراجعة اصطناعية")
    feedback = page.locator("[data-draft-feedback]")
    expect(feedback).to_have_attribute("data-state", "dirty")
    expect(feedback).to_contain_text("لم تُحفظ")
    api.hold_checkpoint = True
    save = page.locator('[data-draft-op="save"]')
    save.click()
    expect(feedback).to_have_attribute("data-state", "saving")
    expect(save).to_have_attribute("aria-disabled", "true")
    api.complete_checkpoint()
    expect(feedback).to_contain_text("حُفظت مسودة الحساب")
    expect(feedback).to_have_attribute("data-state", "saved")
    expect(save).to_be_enabled()
    title.fill("مسودة مراجعة معدّلة")
    expect(feedback).to_have_attribute("data-state", "dirty")


def editor_feedback(page, api):
    login(page, api.origin)
    api.reject_listing = True
    go(page, api.origin, "platform/listing-edit/42")
    title = page.locator("[name='title']")
    address = page.locator("[name='address']")
    title.fill("عنوان المراجعة الاصطناعي")
    page.locator('[data-web-form="platform:listing-save"] button[type="submit"]').click()
    expect(page.locator("#listing-save-feedback")).to_contain_text("راجع العنوان الاصطناعي.")
    expect(title).to_be_focused()
    expect(title).to_have_accessible_description("راجع العنوان الاصطناعي.")
    expect(address).to_have_accessible_description("راجع عنوان الموقع الاصطناعي.")
    title.fill("عنوان مصحّح")
    expect(title).not_to_have_attribute("aria-invalid", "true")
    expect(address).to_have_attribute("aria-invalid", "true")
    expect(title).to_have_value("عنوان مصحّح")


def home_assets(page, api):
    go(page, api.origin, "home")
    expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
    page.evaluate("document.fonts.ready")
    resources = page.evaluate("performance.getEntriesByType('resource').map(r=>new URL(r.name).pathname)")
    assert "/assets/Cairo-Regular.woff2" in resources
    assert not any(path.endswith(".woff") for path in resources)
    if page.viewport_size["width"] < 900:
        assert "/assets/photos/sanaa-house.webp" not in resources
    else:
        assert "/assets/photos/sanaa-house.webp" in resources
        assert "/assets/home-smart-assistant.webp" not in resources


def card_cover_fallback(page, api):
    api.offer_cover_variant = False
    go(page, api.origin, "server-catalog?type=house&mode=list")
    expect(page.locator(".live-card-media img").first).to_have_attribute(
        "src", f"{api.origin}/api/property-media/2?variant=card"
    )

def card_cover_resolution(page, api):
    go(page, api.origin, "server-catalog?type=house&mode=list")
    page.wait_for_function(
        "url => document.querySelector('.live-card-media img')?.currentSrc === url",
        arg=f"{api.origin}/api/property-media/2?variant=card",
    )


def failed_thumbnail(page, api):
    api.thumbnail_error = True
    go(page, api.origin, "server-catalog?type=house&mode=list")
    page.wait_for_function(
        "url => document.querySelector('.live-card-media img')?.currentSrc === url",
        arg=f"{api.origin}/api/property-media/2?variant=card",
    )
    expect(page.locator('.live-card-media source[data-live-thumbnail]')).to_have_count(0)


def focused_checks(browser, origin, out):
    cases = [
        ("support-header-phone", 320, 680, support_header),
        ("support-header-desktop", 1280, 820, support_header),
        ("tile-retry", 768, 1024, map_retry),
        ("map-list-retains-results", 320, 680, map_list),
        ("map-library-retry", 390, 844, map_library_retry),
        ("draft-saving-status", 320, 680, draft_feedback),
        ("listing-field-feedback-phone", 320, 680, editor_feedback),
        ("listing-field-feedback-desktop", 1280, 820, editor_feedback),
        ("phone-assets", 320, 680, home_assets),
        ("desktop-assets", 1280, 820, home_assets),
        ("no-thumbnail-keeps-cover", 390, 844, card_cover_fallback),
        ("desktop-list-keeps-card-resolution", 1280, 820, card_cover_resolution),
        ("failed-thumbnail-uses-same-card-cover", 390, 844, failed_thumbnail),
    ]
    results = []
    for name, width, height, case in cases:
        api = UxApi(origin)
        context = make_context(browser, origin, width, height, api)
        page = context.new_page()
        page.set_default_timeout(5500)
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        try:
            case(page, api)
            assert not errors, errors
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            results.append({"name": name, "passed": True})
            print("PASS", name, flush=True)
        except Exception as error:
            page.screenshot(path=str(out / (name + ".png")))
            results.append({"name": name, "passed": False, "error": str(error)})
            print("FAIL", name, str(error)[:400], flush=True)
        finally:
            context.close()
    (out / "ux-results.json").write_text(json.dumps(results, ensure_ascii=False, indent=2))
    passed = sum(row["passed"] for row in results)
    print(f"{passed}/{len(cases)} focused cases passed", flush=True)
    return passed == len(cases)


def sample(browser, origin, site, width, height):
    context = make_context(browser, origin, width, height, UxApi(origin))
    try:
        page = context.new_page()
        page.goto(origin, wait_until="networkidle")
        expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
        page.evaluate("document.fonts.ready")
        data = page.evaluate("""() => ({
          fcp: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
          files: [...new Set(performance.getEntriesByType('resource').map(x=>new URL(x.name))
            .filter(x=>x.origin===location.origin && !x.pathname.startsWith('/api/'))
            .map(x=>x.pathname.slice(1)))]
        })""")
        files = [site / "dist" / name for name in data["files"]]
        data["static_bytes"] = sum(file.stat().st_size for file in files)
        data["font_bytes"] = sum(file.stat().st_size for file in files if file.suffix in {".woff", ".woff2"})
        data["resource_count"] = len(files)
        return data
    finally:
        context.close()


def compare(browser, baseline, baseline_origin, origin, out):
    trials = []
    sources = [(baseline, baseline_origin, "baseline"), (SITE, origin, "candidate")]
    for width, height in ((320, 680), (1280, 820)):
        for index in range(5):
            for site, host, label in sources[::(-1 if index % 2 else 1)]:
                trials.append({
                    "viewport": width, "variant": label,
                    **sample(browser, host, site, width, height),
                })
    (out / "cold-open-samples.json").write_text(json.dumps(trials, indent=2))
    for width in (320, 1280):
        for _, _, label in sources:
            rows = [row for row in trials if row["viewport"] == width and row["variant"] == label]
            summary = {
                k: median(row[k] for row in rows if row[k] is not None)
                for k in ("static_bytes", "font_bytes", "resource_count", "fcp")
                if any(row[k] is not None for row in rows)
            }
            print(width, label, json.dumps(summary), flush=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", required=True, type=Path)
    parser.add_argument("--baseline", type=Path, help="Measure this baseline against the current site")
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as playwright, serve(SITE) as origin:
        browser = playwright.chromium.launch(
            executable_path=args.chromium, headless=True,
            args=["--no-sandbox", "--disable-background-networking", "--no-proxy-server"],
        )
        print(f"Chromium {browser.version}", flush=True)
        try:
            if args.baseline:
                with serve(args.baseline.resolve()) as baseline_origin:
                    compare(browser, args.baseline.resolve(), baseline_origin, origin, args.out)
                return True
            return focused_checks(browser, origin, args.out)
        finally:
            browser.close()


if __name__ == "__main__":
    raise SystemExit(0 if main() else 1)
