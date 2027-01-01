"""Isolated launch flows with a synthetic API, Google Maps, Firebase and microphone."""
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

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("launch_fixture", Path(__file__).with_name("browser-acceptance.py"))
FIXTURE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(FIXTURE)

MAPS = """
const latLng = (lat,lng) => ({lat:()=>lat,lng:()=>lng});
class TestMap {
  constructor(element, options) {
    this.center = options.center; this.zoom = options.zoom; this.handlers = {};
    window.launchFixture.map = this; element.dataset.googleFixture = 'true';
    setTimeout(() => { this.fire('idle'); this.fire('tilesloaded'); }, 5);
  }
  addListener(key, cb) {
    (this.handlers[key] ??= new Set()).add(cb);
    return {remove:()=>this.handlers[key].delete(cb)};
  }
  fire(key, event) { for (const cb of this.handlers[key] ?? []) cb(event); }
  getCenter() { return latLng(this.center.lat, this.center.lng); }
  getZoom() { return this.zoom; }
  getBounds() {
    return {getSouthWest:()=>latLng(12,42),getNorthEast:()=>latLng(19,54)};
  }
  getProjection() { return {fromLatLngToPoint:value=>({x:value.lng(),y:value.lat()})}; }
  fitBounds(bounds) {
    this.center = {lat:(bounds.south+bounds.north)/2, lng:(bounds.west+bounds.east)/2};
  }
  setCenter(center) { this.center = center; }
  setZoom(zoom) { this.zoom = zoom; }
  setMapTypeId(type) { this.mapType = type; }
}
class Overlay {
  constructor(options) {
    this.options=options; this.handlers={}; (window.launchFixture.overlays ??= []).push(this);
  }
  setMap(map) { this.options.map=map; }
  addListener(key, callback) { this.handlers[key]=callback; return {remove:()=>delete this.handlers[key]}; }
  setContent(content) { this.content=content; }
  open() {}
  close() {}
}
window.google = {maps:{
  LatLng: function(lat,lng) { return latLng(lat,lng); },
  Point: class { constructor(x,y) { this.x=x; this.y=y; } },
  ControlPosition: {RIGHT_CENTER:1},
  SymbolPath: {CIRCLE:0}, event:{clearInstanceListeners(){}, trigger(){}},
  async importLibrary(name) {
    if (name==='places') return {
      AutocompleteSessionToken:class {},
      AutocompleteSuggestion:{async fetchAutocompleteSuggestions(options) {
        window.launchFixture.placesRequests++;
        if (!options.includedRegionCodes.includes('ye') || !options.sessionToken) throw new Error('Invalid Places contract');
        return {suggestions:[{placePrediction:{text:'عدن الاختبار',toPlace() {
          return {location:latLng(12.79,45.01), async fetchFields({fields}) {
            if (fields.join(',')!=='location') throw new Error('Unexpected Places fields');
          }};
        }}}]};
      }},
    };
    return {Map:TestMap,Marker:Overlay,InfoWindow:Overlay,Polygon:Overlay,Polyline:Overlay};
  },
}};
window.launchFixture.clickMap=(lat,lng)=>window.launchFixture.map.fire('click',{latLng:latLng(lat,lng)});
window.aqerGoogleMapsReady();
"""

ANALYTICS = """
export async function isSupported() { return true; }
export function setConsent(data) { window.launchFixture.measure.push(['consent',data]); }
export function initializeAnalytics(app, options) { window.launchFixture.measure.push(['init',options]); return {}; }
export function setAnalyticsCollectionEnabled(app, enabled) { window.launchFixture.measure.push(['enabled',enabled]); }
export function logEvent(app, event, data) { window.launchFixture.measure.push([event,data]); }
"""


class LaunchApi(FIXTURE.SyntheticApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.verify_status = 200
        self.voice_accepted = False
        self.listing_accepted = False
        self.analytics_imported = 0
        self.listing_ai = []
        self.recordings = []
        self.maps_loads = 0

    def handle(self, route):
        request = route.request
        parsed = urlsplit(request.url)
        if parsed.netloc == "maps.googleapis.com" and parsed.path == "/maps/api/js":
            self.maps_loads += 1
            assert parse_qs(parsed.query)["auth_referrer_policy"] == ["origin"]
            assert "authorization" not in request.headers and "proxy-authorization" not in request.headers
            return route.fulfill(content_type="application/javascript", body=MAPS)
        if parsed.netloc == "www.gstatic.com" and parsed.path.startswith("/firebasejs/11.10.0/"):
            if parsed.path.endswith("/firebase-analytics.js"):
                self.analytics_imported += 1
                script = ANALYTICS
            elif parsed.path.endswith("/firebase-app.js"):
                script = "export const getApps=()=>[]; export const initializeApp=(options,name)=>({options,name});"
            else:
                return route.abort()
            return route.fulfill(content_type="application/javascript", body=script,
                                 headers={"Access-Control-Allow-Origin": self.origin})
        if f"{parsed.scheme}://{parsed.netloc}" != self.origin:
            return super().handle(route)
        path = parsed.path

        def reply(data):
            return route.fulfill(json={"data": data}, headers={"Cache-Control": "no-store"})

        if path in ["/api/ai/privacy", "/api/ai/privacy/voice", "/api/ai/privacy/listing_text"]:
            if request.method == "PUT":
                assert request.post_data_json == {"decision": "accepted", "version": "review", "sha256": "a" * 64}
                if path.endswith("/voice"):
                    self.voice_accepted = True
                else:
                    assert path.endswith("/listing_text")
                    self.listing_accepted = True
            return reply({
                "eligible": True,
                "document": {"url": "https://fixture.example.test/legal/ai/review", "version": "review", "sha256": "a" * 64},
                "purposes": [
                    {"key": "voice", "label": "تفريغ الصوت", "accepted": self.voice_accepted,
                     "disclosure": "يُرسل التسجيل الذي تختاره لتفريغه."},
                    {"key": "listing_text", "label": "مسودة الإعلان", "accepted": self.listing_accepted},
                ],
            })
        if path == "/api/ai/transcribe":
            raw = request.post_data_buffer
            assert b"audio/wav" in raw and b"WAVEfmt " in raw and b"voice.wav" in raw
            assert request.headers["authorization"] == "Bearer synthetic-browser-acceptance-only"
            self.recordings.append(len(raw))
            return reply({"complete": True, "transcript": "المطبخ مجهز"})
        if path == "/api/ai/listing-draft":
            payload = request.post_data_json
            assert request.headers["authorization"] == "Bearer synthetic-browser-acceptance-only"
            assert "price" not in payload["facts"] and "address" not in payload["facts"]
            if not self.listing_accepted:
                return route.fulfill(status=428, json={
                    "code": "ai_consent_required", "consent": {"purpose": "listing_text"},
                })
            self.listing_ai.append(payload)
            return reply({"requires_review": True, "fields": {"bedrooms": 4, "price": 1, "contact_phone": "99999"},
                          "copy": {"title": "عنوان مقترح", "description": "وصف مقترح"}})
        if path == "/api/ai/listing-description":
            assert "price" not in request.post_data_json["facts"]
            return reply({"requires_review": True, "description": "وصف محسن"})
        if path == "/api/push/config":
            return reply({"web": {"origin": self.origin, "appId": "1:123:web:abcd",
                                  "projectId": "synthetic", "measurementId": "G-FIXTURE"}})
        if path == "/api/notifications/unread-count":
            return reply({"count": 2})
        if path == "/api/notifications/81/open":
            return reply({"type": "property", "title": "إشعار اصطناعي"})
        if path == "/api/notifications/82/open":
            return reply({"entity_type": "support_report_decision", "entity_id": 55,
                          "title": "إشعار قرار", "data": {"route": "https://outside.invalid"}})
        if path == "/api/support/publication-holds/55":
            assert request.headers["authorization"] == "Bearer synthetic-browser-acceptance-only"
            return reply({"title": "قرار اختبار النشر", "can_request_review": True})
        if path == "/api/notification-preferences":
            return reply({})
        return super().handle(route)


def exercise(page, api, results):
    def go(route):
        page.evaluate("route => { location.hash = route; }", route)

    page.goto(api.origin)
    go("server-catalog?type=house&purpose=sale&currency=YER&min_price=100&mode=map")
    expect(page.locator("[data-google-fixture]")).to_be_visible()
    page.wait_for_function("launchFixture.overlays.some(item=>item.options?.position)")
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    options = page.locator("#catalog-map-options")
    expect(options.locator('input[type="search"]')).to_have_count(1)
    expect(options.locator("[data-place-query],[data-map-places]")).to_have_count(0)
    expect(options.locator("[name='type']")).to_have_value("house")
    expect(options.locator("[name='purpose']")).to_have_value("sale")
    options.locator("[name='search']").fill("منزل")
    with page.expect_request(lambda req: "/api/properties?" in req.url
                             and parse_qs(urlsplit(req.url).query).get("search") == ["منزل"]) as searched:
        options.get_by_role("button", name="ابحث", exact=True).click()
    query = parse_qs(urlsplit(searched.value.url).query)
    assert query["type"] == ["house"] and query["purpose"] == ["sale"]
    assert query["currency"] == ["YER"] and query["min_price"] == ["100"]
    expect(page.locator("[data-google-fixture]")).to_be_visible()
    if page.locator("[data-map-list-toggle]").get_attribute("aria-expanded") == "false":
        page.locator("[data-map-list-toggle]").click()
    expect(page.locator(".live-map-list a[data-web-detail='live-property/42']")).to_be_visible()
    if page.viewport_size['width'] < 900:
        page.locator('[data-map-list-toggle]').click()
    page.locator(".map-layers summary").click()
    page.locator("[data-map-layer]").select_option("terrain")
    assert page.evaluate("launchFixture.map.mapType") == "terrain"
    page.locator(".map-layers summary").click()
    assert page.evaluate("launchFixture.placesRequests") == 0
    page.locator("[data-map-location]").click()
    page.wait_for_function("window.launchFixture.map.getCenter().lat() === 15.37")
    page.locator("[data-map-draw]").click()
    page.evaluate("[[15.3,44.1],[15.3,44.3],[15.5,44.2]].forEach(p=>window.launchFixture.clickMap(...p))")
    with page.expect_request(lambda req: "area_polygon=" in req.url and "/api/properties?" in req.url) as matched:
        page.locator("[data-map-apply]").click()
    ring = json.loads(parse_qs(urlsplit(matched.value.url).query)["area_polygon"][0])
    assert ring == [[44.1,15.3],[44.3,15.3],[44.2,15.5],[44.1,15.3]]
    expect(page.locator("[data-map-clear-area]")).to_be_visible()
    results.append("google-property-search-filters-markers-layers-gps-polygon-contract")

    go("login")
    page.locator("[name='contact']").fill("+967700000099")
    page.locator("[data-web-form='auth-start'] button[type='submit']").click()
    page.locator("[name='code']").fill("123456")
    page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
    page.wait_for_function("window.AqerAuth.signedIn()")
    go("listing-create")
    page.locator("[name='type']").select_option("house")
    page.locator("[name='purpose']").select_option("sale")
    page.locator("[name='tenure_type']").select_option("freehold")
    page.locator("[name='title']").fill("منزل القبول الاصطناعي")
    page.locator("[data-listing-next]").click()
    expect(page.locator("[data-listing-step='location']")).to_be_visible()
    page.locator("[name='governorate']").fill("صنعاء")
    page.locator("[name='address']").fill("عنوان اصطناعي للاختبار")
    page.locator("[data-editor-map] summary").click()
    expect(page.locator("[data-pin-map] [data-google-fixture]")).to_be_visible()
    page.evaluate("window.launchFixture.clickMap(15.123456,44.765432)")
    expect(page.locator("[name='latitude']")).to_have_value("15.123456")
    expect(page.locator("[name='longitude']")).to_have_value("44.765432")
    results.append("google-listing-point-picker")

    page.locator("[data-listing-next]").click()
    expect(page.locator("[data-listing-step='specifications']")).to_be_visible()
    page.locator("[name='area_value']").fill("100")
    page.locator("[name='area_unit']").select_option("libna_sanaani")
    page.locator("[name='bedrooms']").fill("1")
    page.locator("[name='bathrooms']").fill("1")
    page.locator("[name='has_parking']").select_option("0")
    page.locator("[name='building_facade']").select_option("east")
    page.locator("[data-listing-step='specifications'] details summary").click()
    page.locator("[name='floors_count']").fill("1")
    page.locator("[name='units_per_floor']").fill("1")
    page.locator("[data-listing-next]").click()
    expect(page.locator("[data-listing-step='pricing']")).to_be_visible()
    page.locator("[name='price']").fill("42000")
    for _ in range(3):
        page.locator("[data-listing-prev]").click()
    expect(page.locator("[data-listing-step='identity']")).to_be_visible()

    page.locator("[data-listing-assistant] summary").click()
    voice = page.locator("[data-listing-assistant]")
    voice.locator("[data-voice-check]").click()
    review = voice.locator("[data-voice-status]").get_by_role("button", name="راجع الموافقة")
    expect(review).to_be_visible()
    consent = page.get_by_role("dialog", name="خصوصية المساعد الذكي")
    expect(consent).to_have_count(0)
    assert page.evaluate("window.launchFixture.microphone") == 0
    review.click()
    expect(consent.get_by_text("يُرسل التسجيل الذي تختاره لتفريغه.")).to_be_visible()
    consent.get_by_role("button", name="أوافق على الإرسال").click()
    expect(consent.get_by_role("status")).to_contain_text("حُفظ اختيارك")
    consent.get_by_role("button", name="إغلاق").click()
    voice.locator("[data-voice-check]").click()
    expect(voice.locator("[data-voice-status]")).to_contain_text("الميكروفون يسجّل الآن")
    expect(voice.locator('.voice-level-ring i')).to_have_count(18)
    expect(voice.locator('[data-voice-check]')).to_have_attribute('aria-pressed','true')
    assert voice.locator('[data-voice-check]').bounding_box()['width'] == 56
    expect(voice.locator('[data-voice-start]')).to_be_hidden()
    expect(voice.locator('[data-voice-stop]')).to_be_hidden()
    page.wait_for_timeout(350)
    if getattr(api, 'output', None):
        page.screenshot(path=api.output / ('c6-ring-' + str(page.viewport_size['width']) + '.png'))
    voice.locator("[data-voice-check]").click()
    expect(voice.locator("[data-voice-send]")).to_be_visible()
    assert not api.recordings
    voice.locator("[data-voice-send]").click()
    expect(voice.locator("[data-voice-text]")).to_have_value("المطبخ مجهز")
    expect(consent).to_have_count(0)
    expect(page.locator("[data-assistant-notes]")).to_have_value("")
    voice.locator("[data-voice-apply]").click()
    expect(page.locator("[data-assistant-notes]")).to_have_value("المطبخ مجهز")
    assert len(api.recordings) == 1
    results.append("consent-before-microphone-and-verified-wav-review")

    page.locator("[data-assistant-request='prepare']").click()
    listing_review = page.locator("[data-assistant-status]").get_by_role("button", name="راجع الموافقة")
    expect(listing_review).to_be_visible()
    expect(consent).to_have_count(0)
    assert not api.listing_ai
    listing_review.click()
    expect(consent.get_by_text("مسودة الإعلان", exact=True)).to_be_visible()
    consent.get_by_role("button", name="أوافق على الإرسال").click()
    expect(consent.get_by_role("status")).to_contain_text("حُفظ اختيارك")
    consent.get_by_role("button", name="إغلاق").click()
    expect(page.locator("[data-assistant-notes]")).to_have_value("المطبخ مجهز")
    assert not api.listing_ai
    results.append("listing-consent-uses-an-explicit-retry")

    page.locator("[data-assistant-request='prepare']").click()
    page.locator("[data-assistant-proposals] input[type='checkbox']").check()
    page.get_by_role("button", name="طبّق الحقول المحددة").click()
    expect(page.locator("[name='bedrooms']")).to_have_value("4")
    expect(page.locator("[name='price']")).to_have_value("42000")
    assert api.listing_ai[0]["message"] == "المطبخ مجهز"
    page.locator("[data-assistant-request='description']").click()
    expect(page.locator("[data-assistant-proposals]")).to_contain_text("وصف محسن")
    results.append("listing-suggestions-allowlist-and-manual-apply")

    go("notification-preferences")
    preference = page.locator("[data-web-form='platform:web-telemetry']")
    expect(preference.locator("[name='enabled']")).not_to_be_checked()
    go("platform/push-notice/81")
    expect(page.get_by_text("إشعار اصطناعي", exact=True)).to_be_visible()
    go("home")
    assert api.analytics_imported == 0
    go("notification-preferences")
    preference.locator("[name='enabled']").check()
    preference.locator("button[type='submit']").click()
    expect(page.locator("[data-platform-status]")).to_contain_text("حُفظ تفضيل القياسات")
    go("platform/push-notice/81")
    expect(page.get_by_text("إشعار اصطناعي", exact=True)).to_be_visible()
    assert api.analytics_imported == 0
    go("home")
    page.wait_for_function("launchFixture.measure.some(item=>item[0]==='aqer_notification_opened')")
    measurement = page.evaluate("launchFixture.measure")
    assert ["consent", {"analytics_storage":"granted","ad_storage":"denied",
                        "ad_user_data":"denied","ad_personalization":"denied"}] in measurement
    assert ["aqer_notification_opened", {"page_location": api.origin + "/", "page_referrer": "", "page_title": "Aqari"}] in measurement
    go("notification-preferences")
    preference.locator("[name='enabled']").uncheck()
    preference.locator("button[type='submit']").click()
    page.wait_for_function("launchFixture.measure.some(item=>item[0]==='enabled' && item[1]===false)")
    results.append("analytics-explicit-consent-static-payload-and-revocation")

    go("platform/push-notice/82")
    expect(page.get_by_text("قرار اختبار النشر", exact=True)).to_be_visible()
    assert page.evaluate("location.hash") == "#platform/publication-hold/55"
    expect(page.get_by_role("button", name="اطلب مراجعة القرار")).to_be_visible()
    results.append("notification-destination-resolves-from-authenticated-server-record")

    go("server-catalog?mode=map")
    expect(page.locator("[data-google-fixture]")).to_be_visible()
    page.evaluate("window.gm_authFailure()")
    expect(page.locator("#property-map.leaflet-container")).to_be_visible()
    expect(page.locator("[data-map-places]")).to_have_count(0)
    expect(page.locator("[data-map-draw]")).to_be_enabled()
    assert api.maps_loads == 1
    results.append("google-auth-failure-keeps-leaflet-and-drawing")

    go('home')
    page.locator('#quick-search').click()
    compact = page.locator('[data-web-voice]:visible')
    compact.locator('[data-voice-check]').click()
    expect(compact.locator('[data-voice-status]')).to_contain_text('الميكروفون يسجّل الآن')
    size = compact.locator('[data-voice-check]').bounding_box()['width']
    assert size == 48, {"width":size,"styles":compact.locator('[data-voice-check]').evaluate("el=>({width:getComputedStyle(el).width, min:getComputedStyle(el).minWidth, flex:getComputedStyle(el).flex, size:getComputedStyle(el).getPropertyValue('--mic-size'), compact:el.closest('[data-web-voice]').dataset.voiceCompact})")}
    if getattr(api, 'output', None):
        page.screenshot(path=api.output / ('c6-compact-' + str(page.viewport_size['width']) + '.png'))
    go('account')
    page.wait_for_function("launchFixture.tracks.every(track => track.readyState === 'ended')")
    assert len(api.recordings) == 1
    go('home')
    page.locator('#quick-search').click()
    compact = page.locator('[data-web-voice]:visible')
    compact.locator('[data-voice-check]').click()
    expect(compact.locator('[data-voice-status]')).to_contain_text('الميكروفون يسجّل الآن')
    page.evaluate("window.AqerAuth.action('auth-logout')")
    page.wait_for_function("launchFixture.tracks.every(track => track.readyState === 'ended')")
    assert len(api.recordings) == 1
    results.append('microphone-track-disposal-on-route-and-account-change-with-no-upload')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", type=Path)
    parser.add_argument("--width", type=int, default=1200)
    args = parser.parse_args()
    folder = Path(__file__).resolve().parents[1] / "dist"
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(SimpleHTTPRequestHandler, directory=folder))
    Thread(target=server.serve_forever, daemon=True).start()
    api = LaunchApi(f"http://127.0.0.1:{server.server_port}")
    results = []
    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(executable_path=args.chromium, headless=True,
                args=["--no-sandbox", "--use-fake-device-for-media-stream", "--use-fake-ui-for-media-stream",
                      "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
            context = browser.new_context(service_workers="block", permissions=["microphone", "geolocation"],
                geolocation={"latitude": 15.3694, "longitude": 44.191}, viewport={"width": args.width, "height": 900})
            context.add_init_script("""
                window.AQER_GOOGLE_MAPS_WEB={origin:location.origin,browserKey:'fixture-maps-browser-configuration'};
                window.launchFixture={microphone:0,measure:[],overlays:[],placesRequests:0,tracks:[]};
                const capture = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
                navigator.mediaDevices.getUserMedia = async options => {
                  launchFixture.microphone++; const stream=await capture(options);
                  launchFixture.tracks.push(...stream.getTracks()); return stream;
                };
            """)
            context.route("**/*", api.handle)
            page = context.new_page()
            if args.out:
                args.out.mkdir(parents=True, exist_ok=True)
                api.output = args.out
            page.set_default_timeout(8000)
            errors = []
            page.on("pageerror", lambda error: errors.append(str(error)))
            exercise(page, api, results)
            assert not errors, errors
            assert all(url.startswith("https://tile.openstreetmap.org/") for url in api.blocked)
            browser.close()
    finally:
        server.shutdown()
        server.server_close()
        print(json.dumps({"passed": len(results), "cases": results}, ensure_ascii=False))


if __name__ == "__main__":
    main()
