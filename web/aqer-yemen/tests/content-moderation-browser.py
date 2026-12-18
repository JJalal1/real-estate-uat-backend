#!/usr/bin/env python3
"""Exercise the website against Laravel over real, loopback-only HTTP."""

import argparse
import base64
from contextlib import contextmanager
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import runpy
import secrets
import socket
import sqlite3
import subprocess
import tempfile
import threading
import time
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


TESTS = Path(__file__).resolve().parent
BACKEND = TESTS.parents[2] / "backend-api-runtime"
LOCAL = runpy.run_path(str(BACKEND / "tests/Benchmarks/ContentModerationHttpBenchmark.py"))
MOD = "/api/admin/content-moderation"
DASH = "admin-content-moderation"
RULES = "admin-moderation-rules"
EVENTS = "admin-moderation-events"
PHOTO = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAGAAAABgCAIAAABt+uBvAAAA2ElEQVR4nO3QQRHAIADAMMDczGAB71Ow65M9EgW9zufswbd1O+Dv"
    "DAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgU"
    "DAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFAwKBgU"
    "DAoGBYOCQcGgYFAwKBgUDAoGBYOCQcGgYFB4AcnCAfBOBCl1AAAAAElFTkSuQmCC"
)


class QuietFileServer(SimpleHTTPRequestHandler):
    def log_message(self, *_):
        pass


@contextmanager
def local_site(php):
    with tempfile.TemporaryDirectory(prefix="aqer-web-moderation-") as temporary:
        root = Path(temporary)
        db = root / "test.sqlite"
        db.touch(mode=0o600)
        cache = root / "cache"
        cache.mkdir(mode=0o700)
        storage = root / "storage"
        for path in ("app/private", "app/public", "framework/views", "framework/cache", "framework/sessions", "logs"):
            (storage / path).mkdir(mode=0o700, parents=True)
        router = root / "router.php"
        router.write_text(LOCAL["PHP_ROUTER"])
        otp = f"{secrets.randbelow(1000000):06}"
        env = dict(os.environ, APP_ENV="testing", APP_DEBUG="false",
                   APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
                   DB_CONNECTION="sqlite", DB_DATABASE=str(db), DB_URL="", APP_CONFIG_CACHE=str(root / "unused-config.php"),
                   LARAVEL_STORAGE_PATH=str(storage),
                   CACHE_STORE="array", SESSION_DRIVER="array", QUEUE_CONNECTION="sync", BROADCAST_CONNECTION="null",
                   MAIL_MAILER="array", FILESYSTEM_DISK="local", AQER_WEB_SESSION_ENABLED="false",
                   AQER_CONTENT_MODERATION_ENABLED="true", AQER_LOCAL_MODERATION_BENCHMARK="1",
                   AQER_LOCAL_BENCH_ROOT=str(root), AQER_LOCAL_BENCH_APP=str(BACKEND), AQER_LOCAL_BENCH_CACHE=str(cache),
                   UAT_TEST_OTP_ENABLED="true", UAT_TEST_OTP_CODE=otp,
                   UAT_TEST_PHONE_NUMBERS=",".join(f"+96777000000{actor}" for actor in (1, 2, 3, 4)))
        env.pop("AQER_WEB_ORIGINS", None)
        env.pop("PHP_CLI_SERVER_WORKERS", None)
        fixture = subprocess.run([php, str(TESTS / "fixtures/content-moderation-local.php")],
                                 cwd=BACKEND, env=env, check=True, text=True, stdout=subprocess.PIPE)
        ids = json.loads(fixture.stdout)
        with socket.socket() as reservation:
            reservation.bind(("127.0.0.1", 0))
            port = reservation.getsockname()[1]
        api = f"http://127.0.0.1:{port}"
        with (root / "php.log").open("wb") as log, ThreadingHTTPServer(
                ("127.0.0.1", 0), partial(QuietFileServer, directory=TESTS.parent / "dist")) as static:
            process = subprocess.Popen([php, "-S", f"127.0.0.1:{port}", str(router)], cwd=BACKEND,
                                       env=env, stdout=log, stderr=log)
            threading.Thread(target=static.serve_forever, daemon=True).start()
            try:
                for _ in range(120):
                    if process.poll() is not None:
                        raise RuntimeError("The local Laravel server exited.")
                    try:
                        with LOCAL["OPENER"].open(api + "/api/health", timeout=1) as response:
                            if response.status == 200:
                                break
                    except OSError:
                        time.sleep(.05)
                else:
                    raise RuntimeError("The local Laravel server did not become ready.")
                yield f"http://127.0.0.1:{static.server_port}", api, ids, db, otp
            finally:
                static.shutdown()
                process.terminate()
                process.wait(timeout=10)


def site_context(browser, origin, api, width):
    context = browser.new_context(locale="ar-YE", viewport={"width": width, "height": 900})
    context.add_init_script(f"window.AQER_API_BASE = {json.dumps(api + '/api')}")
    context.route("**/*", lambda route: route.continue_() if urlsplit(route.request.url).hostname == "127.0.0.1" else route.abort())
    page = context.new_page()
    page.set_default_timeout(9000)
    page.goto(origin + "/#login")
    assert page.evaluate("!AqerApi.webSession")
    return context, page


def go(page, target):
    page.evaluate("target => { location.hash = target; }", target)


def login(page, actor, otp):
    go(page, "login")
    expect(page.get_by_role("heading", name="الدخول بحساب المشروع")).to_be_visible()
    page.locator('[name=contact]').fill(f"+96777000000{actor}")
    page.locator('[data-web-form="auth-start"] button[type=submit]').click()
    page.locator('[name=code]').fill(otp)
    page.locator('[data-web-form="auth-verify"] button[type=submit]').click()
    page.wait_for_function("AqerAuth.signedIn()")


def editor(page, key):
    return page.locator(f'[data-web-form="platform:{key}"]')


def status(page):
    return page.locator("#other-view [data-platform-status]")


def submit(page, key, method, path, expected):
    with page.expect_response(lambda r: urlsplit(r.url).path == path and r.request.method == method) as response:
        editor(page, key).locator("button[type=submit]").click()
    result = response.value
    if result.status != expected:
        payload = result.json()
        raise AssertionError(f"{method} {path}: expected {expected}, received {result.status}, "
                             f"code={payload.get('code')}, invalid_fields={list(payload.get('errors', {}))}")
    return result.json()


def wire(page, path, method="GET", body=None):
    return page.evaluate("""async ({path, method, body}) => {
        try { return {data:(await AqerAuth.request(path,{authorized:true,method,body})).data}; }
        catch (error) { return {status:error.status,code:error.code}; }
    }""", {"path": path, "method": method, "body": body})


def exercise(browser, origin, api, ids, db, otp, width, checked):
    main_context, author = site_context(browser, origin, api, width)
    reviewer_context, reviewer = site_context(browser, origin, api, width)
    admin_context, manager = site_context(browser, origin, api, width)
    root = author.locator("#other-view")
    property_path = f"/api/properties/{ids['property']}/comments"
    listing_path = f"/api/properties/{ids['draft']}"
    engagement = f"platform/listing-engagement/{ids['property']}"
    draft_route = f"platform/listing-edit/{ids['draft']}"

    go(author, "register")
    expect(author.get_by_role("link", name="الخصوصية والسياسات")).to_be_visible()
    author.locator('[name=contact]').fill("+967770000005")
    author.locator('[name=name]').fill("fixturereview اسم اصطناعي")
    with author.expect_response(lambda r: r.url.endswith("/api/auth/whatsapp/start") and r.request.method == "POST") as response:
        author.locator('[data-web-form="auth-start"] button[type=submit]').click()
    assert response.value.status == 422
    expect(author.locator(".auth-feedback")).to_contain_text("عدّل الاسم")
    expect(author.locator('[name=name]')).to_have_value("fixturereview اسم اصطناعي")
    expect(author.locator('[name=contact]')).to_have_value("+967770000005")
    checked("registration-review-without-anonymous-queue")

    login(author, 1, otp)
    login(reviewer, 3, otp)
    login(manager, 4, otp)
    go(author, DASH)
    expect(root).to_contain_text("لا يملك صلاحية الوصول")
    assert wire(author, "/admin/content-moderation/workspace")["status"] == 403
    go(reviewer, DASH)
    expect(reviewer.get_by_role("heading", name="تشغيل النظام")).to_be_visible()
    expect(reviewer.get_by_role("button", name="احفظ إعداد الموضع")).to_have_count(0)
    expect(reviewer.get_by_role("heading", name="محاكاة النقاط")).to_have_count(0)
    go(manager, DASH)
    expect(manager.get_by_role("button", name="احفظ إعداد الموضع").first).to_be_visible()
    checked("real-administration-permissions")

    expect(manager.get_by_role("heading", name="محاكاة النقاط")).to_be_visible()
    simulation = editor(manager, "simulate-penalties")
    simulation.locator("[name=state_moderate]").select_option("reversed")
    payload = submit(manager, "simulate-penalties", "POST", f"{MOD}/penalty-simulation", 200)["data"]
    assert payload["total_points"] == 5 and payload["result"] == "notice" and not payload["enforcement_enabled"]
    expect(status(manager)).to_contain_text("تنبيه مقترح")
    with sqlite3.connect(db) as connection:
        assert connection.execute("SELECT COUNT(*) FROM support_moderation_actions").fetchone()[0] == 0
    checked("penalty-simulation-reversals-and-no-account-mutations")

    go(author, engagement)
    comment = editor(author, "comment").locator("[name=body]")
    comment.fill("fixtureblock تعليق")
    submit(author, "comment", "POST", property_path, 422)
    expect(comment).to_have_value("fixtureblock تعليق")
    expect(comment).to_have_attribute("aria-invalid", "true")
    expect(status(author)).to_contain_text("سياسة المحتوى")
    comment.fill("قبل fixturemask وبعد")
    submit(author, "comment", "POST", property_path, 201)
    expect(root).to_contain_text("قبل *********** وبعد")
    expect(status(author)).to_contain_text("أُخفيت")
    checked("comment-block-and-mask-use-real-server-response")

    held = "fixturereview تعليق سيعاد إرساله"
    comment.fill(held)
    payload = submit(author, "comment", "POST", property_path, 202)
    event = payload["moderation"]["event_id"]
    expect(comment).to_have_value(held)
    expect(status(author)).to_contain_text("أُحيل النص")
    assert wire(reviewer, f"/content-moderation/submissions/{event}")["status"] == 404
    track = author.get_by_role("button", name="تحقّق من حالة المراجعة")
    track.click()
    expect(status(author)).to_contain_text("النص قيد المراجعة")
    go(reviewer, EVENTS)
    expect(reviewer.get_by_role("heading", name="حالات المراجعة البشرية")).to_be_visible()
    go(reviewer, f"platform/admin-moderation-event/{event}")
    expect(reviewer.locator("#other-view")).to_contain_text(held)
    go(manager, f"platform/admin-moderation-event/{event}")
    stale = editor(manager, "decision/reject")
    stale.locator("[name=reason]").select_option("policy_violation")
    stale.locator("[name=confirm]").check()
    editor(reviewer, "decision/approve").locator("[name=reason]").select_option("context_allowed")
    editor(reviewer, "decision/approve").locator("[name=confirm]").check()
    submit(reviewer, "decision/approve", "POST", f"{MOD}/events/{event}/decision", 200)
    expect(reviewer.get_by_role("heading", name="سجل قرارات المراجعة")).to_be_visible()
    submit(manager, "decision/reject", "POST", f"{MOD}/events/{event}/decision", 409)
    expect(stale).to_contain_text("النسخة الحالية")
    expect(stale.get_by_role("button", name="اعتمد النسخة الحالية للتحرير")).to_have_count(0)
    track.click()
    expect(status(author)).to_contain_text("اعتُمد النص")
    assert held not in [row["body"] for row in wire(author, property_path[4:])["data"]]
    submit(author, "comment", "POST", property_path, 201)
    expect(status(author)).to_contain_text("تم إرسال التعليق")
    expect(track).to_have_count(0)
    expect(root).to_contain_text(held)
    checked("accepted-review-owner-only-approval-and-explicit-resubmission")

    comment.fill("fixturepersonal نص خاص لا يعرض للموظف")
    data_event = submit(author, "comment", "POST", property_path, 202)["moderation"]["event_id"]
    go(reviewer, f"platform/admin-moderation-event/{data_event}")
    expect(reviewer.locator("#other-view")).to_contain_text("حُجبت البيانات الشخصية")
    expect(reviewer.locator("#other-view")).not_to_contain_text("fixturepersonal")
    rejection = editor(reviewer, "decision/reject")
    rejection.locator("[name=reason]").select_option("insufficient_context")
    expect(rejection.locator("[name=severity]")).to_have_count(0)
    rejection.locator("[name=reason]").select_option("policy_violation")
    expect(rejection.locator("[name=severity]")).to_have_count(0)
    rejection.locator("[name=confirm]").check()
    decision_path = f"{MOD}/events/{data_event}/decision"
    with reviewer.expect_request(lambda r: r.method == "POST" and r.url.endswith(decision_path)) as decision_request:
        submit(reviewer, "decision/reject", "POST", decision_path, 200)
    body = decision_request.value.post_data_json
    assert set(body) == {"expected_revision", "decision", "reason"} and body["reason"] == "policy_violation"
    expect(reviewer.locator("#other-view")).to_contain_text("مخالفة السياسة")
    checked("human-rejection-and-personal-data-redaction")

    evidence = "fixturereview تعليق اصطناعي ظاهر للمراجع"
    comment.fill(evidence)
    verified_event = submit(author, "comment", "POST", property_path, 202)["moderation"]["event_id"]
    go(reviewer, f"platform/admin-moderation-event/{verified_event}")
    expect(reviewer.locator("#other-view")).to_contain_text(evidence)
    verified_decision = editor(reviewer, "decision/reject")
    verified_decision.locator("[name=reason]").select_option("insufficient_context")
    expect(verified_decision.locator("[name=severity]")).to_be_hidden()
    verified_decision.locator("[name=reason]").select_option("policy_violation")
    verified_decision.locator("[name=severity]").select_option("moderate")
    verified_decision.locator("[name=confirm]").check()
    submit(reviewer, "decision/reject", "POST", f"{MOD}/events/{verified_event}/decision", 200)

    assert wire(reviewer, "/admin/content-moderation/enforcement")["status"] == 403
    go(manager, "admin-moderation-enforcement")
    enforcement = editor(manager, "save-enforcement")
    expect(enforcement).to_be_visible()
    enforcement.locator("[name=enabled]").select_option("1")
    enforcement.locator("[name=action_warning]").select_option("1")
    enforcement.locator("[name=points_minor]").fill("٢")
    enforcement.locator("[name=reason]").fill("إعداد اختباري للإنفاذ المعزول")
    policy = submit(manager, "save-enforcement", "PATCH", f"{MOD}/enforcement", 200)["data"]
    assert policy["policy"]["revision"] == 2 and policy["policy"]["enabled"] and not policy["armed"]
    assert policy["policy"]["rules"]["severities"]["minor"]["points"] == 2
    stop = editor(manager, "stop")
    expect(stop.locator("[name=expected_revision]")).to_have_value("2")
    stop.locator("[name=reason]").fill("أوقف إعداد التجربة")
    stop.locator("[name=confirm]").check()
    policy = submit(manager, "stop", "PATCH", f"{MOD}/enforcement/emergency", 200)["data"]
    assert policy["policy"]["revision"] == 3 and policy["policy"]["rules_revision"] == 2
    assert policy["policy"]["emergency_stopped"] and not policy["armed"]
    expect(manager.locator("#other-view")).to_contain_text("الإيقاف الطارئ مفعّل")
    selector = editor(manager, "enforcement-filter")
    selector.locator("[name=panel]").select_option("violations")
    selector.locator("button[type=submit]").click()
    expect(manager.get_by_role("heading", name="المخالفات", exact=True)).to_be_visible()
    expect(manager.get_by_role("table")).to_contain_text("مثبتة")
    expect(manager.locator("#other-view")).not_to_contain_text("fixturepersonal")
    checked("versioned-enforcement-controls-and-redacted-violation-register")

    go(author, f"platform/advertiser/{ids['owner']}")
    rating = editor(author, "rating")
    rating.locator("[name=rating]").select_option("2")
    rating.locator("[name=comment]").fill("fixturereview تقييم")
    submit(author, "rating", "PUT", f"/api/advertisers/{ids['owner']}/rating", 202)
    expect(rating.locator("[name=rating]")).to_have_value("2")
    expect(rating.locator("[name=comment]")).to_have_value("fixturereview تقييم")
    go(author, "account-profile")
    profile = editor(author, "profile-save")
    profile.locator("[name=name]").fill("fixturereview الاسم")
    submit(author, "profile-save", "PATCH", "/api/auth/profile", 202)
    expect(profile.locator("[name=name]")).to_have_value("fixturereview الاسم")
    expect(status(author)).not_to_contain_text("حُفظت بيانات الحساب")
    checked("rating-stars-and-profile-fields-survive-202")

    thread = wire(author, f"/properties/{ids['property']}/conversation", "POST", {})["data"]["id"]
    go(author, f"platform/message/{thread}")
    message = editor(author, "send-message").locator("[name=body]")
    secret_text = "fixturereview رسالة خاصة بعينة الاختبار"
    message.fill(secret_text)
    data = submit(author, "send-message", "POST", f"/api/messages/threads/{thread}/messages", 422)
    assert data["code"] == "content_moderation_private_review_required"
    expect(message).to_have_value(secret_text)
    expect(author.get_by_role("button", name="تحقّق من حالة المراجعة")).to_have_count(0)
    go(manager, EVENTS)
    expect(manager.locator("#other-view")).not_to_contain_text(secret_text)
    with sqlite3.connect(db) as connection:
        private_rows = connection.execute("SELECT id, actor_user_id, subject_id, pending_fields FROM content_moderation_events WHERE is_private=1").fetchall()
    assert private_rows and all(row[1:] == (None, None, None) for row in private_rows)
    assert wire(manager, f"/admin/content-moderation/events/{private_rows[-1][0]}")["status"] == 404
    checked("private-messages-never-enter-the-review-workspace")

    go(manager, RULES)
    new_rule = editor(manager, "create-rule")
    new_rule.locator("[name=pattern]").fill("عبارة محلية جديدة")
    rule = submit(manager, "create-rule", "POST", f"{MOD}/rules", 201)["data"]["rule"]["id"]
    expect(status(manager)).to_have_text("حُفظ التعديل.")
    new_rule.locator("[name=kind]").select_option("exception")
    new_rule.locator("[name=pattern]").fill("استثناء محلي")
    exception = submit(manager, "create-rule", "POST", f"{MOD}/rules", 201)["data"]["rule"]["id"]
    expect(status(manager)).to_have_text("حُفظ التعديل.")
    go(manager, f"platform/admin-moderation-rule/{rule}")
    edit = editor(manager, "edit-rule")
    edit.locator("[name=pattern]").fill("عبارة معدلة في المحرر")
    catalog = wire(manager, "/admin/content-moderation/workspace")["data"]["revision"]
    assert wire(manager, "/admin/content-moderation/surfaces/rating", "PATCH",
                {"expected_revision": catalog, "enabled": False})["data"]["revision"] == catalog + 1
    submit(manager, "edit-rule", "PATCH", f"{MOD}/rules/{rule}", 409)
    expect(edit.locator("[name=pattern]")).to_have_value("عبارة معدلة في المحرر")
    expect(edit).to_contain_text("عبارة محلية جديدة")
    edit.get_by_role("button", name="اعتمد النسخة الحالية للتحرير").click()
    expect(edit.locator("[name=pattern]")).to_have_value("عبارة معدلة في المحرر")
    submit(manager, "edit-rule", "PATCH", f"{MOD}/rules/{rule}", 200)
    expect(manager.locator("#other-view h2").first).to_have_text("القاعدة الحالية")
    expect(manager.locator("#other-view")).to_contain_text("عبارة معدلة في المحرر")
    go(manager, f"platform/admin-moderation-rule/{exception}")
    editor(manager, "archive-rule").locator("[name=confirm]").check()
    submit(manager, "archive-rule", "DELETE", f"{MOD}/rules/{exception}", 200)
    expect(editor(manager, "edit-rule")).to_have_count(0)
    checked("dictionary-exceptions-archive-and-explicit-409-resolution")

    go(manager, DASH)
    editor(manager, "policy/listing/harassment").locator("[name=action]").select_option("review")
    submit(manager, "policy/listing/harassment", "PATCH", f"{MOD}/policies", 200)
    expect(status(manager)).to_have_text("حُفظ التعديل.")
    editor(manager, "surface/rating").locator("[name=enabled]").select_option("1")
    submit(manager, "surface/rating", "PATCH", f"{MOD}/surfaces/rating", 200)
    expect(manager.locator("#other-view")).to_contain_text("الرسائل الخاصة، إجمالي فقط")
    assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth")
    checked("policy-surface-and-private-aggregate-statistics")

    go(author, draft_route)
    listing = editor(author, "listing-save")
    description = listing.locator("[name=description]")
    photos = listing.locator("[name=images]")
    photos.set_input_files({"name": "photo.png", "mimeType": "image/png", "buffer": PHOTO})
    for response_code, text in [(422, "fixtureblock وصف عقار"), (202, "fixturereview وصف عقار"),
                                (503, "وصف عقار محفوظ في المحرر")]:
        if response_code == 503:
            with sqlite3.connect(db) as connection:
                connection.execute("ALTER TABLE content_moderation_catalogs RENAME TO unavailable_catalog")
        description.fill(text)
        data = submit(author, "listing-save", "POST", listing_path, response_code)
        expect(description).to_have_value(text)
        assert photos.evaluate("input => input.files.length === 1")
        assert "listing-edit" in author.url
        if response_code == 503:
            assert data["code"] == "content_moderation_unavailable"
            expect(status(author)).to_contain_text("غير متاحة الآن")
    with sqlite3.connect(db) as connection:
        assert connection.execute("SELECT description FROM properties WHERE id=?", (ids["draft"],)).fetchone()[0] == "وصف عقار محلي"
    checked("listing-202-422-503-preserve-text-and-selected-photo")

    go(author, engagement)
    comment.fill("مسودة تعليق تخص الحساب السابق")
    author.evaluate("AqerAuth.action('auth-logout')")
    expect(comment).to_have_count(0)
    expect(root).not_to_contain_text("مسودة تعليق تخص الحساب السابق")
    checked("logout-purges-unpublished-fields-on-a-public-route")
    for context in (main_context, reviewer_context, admin_context):
        context.close()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--php", default=os.environ.get("AQER_TEST_PHP", "php"))
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    results = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=[
            "--no-sandbox", "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        for width in (390, 1280):
            with local_site(args.php) as local:
                def checked(case):
                    results.append({"width": width, "case": case})
                    print(f"PASS {width} {case}", flush=True)
                exercise(browser, *local, width, checked)
        browser.close()
    args.out.mkdir(parents=True, exist_ok=True)
    (args.out / "results.json").write_text(json.dumps(results, indent=2) + "\n")
    print(f"{len(results)}/{len(results)} real Laravel browser cases passed")


if __name__ == "__main__":
    main()
