"""W1 browser checks and screenshots against a loopback-only fixture."""

import argparse
import importlib.util
import json
import re
import sys
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location(
    "comparison", Path(__file__).with_name("category-comparison-browser.py")
)
COMPARISON = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(COMPARISON)
UX = COMPARISON.SUITE
PHONE_WIDTHS = (320, 390, 430)
WIDTHS = (*PHONE_WIDTHS, 1280, 1440)
SCREENSHOTS = (390, 1440)
LONG_TITLE = "شقة الدوحة الثانية بإطلالة على المدينة وبالقرب من الأسواق والمدارس والخدمات الرئيسية في مديرية الثورة"

GOOGLE_SPEC = importlib.util.spec_from_file_location(
    "public_launch", Path(__file__).with_name("public-launch-browser.py")
)
GOOGLE = importlib.util.module_from_spec(GOOGLE_SPEC)
GOOGLE_SPEC.loader.exec_module(GOOGLE)
GOOGLE_MAPS = GOOGLE.MAPS.replace("window.aqerGoogleMapsReady();", """
google.maps.ControlPosition = {RIGHT_CENTER: 1};
google.maps.Point = class { constructor(x, y) { this.x = x; this.y = y; } };
TestMap.prototype.setMapTypeId = function (type) { this.mapType = type; };
const addListener = Overlay.prototype.addListener;
Overlay.prototype.addListener = function (...args) {
  if (this.options?.position) window.launchFixture.markers++;
  return addListener.apply(this, args);
};
window.aqerGoogleMapsReady();
""")


class GoogleMapApi(UX.UxApi):
    def handle(self, route):
        url = urlsplit(route.request.url)
        if url.hostname == "maps.googleapis.com" and url.path == "/maps/api/js":
            return route.fulfill(body=GOOGLE_MAPS, content_type="application/javascript")
        return super().handle(route)


class W1Api(COMPARISON.Api):
    def __init__(self, origin):
        super().__init__(origin)
        self.badge = 100
        self.notification_status = 200
        self.notification_writes = []
        self.notices = [
            {"id": 81, "title": "رسالة جديدة · مثال محلي", "body": "تفاصيل الشقة ۱۲ كما كتبها المرسل.",
             "type": "message_received", "entity_type": "message_thread", "entity_id": 71},
            {"id": 82, "title": "محاولة اتصال جديدة", "body": "اتصال بخصوص إعلان قيد الاختبار.",
             "type": "external_call_started", "entity_type": "message_thread", "entity_id": 72},
            {"id": 83, "title": "تحديث الإعلان", "body": "تم تحديث سعر الإعلان.",
             "type": "listing_updated", "entity_type": "property", "entity_id": 42},
        ]
        for notice in self.notices:
            notice.update(created_at="2026-12-31T12:34:00Z", read_at=None)

    def listing(self, listing_id=42):
        listing = super().listing(listing_id)
        if listing_id == 43:
            listing["title"] = LONG_TITLE
        return listing

    def reply(self, route, payload, status=200):
        return route.fulfill(status=status, json=payload, headers={"Cache-Control": "no-store"})

    def handle(self, route):
        request = route.request
        parsed = urlsplit(request.url)
        path = parsed.path
        if f"{parsed.scheme}://{parsed.netloc}" != self.origin or not path.startswith("/api/notifications"):
            return super().handle(route)
        assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
        unread = [notice for notice in self.notices if not notice["read_at"]]
        if path == "/api/notifications/unread-count":
            return self.reply(route, {"data": {"count": len(unread) if self.badge is None else self.badge}})
        if path == "/api/notifications":
            if self.notification_status != 200:
                return self.reply(route, {}, self.notification_status)
            history = parse_qs(parsed.query).get("platform_history") == ["1"]
            return self.reply(route, {"data": self.notices if history else unread, "meta": {"unread_count": len(unread)}})
        assert request.method == "POST", path
        self.notification_writes.append(path)
        if path in ("/api/notifications/read-all", "/api/notifications/history/read-all"):
            for notice in unread:
                notice["read_at"] = "2026-12-31T13:00:00Z"
        else:
            match = re.fullmatch(r"/api/notifications/(81|82|83)/read", path)
            assert match, path
            next(item for item in self.notices if item["id"] == int(match[1]))["read_at"] = "2026-12-31T13:00:00Z"
        return self.reply(route, {"data": {}})


def capture(page, out, name):
    width = page.viewport_size["width"]
    if width in SCREENSHOTS or name.startswith("property-card"):
        expect(page.locator("#toast.on")).to_have_count(0)
        page.screenshot(path=out / f"{width}-{name}.png", animations="disabled")


def no_overflow(page):
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    assert page.evaluate("document.documentElement.dir === 'rtl'")


def drawer(page, api, out):
    UX.go(page, api.origin, "home")
    trigger = page.locator("[data-site-menu]:visible")
    trigger.focus()
    page.keyboard.press("Enter")
    panel = page.locator("#site-navigation")
    expect(panel).to_be_visible()
    close = panel.get_by_role("button", name="إغلاق القائمة")
    expect(close).to_be_focused()
    expect(trigger).to_have_attribute("aria-expanded", "true")
    expect(panel.locator("nav a")).to_have_text(["العقارات", "الخريطة", "المفضلة", "حسابي", "المساعدة"])
    assert page.locator('link[href="admin-console.css"]').count() == 0
    page.wait_for_function("Math.abs(document.querySelector('#site-navigation').getBoundingClientRect().right - innerWidth) < 2")
    bounds = panel.bounding_box()
    assert bounds["x"] > 0
    assert abs(bounds["x"] + bounds["width"] - page.viewport_size["width"]) < 2, bounds
    link_tops = [link.bounding_box()["y"] for link in panel.locator("nav a").all()]
    assert link_tops == sorted(set(link_tops))
    no_overflow(page)
    capture(page, out, "drawer")
    page.keyboard.press("Tab")
    expect(panel.get_by_role("link", name="العقارات")).to_be_focused()
    page.keyboard.press("Escape")
    expect(panel).to_be_hidden()
    expect(trigger).to_be_focused()
    expect(trigger).to_have_attribute("aria-expanded", "false")
    trigger.click()
    page.mouse.click(4, 150)
    expect(panel).to_be_hidden()


def notifications(page, api, out):
    UX.login(page, api.origin)
    UX.go(page, api.origin, "home")
    bell = page.locator(".notification-bell:visible")
    badge = bell.locator("[data-notification-badge]")
    expect(badge).to_have_text("99+")
    expect(bell).to_have_accessible_name("الإشعارات، غير المقروءة 100")
    bell_box = bell.bounding_box()
    badge_box = badge.bounding_box()
    assert abs(badge_box["y"] - bell_box["y"]) < 6
    assert abs((badge_box["x"] + badge_box["width"]) - (bell_box["x"] + bell_box["width"])) < 6
    assert badge_box["x"] + badge_box["width"] / 2 > bell_box["x"] + bell_box["width"] / 2
    capture(page, out, "notification-bell")
    for count in (1, 0):
        api.badge = count
        page.evaluate("window.dispatchEvent(new Event('focus'))")
        if count:
            expect(badge).to_have_text("1")
        else:
            expect(badge).to_be_hidden()
    api.badge = None
    bell.click()
    feed = page.locator(".notification-list")
    expect(feed.locator(".notification-row")).to_have_count(3)
    expect(feed.locator(".notification-unread")).to_have_count(3)
    expect(feed.locator(".notification-icon svg")).to_have_count(3)
    expect(feed.locator(".notification-copy").first).to_contain_text("۱۲ كما كتبها المرسل")
    expect(feed.locator("time").first).to_contain_text(re.compile(r"[0-9]{2}:[0-9]{2}"))
    expect(feed.locator("a[href='#platform/message/71']")).to_be_visible()
    no_overflow(page)
    capture(page, out, "notifications")
    feed.get_by_role("link", name=re.compile("تحديث الإعلان")).click()
    expect(page.locator(".live-detail-summary")).to_contain_text("شقة الدوحة الأولى")
    assert api.notification_writes == []
    UX.go(page, api.origin, "account-alerts")
    expect(feed.locator(".notification-unread")).to_have_count(3)
    feed.locator('[data-web-action="platform:read/81"]').click()
    expect(feed.locator(".notification-row")).to_have_count(2)
    feed.get_by_role("button", name="السجل الأخير").click()
    expect(feed.locator(".notification-row")).to_have_count(3)
    expect(feed.locator(".notification-row[data-unread=false]")).to_have_count(1)
    feed.get_by_role("button", name="علّم الكل كمقروء").click()
    expect(feed.locator(".notification-row[data-unread=false]")).to_have_count(3)
    assert api.notification_writes == ["/api/notifications/81/read", "/api/notifications/history/read-all"]
    feed.get_by_role("button", name="غير المقروءة").click()
    expect(feed).to_contain_text("لا توجد إشعارات غير مقروءة")
    for status in (403, 503):
        api.notification_status = status
        feed.get_by_role("button", name="حدّث الإشعارات").click()
        expect(page.get_by_role("heading", name="تعذّر فتح الصفحة")).to_be_visible()
        api.notification_status = 200
        page.get_by_role("button", name="أعد المحاولة").click()
        expect(feed).to_contain_text("لا توجد إشعارات غير مقروءة")


def home_card_sizes(rail):
    return rail.evaluate("""rail => {
        const frame = rail.getBoundingClientRect();
        return Array.from(rail.querySelectorAll('.live-card'), card => {
            const box = card.getBoundingClientRect();
            return {
                width: box.width,
                visible: Math.max(0, Math.min(frame.right, box.right) - Math.max(frame.left, box.left))
            };
        });
    }""")


def mobile_card_readable(card):
    problem = card.evaluate("""card => {
        const frame = card.getBoundingClientRect();
        const parts = card.querySelectorAll('h3, .web-listing-price, .live-facts, .live-action-saved, .live-action-compare');
        const contained = box => box.left >= frame.left - 1 && box.right <= frame.right + 1 &&
            box.top >= frame.top - 1 && box.bottom <= frame.bottom + 1;
        return Array.from(parts).filter(part => {
            if (!contained(part.getBoundingClientRect()) || part.scrollWidth > part.clientWidth + 1) return true;
            if (getComputedStyle(part).overflowY !== 'visible' && part.scrollHeight > part.clientHeight + 1) return true;
            if (part.matches('button')) return false;
            const text = document.createRange();
            text.selectNodeContents(part);
            return !contained(text.getBoundingClientRect());
        }).map(part => part.className || part.tagName);
    }""")
    assert not problem, problem
    for selector in ("h3", ".web-listing-price"):
        assert card.locator(selector).evaluate("el => parseFloat(getComputedStyle(el).fontSize)") >= 16
    heart = card.locator(".live-action-saved")
    compare = card.locator(".live-action-compare")
    for button in (heart, compare):
        assert button.bounding_box()["height"] >= 44
    cover = card.locator(".live-card-cover").bounding_box()
    heart_box = heart.bounding_box()
    assert cover["y"] <= heart_box["y"] <= cover["y"] + cover["height"] - heart_box["height"]
    assert compare.bounding_box()["width"] < card.bounding_box()["width"] * .8


def mobile_home_rail(page, rail, out):
    width = page.viewport_size["width"]
    cards = rail.locator(".live-card")
    sizes = home_card_sizes(rail)
    assert sizes[0]["width"] >= width * .65, sizes
    assert abs(sizes[0]["width"] - sizes[0]["visible"]) < 2, sizes
    assert all(card["visible"] < 2 for card in sizes[1:]), sizes
    mobile_card_readable(cards.first)
    no_overflow(page)
    print(f"HOME CARD {width}px: {sizes[0]['width']:.0f}px, next visible {sizes[1]['visible']:.0f}px", flush=True)

    rail.evaluate("rail => rail.scrollBy({left: -rail.clientWidth, behavior: 'instant'})")
    after_scroll = home_card_sizes(rail)
    assert after_scroll[0]["visible"] < 2, after_scroll
    assert abs(after_scroll[1]["width"] - after_scroll[1]["visible"]) < 2, after_scroll
    next_card = cards.nth(1)
    expect(next_card.locator("h3")).to_have_text(LONG_TITLE)
    mobile_card_readable(next_card)
    if width == 320:
        scroll_y = page.evaluate("scrollY")
        next_card.evaluate("card => card.scrollIntoView({block: 'center', inline: 'nearest', behavior: 'instant'})")
        capture(page, out, "property-card-next")
        page.evaluate("y => scrollTo({top: y, behavior: 'instant'})", scroll_y)
    rail.evaluate("rail => rail.scrollTo({left: 0, behavior: 'instant'})")
    assert home_card_sizes(rail)[1]["visible"] < 2


def cards_and_filters(page, api, out):
    UX.go(page, api.origin, "home")
    rail = page.locator("#home-uat-feed .web-cards")
    cards = rail.locator(".live-card")
    expect(cards).to_have_count(3)
    if page.viewport_size["width"] in PHONE_WIDTHS:
        mobile_home_rail(page, rail, out)
    else:
        sizes = home_card_sizes(rail)
        assert all(abs(card["width"] - card["visible"]) < 2 for card in sizes), sizes
    card = cards.filter(has_text="شقة الدوحة الأولى")
    expect(card).to_be_visible()
    card.scroll_into_view_if_needed()
    expect(card.locator(".live-card-purpose")).to_have_text("بيع")
    expect(card.locator(".live-facts")).to_contain_text("2 حمام")
    expect(card.locator(".web-listing-price")).to_contain_text("9,000,000 ريال يمني")
    expect(card.locator(".previous-listing-price")).to_contain_text("15,000,000")
    card.locator(".live-card-media img").evaluate("(img) => img.decode()")
    assert card.locator(".live-card-media img").evaluate("(img) => img.naturalWidth > 1")
    heart = card.get_by_role("button", name="احفظ في المفضلة")
    assert heart.evaluate("(node) => getComputedStyle(node).borderRadius === '50%'")
    heart.click()
    expect(card.get_by_role("button", name="إزالة من المفضلة")).to_have_attribute("aria-pressed", "true")
    compare = card.get_by_role("button", name="أضف للمقارنة")
    assert compare.bounding_box()["width"] < card.bounding_box()["width"] * .8
    compare.click()
    expect(card.get_by_role("button", name="مضاف للمقارنة")).to_have_attribute("aria-pressed", "true")
    capture(page, out, "property-card")
    card.get_by_role("button", name="إزالة من المفضلة").click()
    expect(heart).to_have_attribute("aria-pressed", "false")

    UX.go(page, api.origin, "categories")
    page.locator(".purpose-row").get_by_role("button", name="للبيع").click()
    rail = page.locator("[data-category-types]")
    toggle = rail.get_by_role("button", name="تصفية", exact=True)
    expect(rail.locator("button:last-child")).to_have_text("تصفية")
    expect(page.get_by_role("button", name="المزيد", exact=True)).to_have_count(0)
    expect(toggle).to_have_count(1)
    toggle.scroll_into_view_if_needed()
    toggle.click()
    expect(toggle).to_have_attribute("aria-expanded", "true")
    fields = page.locator("#catalog-category-filter")
    expect(fields.locator("[name=purpose]")).to_have_value("sale")
    expect(fields).to_be_visible()
    toggle.click()
    expect(fields).to_be_hidden()
    toggle.click()
    fields.locator("[name=min_price]").fill("1234.5")
    no_overflow(page)
    capture(page, out, "category-filter")
    fields.get_by_role("button", name="عرض النتائج").click()
    expect(page.locator("[data-live-content=list] .live-card")).to_have_count(3)
    expect(page.locator(".criteria-tags")).to_contain_text("1234.5")
    COMPARISON.click_compare(page, 43)
    page.locator('[data-comparison-strip]:visible [data-view=compare]').click()
    expect(page.locator(".aq-comparison-card")).to_have_count(2)
    expect(page.locator(".aq-comparison-facts")).to_contain_text(["المساحة", "السعي", "نوع الملكية", "صنعاء"])
    no_overflow(page)
    capture(page, out, "comparison")


def account(page, api, out):
    screens = {
        "account": ".account-dashboard[data-account-state=signed-in]",
        "profile": "form[data-web-form=profile]",
        "account-profile": "[data-platform-page=account-profile] form",
        "account-privacy": "[data-platform-page=account-privacy] [data-web-action='platform:erase-account']",
    }
    for route, content in screens.items():
        UX.go(page, api.origin, route)
        expect(page.locator(content)).to_be_visible()
        expect(page.get_by_text("الحساب جاهز")).to_have_count(0)
        if route == "account":
            expect(page.locator(".account-profile-name")).to_contain_text("حساب القبول الاصطناعي")
            capture(page, out, "account")
    UX.go(page, api.origin, "appearance")
    page.locator("select[name=theme]").select_option("dark")
    page.get_by_role("button", name="احفظ المظهر").click()
    expect(page.locator("html")).to_have_attribute("data-theme", "dark")
    UX.go(page, api.origin, "account-alerts")
    expect(page.locator(".notification-list")).to_be_visible()
    page.get_by_role("button", name="السجل الأخير").click()
    expect(page.locator(".notification-row")).to_have_count(3)
    no_overflow(page)
    capture(page, out, "notifications-dark")


def map_options(page, api, out, google=False):
    api.tile_error = False
    api.viewport_test = True
    UX.go(page, api.origin, "server-catalog?type=house&purpose=sale&mode=map")
    if google:
        expect(page.locator("#property-map [data-google-fixture]")).to_be_visible()
        page.wait_for_function("window.launchFixture.markers > 0")
    else:
        expect(page.locator("#property-map.leaflet-container")).to_be_visible()
        expect(page.locator(".leaflet-marker-icon").first).to_be_visible()
    page.get_by_role("button", name="البحث على الخريطة", exact=True).click()
    dialog = page.locator("#catalog-map-options")
    expect(dialog.locator('input[type="search"]')).to_have_count(1)
    expect(dialog.locator("[data-map-places]")).to_have_count(0)
    expect(dialog.locator("[name=type]")).to_have_value("house")
    expect(dialog.locator("[name=purpose]")).to_have_value("sale")
    assert api.viewport_requests[-1]["type"] == ["house"]
    no_overflow(page)
    if google:
        dialog.get_by_role("button", name="إغلاق").click()
        page.locator(".map-layers summary").click()
        layer = page.locator("[data-map-layer]")
        layer.select_option("satellite")
        assert page.evaluate("window.launchFixture.map.mapType") == "satellite"
        layer.select_option("leaflet")
        expect(page.locator("#property-map.leaflet-container")).to_be_visible()
    else:
        capture(page, out, "map-search")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", required=True, type=Path)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    with UX.serve(UX.SITE) as origin, sync_playwright() as driver:
        browser = driver.chromium.launch(executable_path=args.chromium, args=["--no-sandbox", "--no-proxy-server"])
        for width in WIDTHS:
            height = 844 if width < 900 else 1000
            api = W1Api(origin)
            with UX.make_context(browser, origin, width, height, api) as context:
                page = context.new_page()
                for case in (drawer, notifications, cards_and_filters, account):
                    case(page, api, args.out)
                    print(f"PASS {width} {case.__name__}", flush=True)
            api = UX.UxApi(origin)
            with UX.make_context(browser, origin, width, height, api) as context:
                map_options(context.new_page(), api, args.out)
                print(f"PASS {width} map_options", flush=True)
        api = GoogleMapApi(origin)
        with UX.make_context(browser, origin, 1440, 1000, api) as context:
            context.add_init_script("""
                window.AQER_GOOGLE_MAPS_WEB = {origin: location.origin, browserKey: 'fixture-maps-browser-configuration'};
                window.launchFixture = {markers: 0};
            """)
            map_options(context.new_page(), api, args.out, google=True)
            print("PASS 1440 google_layers_and_fallback", flush=True)
        browser.close()
    print(json.dumps({"passed": len(WIDTHS) * 5 + 1, "widths": WIDTHS, "fixture": "loopback only"}))


if __name__ == "__main__":
    main()
