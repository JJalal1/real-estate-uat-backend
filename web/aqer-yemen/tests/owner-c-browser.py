#!/usr/bin/env python3
"""Browser acceptance of the owner's six changes with a local API."""

import argparse
import json
import runpy
from pathlib import Path
from urllib.parse import parse_qs

from playwright.sync_api import expect, sync_playwright


integration = runpy.run_path(str(Path(__file__).with_name("ab-integration-browser.py")))


class OwnerFixture(integration["Fixture"]):
    def __init__(self):
        super().__init__()
        self.paid = False
        self.confirm_erasure = False
        self.active_rows = [
            {"id": 91, "title": "إعلان قابل للتصحيح", "is_owner": True, "review_status": "returned_for_correction",
             "last_review_reason": "الصورة غير واضحة", "can_edit": True, "can_delete": True},
            {"id": 92, "title": "إعلان مرفوض نهائيًا", "review_status": "rejected_blocked",
             "last_review_reason": "سبب الرفض النهائي", "can_edit": False, "can_delete": False},
            {"id": 93, "title": "إعلان تجري مراجعته", "review_status": "under_review", "can_edit": False, "can_delete": False},
        ]
        self.completed = [
            {"id": 94, "title": "عقار بيع سابقًا", "availability_status": "sold", "can_edit": False},
            {"id": 95, "title": "عقار أُجر حديثًا", "availability_status": "rented", "can_edit": False},
        ]
        self.can_remove_property = False

    def reply(self, request, payload):
        method, path = request["method"], request["path"]
        data, meta = None, {}
        if path in {"/api/notifications", "/api/notifications/unread-count"}:
            history = parse_qs(request["query"]).get("platform_history") == ["1"]
            reminders = [
                {"id": 111, "title": "تذكير أول للمستحق المعتمد", "entity_id": 101},
                {"id": 112, "title": "تذكير قديم مقروء للمستحق المعتمد", "entity_id": 101, "read_at": "2026-12-07"},
                {"id": 113, "title": "تذكير لمستحق قائم آخر", "entity_id": 102},
            ]
            data = [{**row, "type": "platform_receivable_reminder", "entity_type": "property_platform_receivable"}
                    for row in reminders if not self.paid or row["entity_id"] != 101]
            data.append({"id": 114, "title": "رد دعم عام", "type": "support_case_reply"})
            if self.paid:
                data.append({"id": 115, "title": "إشعار اعتماد السداد", "type": "platform_receivable_paid",
                             "entity_type": "property_platform_receivable", "entity_id": 101})
            meta["unread_count"] = sum(not notice.get("read_at") for notice in data)
            if path.endswith("unread-count"):
                data = {"count": meta["unread_count"]}
            elif not history:
                data = [row for row in data if not row.get("read_at")]
        elif path == "/api/finance/receivables/101":
            data = {"receivable": {"status": "paid", "remaining_amount": 0, "currency": "YER"}}
        elif path == "/api/broker/workspace":
            data = {"achievements": {"first_confirmed_deal_id": 61, "first_confirmed_at": "2026-12-01T07:00:00Z",
                                     "inquiries_month": "2026-12", "listing_inquiries_this_month": 1,
                                     "customer_ratings_count": 2, "completed_properties_count": 2}}
        elif path == "/api/broker/deals/61":
            data = {"title": "تفاصيل أول صفقة فعلية", "status": "confirmed", "confirmed_at": "2026-12-01T07:00:00Z"}
        elif path == "/api/broker/achievements/ratings":
            data = {"average": 4, "count": 2, "latest": [{"id": 7, "rater_name": "عميل اصطناعي", "rating": 3, "comment": "تقييم ظاهر"}]}
        elif path == "/api/broker/achievements/inquiries":
            assert parse_qs(request["query"]) == {"page": ["1"], "month": ["2026-12"]}
            meta = {"month": "2026-12", "timezone": "Asia/Aden", "current_page": 1, "last_page": 1, "total": 1}
            data = [{"thread_id": 41, "property_id": 91, "property_title": "عنوان عقار اختباري", "customer_name": "عميل اصطناعي",
                     "message_id": 85, "body": "هل العقار متاح؟", "created_at": "2026-12-02T09:00:00Z"}]
        elif path == "/api/properties/mine/list":
            query = parse_qs(request["query"])
            collection, completion = query["collection"][0], query.get("completion", ["all"])[0]
            meta = {"collection": collection, "completion": completion, "current_page": 1, "last_page": 1}
            data = self.active_rows if collection == "active" else [
                row for row in self.completed if completion == "all" or completion == row["availability_status"]]
        elif path == "/api/properties/91":
            if method == "DELETE":
                assert self.can_remove_property
                self.active_rows = [row for row in self.active_rows if row["id"] != 91]
                return 200, {"message": "Listing deleted."}, {}
            data = {**self.active_rows[0]} if self.can_remove_property else {
                **self.active_rows[0], "review_status": "under_review", "can_delete": False}
        elif path == "/api/account/blocked-users":
            data = []
        elif path == "/api/account/deletion-request":
            data = {"case_id": None}
        elif path == "/api/account/deletion-overview":
            data = {"page": 1, "has_more": False, "outstanding_by_currency": {"YER": 300, "USD": 30},
                    "pending_payouts_by_currency": {"USD": 200}, "receivables": [
                        {"id": 101, "reference": "DUE-SYNTHETIC", "reason": "حصة المنصة من صفقة عقارية",
                         "remaining_amount": 300, "currency": "YER", "status": "disputed", "proof_under_review": True,
                         "due_at": "2026-12-07T14:00:00Z"}]}
        elif path == "/api/account" and method == "DELETE":
            assert payload == {"confirm_phrase": "حذف حسابي نهائيًا"}
            data = {"account_deleted": True}
            if self.confirm_erasure:
                data.update(access_revoked=True, personal_identity_erased=True, public_listings_archived=True,
                            receipt_reference="7fa4669e-743a-4742-818d-1e749c6d2c36")
        elif path == "/api/admin/content-moderation/workspace":
            data = {"revision": 1, "hard_enabled": False,
                    "capabilities": {"can_read": True, "can_manage": False, "can_review": True},
                    "surfaces": [{"key": "comment", "label": "التعليقات", "enabled": False, "public": True}],
                    "categories": [{"key": "insults", "label": "فئة اصطناعية"}],
                    "policies": [{"surface": "comment", "category": "insults", "action": "hide"}],
                    "actions": ["hide"], "counts": {"rules": 1}}
        elif path == "/api/admin/content-moderation/statistics":
            data = {"total": 1, "review": {"pending": 0}, "private": {"total": 0}}
        else:
            return super().reply(request, payload)
        assert request["headers"].get("authorization") == integration["SECRET_HEADER"](self.actor)
        return 200, {"data": data, "meta": meta}, {}


def exercise(browser, fixture, api, width, checked):
    context, page, _ = integration["setup"](browser, fixture, api, width)
    page.set_default_timeout(7000)
    integration["sign_in"](page)
    main = page.locator("#other-view")
    go = lambda route: page.evaluate("route => location.hash = route", route)

    go("notifications")
    main.get_by_role("button", name="السجل الأخير").click()
    expect(main).to_contain_text("تذكير قديم مقروء للمستحق المعتمد")
    fixture.paid = True
    main.get_by_role("button", name="حدّث الإشعارات").click()
    expect(main).to_contain_text("إشعار اعتماد السداد")
    expect(main).not_to_contain_text("للمستحق المعتمد")
    expect(main).to_contain_text("تذكير لمستحق قائم آخر")
    expect(main).to_contain_text("رد دعم عام")
    go("platform/receivable/101")
    expect(main).to_contain_text("٠ ريال")
    expect(main).to_contain_text("تم سداد مستحق المنصة")
    checked("confirmed-payment-removes-old-reminder-cards")

    go("broker-live")
    rail = page.locator(".broker-achievement-rail")
    expect(rail.locator("a")).to_have_count(4)
    assert rail.locator("a strong").all_text_contents() == [
        "أول صفقة مؤكدة", "تقييمات العملاء", "استفسارات على إعلاناتك", "العقارات المكتملة"]
    for index, destination, detail in [
        (0, "platform/broker-deal/61", "تفاصيل أول صفقة فعلية"),
        (1, "broker-ratings", "تقييم ظاهر"),
        (2, "platform/broker-inquiries/2026-12", "هل العقار متاح؟"),
        (3, "completed-properties", "عقار بيع سابقًا"),
    ]:
        main.locator(f"[data-achievement-nav='{index}']").click()
        expect(main.locator(f"[data-achievement-nav='{index}']")).to_have_attribute("aria-pressed", "true")
        rail.locator(f"[data-achievement='{index}']").click()
        page.wait_for_url(f"**/#{destination}")
        expect(main).to_contain_text(detail)
        if index == 2:
            expect(main.get_by_role("link", name="فتح المحادثة")).to_have_attribute("href", "#platform/message/41")
        if index != 3:
            go("broker-live")
    checked("four-rtl-achievement-cards-open-their-own-destinations")

    main.get_by_role("button", name="تم البيع").click()
    expect(main).to_contain_text("عقار بيع سابقًا")
    expect(main).not_to_contain_text("عقار أُجر حديثًا")
    main.get_by_role("button", name="تم التأجير").click()
    expect(main).to_contain_text("عقار أُجر حديثًا")
    expect(main).not_to_contain_text("عقار بيع سابقًا")
    go("account-listings")
    expect(main).to_contain_text("إعلان قابل للتصحيح")
    expect(main).not_to_contain_text("عقار بيع سابقًا")
    for row in fixture.active_rows:
        expected = 1 if row["id"] == 91 else 0
        expect(main.get_by_label("إجراءات " + row["title"])).to_have_count(expected)
    expect(main).to_contain_text("سبب الرفض النهائي")
    expect(main).to_contain_text("قيد المراجعة")
    checked("completed-and-active-collections-stay-separate")

    main.get_by_label("إجراءات إعلان قابل للتصحيح").click()
    expect(main.get_by_role("link", name="تعديل", exact=True)).to_have_attribute("href", "#platform/listing-edit/91")
    main.get_by_role("button", name="حذف", exact=True).click()
    page.get_by_role("button", name="تأكيد حذف الإعلان").click()
    expect(page.locator('[data-confirm-removal]')).to_contain_text("تغيّرت حالة الإعلان")
    assert not any(item["method"] == "DELETE" and item["path"] == "/api/properties/91" for item in fixture.calls)
    fixture.can_remove_property = True
    page.get_by_role("button", name="تأكيد حذف الإعلان").click()
    expect(main).not_to_contain_text("إعلان قابل للتصحيح")
    checked("correctable-listing-rechecks-authority-before-deletion")

    page.clock.install()
    page.goto(fixture.origin + "/#home")
    rotating = page.locator("[data-home-rotation]:visible")
    shown = rotating.locator("[data-home-slide]:visible")
    expect(shown).to_contain_text("ابحث عن عقار أو جهّز إعلانك")
    original = shown.bounding_box()
    for text in ("شاهد العقارات القريبة منك", "حدّد احتياجك قبل البحث", "ابحث عن عقار أو جهّز إعلانك"):
        page.clock.fast_forward(5000)
        expect(shown).to_contain_text(text)
        assert all(abs(shown.bounding_box()[axis] - original[axis]) < 1 for axis in ("width", "height"))
        if text.startswith("حدّد"):
            assert shown.evaluate("element => element.tagName") == "DIV"
    shown.click()
    expect(page.locator("#smart-form")).to_be_visible()
    page.keyboard.press("Escape")
    rotating.get_by_role("button", name="استكشف الخريطة", exact=True).click()
    shown.click()
    page.wait_for_url("**/*mode=map*")
    checked("homepage-cards-rotate-every-five-seconds-and-keep-size")

    if not page.evaluate("AqerAuth.signedIn()"):
        integration["sign_in"](page)
    go("admin-content-moderation")
    expect(main).to_contain_text("مفتاح تشغيل الرقابة في الخادم معطّل")
    expect(main).to_contain_text("فئة اصطناعية")
    expect(main.get_by_role("button", name="احفظ إعداد الموضع")).to_have_count(0)
    expect(main.get_by_role("link", name="افتح البلاغات وقراراتها")).to_be_visible()
    checked("moderation-disabled-readonly-with-existing-report-entry")

    go("account-privacy")
    expect(main).to_contain_text("300 YER")
    expect(main).to_contain_text("30 USD")
    expect(main).to_contain_text("200 USD")
    expect(main).to_contain_text("قيد النزاع")
    expect(main).to_contain_text("إثبات سداد قيد المراجعة")
    expect(main.get_by_role("link", name="التفاصيل والسداد")).to_have_attribute("href", "#platform/receivable/101")
    checked("account-erasure-previews-private-obligations-by-currency")
    main.get_by_role("button", name="حذف الحساب نهائيًا").click()
    dialog = page.locator("#panel")
    expect(dialog.locator("input")).to_have_count(0)
    dialog.get_by_role("button", name="إلغاء", exact=True).click()
    assert not any(item["method"] == "DELETE" and item["path"] == "/api/account" for item in fixture.calls)
    main.get_by_role("button", name="حذف الحساب نهائيًا").click()
    dialog.get_by_role("button", name="تأكيد حذف الحساب").click()
    expect(dialog).to_contain_text("تعذّر تأكيد حذف الحساب")
    assert page.evaluate("AqerAuth.signedIn()")
    fixture.confirm_erasure = True
    dialog.get_by_role("button", name="تأكيد حذف الحساب").click()
    expect(dialog).to_contain_text("تم حذف حسابك نهائيًا")
    expect(dialog).to_contain_text("7fa4669e-743a-4742-818d-1e749c6d2c36")
    assert not page.evaluate("AqerAuth.signedIn()")
    dialog.get_by_role("link", name="العودة للرئيسية").click()
    expect(page.locator("#home")).to_be_visible()
    checked("account-erasure-confirmation-cancel-and-authoritative-receipt")
    context.close()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    result = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=[
            "--no-sandbox", "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        for width in (390, 1280):
            with integration["local_servers"](OwnerFixture) as (fixture, api):
                def checked(name):
                    result.append({"width": width, "case": name})
                    print(f"PASS {width} {name}", flush=True)
                exercise(browser, fixture, api, width, checked)
        browser.close()
    (args.out / "results.json").write_text(json.dumps(result, indent=2) + "\n")
    print(f"{len(result)}/{len(result)} owner browser cases passed")


if __name__ == "__main__":
    main()
