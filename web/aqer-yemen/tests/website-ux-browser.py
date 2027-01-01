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
from urllib.parse import parse_qs, urlsplit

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
        self.viewport_test = False
        self.viewport_requests = []
        self.viewport_fail = False
        self.empty_home = False
        self.held_home = None
        self.policy_required = False
        self.policy_accepted = False
        self.policy_requests = []
        self.fail_draft = False
        self.inbox_hold = None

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
        if self.policy_required and address in ("/api/account/ugc-policy", "/api/account/ugc-policy/accept"):
            policy = {"id":"a" * 64, "version":"synthetic-1",
                      "terms_url":"https://example.test/terms", "rules_url":"https://example.test/rules"}
            self.policy_requests.append(request.method)
            if request.method == "POST":
                assert request.post_data_json == {"policy_id":policy["id"], "accepted":True}
                self.policy_accepted = True
            return route.fulfill(json={"data":{"policy":policy, "accepted":self.policy_accepted}})
        if self.fail_draft and request.method == "PUT" and address.startswith("/api/listing-editor-drafts/"):
            self.fail_draft = False
            return route.abort("internetdisconnected")
        if self.inbox_hold is True and address == "/api/messages/threads":
            self.inbox_hold = route
            return None
        if self.leaflet_error and address == "/vendor/leaflet/leaflet.js":
            return route.abort("failed")
        if self.thumbnail_error and address.startswith("/api/property-media/") and url.query == "variant=thumb":
            return route.abort("failed")
        if self.held_home is True and address == "/api/properties":
            self.held_home = route
            return None
        if self.empty_home and address == "/api/properties" and "representation" not in parse_qs(url.query):
            return route.fulfill(json={"data": [], "meta": {"total": 0}}, headers={"Cache-Control": "no-store"})
        if self.viewport_test and address == "/api/properties":
            query = parse_qs(url.query)
            if query.get("representation") == ["markers"]:
                self.viewport_requests.append(query)
                assert request.headers.get("authorization") is None
                assert request.headers.get("cookie") is None
                if self.viewport_fail:
                    self.viewport_fail = False
                    return route.fulfill(status=503, json={})
                rows = []
                for listing_id in (42, 43):
                    listing = self.listing(listing_id)
                    if not float(query["view_south"][0]) <= listing["latitude"] <= float(query["view_north"][0]):
                        continue
                    if not float(query["view_west"][0]) <= listing["longitude"] <= float(query["view_east"][0]):
                        continue
                    pin = {key: listing[key] for key in ("id", "title", "status", "purpose", "type", "price",
                          "currency", "latitude", "longitude", "main_image")}
                    if listing_id == 43:
                        pin["title"] = "عقار ثان في النطاق"
                    rows.append(pin)
                return route.fulfill(json={"data": rows, "meta": {"current_page": 1, "last_page": 1, "total": len(rows), "map_contract": 1}},
                                     headers={"Cache-Control": "no-store", "X-Aqer-Map-Contract": "1"})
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


def login(page, origin, account_name="حساب القبول الاصطناعي", destination=None):
    go(page, origin, "login")
    page.locator("[name='contact']").fill("+967700000099")
    page.locator("[data-web-form='auth-start'] button").click()
    page.locator("[name='code']").fill("123456")
    page.locator("[data-web-form='auth-verify'] button").click()
    if destination:
        expect(page).to_have_url(f"{origin}/#{destination}")
        expect(page.locator(".admin-identity")).to_have_accessible_name(f"حسابي، {account_name}")
    else:
        expect(page.locator(".auth-card")).to_contain_text(account_name)


def support_header(page, api):
    api.role = "support_agent"
    login(page, api.origin, "حساب الدعم الاصطناعي", destination="admin-support")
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
    expect(page.locator(".live-map-list")).to_contain_text("منزل القبول الاصطناعي")
    api.public_offline = True
    previous_requests = len([r for r in api.requests if r["path"] == "/properties"])
    notice.get_by_role("button", name="عرض القائمة").click()
    expect(page.locator(".live-list-mode")).to_contain_text("منزل القبول الاصطناعي")
    page.wait_for_function(
        "url => document.querySelector('.live-card-media img')?.currentSrc === url",
        arg=f"{api.origin}/api/property-media/2?variant=thumb",
    )
    assert "type=house" in page.url and "mode=list" in page.url
    expect(page.locator("[data-live-content]")).to_contain_text("هذه آخر إعلانات ظهرت في الخريطة")
    assert len([r for r in api.requests if r["path"] == "/properties"]) == previous_requests + 1


def map_library_retry(page, api):
    api.leaflet_error = True
    go(page, api.origin, "server-catalog?type=house&mode=map")
    expect(page.locator(".map-feedback")).to_contain_text("تعذّر تحميل الخريطة الآن")
    expect(page.locator(".map-feedback").get_by_role("button", name="عرض القائمة")).to_be_visible()
    api.leaflet_error = False
    api.tile_error = False
    page.locator(".map-feedback").get_by_role("button", name="إعادة المحاولة").click()
    expect(page.locator(".leaflet-tile-loaded").first).to_be_visible()
    expect(page.locator(".live-map-list")).to_contain_text("منزل القبول الاصطناعي")


def live_viewport(page, api):
    api.viewport_test = True
    api.tile_error = False
    page.add_init_script("""window.gpsPrompts = 0;
      Object.defineProperty(navigator.geolocation, 'getCurrentPosition', {
        value: (_, rejected) => { window.gpsPrompts++; rejected({code: 1}); }
      });""")
    go(page, api.origin, "server-catalog?type=house&purpose=sale&mode=map")
    expect(page.locator(".live-map-list")).to_contain_text("عقار ثان في النطاق")
    expect(page.locator(".leaflet-marker-icon")).to_have_count(1)
    assert page.evaluate("window.gpsPrompts") == 0
    page.get_by_role("button", name="حدّد موقعي").click()
    expect(page.locator("[data-map-location-status]")).to_contain_text("لم تسمح")
    assert page.evaluate("window.gpsPrompts") == 1
    assert not any(row["path"].startswith("/property-media/") for row in api.requests)
    assert len(api.viewport_requests) == 1
    camera = api.viewport_requests[0]

    api.viewport_fail = True
    page.locator(".leaflet-control-zoom-in").evaluate("(button) => { button.click(); button.click(); button.click(); }")
    expect(page.locator("[data-map-status]")).to_contain_text("تعذّر جلب")
    assert len(api.viewport_requests) == 2
    moved = api.viewport_requests[-1]
    assert moved["view_west"] != camera["view_west"]
    assert moved["type"] == ["house"] and moved["purpose"] == ["sale"]
    page.get_by_role("button", name="أعد جلب الإعلانات").click()
    expect(page.locator("[data-map-retry]")).to_be_hidden()
    expect(page.locator("[data-map-status]")).not_to_contain_text("جارٍ جلب")
    assert len(api.viewport_requests) == 3 and api.viewport_requests[-1] == moved

    # Return to the global list with its original filters and working details.
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    page.locator(".catalog-more summary").click()
    page.locator('[data-web-action="live-mode/list"]').click()
    expect(page.locator(".live-list-mode")).to_contain_text("منزل القبول الاصطناعي")
    assert "type=house" in page.url and "purpose=sale" in page.url
    page.locator('.live-list-mode [href="#live-property/42"]').first.click()
    expect(page.locator("[data-live-content='42']")).to_contain_text("وصف اصطناعي")


def map_account_switch(page, api):
    api.tile_error = False
    page.add_init_script("""(() => {
      const network = window.fetch;
      window.fetch = (url, options) => {
        if (!String(url).includes('representation=markers') || !window.delayViewport) return network(url, options);
        window.delayViewport = false;
        options.signal.addEventListener('abort', () => { window.abortedViewport = true; });
        return new Promise(resolve => {
          window.releaseViewport = () => resolve(new Response(JSON.stringify({
            data: [{id:42, title:'استجابة من الجلسة السابقة', status:'published', purpose:'sale', type:'house',
                    latitude:15.36, longitude:44.19, price:100, currency:'YER'}],
            meta:{map_contract:1, total:1, current_page:1, last_page:1},
          })));
        });
      };
    })()""")
    login(page, api.origin)
    first_actor = page.evaluate("window.AqerAuth.accountId()")
    go(page, api.origin, "server-catalog?type=house&mode=map")
    results = page.locator(".live-map-list")
    expect(results).to_contain_text("منزل القبول الاصطناعي")
    page.evaluate("window.delayViewport = true")
    page.locator(".leaflet-control-zoom-in").click()
    page.wait_for_function("typeof window.releaseViewport === 'function'")
    page.evaluate('window.AqerAuth.action("auth-logout")')
    assert page.evaluate("window.AqerAuth.accountId()") == 0
    assert page.evaluate("window.abortedViewport") is True
    page.evaluate("window.releaseViewport()")
    expect(results).to_contain_text("منزل القبول الاصطناعي")
    expect(results).not_to_contain_text("استجابة من الجلسة السابقة")
    api.actor = first_actor + 1
    login(page, api.origin)
    assert page.evaluate("window.AqerAuth.accountId()") == api.actor
    go(page, api.origin, "server-catalog?type=house&mode=map")
    expect(results).to_contain_text("منزل القبول الاصطناعي")
    expect(results).not_to_contain_text("استجابة من الجلسة السابقة")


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
    # The page enters the saving state before the asynchronous request reaches
    # the route interceptor. Release only after the fixture holds that request.
    for _ in range(50):
        if api.checkpoint_request is not None:
            break
        page.wait_for_timeout(20)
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
    for step in range(2, 5):
        page.locator("[data-listing-next]").click()
        expect(page.locator("[data-listing-progress]")).to_have_text(f"{step}/4")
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
    assert "/assets/photos/sanaa-house.webp" not in resources
    assert "/assets/home-smart-assistant.webp" in resources
    assert not any(path.startswith("/admin-") and path != "/admin-console.js" for path in resources)
    assert "/web-account-drafts.js" not in resources
    assert "/web-voice.js" not in resources
    assert not any("/vendor/leaflet/" in path for path in resources)
    expect(page.get_by_role("searchbox", name="ابحث عن عقار أو منطقة")).to_be_visible()
    expect(page.locator("#home-types [data-home-type]").first).to_be_visible()


def home_empty_shortcuts(page, api):
    api.empty_home = True
    go(page, api.origin, "home")
    region = page.locator(".home-empty").get_by_role("button", name="تغيير المنطقة")
    expect(region).to_be_visible()
    map_button = page.get_by_role("button", name="البحث على الخريطة", exact=True)
    smart_button = page.locator("#float-search")
    expect(map_button).to_be_in_viewport(ratio=1)
    expect(smart_button).to_be_in_viewport(ratio=1)
    region_box, map_box, smart_box = region.bounding_box(), map_button.bounding_box(), smart_button.bounding_box()
    nav_box = page.locator("#bottom-nav").bounding_box()
    assert smart_box["x"] + smart_box["width"] <= region_box["x"]
    assert map_box["y"] + map_box["height"] <= smart_box["y"]
    assert smart_box["y"] + smart_box["height"] <= nav_box["y"]
    region.click()
    expect(page.locator("#region-query")).to_be_visible()
    page.keyboard.press("Escape")
    map_button.click()
    expect(page.locator("#property-map")).to_be_visible()


def fixed_home_shortcuts(page, api, out):
    api.held_home = True
    page.route("**/api/property-media/**", lambda route: route.fulfill(
        content_type="image/webp", path=SITE / "dist/assets/photos/sanaa-house.webp"))
    go(page, api.origin, "home")
    map_button = page.get_by_role("button", name="البحث على الخريطة", exact=True)
    smart_button = page.locator("#float-search")
    expect(page.locator("#home-uat-feed .home-feed-placeholders")).to_be_visible()
    expect(map_button).to_be_in_viewport(ratio=1)
    expect(smart_button).to_be_in_viewport(ratio=1)
    initial = (map_button.bounding_box(), smart_button.bounding_box())
    assert initial[0]["x"] == initial[1]["x"]
    assert initial[0]["y"] + initial[0]["height"] < initial[1]["y"]
    assert initial[1]["y"] + initial[1]["height"] < page.locator("#bottom-nav").bounding_box()["y"]
    page.screenshot(path=str(out / "home-phone-loading.png"))

    for _ in range(50):
        if api.held_home is not True:
            break
        page.wait_for_timeout(20)
    assert api.held_home is not True
    api.handle(api.held_home)
    expect(page.locator("#home-uat-feed")).to_contain_text("منزل القبول الاصطناعي")
    for portion in (0.5, 1):
        page.evaluate("portion => scrollTo(0, (document.documentElement.scrollHeight - innerHeight) * portion)", portion)
        page.wait_for_function("scrollY > 0")
        assert (map_button.bounding_box(), smart_button.bounding_box()) == initial
    page.screenshot(path=str(out / "home-phone-scrolled.png"))

    page.evaluate("document.getElementById('comparison-tray').hidden = false")
    page.wait_for_function("""() => document.querySelector('#float-search').getBoundingClientRect().bottom
      < document.getElementById('comparison-tray').getBoundingClientRect().top""")
    page.evaluate("document.getElementById('comparison-tray').hidden = true")
    page.wait_for_function("y => document.querySelector('#float-search').getBoundingClientRect().top === y",
                           arg=initial[1]["y"])

    smart_button.click()
    expect(page.locator("#panel.smart-search")).to_be_visible()
    expect(map_button).to_be_hidden()
    page.keyboard.press("Escape")
    expect(smart_button).to_be_visible()
    page.evaluate("scrollTo(0, 0)")
    page.locator("#home-search input").focus()
    expect(smart_button).to_be_hidden()
    page.locator("#home-search input").blur()
    expect(smart_button).to_be_visible()
    page.locator(".nav-create summary").click()
    expect(map_button).to_be_hidden()
    page.locator(".nav-create-scrim").click(position={"x": 12, "y": 12})

    page.set_viewport_size({"width": 430, "height": 730})
    page.evaluate("document.documentElement.dataset.theme='dark'; document.body.classList.add('web-large-text')")
    expect(map_button).to_be_in_viewport(ratio=1)
    expect(smart_button).to_be_in_viewport(ratio=1)
    page.screenshot(path=str(out / "home-phone-dark.png"))
    page.set_viewport_size({"width": 730, "height": 430})
    expect(smart_button).to_be_in_viewport(ratio=1)
    map_button.click()
    expect(page.locator("#property-map")).to_be_visible()
    expect(page.locator("#float-search")).to_be_hidden()
    page.go_back()
    expect(page.locator("#float-search")).to_be_in_viewport(ratio=1)
    page.set_viewport_size({"width": 1280, "height": 820})
    page.evaluate("document.documentElement.dataset.theme='light'; scrollTo(0, 0)")
    expect(page.locator("#bottom-nav")).to_be_hidden()
    expect(smart_button).to_be_in_viewport(ratio=1)
    page.screenshot(path=str(out / "home-desktop.png"))


def discovery_layout(page, api):
    api.tile_error = False
    go(page, api.origin, "server-catalog?type=house&mode=map")
    map_box = page.locator("#property-map")
    results = page.locator(".map-results")
    map_controls = page.get_by_role("group", name="أدوات الخريطة").locator(":scope > *")
    results_control = page.get_by_role("button", name="قائمة", exact=True)
    options = page.get_by_role("dialog", name="البحث على الخريطة")
    expect(map_box).to_be_visible()
    expect(page.locator(".leaflet-marker-icon.aq-map-price")).to_contain_text("بيع")
    expect(page.locator(".privacy-note")).to_be_visible()
    desktop = page.viewport_size["width"] >= 900
    if desktop:
        expect(results).to_be_visible()
        assert map_box.bounding_box()["width"] > results.bounding_box()["width"]
        expect(page.locator(".desktop-navigation [data-open-map]")).to_have_attribute("aria-current", "page")
    else:
        expect(results).to_be_hidden()
        expect(results_control).to_be_in_viewport(ratio=1)
        assert page.evaluate("document.documentElement.scrollHeight <= innerHeight + 1")
        assert map_box.bounding_box()["height"] >= page.viewport_size["height"] / 2
    bounds = map_box.bounding_box()
    bar = page.locator(".map-result-bar").bounding_box()
    for control in map_controls.all():
        box = control.bounding_box()
        assert bounds["y"] <= box["y"] < box["y"] + box["height"] <= bar["y"]
    expect(page.locator(".catalog-map-header .type-rail [data-web-action]")).to_have_count(9)
    results_control.click()
    expect(results_control).to_have_attribute("aria-expanded", "false" if desktop else "true")
    if desktop:
        expect(results).to_be_hidden()
    else:
        expect(results).to_be_visible()
        expect(results).to_contain_text("منزل القبول الاصطناعي")
    results_control.click()
    page.get_by_role("button", name="تصفية الخريطة").click()
    expect(options).to_be_visible()
    expect(options.get_by_label("المحافظة")).to_be_visible()
    page.keyboard.press("Escape")
    expect(options).to_be_hidden()
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    expect(options.get_by_role("searchbox", name="الكلمات الرئيسية")).to_be_focused()
    options.locator(".catalog-more summary").click()
    options.get_by_role("button", name="ملء الشاشة", exact=True).click()
    page.wait_for_function(
        "document.fullscreenElement || document.querySelector('.catalog-map-layout.map-is-expanded')"
    )
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    options.get_by_role("button", name="إنهاء ملء الشاشة").click()
    page.wait_for_function(
        "!document.fullscreenElement && !document.querySelector('.map-is-expanded')"
    )
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    page.locator('[data-web-action="live-mode/list"]').click()
    page.locator('[data-live-content] .live-card-main').first.click()
    detail = page.locator(".live-detail")
    expect(detail.get_by_role("heading", name="حول العقار")).to_be_visible()
    expect(detail.get_by_role("link", name="تواصل مع المعلن")).to_have_attribute("href", "#platform/contact-property/42")
    if page.viewport_size["width"] >= 900:
        gallery_box = detail.locator(".live-gallery").bounding_box()
        contact_box = detail.locator(".live-detail-summary").bounding_box()
        assert gallery_box["y"] == contact_box["y"] and gallery_box["width"] > contact_box["width"]
    else:
        assert detail.locator(".live-gallery").bounding_box()["y"] < detail.locator(".live-detail-summary").bounding_box()["y"]


def desktop_listing_entry(page, api):
    login(page, api.origin)
    go(page, api.origin, "home")
    create = page.locator(".desktop-create")
    create.locator("summary").click()
    create.get_by_role("link", name="تعبئة يدوي").click()
    editor = page.locator('[data-web-form="platform:listing-save"]')
    expect(editor.locator(".listing-editor-section h3")).to_have_text(
        ["نوع الإعلان والعقار", "موقع العقار", "المواصفات", "السعر والتواصل"]
    )
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")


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


def smart_examples(page, api):
    go(page, api.origin, "home")
    page.locator("#float-search").click()
    panel = page.locator("#panel.smart-search")
    expect(panel.get_by_role("heading", name="البحث الذكي")).to_be_visible()
    expect(panel.get_by_role("heading", name="مكان يناسبك")).to_be_visible()
    text = panel.get_by_role("textbox", name="وصف العقار المطلوب")
    examples = panel.locator(".smart-examples")
    option = examples.get_by_role("button", name="شقة للبيع في صنعاء")
    expect(option).to_be_hidden()
    examples.locator("summary").click()
    option.click()
    expect(text).to_have_value("شقة للبيع في صنعاء")
    assert not any(request["path"] == "/ai/search" for request in api.requests)
    page.keyboard.press("Escape")
    page.locator("#float-search").click()
    expect(text).to_have_value("شقة للبيع في صنعاء")
    panel.get_by_role("button", name="بدء بحث جديد").click()
    expect(text).to_have_value("")
    expect(panel.get_by_role("button", name="ابحث لي")).to_be_disabled()


def categories_empty(page, api):
    api.empty_home = True
    go(page,api.origin,"categories")
    expect(page.get_by_text("لا توجد عقارات في هذا القسم الآن")).to_be_visible()
    page.locator(".purpose-row").get_by_role("button",name="للبيع").click()
    expect(page.get_by_role("heading",name="عقارات للبيع")).to_be_visible()
    expect(page.locator("#catalog-category-filter [name=search]")).to_be_hidden()
    page.get_by_role("button", name="تصفية", exact=True).click()
    expect(page.locator("#catalog-category-filter [name=search]")).to_be_visible()
    expect(page.get_by_role("button",name="احفظ البحث")).to_be_visible()
    expect(page.get_by_role("button",name="شارك البحث")).to_be_visible()


def inbox_states(page, api):
    login(page,api.origin)
    api.inbox_hold = True
    go(page,api.origin,"account-inbox")
    expect(page.locator(".inbox-loading span")).to_have_count(3)
    expect(page.locator(".inbox-loading")).to_be_visible()
    for _ in range(50):
        if api.inbox_hold is not True:
            break
        page.wait_for_timeout(20)
    assert api.inbox_hold is not True
    api.inbox_hold.fulfill(status=503,json={})
    page.get_by_role("button",name="أعد المحاولة").click()
    expect(page.get_by_role("link",name="محادثة الحساب الاصطناعية")).to_be_visible()
    page.get_by_role("button",name="غير المقروء فقط").click()
    expect(page.get_by_text("ما عندك رسائل غير مقروءة")).to_be_visible()


def draft_policy_and_recovery(page, api):
    api.policy_required = True
    login(page,api.origin)
    go(page,api.origin,"listing-create")
    title = page.locator("[name=title]")
    feedback = page.locator("[data-draft-feedback]")
    save = page.locator('[data-draft-op="save"]')
    image = page.locator("[name=images]")
    title.fill("قبل قبول شروط المسودة")
    image.set_input_files({"name": "draft-test.png", "mimeType": "image/png", "buffer": FIXTURES.FIXTURE.PNG})
    save.click()
    expect(feedback).to_have_attribute("data-state","policy")
    expect(page.get_by_role("dialog")).to_have_count(0)
    assert api.policy_requests == ["GET"]
    title.fill("مسودة اصطناعية محفوظة بعد التعديل")
    save.click()
    expect(feedback).to_have_attribute("data-state","policy")
    assert api.policy_requests == ["GET"]
    api.fail_draft = True
    page.get_by_role("button",name="مراجعة الشروط").click()
    page.get_by_role("dialog").get_by_role("button",name="أوافق وأتابع").click()
    expect(feedback).to_have_attribute("data-state","error")
    expect(feedback).to_contain_text("محفوظة على هذا الجهاز")
    assert api.policy_requests == ["GET","POST"]
    page.once("dialog",lambda dialog: dialog.accept())
    page.reload(wait_until="domcontentloaded")
    expect(page.get_by_role("heading",name="سجّل الدخول للمتابعة")).to_be_visible()
    login(page,api.origin)
    go(page,api.origin,"listing-create")
    expect(title).to_have_value("مسودة اصطناعية محفوظة بعد التعديل")
    expect(feedback).to_have_attribute("data-state","device")
    assert image.evaluate("el => el.files[0].name") == "draft-test.png"
    save.click()
    expect(feedback).to_have_attribute("data-state","saved")
    draft, = api.drafts.values()
    assert len(draft["images"]) == 1
    with page.context.browser.new_context() as other:
        other.route("**/*", api.handle)
        other.add_init_script("window.AQER_API_BASE=" + json.dumps(api.origin + "/api"))
        device = other.new_page()
        login(device,api.origin)
        go(device,api.origin,"platform/account-draft/" + draft["key"])
        expect(device.locator("[name=title]")).to_have_value("مسودة اصطناعية محفوظة بعد التعديل")


def focused_checks(browser, origin, out):
    cases = [
        ("support-header-phone", 320, 680, support_header),
        ("support-header-desktop", 1280, 820, support_header),
        ("tile-retry", 768, 1024, map_retry),
        ("map-list-retains-results", 320, 680, map_list),
        ("map-library-retry", 390, 844, map_library_retry),
        ("bounded-map-cluster-movement-and-location", 768, 1024, live_viewport),
        ("map-account-switch-discards-pending-viewport", 768, 1024, map_account_switch),
        ("draft-saving-status", 320, 680, draft_feedback),
        ("listing-field-feedback-phone", 320, 680, editor_feedback),
        ("listing-field-feedback-desktop", 1280, 820, editor_feedback),
        ("phone-assets", 320, 680, home_assets),
        ("desktop-assets", 1280, 820, home_assets),
        ("empty-home-phone-controls", 390, 844, home_empty_shortcuts),
        ("fixed-home-shortcuts", 320, 620, lambda page, api: fixed_home_shortcuts(page, api, out)),
        ("app-style-map-and-detail-phone", 320, 680, discovery_layout),
        ("app-style-map-and-detail-desktop", 1280, 820, discovery_layout),
        ("desktop-listing-entry-and-sections", 900, 820, desktop_listing_entry),
        ("no-thumbnail-keeps-cover", 390, 844, card_cover_fallback),
        ("desktop-list-keeps-card-resolution", 1280, 820, card_cover_resolution),
        ("failed-thumbnail-uses-same-card-cover", 390, 844, failed_thumbnail),
        ("smart-collapsed-examples-and-retained-input", 390, 844, smart_examples),
        ("categories-empty-and-secondary-tools", 360, 780, categories_empty),
        ("inbox-loading-error-success-empty", 430, 844, inbox_states),
        ("draft-policy-consent-network-recovery", 390, 844, draft_policy_and_recovery),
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
