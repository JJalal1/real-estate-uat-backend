"""Local browser checks for inbox parity and role-based workspace entry."""

import argparse
import datetime as dt
import importlib.util
import sys
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("ux", Path(__file__).with_name("website-ux-browser.py"))
ux = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ux)


class Api(ux.UxApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.identity = None
        self.expired = False
        self.posts = []
        self.visits = []
        self.receipts = {}
        self.marked_read = False
        self.fail_once = True
        self.inbox_fail_once = True
        self.blocked = False
        self.no_property = False
        self.unavailable = False
        self.stamp = dt.datetime.now(dt.timezone.utc).isoformat()
        self.preview = {"id": 42, "title": "منزل القبول الاصطناعي", "excerpt": "معاينة من الخادم"}

    def handle(self, route):
        request = route.request
        parsed = urlsplit(request.url)
        path = parsed.path
        if f"{parsed.scheme}://{parsed.netloc}" != self.origin:
            return super().handle(route)
        if self.expired and path == "/api/auth/me":
            return route.fulfill(status=401, json={"message": "Expired synthetic session"})
        if self.identity is not None and path in ["/api/auth/me", "/api/auth/whatsapp/verify"]:
            return route.fulfill(json={"data": {"token": "synthetic-browser-acceptance-only", "user": {
                "id": self.actor, "name": "حساب اصطناعي مخوّل", "account_status": "active", **self.identity,
            }}})
        if path.startswith("/api/admin/"):
            self.visits.append(path)
            assert request.headers.get("authorization") == "Bearer synthetic-browser-acceptance-only"
            if path.endswith("/operations"):
                return route.fulfill(json={"data":{"summary":{"registered":3}}})
            if path.endswith("/dashboard"):
                return route.fulfill(json={"data":{"counts":{"assigned":4,"received":2,"waiting_user":1,"open_tickets":2,"completed":7,"unreceived_overdue":0}}})
        if path == "/api/messages/threads":
            if self.inbox_fail_once:
                self.inbox_fail_once = False
                return route.fulfill(status=503, json={})
            items = [{"id":71, "other_user":{"id":80,"name":"اسم حساب اصطناعي طويل جدًا — Aqari Doha Android Tester for local validation"},
                      "last_message_preview":"ملخص رسالة الحساب", "last_message_is_mine":True,
                      "unread_count":0, "last_message_at":self.stamp}]
            if parse_qs(parsed.query).get("unread_only") != ["1"] or not self.marked_read:
                items.append({"id":72,"other_user":{"id":81,"name":"حساب الطرف الثاني"},
                    "last_message_preview":"رسالة واردة", "unread_count":2, "last_message_at":self.stamp})
            if parse_qs(parsed.query).get("unread_only") == ["1"]:
                items = [item for item in items if item["unread_count"]]
            return route.fulfill(json={"data":items})
        if path == "/api/messages/threads/72":
            thread = {"other_user":{"id":81,"name":"حساب الطرف الثاني"},"can_send":not self.blocked,
                      "can_call_advertiser":not self.blocked and not self.unavailable,"property_id":None if self.no_property else 42,
                      "property_status":"unavailable" if self.unavailable else "published",
                      "listing_preview":None if self.unavailable else self.preview}
            messages = [{"id":31,"sender_user_id":81,"is_mine":False,"body":"هذه رسالة واردة بلا إعلان",
                         "created_at":self.stamp},
                        {"id":32,"sender_user_id":self.actor,"is_mine":True,"body":"تفاصيل المنزل",
                         "listing_preview":self.preview,"created_at":self.stamp}]
            messages.extend(self.receipts.values())
            messages.append({"id":34,"sender_user_id":self.actor,"is_mine":True,"body":"بدأت اتصالاً بالمعلن",
                             "message_type":"call_started","listing_preview":self.preview,"created_at":self.stamp})
            return route.fulfill(json={"data":{"thread":thread,"messages":messages}})
        if path == "/api/messages/threads/72/messages":
            body = request.post_data_json
            self.posts.append(body)
            key = body["client_message_id"]
            self.receipts.setdefault(key, {"id":33,"sender_user_id":self.actor,"is_mine":True,**body,
                                            "created_at":self.stamp})
            if self.fail_once:
                self.fail_once = False
                return route.abort("internetdisconnected")
            return route.fulfill(json={"data":self.receipts[key]})
        if path == "/api/messages/threads/72/read":
            assert parse_qs(parsed.query)["unified"] == ["1"]
            self.marked_read = True
            return route.fulfill(json={"message":"read"})
        return super().handle(route)


def sign_in(page, origin):
    ux.go(page, origin, "login")
    page.locator("[name=contact]").fill("+967700000099")
    page.locator("[data-web-form='auth-start'] button").click()
    page.locator("[name=code]").fill("123456")
    page.locator("[data-web-form='auth-verify'] button").click()
    page.wait_for_function("window.AqerAuth.signedIn()")


def message_checks(browser, origin, out):
    api = Api(origin)
    context = ux.make_context(browser, origin, 390, 780, api)
    page = context.new_page()
    sign_in(page, origin)
    expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")
    ux.go(page, origin, "messages")
    page.get_by_role("button", name="أعد المحاولة").click()
    title = page.locator(".inbox-row-title strong").first
    expect(title).to_have_attribute("title", "اسم حساب اصطناعي طويل جدًا — Aqari Doha Android Tester for local validation")
    assert title.evaluate("el=>el.scrollWidth>el.clientWidth")
    expect(page.locator(".inbox-row-title small").first).to_contain_text("أنت:")
    assert page.locator(".inbox-row-meta time").first.inner_text().strip().count(":") == 1
    expect(page.locator("#bottom-nav a[data-view=messages]")).to_have_attribute("aria-current","page")
    page.screenshot(path=out / "messages-inbox.png")
    page.get_by_role("button",name="غير المقروء فقط").click()
    expect(page.locator(".inbox-row")).to_have_count(1)
    page.locator(".inbox-row").click()
    expect(page.locator(".thread-messages li")).to_have_count(3)
    expect(page.locator(".thread-messages .message-listing")).to_have_count(0)
    expect(page.locator(".thread-property .message-listing")).to_have_count(1)
    expect(page.locator("[data-event=call]")).to_have_count(1)
    expect(page.get_by_role("link",name="عرض الإعلان")).to_have_attribute("href","#live-property/42")
    expect(page.get_by_role("link",name="أبلغ عن الرسالة")).to_have_attribute("href","#platform/report-conversation/72-31")
    expect(page.get_by_role("button",name="اتصل بالمعلن")).to_be_visible()
    own = page.locator(".thread-messages [data-mine=true]").first.bounding_box()
    received = page.locator(".thread-messages [data-mine=false]").first.bounding_box()
    assert own["x"] < received["x"], (own, received)
    field = page.get_by_role("textbox",name="الرسالة")
    assert field.bounding_box()["y"] > 590
    page.screenshot(path=out / "messages-thread.png")
    page.evaluate("""() => {
      const viewport = window.visualViewport;
      Object.defineProperty(viewport,'height',{value:430,configurable:true});
      viewport.dispatchEvent(new Event('resize'));
    }""")
    assert field.bounding_box()["y"] + field.bounding_box()["height"] <= 430
    page.evaluate("""() => {
      const viewport = window.visualViewport;
      delete viewport.height;
      viewport.dispatchEvent(new Event('resize'));
    }""")
    field.fill("🙂نص متعدد الأسطر\nالرسالة الثالثة")
    expect(page.locator(".thread-count")).to_have_text(f"{len('🙂نص متعدد الأسطر' + chr(10) + 'الرسالة الثالثة')}/2000")
    page.get_by_role("button",name="أرسل الرسالة").click()
    expect(page.locator("[data-platform-status]")).not_to_be_empty()
    expect(field).to_have_value("🙂نص متعدد الأسطر\nالرسالة الثالثة")
    page.get_by_role("button",name="أرسل الرسالة").click()
    expect(page.locator(".thread-messages li")).to_have_count(4)
    expect(page.locator(".message-listing")).to_have_count(1)
    expect(field).to_have_value("")
    assert api.posts[0] == api.posts[1] and len(api.receipts) == 1
    api.no_property = True
    page.locator(".thread-more summary").click()
    page.get_by_role("button",name="تحديث",exact=True).click()
    expect(page.locator(".thread-property")).to_have_count(0)
    expect(page.locator(".message-listing")).to_have_count(0)
    api.no_property = False
    api.unavailable = True
    page.locator(".thread-more summary").click()
    page.get_by_role("button",name="تحديث",exact=True).click()
    expect(page.locator(".thread-property")).to_contain_text("غير متاح")
    expect(page.get_by_role("link",name="عرض الإعلان")).to_have_count(0)
    page.locator(".thread-more summary").click()
    page.get_by_role("button",name="علّم المحادثة كمقروءة").click()
    assert api.marked_read
    api.blocked = True
    page.get_by_role("button",name="تحديث",exact=True).click()
    expect(page.locator(".thread-disabled")).to_contain_text("إرسال الرسائل متوقف")
    expect(page.get_by_role("button",name="اتصل بالمعلن")).to_have_count(0)
    expect(page.get_by_role("textbox",name="الرسالة")).to_have_count(0)
    page.get_by_role("link",name="كل الرسائل").click()
    page.get_by_role("button",name="غير المقروء فقط").click()
    expect(page.locator(".inbox-empty")).to_contain_text("ما عندك رسائل غير مقروءة")
    print("PASS inbox retry, current/filtered rows, readable time, active nav, thread links, glyph count, viewport, lost reply, read state and blocked capabilities")
    context.close()


def role_checks(browser, origin, out):
    profiles = [
        ("owner", {"is_platform_owner":True}, "admin-home", "الرئيسية"),
        ("support", {"roles":["support_agent"],"permissions":["support.handle_reports"]}, "admin-support", "مركز الدعم"),
        ("limited", {"roles":[],"permissions":["users.view"]}, "admin-tools", "الإدارة"),
    ]
    for role, profile, target, label in profiles:
        for width in (390,1280):
            api = Api(origin); api.identity = profile
            ctx = ux.make_context(browser, origin, width, 800, api)
            page = ctx.new_page()
            sign_in(page, origin)
            expect(page.locator(".admin-header h1")).to_have_text(label)
            assert page.url.endswith("#" + target)
            if role == "support":
                expect(page.locator("[data-platform-body]")).to_contain_text("المهام المسندة إليك")
                assert len(page.locator(".admin-nav a").all()) == 5
            if role == "limited":
                expect(page.locator("[data-platform-body]")).to_contain_text("الحسابات والأدوار")
                assert not page.locator(".admin-nav [data-view=admin-cash]").count()
                before = len(api.visits)
                ux.go(page,origin,"admin-cash")
                expect(page.locator("#other-view")).to_contain_text("حسابك لا يملك صلاحية")
                assert len(api.visits) == before
            else:
                expect(page.locator("[data-platform-body]")).not_to_have_attribute("aria-busy","true")
                expect(page.locator("#toast")).not_to_have_class("on")
                page.screenshot(path=out / f"{role}-{width}.png")
            if role == "support":
                api.identity = {"roles":[],"permissions":[]}
                page.locator(".admin-nav [data-view=admin-account]").click()
                expect(page.locator("#other-view")).to_contain_text("حسابك لا يملك صلاحية")
                assert page.locator(".admin-shell").count() == 0
            ctx.close()
    normal = Api(origin)
    normal.identity = {"name":"حساب القبول الاصطناعي", "roles":[], "permissions":[], "email_verified_at":"2026-12-31T12:00:00Z", "phone_verified_at":None}
    ctx = ux.make_context(browser, origin, 390, 780, normal)
    page = ctx.new_page()
    ux.go(page,origin,"admin-live")
    expect(page.locator("#other-view")).to_contain_text("سجّل الدخول")
    assert normal.visits == []
    sign_in(page, origin)
    expect(page.locator(".auth-card")).to_contain_text("حساب القبول الاصطناعي")
    ux.go(page,origin,"account")
    expect(page.locator(".account-notice")).to_have_count(0)
    assert page.evaluate("window.AqerAuth.account().phoneVerificationRequired") is False
    ux.go(page,origin,"admin-tools")
    expect(page.locator("#other-view")).to_contain_text("حسابك لا يملك صلاحية")
    assert normal.visits == []
    ctx.close()
    expiring = Api(origin)
    expiring.identity = {"roles": ["support_agent"], "permissions": ["support.handle_reports"]}
    ctx = ux.make_context(browser, origin, 390, 780, expiring)
    page = ctx.new_page()
    sign_in(page, origin)
    expect(page.locator("[data-platform-body]")).to_contain_text("المهام المسندة إليك")
    expiring.expired = True
    page.locator(".admin-nav [data-view=admin-account]").click()
    expect(page.locator("#other-view")).to_contain_text("سجّل الدخول")
    expect(page.locator(".admin-shell")).to_have_count(0)
    ctx.close()
    print("PASS owner/support/limited staff at 390 and 1280, revocation, expiry, guest and ordinary direct denial")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    with ux.serve(ux.SITE) as origin, sync_playwright() as browser_driver:
        browser = browser_driver.chromium.launch(executable_path=args.chromium, args=["--no-sandbox"])
        try:
            message_checks(browser, origin, args.out)
            role_checks(browser, origin, args.out)
        finally:
            browser.close()


if __name__ == "__main__":
    main()
