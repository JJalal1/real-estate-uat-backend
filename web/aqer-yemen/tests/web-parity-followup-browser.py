"""Local web acceptance against a synthetic Doha v1 HTTP server."""

import argparse
import importlib.util
import json
import re
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlsplit
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("aqer_ux", Path(__file__).with_name("website-ux-browser.py"))
UX = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(UX)

POLICY = {"id": "b" * 64, "version": "synthetic-2", "terms_url": "https://example.test/terms",
          "rules_url": "https://example.test/rules"}
FORM = "[data-web-form='platform:listing-save']"
SELECT_REDUCTION = "[data-web-action='platform:reduce-price/42']"
PRICE_ENDPOINT = "/api/properties/42/price-reduction"


class FollowupApi(UX.UxApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.owner = True
        self.allowed = True
        self.listing_status = "published"
        self.review_status = "approved"
        self.rent = False
        self.price = 100000
        self.previous = None
        self.calls = []
        self.quote = None
        self.quotes = {}
        self.receipts = {}
        self.hold_preview = False
        self.preview_error = None
        self.drop_replies = 0
        self.wrong_operation_replies = 0
        self.replayed = []
        self.include_property = True
        self.preview_fees = (4500, 450)
        self.bad_policy_receipt = False
        self.photo_error = None
        self.photo_posts = 0

    def listing(self, listing_id=42):
        data = super().listing(listing_id)
        data.update(is_owner=self.owner, availability_status="available", can_delete=self.owner,
                    can_submit=False, status=self.listing_status, review_status=self.review_status,
                    price=self.price, display_price=self.price, previous_display_price=self.previous,
                    previous_price=self.previous * 3 if self.rent and self.previous is not None else self.previous)
        if self.allowed is not None:
            data["can_reduce_price"] = self.allowed and self.listing_status == "published"
        if self.rent:
            data.update(purpose="rent", price=300000, monthly_rent=self.price)
        return data

    def price_reduction(self, route, quoting, reply):
        request = route.request
        assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
        assert request.method == ("POST" if quoting else "PATCH")
        body = request.post_data_json
        self.calls.append(("quote" if quoting else "confirm", body))
        if not self.owner or not self.allowed:
            return reply({"code": "PRICE_REDUCTION_FORBIDDEN", "message": "Forbidden"}, 403)
        if self.listing_status != "published":
            return reply({"code": "LISTING_NOT_REDUCIBLE", "message": "Listing changed"}, 409)

        if quoting:
            assert set(body) == {"new_price"} and re.fullmatch(r"\d+\.\d{2}", body["new_price"])
            if self.preview_error:
                status, payload = self.preview_error
                return reply(payload, status)
            total_sai, platform_share = self.preview_fees
            self.quote = {"property_id": 42, "new_price": body["new_price"], "current_price": f"{self.price:.2f}",
                          "preview_id": f"synthetic-preview-{len(self.quotes) + 1}", "operation_id": str(uuid4()),
                          "expires_at": (datetime.now(timezone.utc) + timedelta(minutes=10)).isoformat(),
                          "currency": "YER", "purpose": "rent" if self.rent else "sale", "sai_term_id": 71,
                          "before": {"total_sai": "5000.00", "platform_share": "500.00", "broker_share": "4500.00"},
                          "after": {"total_sai": str(total_sai), "platform_share": str(platform_share),
                                    "broker_share": str(total_sai - platform_share)}}
            self.quotes[self.quote["preview_id"]] = self.quote
            if self.hold_preview is True:
                self.hold_preview = route
                return None
            return reply({"data": self.quote})

        assert set(body) == {"preview_id"}
        preview_id = body["preview_id"]
        quote = self.quotes.get(preview_id)
        if not quote:
            return reply({"code": "PRICE_PREVIEW_INVALID", "message": "Invalid preview"}, 422)
        replayed = preview_id in self.receipts
        if not replayed:
            if datetime.fromisoformat(quote["expires_at"]) <= datetime.now(timezone.utc):
                return reply({"code": "PRICE_PREVIEW_EXPIRED", "message": "Expired preview"}, 410)
            if f"{self.price:.2f}" != quote["current_price"]:
                return reply({"code": "PRICE_PREVIEW_STALE", "message": "Price changed"}, 409)
            self.previous = self.price
            self.price = float(quote["new_price"])
            self.receipts[preview_id] = {"saved": True, "operation_id": quote["operation_id"], "applied_price": quote["new_price"]}
        receipt = {**self.receipts[preview_id], "replayed": replayed}
        self.replayed.append(replayed)
        if self.include_property:
            receipt["property"] = self.listing()
        if self.drop_replies:
            self.drop_replies -= 1
            return route.abort("internetdisconnected")
        if self.wrong_operation_replies:
            self.wrong_operation_replies -= 1
            receipt["operation_id"] = str(uuid4())
        return reply({"data": receipt})

    def handle(self, route):
        request = route.request
        url = urlsplit(request.url)
        if f"{url.scheme}://{url.netloc}" != self.origin:
            return super().handle(route)

        def reply(data, code=200):
            return route.fulfill(status=code, json=data, headers={"Cache-Control": "no-store"})

        if url.path.startswith("/api/property-media/"):
            return route.fulfill(content_type="image/webp", path=UX.SITE / "dist/assets/photos/sanaa-house.webp")
        if url.path == "/api/properties/mine/list":
            return reply({"data": [self.listing()], "meta": {"last_page": 1, "collection": "active"}})
        if url.path == "/api/ai/privacy":
            return reply({"data": {"eligible": True, "document": {"version": "synthetic"},
                                   "purposes": [{"key": "voice", "accepted": True}]}})
        if url.path in (PRICE_ENDPOINT + "/quote", PRICE_ENDPOINT):
            return self.price_reduction(route, url.path.endswith("/quote"), reply)
        if self.policy_required and url.path in ("/api/account/ugc-policy", "/api/account/ugc-policy/accept"):
            self.policy_requests.append(request.method)
            if request.method == "POST":
                assert request.post_data_json == {"policy_id": POLICY["id"], "accepted": True}
                if self.bad_policy_receipt:
                    return reply({"data": {"policy": {**POLICY, "version": "older"}, "accepted": True}})
                self.policy_accepted = True
            return reply({"data": {"policy": POLICY, "accepted": self.policy_accepted}})
        if url.path.startswith("/api/listing-editor-drafts/") and "/images/" in url.path and request.method == "POST":
            self.photo_posts += 1
            if self.photo_error == 428:
                self.policy_required = True
                self.policy_accepted = False
                self.photo_error = None
                return reply({"code": "ugc_policy_acceptance_required", "policy": POLICY}, 428)
            if self.photo_error == "offline":
                self.photo_error = None
                return route.abort("internetdisconnected")
        return super().handle(route)


def go(page, api, route):
    UX.go(page, api.origin, route)


def open_price(page, api, route="account-listings"):
    go(page, api, route)
    if route == "account-listings":
        page.get_by_label("إجراءات منزل القبول الاصطناعي").click()
    page.locator(SELECT_REDUCTION).click()
    panel = page.get_by_role("dialog", name="تخفيض السعر")
    expect(panel).to_be_visible()
    return panel


def owner_price(page, api, out):
    api.include_property = False
    UX.login(page, api.origin)
    go(page, api, "home")
    page.locator("#home-uat-feed [data-web-action='live-compare/42']").first.click()
    go(page, api, "account-listings")
    menu = page.get_by_label("إجراءات منزل القبول الاصطناعي")
    menu.focus()
    page.keyboard.press("Enter")
    expect(page.get_by_role("link", name="تعديل", exact=True)).to_be_visible()
    expect(page.get_by_role("button", name="حذف", exact=True)).to_have_count(0)
    expect(page.locator("#toast")).not_to_have_class("on")
    page.screenshot(path=out / "price-owner-menu.png")
    page.locator(SELECT_REDUCTION).click()
    panel = page.get_by_role("dialog", name="تخفيض السعر")
    new_price = panel.get_by_label("السعر الجديد")
    for invalid in ("", "-5", "صفر", "0", "100000", "100001"):
        new_price.fill(invalid)
        panel.get_by_role("button", name="معاينة التخفيض").click()
        expect(new_price).to_have_attribute("aria-invalid", "true")
    assert not api.calls
    new_price.fill("٩٠٬٠٠٠")
    panel.get_by_role("button", name="معاينة التخفيض").click()
    confirm = panel.get_by_role("button", name="أكّد تخفيض السعر")
    expect(confirm).to_be_enabled()
    for value in api.preview_fees:
        shown = page.evaluate("n => new Intl.NumberFormat('ar-YE-u-nu-latn').format(n)", value)
        expect(panel.get_by_role("table")).to_contain_text(shown)
    assert api.calls == [("quote", {"new_price": "90000.00"})]
    page.screenshot(path=out / "price-owner-preview.png")
    reads = sum(item["path"] == "/properties/42" for item in api.requests)
    confirm.click()
    expect(panel).to_be_hidden()
    expect(page.locator("[data-platform-status]")).to_contain_text("تم تخفيض السعر")
    current = page.evaluate("new Intl.NumberFormat('ar-YE-u-nu-latn').format(90000)")
    expect(page.locator("[data-managed-price]")).to_contain_text(current)
    expect(page.locator("[data-managed-price] del")).to_be_visible()
    assert api.calls[-1] == ("confirm", {"preview_id": api.quote["preview_id"]})
    assert sum(item["path"] == "/properties/42" for item in api.requests) == reads + 1
    assert not any(item["path"] == "/properties/42" and item["method"] != "GET" for item in api.requests)
    go(page, api, "home")
    expect(page.locator("#home-uat-feed del").first).to_be_visible()
    go(page, api, "compare")
    expect(page.locator(".aq-comparison-facts tbody del")).to_be_visible()
    go(page, api, "server-catalog")
    expect(page.locator("#other-view .live-card del").first).to_be_visible()
    favorite = page.locator("#other-view [data-web-action='live-saved/42']").first
    favorite.click()
    expect(favorite).to_have_attribute("aria-pressed", "true")
    go(page, api, "saved")
    expect(page.locator("#other-view .live-card del").first).to_be_visible()
    go(page, api, "live-property/42")
    expect(page.locator(".live-detail-summary del")).to_be_visible()
    expect(page.locator("#toast")).not_to_have_class("on")
    page.screenshot(path=out / "price-owner-detail.png")


def unauthorized_price(page, api, out):
    go(page, api, "account-listings")
    expect(page.get_by_role("heading", name="سجّل الدخول للمتابعة")).to_be_visible()
    expect(page.locator(SELECT_REDUCTION)).to_have_count(0)
    api.owner = False
    UX.login(page, api.origin)
    go(page, api, "account-listings")
    expect(page.get_by_text("منزل القبول الاصطناعي")).to_be_visible()
    expect(page.locator(SELECT_REDUCTION)).to_have_count(0)
    page.screenshot(path=out / "price-unauthorized.png")
    go(page, api, "platform/listing-status/42")
    expect(page.get_by_role("heading", name="منزل القبول الاصطناعي")).to_be_visible()
    expect(page.locator(SELECT_REDUCTION)).to_have_count(0)
    api.owner, api.allowed = True, None
    go(page, api, "account-listings")
    page.get_by_label("إجراءات منزل القبول الاصطناعي").click()
    expect(page.locator(SELECT_REDUCTION)).to_have_count(0)
    api.allowed, api.listing_status = True, "draft"
    go(page, api, "platform/listing-status/42")
    expect(page.locator("[data-managed-price]")).to_be_visible()
    expect(page.locator(SELECT_REDUCTION)).to_have_count(0)
    assert not api.calls


def changed_preview_input(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    price = panel.get_by_label("السعر الجديد")
    preview = panel.get_by_role("button", name="معاينة التخفيض")
    confirm = panel.get_by_role("button", name="أكّد تخفيض السعر")
    api.hold_preview = True
    price.fill("90000")
    preview.click()
    expect(panel.get_by_role("status")).to_contain_text("جارٍ تحميل")
    price.fill("88000")
    api.hold_preview.fulfill(json={"data": api.quote})
    expect(preview).to_be_enabled()
    expect(confirm).to_be_hidden()
    preview.click()
    expect(confirm).to_be_enabled()
    assert api.calls == [("quote", {"new_price": "90000.00"}), ("quote", {"new_price": "88000.00"})]


def request_preview(panel):
    panel.get_by_label("السعر الجديد").fill("90000")
    panel.get_by_role("button", name="معاينة التخفيض").click()
    return panel.get_by_role("button", name="أكّد تخفيض السعر")


def price_forbidden(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    status = panel.get_by_role("status")
    api.allowed = False
    confirm = request_preview(panel)
    expect(status).to_contain_text("صلاحية حسابك لا تتيح تخفيض سعر هذا الإعلان")
    expect(confirm).to_be_hidden()
    api.allowed = True
    confirm = request_preview(panel)
    expect(confirm).to_be_visible()
    api.allowed = False
    confirm.click()
    expect(status).to_contain_text("صلاحية حسابك لا تتيح تخفيض سعر هذا الإعلان")
    expect(panel.get_by_role("button", name="معاينة التخفيض")).to_be_disabled()
    assert api.price == 100000 and not api.receipts
    assert [stage for stage, _ in api.calls] == ["quote", "quote", "confirm"]


def price_changed(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    confirm = request_preview(panel)
    expect(confirm).to_be_visible()
    api.price = 95000
    confirm.click()
    expect(panel.get_by_role("status")).to_contain_text("تغيّر السعر أو السعي")
    expect(panel.get_by_role("button", name="معاينة التخفيض")).to_be_disabled()
    assert api.price == 95000 and not api.receipts
    assert [stage for stage, _ in api.calls] == ["quote", "confirm"]


def expired_price_preview(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    confirm = request_preview(panel)
    expect(confirm).to_be_visible()
    expired_id = api.quote["preview_id"]
    api.quote["expires_at"] = "2000-01-01T00:00:00+00:00"
    confirm.click()
    expect(panel.get_by_role("status")).to_contain_text("انتهت صلاحية المعاينة")
    expect(confirm).to_be_hidden()
    expect(panel.get_by_label("السعر الجديد")).to_have_value("90000")
    assert api.price == 100000 and not api.receipts and len(api.quotes) == 1
    panel.get_by_role("button", name="معاينة التخفيض").click()
    expect(confirm).to_be_enabled()
    assert api.quote["preview_id"] != expired_id and not api.receipts
    confirm.click()
    expect(panel).to_be_hidden()
    assert api.price == 90000 and len(api.receipts) == 1


def lost_reply_replays_confirmation(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    api.drop_replies = 1
    request_preview(panel).click()
    expect(panel).to_be_hidden()
    expect(page.locator("[data-platform-status]")).to_contain_text("تم تخفيض السعر")
    same_confirmation = ("confirm", {"preview_id": api.quote["preview_id"]})
    assert api.calls == [("quote", {"new_price": "90000.00"}), same_confirmation, same_confirmation]
    assert api.replayed == [False, True] and len(api.receipts) == 1


def verification_requires_matching_receipt(page, api, out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    api.drop_replies = 2
    api.wrong_operation_replies = 1
    request_preview(panel).click()
    verify = panel.get_by_role("button", name="تحقّق من التخفيض")
    expect(verify).to_be_focused()
    expect(panel.get_by_role("status")).to_contain_text("تعذّر تأكيد حفظ التخفيض")
    expect(panel.get_by_label("السعر الجديد")).to_be_disabled()
    expect(page.locator("[data-managed-price] del")).to_have_count(0)
    page.screenshot(path=out / "price-save-failure.png")

    verify.click()
    expect(verify).to_be_focused()
    expect(panel.get_by_role("status")).to_contain_text("تعذّر تأكيد حفظ التخفيض")
    expect(page.locator("[data-managed-price] del")).to_have_count(0)
    verify.click()
    expect(panel).to_be_hidden()
    expect(page.locator("[data-managed-price] del")).to_be_visible()
    assert api.calls == [("quote", {"new_price": "90000.00"})] + [("confirm", {"preview_id": api.quote["preview_id"]})] * 4
    assert api.replayed == [False, True, True, True] and len(api.receipts) == 1


def quote_errors(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    api.preview_error = (409, {"code": "SAI_TERMS_MISSING", "message": "Missing Sai terms"})
    confirm = request_preview(panel)
    expect(panel.get_by_role("status")).to_contain_text("راجع شروط السعي")
    expect(panel.get_by_role("table")).to_have_count(0)
    api.preview_error = (422, {"errors": {"new_price": ["السعر الجديد غير مقبول."]}})
    panel.get_by_role("button", name="معاينة التخفيض").click()
    expect(panel.get_by_role("status")).to_contain_text("السعر الجديد غير مقبول")
    expect(panel.get_by_label("السعر الجديد")).to_have_attribute("aria-invalid", "true")
    expect(confirm).to_be_hidden()
    assert not api.receipts and len(api.calls) == 2


def direct_receipt(page, api, _out):
    api.rent = True
    api.preview_fees = (4375, 415)
    UX.login(page, api.origin)
    panel = open_price(page, api, "platform/listing-status/42")
    expect(panel.get_by_text("الإيجار الشهري الحالي")).to_be_visible()
    reads = sum(item["path"] == "/properties/42" for item in api.requests)
    panel.get_by_label("السعر الجديد").fill("90000")
    panel.get_by_role("button", name="معاينة التخفيض").click()
    for value in api.preview_fees:
        shown = page.evaluate("n => new Intl.NumberFormat('ar-YE-u-nu-latn').format(n)", value)
        expect(panel.get_by_role("table")).to_contain_text(shown)
    panel.get_by_role("button", name="أكّد تخفيض السعر").click()
    previous = page.evaluate("new Intl.NumberFormat('ar-YE-u-nu-latn').format(100000)")
    expect(page.locator("[data-managed-price] del")).to_contain_text(previous)
    assert sum(item["path"] == "/properties/42" for item in api.requests) == reads


def reduction_preserves_delete_eligibility(page, api, _out):
    UX.login(page, api.origin)
    go(page, api, "account-listings")
    menu = page.get_by_label("إجراءات منزل القبول الاصطناعي")
    actions = page.locator(".listing-card-operations .web-actions").locator("a, button")

    def expect_actions(labels):
        page.evaluate("window.aqUI.refresh()")
        menu.click()
        expect(actions).to_have_text(labels)

    # The server's can_delete flag already exists on published listings.
    assert api.listing()["can_delete"] is True
    api.allowed = False
    expect_actions(["تعديل"])
    api.listing_status, api.review_status = "draft", "returned_for_correction"
    expect_actions(["تعديل", "حذف"])

    api.allowed = True
    expect_actions(["تعديل", "حذف"])
    api.listing_status, api.review_status = "published", "approved"
    expect_actions(["تعديل", "تخفيض السعر"])

    assert page.locator("script[src*='web-price-reduction.js']").count() == 0
    assert not api.calls


def draft_failure(page, api, out):
    UX.login(page, api.origin)
    go(page, api, "listing-create")
    editor = page.locator(FORM)
    title = editor.locator("[name=title]")
    photo = editor.locator("[name=images]")
    status = page.locator("[data-draft-feedback]")
    save = page.locator("[data-draft-op=save]")
    api.photo_error = 428
    title.fill("مسودة اختبار لفشل رفع الصورة")
    photo.set_input_files({"name": "synthetic.png", "mimeType": "image/png", "buffer": UX.FIXTURES.FIXTURE.PNG})
    save.click()
    expect(status).to_have_attribute("data-state", "policy")
    expect(page.get_by_role("dialog")).to_have_count(0)
    assert len(api.drafts) == 1 and api.photo_posts == 1
    review = page.locator("[data-draft-op=review-policy]")
    review.click()
    panel = page.get_by_role("dialog")
    panel.get_by_role("button", name="ليس الآن").click()
    expect(panel).to_have_count(0)
    save.click()
    expect(status).to_have_attribute("data-state", "policy")
    assert api.photo_posts == 1
    api.bad_policy_receipt = True
    review.click()
    panel.get_by_role("button", name="أوافق وأتابع").click()
    expect(panel.get_by_role("status")).to_contain_text("تعذّر تسجيل الموافقة")
    assert api.photo_posts == 1 and not api.policy_accepted
    api.bad_policy_receipt = False
    api.photo_error = "offline"
    panel.get_by_role("button", name="أوافق وأتابع").click()
    expect(status).to_have_attribute("data-state", "error")
    expect(status).to_contain_text("محفوظة على هذا الجهاز")
    expect(status).to_contain_text("تعذّر تأكيد حفظ التقدم في حسابك")
    assert api.photo_posts == 2 and not next(iter(api.drafts.values()))["images"]
    expect(page.locator("#toast")).not_to_have_class("on")
    page.screenshot(path=out / "draft-photo-failure.png")
    page.reload(wait_until="domcontentloaded")
    expect(page.get_by_role("heading", name="سجّل الدخول للمتابعة")).to_be_visible()
    UX.login(page, api.origin)
    go(page, api, "listing-create")
    expect(title).to_have_value("مسودة اختبار لفشل رفع الصورة")
    assert photo.evaluate("input => input.files[0].name") == "synthetic.png"
    save.click()
    expect(status).to_have_attribute("data-state", "saved")
    assert api.photo_posts == 3
    draft, = api.drafts.values()
    assert len(draft["images"]) == 1


def layout(page, api, out):
    width = page.viewport_size["width"]
    go(page, api, "appearance")
    page.locator("select[name=theme]").select_option("dark")
    page.get_by_role("button", name="احفظ المظهر").click()
    expect(page.locator("html")).to_have_attribute("data-theme", "dark")
    go(page, api, "profile")
    font = page.evaluate("getComputedStyle(document.documentElement).fontSize")
    page.locator("select[name=textSize]").select_option("large")
    page.get_by_role("button", name="احفظ التفضيلات").click()
    assert page.evaluate("getComputedStyle(document.documentElement).fontSize") != font

    def check(route, visible):
        go(page, api, route)
        expect(page.locator(visible).first).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1"), route
        assert page.evaluate("getComputedStyle(document.body).direction") == "rtl", route

    check("home", ".home-shortcuts button")
    check("categories", ".category-filter-button")
    page.locator(".category-filter-button").click()
    expect(page.get_by_role("button", name="شارك البحث")).to_be_visible()
    expect(page.get_by_role("button", name="احفظ البحث")).to_be_visible()
    check("server-catalog?mode=map", ".map-result-bar")
    check("live-property/42", ".live-detail-summary")
    check("services", "#other-view .web-page")
    check("support", "#other-view .web-page")
    check("account", ".account-dashboard")
    expect(page.locator("[data-web-action^='platform:reduce-price']")).to_have_count(0)
    UX.login(page, api.origin)
    check("account", ".account-dashboard")
    check("messages", ".inbox-filters")
    check("listing-create", "[data-listing-next]")
    check("account-listings", "[data-managed-price]")
    if width in (320, 1024, 1280):
        panel = open_price(page, api)
        panel.get_by_label("السعر الجديد").fill("90000")
        panel.get_by_role("button", name="معاينة التخفيض").click()
        expect(panel.get_by_role("button", name="أكّد تخفيض السعر")).to_be_visible()
        assert panel.evaluate("el => el.scrollWidth <= el.clientWidth + 1")
        assert panel.evaluate("el => getComputedStyle(el).backgroundColor === getComputedStyle(document.querySelector('.platform-surface')).backgroundColor")
        page.screenshot(path=out / f"price-dark-large-{width}.png")


def zoom_and_short_viewport(page, api, _out):
    UX.login(page, api.origin)
    panel = open_price(page, api)
    page.evaluate("document.documentElement.style.fontSize = '200%'")
    page.set_viewport_size({"width": 320, "height": 440})
    panel.get_by_label("السعر الجديد").fill("90000")
    panel.get_by_role("button", name="معاينة التخفيض").click()
    confirm = panel.get_by_role("button", name="أكّد تخفيض السعر")
    confirm.scroll_into_view_if_needed()
    expect(confirm).to_be_in_viewport()
    assert panel.evaluate("el => el.scrollWidth <= el.clientWidth + 1")
    expect(panel.get_by_role("button", name="إلغاء")).to_be_enabled()


def voice_permission_denied(page, api, _out):
    UX.login(page, api.origin)
    go(page, api, "home")
    page.evaluate("""() => {
        navigator.mediaDevices.getUserMedia = async () => { throw new DOMException('Denied', 'NotAllowedError'); };
    }""")
    page.locator("#float-search").click()
    panel = page.locator("#panel.smart-search")
    query = panel.get_by_role("textbox", name="وصف العقار المطلوب")
    query.fill("شقة في صنعاء قرب Avenue 12")
    panel.get_by_role("button", name="الإدخال الصوتي").click()
    panel.get_by_role("button", name="سجّل وصفًا صوتيًا").click()
    expect(panel.locator("[data-voice-status]")).to_contain_text("تحقّق من إذن الميكروفون")
    expect(query).to_have_value("شقة في صنعاء قرب Avenue 12")
    assert not any(item["path"] == "/ai/transcribe" for item in api.requests)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    cases = [("owner-confirm-and-refresh", 390, owner_price), ("non-owner-and-guest", 390, unauthorized_price),
             ("stale-preview-after-input-change", 390, changed_preview_input), ("price-reduction-forbidden", 390, price_forbidden),
             ("listing-price-changed-after-quote", 390, price_changed), ("price-preview-expired", 390, expired_price_preview),
             ("lost-price-confirmation-replays-same-preview", 390, lost_reply_replays_confirmation),
             ("verification-requires-matching-operation", 390, verification_requires_matching_receipt), ("price-quote-errors", 390, quote_errors),
             ("policy-receipt-and-photo-failure", 390, draft_failure),
             ("owner-receipt-without-reload", 1280, direct_receipt), ("reduction-preserves-delete-eligibility", 390, reduction_preserves_delete_eligibility),
             ("zoom-200-short-viewport", 320, zoom_and_short_viewport), ("microphone-denied-preserves-query", 390, voice_permission_denied)]
    cases += [(f"rtl-dark-large-{width}", width, layout) for width in (320, 360, 390, 430, 1024, 1280)]
    results = []
    with UX.serve(UX.SITE) as origin, sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=args.chromium, args=["--no-sandbox"])
        for name, width, check in cases:
            api = FollowupApi(origin)
            with UX.make_context(browser, origin, width, 844, api) as context:
                page = context.new_page()
                page.set_default_timeout(5500)
                errors = []
                page.on("pageerror", lambda error: errors.append(str(error)))
                try:
                    check(page, api, args.out)
                    assert not errors, errors
                    results.append({"name": name, "passed": True})
                    print("PASS", name, flush=True)
                except Exception as error:
                    page.screenshot(path=args.out / f"failed-{name}.png")
                    results.append({"name": name, "passed": False, "error": str(error) or repr(error), "route": page.url})
                    print("FAIL", name, page.url, error or repr(error), flush=True)
        browser.close()
    (args.out / "followup-results.json").write_text(json.dumps(results, ensure_ascii=False, indent=2))
    print(f"{sum(row['passed'] for row in results)}/{len(results)} follow-up cases passed")
    return 0 if all(row["passed"] for row in results) else 1


if __name__ == "__main__":
    raise SystemExit(main())
