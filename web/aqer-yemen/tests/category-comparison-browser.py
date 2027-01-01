"""Verify categories and public property comparison against deterministic local responses."""

import argparse
import importlib.util
import sys
import json
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
SITE = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("suite", Path(__file__).with_name("website-ux-browser.py"))
SUITE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(SUITE)

class Api(SUITE.UxApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.pending = None
        self.fail_catalog = False
        self.hidden = set()
        self.detail_errors = {}
        self.bad_visibility = False
        self.prices = {42: 9000000, 43: 11000000, 44: 8000000}
        self.details_seen = []
        self.sai_seen = []

    def listing(self, listing_id=42):
        data = super().listing(listing_id)
        titles = {42:"شقة الدوحة الأولى", 43:"شقة الدوحة الثانية", 44:"منزل الدوحة الثالث"}
        data.update(title=titles[listing_id], purpose="sale", type="house" if listing_id == 44 else "apartment",
                    status="published", area_m2={42: 500, 43: 400, 44: 550}[listing_id],
                    area_value={42: 500, 43: 400, 44: 550}[listing_id], area_unit='sqm',
                    price=self.prices[listing_id], display_price=self.prices[listing_id],
                    previous_display_price=15000000 if listing_id == 42 else None,
                    bedrooms=3 if listing_id != 43 else 2,
                    bathrooms=2 if listing_id != 43 else None,
                    address="صنعاء، مديرية الثورة", currency="YER",
                    has_parking=listing_id != 43, tenure_type="freehold")
        if listing_id == 43:
            data.update(main_image=None, image_urls=[], images=[])
        return data

    def handle(self, route):
        req = route.request
        url = urlsplit(req.url)
        if f"{url.scheme}://{url.netloc}" != self.origin:
            return super().handle(route)
        if url.path.startswith("/api/property-media/"):
            return route.fulfill(content_type="image/webp", path=SITE / "dist/assets/photos/sanaa-house.webp")
        if not url.path.startswith("/api/properties"):
            return super().handle(route)
        def reply(payload, code=200):
            return route.fulfill(status=code, json=payload, headers={"Cache-Control":"no-store"})
        if url.path == "/api/properties":
            query = parse_qs(url.query)
            if self.pending is True:
                self.pending = route
                return None
            if self.fail_catalog:
                return reply({},503)
            rows = [self.listing(i) for i in self.prices if i not in self.hidden]
            for key in ("purpose","type"):
                if key in query:
                    rows = [listing for listing in rows if listing[key] in query[key]]
            return reply({"data": rows,"meta":{"total":len(rows),"last_page":1}})
        if url.path == "/api/properties/visible":
            ids = [int(i) for i in parse_qs(url.query).get("ids[]", [])]
            assert "authorization" not in req.headers
            visible = ["unexpected"] if self.bad_visibility else [i for i in ids if i not in self.hidden]
            return reply({"data":{"property_ids":visible}})
        parts = url.path.split("/")
        if len(parts) >= 4 and parts[3].isdigit():
            item_id = int(parts[3])
            if len(parts) == 5 and parts[4] == "sai":
                self.sai_seen.append(item_id)
                assert "authorization" not in req.headers
                return reply({"data":{"sai":{"display_text":"السعي ٤٥٠٠٠ YER - يتحمله البائع"} if item_id == 42 else None}})
            if len(parts) == 4:
                self.details_seen.append(item_id)
                if item_id in self.detail_errors:
                    return reply({}, self.detail_errors[item_id])
                return reply({"data":self.listing(item_id)})
        return super().handle(route)

def click_compare(page, item_id):
    page.locator(f'[data-live-content=list] .live-card [data-web-action="live-compare/{item_id}"]').click()

def no_overflow(page):
    assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), "document overflow"

def stored_ids(page):
    return page.evaluate("JSON.parse(localStorage.getItem('aqer.web.live-compare.1') || '[]').map(item => item.id)")

def run(page, api, width, output):
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    api.pending = True
    SUITE.go(page, api.origin, "categories")
    expect(page.locator("[data-live-content=list]")).to_have_attribute("aria-busy","true")
    expect(page.locator(".category-empty")).to_have_count(0)
    page.wait_for_timeout(180)
    assert api.pending is not True
    pending = api.pending
    api.pending = None
    pending.fulfill(json={"data":[],"meta":{"total":0}}, headers={"Cache-Control":"no-store"})
    pic = page.locator(".category-empty img")
    expect(pic).to_be_visible()
    page.wait_for_function("document.querySelector('.category-empty img')?.naturalWidth === 186")
    buttons = page.locator(".purpose-row button").all()
    assert len(buttons) == 2
    assert all(0 <= button.bounding_box()["x"] < button.bounding_box()["x"] + button.bounding_box()["width"] <= width for button in buttons)
    rail = page.locator("[data-category-types]")
    expect(rail.locator("[data-type]")).to_have_count(9)
    filter_button = rail.locator("button:last-child")
    expect(filter_button).to_have_text("تصفية")
    expect(page.locator(".catalog-category-title")).to_contain_text("عقارات للإيجار")
    expect(page.locator("[data-comparison-strip]:visible")).to_have_count(0)
    no_overflow(page)
    filter_button.click()
    expect(page.get_by_role("button",name="عرض النتائج", exact=True)).to_be_visible()
    expect(page.get_by_role("button",name="احفظ البحث")).to_be_visible()
    expect(page.get_by_role("button",name="شارك البحث")).to_be_visible()
    filter_button.click()
    expect(page.get_by_role("button",name="عرض النتائج", exact=True)).to_be_hidden()
    api.fail_catalog = True
    page.locator('.purpose-row [data-purpose="بيع"]').click()
    expect(page.locator("[data-live-content=list]")).to_contain_text("تعذّر جلب الإعلانات")
    expect(page.locator(".category-empty")).to_have_count(0)
    api.fail_catalog = False
    page.get_by_role("button", name="أعد المحاولة").click()
    expect(page.locator("[data-live-content=list] .live-card")).to_have_count(3)
    expect(page.locator(".category-empty")).to_have_count(0)
    click_compare(page, 42)
    expect(page.locator("[data-comparison-strip]:visible")).to_contain_text("اختر العقار الثاني (1 من 2)")
    if width < 900:
        dock = page.locator("#bottom-nav [data-comparison-strip]")
        assert dock.is_visible()
        assert dock.bounding_box()["y"] + dock.bounding_box()["height"] <= page.locator("#bottom-nav .nav-inner").bounding_box()["y"]
    page.locator('[data-category-types] [data-type="فلل"]').click()
    expect(page.locator(".catalog-category-title")).to_contain_text("فلل للبيع")
    expect(pic).to_be_visible()
    assert stored_ids(page) == ["42"]
    if output:
        page.wait_for_function("getComputedStyle(document.getElementById('toast')).opacity === '0'")
        page.screenshot(path=str(output / f"after-categories-{width}.png"), full_page=False)
    page.locator("[data-comparison-strip]:visible [data-view=compare]").click()
    expect(page.locator("#screen-title")).to_contain_text("مقارنة العقارات")
    expect(page.locator(".aq-comparison-card")).to_have_count(1)
    expect(page.locator(".aq-comparison-card")).to_contain_text("شقة الدوحة الأولى")
    expect(page.locator(".aq-comparison-price del")).to_contain_text("15,000,000")
    expect(page.get_by_role("link", name="اختر العقار الثاني")).to_be_visible()
    expect(page.get_by_role("button", name="الاختلافات فقط")).to_be_disabled()
    expect(page.locator(".aq-comparison-facts")).to_contain_text(["المساحة", "السعي", "نوع الملكية", "صنعاء"])
    expect(page.get_by_role("link", name="الدعم", exact=True)).to_be_visible()
    expect(page.get_by_role("link", name="الخصوصية والبيانات", exact=True)).to_be_visible()
    no_overflow(page)
    if output:
        page.wait_for_function("document.querySelector('.aq-comparison-photo img[data-live-image]')?.naturalWidth > 1")
        page.screenshot(path=str(output / f"after-comparison-one-{width}.png"), full_page=True)
    page.get_by_role("link", name="اختر العقار الثاني").click()
    page.locator('[data-category-types] [data-type=""]').click()
    click_compare(page, 43)
    expect(page.locator("[data-comparison-strip]:visible")).to_contain_text("قارن العقارين (2 من 2)")
    click_compare(page, 44)
    assert stored_ids(page) == ["43", "42"]
    page.locator("[data-comparison-strip]:visible [data-view=compare]").click()
    expect(page.locator(".aq-comparison-card")).to_have_count(2)
    expect(page.locator(".aq-comparison-summary")).to_contain_text("أقل سعرًا")
    expect(page.locator(".aq-comparison-photo img[data-missing-image]")).to_have_count(1)
    expect(page.locator(".aq-comparison-facts").first).to_contain_text("غير مذكور")
    page.get_by_role("button",name="الاختلافات فقط").click()
    expect(page.get_by_role("row",name="العنوان",exact=False)).to_have_count(0)
    expect(page.get_by_role("row",name="المساحة",exact=False)).to_be_visible()
    page.get_by_role("button",name="كل المواصفات").click()
    expect(page.get_by_role("row",name="العنوان",exact=False)).to_be_visible()
    no_overflow(page)
    if output:
        page.wait_for_function("getComputedStyle(document.getElementById('toast')).opacity === '0' && document.querySelector('.aq-comparison-photo img[data-live-image]')?.naturalWidth > 1")
        page.screenshot(path=str(output / f"after-comparison-two-{width}.png"), full_page=True)
    page.locator('[data-web-action="live-compare-replace/43"]').click()
    expect(page.locator("[data-comparison-strip]:visible")).to_contain_text("اختر العقار البديل")
    page.locator('[data-category-types] [data-type=""]').click()
    click_compare(page, 44)
    expect(page.locator(".aq-comparison-card")).to_have_count(2)
    expect(page.get_by_role("heading",name="منزل الدوحة الثالث")).to_be_visible()
    assert stored_ids(page) == ["44","42"]
    api.prices[42] = 8500000
    page.get_by_role("button", name="تحديث البيانات").click()
    expect(page.locator(".aq-comparison-price").last).to_contain_text("8,500,000")
    api.detail_errors[42] = 503
    page.get_by_role("button", name="تحديث البيانات").click()
    expect(page.locator("[data-live-stored=compare]")).to_contain_text("تعذّر التحقق")
    expect(page.locator(".aq-comparison-card")).to_have_count(0)
    assert stored_ids(page) == ["44","42"]
    api.detail_errors[42] = 200
    page.get_by_role("button", name="تحديث البيانات").click()
    expect(page.locator("[data-live-stored=compare]")).to_contain_text("تعذّر التحقق")
    assert stored_ids(page) == ["44","42"]
    api.detail_errors.pop(42)
    api.bad_visibility = True
    page.get_by_role("button", name="تحديث البيانات").click()
    expect(page.locator("[data-live-stored=compare]")).to_contain_text("تعذّر التحقق")
    assert stored_ids(page) == ["44","42"]
    api.bad_visibility = False
    api.detail_errors[42] = 403
    page.get_by_role("button", name="تحديث البيانات").click()
    expect(page.locator(".aq-comparison-card")).to_have_count(1)
    expect(page.locator("[data-live-stored=compare]")).to_contain_text("لم تعد متاحة")
    assert stored_ids(page) == ["44"]
    assert 42 in api.sai_seen
    page.get_by_role("link", name="عرض العقار").click()
    expect(page.locator(".live-detail-summary h2")).to_contain_text("منزل الدوحة الثالث")
    page.locator("#back").click()
    expect(page.locator(".aq-comparison-card")).to_have_count(1)
    page.locator('[data-web-action="live-compare-remove/44"]').click()
    expect(page.get_by_role("heading",name="اختر عقارين للمقارنة")).to_be_visible()
    assert stored_ids(page) == []
    assert not errors, errors

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--chromium", required=True, type=Path)
    parser.add_argument("--out", type=Path, help="Optional directory for screenshots")
    args = parser.parse_args()
    if args.out:
        args.out.mkdir(parents=True, exist_ok=True)

    viewports = [(320, 760, "dark", True), (390, 844, "light", False),
                 (430, 900, "dark", True), (1440, 1040, "light", False)]
    with SUITE.serve(SITE) as origin, sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=str(args.chromium.resolve()), args=["--no-sandbox"])
        try:
            for width, height, theme, large in viewports:
                api = Api(origin)
                with SUITE.make_context(browser, origin, width, height, api) as context:
                    context.add_init_script(
                        f"localStorage.setItem('aqer.web.theme', '{theme}'); document.addEventListener("
                        f"'DOMContentLoaded', ()=>document.body.classList.toggle('web-large-text',{json.dumps(large)}))"
                    )
                    page = context.new_page()
                    page.set_default_timeout(4500)
                    run(page, api, width, args.out)
                print(f"PASS {width}px {theme} large={large}", flush=True)
        finally:
            browser.close()


if __name__ == "__main__":
    main()
