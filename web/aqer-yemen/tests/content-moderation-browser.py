#!/usr/bin/env python3
"""Check the existing report route and moderation views with synthetic data."""

import argparse
import json
import runpy
from pathlib import Path
from urllib.parse import parse_qs

from playwright.sync_api import expect, sync_playwright


integration = runpy.run_path(str(Path(__file__).with_name("ab-integration-browser.py")))
ROUTE = "admin-content-moderation"
WAITING = "بانتظار ربط الخادم"
REPORTS_LINK = "افتح البلاغات وقراراتها"


class ModerationFixture(integration["Fixture"]):
    deny_reports = False

    def user(self, actor):
        user = super().user(actor)
        roles, permissions = {
            1: (["support_agent"], ["support.handle_reports"]),
            2: ([], []),
            3: ([], ["content.moderate"]),
        }[actor]
        return {**user, "roles": roles, "permissions": permissions}

    def reply(self, request, payload):
        if request["path"] != "/api/admin/workspace/tasks":
            return super().reply(request, payload)
        assert request["method"] == "GET"
        assert request["headers"]["authorization"] == integration["SECRET_HEADER"](1)
        filters = parse_qs(request["query"])
        assert filters["type"] == ["report"] and filters["workspace_v2"] == ["1"]
        if self.deny_reports:
            return 403, {"message": "No access"}, {}
        rows = {
            "inbox": {"id": 32, "title": "بلاغ جديد", "status": "new"},
            "assigned": {"id": 31, "title": "بلاغ قيد المعالجة", "status": "in_progress"},
        }
        row = rows[filters["scope"][0]]
        if "status" in filters:
            assert filters["status"] == [row["status"]]
        return 200, {"data": [row], "meta": {"current_page": 1, "last_page": 1}}, {}


def go(page, route=ROUTE):
    page.evaluate("route => location.hash = route", route)


def mount(page, *, read_status=0, writable=True):
    page.evaluate("""async ({readStatus, writable}) => {
        const root = document.querySelector('#other-view [data-platform-body]');
        const h = window.moderationFixture = {readStatus, writeStatus:0, reads:0, writes:[], gate:null};
        const model = {
            capabilities:{dictionary:true,exceptions:true,policies:true,scopes:true,statistics:true,reviewCases:true,history:true},
            operations:writable ? ['create-word','edit-word','delete-word','create-exception','edit-exception',
                'delete-exception','set-policy','set-scopes'] : [],
            categories:[{key:'a',label:'<em data-fixture-mark>فئة أولى</em>',action:'review'},
                {key:'b',label:'فئة ثانية',action:'block'}],
            words:[{id:1,term:'مدخل القاموس',category:'a'}],
            exceptions:[{id:2,term:'استثناء موجود'}],
            scopes:[{kind:'comment',enabled:true},{kind:'conversation',enabled:false}],
            counts:[{category:'a',kind:'comment',count:2}],
            reviewCases:[{reference:'CASE-7',kind:'conversation',status:'pending_review',date:'2026-12-10',
                evidence:'PRIVATE-FIXTURE'}],
            history:[{reference:'CASE-8',kind:'conversation',action:'review',reviewer:'اسم المراجع',
                reason:'PRIVATE-FIXTURE',privateText:'PRIVATE-FIXTURE'}],
        };
        const failure = status => Object.assign(new Error('PRIVATE-FIXTURE'), {status,retryAfterSeconds:15});
        await AqerContentModeration.mountManagement(root,{
            read:async () => {
                h.reads++;
                if (h.readStatus) throw failure(h.readStatus);
                return structuredClone(model);
            },
            perform:async (op,input) => {
                h.writes.push(op);
                if (h.gate) await h.gate;
                if (h.writeStatus) throw failure(h.writeStatus);
                const list = op.endsWith('-word') ? model.words : model.exceptions;
                const id = Number(input.get('entry'));
                const entry = list.find(item => item.id === id);
                switch (op) {
                    case 'create-word':
                    case 'create-exception':
                        list.push({id:10+h.writes.length,term:input.get('term'),category:input.get('category')});
                        break;
                    case 'edit-word':
                    case 'edit-exception':
                        Object.assign(entry,{term:input.get('term'),category:input.get('category')});
                        break;
                    case 'delete-word':
                    case 'delete-exception':
                        list.splice(list.indexOf(entry),1);
                        break;
                    case 'set-policy':
                        model.categories.find(item=>item.key===input.get('entry')).action=input.get('decision');
                        break;
                    case 'set-scopes':
                        model.scopes.forEach(item=>{item.enabled=input.getAll('scope').includes(item.kind);});
                        break;
                    default:
                        throw Error('Unexpected operation '+op);
                }
            },
        });
    }""", {"readStatus": read_status, "writable": writable})


def access_cases(browser, fixture, api, width, checked):
    context, page, _ = integration["setup"](browser, fixture, api, width)
    main = page.locator("#other-view")
    go(page)
    expect(main.get_by_role("heading", name="سجّل الدخول للمتابعة")).to_be_visible()
    context.close()

    for actor in (2, 3):
        fixture.actor = actor
        context, page, _ = integration["setup"](browser, fixture, api, width)
        integration["sign_in"](page, actor)
        main = page.locator("#other-view")
        go(page)
        if actor == 2:
            expect(main.get_by_text("حسابك لا يملك صلاحية الوصول إلى هذه الصفحة.")).to_be_visible()
        else:
            expect(main).to_contain_text(WAITING)
        expect(main.get_by_role("link", name=REPORTS_LINK)).to_have_count(0)
        expect(main.locator("[data-moderation-operation]")).to_have_count(0)
        context.close()
    assert not any(call["path"].startswith("/api/admin/workspace/tasks") for call in fixture.calls)
    checked("guest-member-and-moderator-access")


def review_reports(page, fixture, main, checked):
    go(page)
    expect(main).to_contain_text(WAITING)
    main.get_by_role("link", name=REPORTS_LINK).click()
    expect(main).to_contain_text("بلاغ جديد")
    main.locator("[name=scope]").select_option("assigned")
    main.locator("[name=status]").select_option("in_progress")
    main.get_by_role("button", name="عرض النتائج").click()
    expect(main).to_contain_text("بلاغ قيد المعالجة")
    expect(main).not_to_contain_text("بلاغ جديد")
    fixture.deny_reports = True
    main.get_by_role("button", name="عرض النتائج").click()
    expect(main).to_contain_text("هذه البيانات أو الإجراءات غير متاحة لصلاحية حسابك.")
    expect(main).not_to_contain_text("بلاغ قيد المعالجة")
    fixture.deny_reports = False
    fixture.can_read_conversation = True
    go(page, "platform/admin-report-case/31")
    expect(main).to_contain_text("ملف البلاغ")
    expect(main.locator('[data-web-action="platform:evidence/45"]')).to_have_count(0)
    assert not any(call["path"].startswith("/api/admin/messages/reports/") for call in fixture.calls)
    checked("report-status-filter-uses-existing-route-and-private-evidence-stays-gated")


def exercise(browser, fixture, api, width, checked):
    access_cases(browser, fixture, api, width, checked)
    fixture.actor = 1
    context, page, _ = integration["setup"](browser, fixture, api, width)
    page.set_default_timeout(8000)
    integration["sign_in"](page)
    main = page.locator("#other-view")
    review_reports(page, fixture, main, checked)
    go(page)
    expect(main).to_contain_text(WAITING)

    panel = main.locator("[data-moderation-management]")
    status = main.locator("[data-platform-body] > [role=status]")
    refresh = main.get_by_role("button", name="حدّث بيانات الرقابة")

    def form(key):
        return panel.locator(f'[data-moderation-operation="{key}"]')

    def submit(key):
        form(key).get_by_role("button").click()
        expect(status).to_have_text("حُفظ التعديل.")

    mount(page, read_status=503, writable=False)
    expect(status).to_contain_text("تعذّر تحميل بيانات الرقابة")
    expect(panel.locator("table")).to_have_count(0)
    page.evaluate("moderationFixture.readStatus = 0")
    refresh.click()
    expect(panel).to_contain_text("بانتظار المراجعة")
    expect(panel).to_contain_text("CASE-8")
    expect(panel).to_contain_text("معطّلة")
    expect(panel.locator("form")).to_have_count(0)
    expect(panel).not_to_contain_text("PRIVATE-FIXTURE")
    checked("read-retry-readonly-sections-and-case-metadata")

    mount(page)
    expect(panel.locator("[data-fixture-mark]")).to_have_count(0)
    expect(form("set-policy").first).to_contain_text("<em data-fixture-mark>فئة أولى</em>")
    form("create-word").locator("[name=term]").fill("كلمة جديدة")
    form("create-word").locator("[name=category]").select_option("b")
    submit("create-word")
    panel.get_by_text("كلمة جديدة", exact=True).click()
    word = panel.locator("details[open]").filter(has_text="كلمة جديدة")
    expect(word).to_contain_text("فئة ثانية")
    word.locator('[data-moderation-operation="edit-word"] [name=term]').fill("كلمة معدّلة")
    word.get_by_role("button", name="احفظ الكلمة").click()
    expect(panel.get_by_text("كلمة معدّلة", exact=True)).to_be_visible()
    panel.get_by_text("كلمة معدّلة", exact=True).click()
    word = panel.locator("details[open]").filter(has_text="كلمة معدّلة")
    word.get_by_role("button", name="احذف الكلمة").click()
    assert page.evaluate("moderationFixture.writes.includes('delete-word')") is False
    word.get_by_label("أؤكد حذف الكلمة").check()
    word.get_by_role("button", name="احذف الكلمة").click()
    expect(panel.get_by_text("كلمة معدّلة", exact=True)).to_have_count(0)
    checked("dictionary-add-classify-edit-confirm-delete")

    form("create-exception").locator("[name=term]").fill("اسم حي")
    submit("create-exception")
    panel.get_by_text("اسم حي", exact=True).click()
    exception = panel.locator("details[open]").filter(has_text="اسم حي")
    exception.locator("[name=term]").fill("اسم حي معتمد")
    exception.get_by_role("button", name="احفظ الاستثناء").click()
    panel.get_by_text("اسم حي معتمد", exact=True).click()
    exception = panel.locator("details[open]").filter(has_text="اسم حي معتمد")
    exception.get_by_label("أؤكد حذف الاستثناء").check()
    exception.get_by_role("button", name="احذف الاستثناء").click()
    expect(panel.get_by_text("اسم حي معتمد", exact=True)).to_have_count(0)
    policy = form("set-policy").first
    policy.locator("select").select_option("mask")
    policy.get_by_role("button").click()
    expect(status).to_have_text("حُفظ التعديل.")
    expect(policy.locator("select")).to_have_value("mask")
    form("set-scopes").get_by_label("تعليق").uncheck()
    form("set-scopes").get_by_label("محادثة خاصة").check()
    submit("set-scopes")
    expect(form("set-scopes").get_by_label("تعليق")).not_to_be_checked()
    expect(form("set-scopes").get_by_label("محادثة خاصة")).to_be_checked()
    checked("exceptions-policies-and-content-switches")

    editor = form("create-exception").locator("[name=term]")
    button = form("create-exception").get_by_role("button")
    editor.fill("استثناء معلّق")
    for code, message in [(422, "لم تُقبل البيانات"), (429, "طلبات كثيرة"), (409, "تعذّر تأكيد التعديل")]:
        page.evaluate("code => moderationFixture.writeStatus = code", code)
        button.click()
        expect(status).to_contain_text(message)
        expect(editor).to_have_value("استثناء معلّق")
        expect(status).not_to_contain_text("PRIVATE-FIXTURE")
    expect(button).to_be_disabled()
    expect(refresh).to_be_focused()
    refresh.click()
    expect(button).to_be_enabled()
    checked("validation-rate-limit-and-refresh-before-retry")

    page.evaluate("""() => {
        const h = moderationFixture;
        h.writeStatus = 0;
        h.readStatus = 503;
        h.gate = new Promise(resolve=>{h.release = resolve;});
    }""")
    previous = page.evaluate("moderationFixture.writes.length")
    editor.fill("استثناء محفوظ")
    button.click()
    expect(form("create-word").get_by_role("button")).to_be_disabled()
    form("create-word").dispatch_event("submit")
    assert page.evaluate("moderationFixture.writes.length") == previous + 1
    page.evaluate("moderationFixture.release()")
    expect(status).to_have_text("حُفظ التعديل. تعذّر تحديث بيانات الرقابة.")
    expect(button).to_be_disabled()
    page.evaluate("moderationFixture.readStatus = 0")
    refresh.click()
    expect(panel).to_contain_text("استثناء محفوظ")
    assert page.evaluate("moderationFixture.writes.length") == previous + 1
    checked("single-write-and-read-recovery-after-confirmation")

    page.evaluate("""() => {
        const notices = document.createElement('div');
        notices.id = 'moderation-feedback-fixture';
        for (const item of [
            {action:'mask',privateContext:false,maskedText:'نص عام ***',reason:'سبب آمن'},
            {action:'mask',maskedText:'PRIVATE-FIXTURE'},
            {action:'block',privateContext:true,reason:'PRIVATE-FIXTURE'},
            {action:'review',privateContext:true,reason:'PRIVATE-FIXTURE'},
            {action:'allow',privateContext:false,reason:'PRIVATE-FIXTURE'},
        ]) notices.insertAdjacentHTML('beforeend',AqerContentModeration.feedback(item));
        document.querySelector('[data-moderation-management]').after(notices);
    }""")
    notices = page.locator("#moderation-feedback-fixture")
    expect(notices).to_contain_text("نص عام ***")
    expect(notices).to_contain_text("سبب آمن")
    expect(notices.get_by_role("alert")).to_contain_text("تعذّر إرسال الرسالة")
    expect(notices).to_contain_text("أُحيلت الرسالة إلى المراجعة")
    expect(notices).not_to_contain_text("PRIVATE-FIXTURE")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    page.evaluate("moderationFixture.writeStatus = 403")
    editor.fill("بيانات مرتبطة بالصلاحية")
    button.click()
    expect(status).to_contain_text("حسابك لا يملك صلاحية")
    expect(panel.locator("form")).to_have_count(0)
    expect(panel).not_to_contain_text("استثناء محفوظ")
    checked("moderation-feedback-and-clear-view-on-denied-write")

    mount(page)
    page.evaluate("() => { moderationFixture.gate = new Promise(resolve=>{moderationFixture.release=resolve;}); }")
    editor.fill("تعديل الحساب السابق")
    button.click()
    page.wait_for_function("moderationFixture.writes.length === 1")
    page.evaluate("AqerAuth.action('auth-logout')")
    page.wait_for_function("!AqerAuth.signedIn()")
    fixture.actor = 3
    integration["sign_in"](page, 3)
    go(page)
    expect(main).to_contain_text(WAITING)
    page.evaluate("moderationFixture.release()")
    expect(main).not_to_contain_text("تعديل الحساب السابق")
    expect(main).not_to_contain_text("حُفظ التعديل")
    assert page.evaluate("moderationFixture.reads === 1")
    assert not any("moderation" in call["path"] for call in fixture.calls)
    checked("account-switch-ignores-old-response-and-no-unapproved-requests")
    context.close()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    results = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=[
            "--no-sandbox", "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        for width in (390, 1280):
            with integration["local_servers"](ModerationFixture) as (fixture, api):
                def checked(name):
                    results.append({"width": width, "case": name})
                    print(f"PASS {width} {name}", flush=True)
                exercise(browser, fixture, api, width, checked)
        browser.close()
    (args.out / "results.json").write_text(json.dumps(results, indent=2) + "\n")
    print(f"{len(results)}/{len(results)} moderation browser cases passed")


if __name__ == "__main__":
    main()
