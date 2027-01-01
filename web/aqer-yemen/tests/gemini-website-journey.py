#!/usr/bin/env python3
"""Run the shipped Web UI through real local Laravel and fake Gemini."""

import argparse
import base64
from contextlib import contextmanager
from functools import partial
from http.client import HTTPConnection
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import json
import math
import os
from pathlib import Path
import secrets
import socket
import ssl
import struct
import subprocess
import tempfile
import threading
import time
from urllib.parse import urlsplit
import wave
import zlib

from playwright.sync_api import expect, sync_playwright


TESTS = Path(__file__).resolve().parent
BACKEND = TESTS.parents[2] / "backend-api-runtime"
ROUTER = TESTS / "fixtures/gemini-website-local.php"
DOCUMENTS = ("terms", "privacy", "ugc", "reports", "intellectual-property",
             "deletion", "support", "financial", "ai", "about")
VERSION = "isolated-gemini-web-v1"


class Site(SimpleHTTPRequestHandler):
    def __init__(self, *args, php_port, **kwargs):
        self.php_port = php_port
        super().__init__(*args, directory=TESTS.parent / "dist", **kwargs)

    def log_message(self, *_):
        pass

    def api(self):
        path = urlsplit(self.path).path
        if not (path.startswith("/api/") or path == "/legal" or path.startswith("/legal/")):
            self.send_error(404)
            return
        headers = dict(self.headers)
        headers["X-Forwarded-Proto"] = "https"
        body = self.rfile.read(int(headers.get("Content-Length", 0)))
        connection = HTTPConnection("127.0.0.1", self.php_port, timeout=55)
        try:
            connection.request(self.command, self.path, body=body, headers=headers)
            reply = connection.getresponse()
            content = reply.read()
            self.send_response(reply.status)
            for key, value in reply.getheaders():
                if key.lower() not in ("content-length", "connection", "transfer-encoding", "server", "date"):
                    self.send_header(key, value)
            self.send_header("Content-Length", str(len(content)))
            self.end_headers()
            if self.command != "HEAD":
                self.wfile.write(content)
        finally:
            connection.close()

    def do_GET(self):
        if self.path.startswith(("/api/", "/legal")):
            self.api()
        else:
            super().do_GET()

    do_POST = do_PUT = do_PATCH = do_DELETE = api


@contextmanager
def local_site(php):
    with tempfile.TemporaryDirectory(prefix="aqari-gemini-website-") as directory:
        root = Path(directory)
        db = root / "isolated.sqlite"
        db.touch(mode=0o600)
        storage = root / "storage"
        for location in ("app/private", "app/public", "framework/views", "framework/cache/data", "framework/sessions", "logs"):
            (storage / location).mkdir(mode=0o700, parents=True)
        (root / "provider-mode").write_text("ok")
        cert = root / "certificate.pem"
        key = root / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1",
                        "-keyout", str(key), "-out", str(cert)], check=True, capture_output=True)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cert, key)
        with socket.socket() as reservation:
            reservation.bind(("127.0.0.1", 0))
            php_port = reservation.getsockname()[1]
        with ThreadingHTTPServer(("127.0.0.1", 0), partial(Site, php_port=php_port)) as site:
            site.socket = context.wrap_socket(site.socket, server_side=True)
            origin = f"https://127.0.0.1:{site.server_port}"
            otp = f"{secrets.randbelow(1000000):06d}"
            env = dict(os.environ, APP_ENV="testing", APP_DEBUG="false", APP_URL=origin,
                       APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
                       DB_CONNECTION="sqlite", DB_DATABASE=str(db), DB_URL="", APP_CONFIG_CACHE=str(root / "unused-config.php"),
                       LARAVEL_STORAGE_PATH=str(storage), CACHE_STORE="file", SESSION_DRIVER="array",
                       QUEUE_CONNECTION="sync", BROADCAST_CONNECTION="null", MAIL_MAILER="array",
                       FILESYSTEM_DISK="local", GEMINI_ENABLED="false", GEMINI_API_KEY="",
                       AQARI_LOCAL_GEMINI_ROOT=str(root), AQARI_LOCAL_GEMINI_ORIGIN=origin,
                       UAT_TEST_OTP_ENABLED="true", UAT_TEST_OTP_CODE=otp,
                       UAT_TEST_PHONE_NUMBERS="+967770000011,+967770000012")
            env.pop("PHP_CLI_SERVER_WORKERS", None)
            fixture = subprocess.run([php, str(ROUTER)], cwd=BACKEND, env=env, check=True, capture_output=True, text=True)
            ids = json.loads(fixture.stdout)
            with (root / "php.log").open("wb") as log:
                backend = subprocess.Popen([php, "-S", f"127.0.0.1:{php_port}", str(ROUTER)], cwd=BACKEND,
                                           env=env, stdout=log, stderr=log)
                threading.Thread(target=site.serve_forever, daemon=True).start()
                try:
                    for _ in range(100):
                        if backend.poll() is not None:
                            raise RuntimeError("The isolated Laravel server exited.")
                        try:
                            with socket.create_connection(("127.0.0.1", php_port), timeout=0.2):
                                break
                        except OSError:
                            time.sleep(0.05)
                    else:
                        raise RuntimeError("The isolated Laravel server did not become ready.")
                    yield origin, ids, otp, root
                finally:
                    site.shutdown()
                    backend.terminate()
                    backend.wait(timeout=10)


def go(page, view):
    page.evaluate("(hash) => { location.hash = hash; }", view)


def post(page, suffix, action):
    with page.expect_response(lambda response: response.url.endswith(suffix) and response.request.method == "POST") as reply:
        action()
    return reply.value


def sign_in(page, actor, actor_id, otp):
    go(page, "login")
    page.locator('[name="contact"]').fill(f"+96777000001{actor}")
    assert post(page, "/api/auth/whatsapp/start", page.locator('[data-web-form="auth-start"] button[type="submit"]').click).ok
    page.locator('[name="code"]').fill(otp)
    bound = post(page, "/api/auth/web-session", page.locator('[data-web-form="auth-verify"] button[type="submit"]').click)
    assert bound.ok and bound.json()["data"]["web_session"]["transport"] == "http_only_cookie"
    page.wait_for_function("id => AqerAuth.accountId() === id", arg=actor_id)
    cookie = next(item for item in page.context.cookies() if item["name"] == "__Host-aqer_web_session")
    assert cookie["secure"] and cookie["httpOnly"] and cookie["sameSite"] == "Strict"


def approve(page, target=None, purpose=None):
    if target is not None:
        target.get_by_role("button", name="راجع الموافقة").click()
    else:
        page.evaluate("purpose => AqerAiPrivacy.openPreferences(AqerAuth.scope(), purpose)", purpose)
    dialog = page.get_by_role("dialog", name="خصوصية المساعد الذكي")
    dialog.get_by_role("button", name="أوافق على الإرسال").click()
    expect(dialog.get_by_role("status")).to_contain_text("حُفظ اختيارك")
    dialog.get_by_role("button", name="إغلاق").click()


def sound(path):
    with wave.open(str(path), "wb") as output:
        output.setparams((1, 2, 16000, 0, "NONE", "not compressed"))
        output.writeframes(b"".join(struct.pack("<h", int(2000 * math.sin(frame * 0.17))) for frame in range(16000)))


def screenshot_fixture():
    def chunk(kind, payload):
        return struct.pack("!I", len(payload)) + kind + payload + struct.pack("!I", zlib.crc32(kind + payload))
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack("!IIBBBBB", 64, 64, 8, 0, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress((b"\x00" + bytes(range(64))) * 64)) + chunk(b"IEND", b""))


def exercise(browser, origin, ids, otp, root, checked):
    context = browser.new_context(ignore_https_errors=True, locale="ar-YE", viewport={"width": 1280, "height": 900},
                                  permissions=["microphone"])
    context.route("**/*", lambda route: route.continue_() if urlsplit(route.request.url).hostname == "127.0.0.1" else route.abort())
    config = {"enabled": True, "siteOrigin": origin, "apiOrigin": origin}
    context.add_init_script(f"window.AQER_API_BASE={json.dumps(origin + '/api')}; window.AQER_WEB_SESSION={json.dumps(config)};")
    page = context.new_page()
    page.goto(origin + "/#login")
    sign_in(page, 1, ids["first"], otp)
    checked("existing-account-login-and-secure-cookie")

    reader = context.new_page()
    for document in DOCUMENTS:
        reply = reader.goto(f"{origin}/legal/{document}/{VERSION}")
        assert reply.ok
        expect(reader.locator("html")).to_have_attribute("dir", "rtl")
        expect(reader.locator("body")).to_contain_text(VERSION)
    reader.close()
    checked("ten-arabic-versioned-legal-pages")

    go(page, "server-catalog?mode=list&type=apartment&purpose=sale")
    page.get_by_role("button", name="حسّن البحث بالوصف").click()
    search = page.locator("#smart-form")
    search.locator("#smart-text").fill("أبحث عن شقة هادئة قريبة من الحديقة فيها ثلاث غرف")
    send_search = search.locator('button[type="submit"]')
    assert post(page, "/api/ai/search", send_search.click).status == 428
    expect(page.get_by_role("dialog", name="خصوصية المساعد الذكي")).to_have_count(0)
    approve(page, search)
    result = post(page, "/api/ai/search", send_search.click)
    assert result.ok and result.json()["data"]["filters"]["min_bedrooms"] == 3
    expect(search).not_to_be_visible()
    checked("smart-search-explicit-consent-and-results")

    panel = page.locator("[data-semantic-panel]")
    result = post(page, "/api/ai/property-matches", panel.get_by_role("button", name="اقترح عقارات حسب المعنى").click)
    assert result.ok and result.json()["meta"]["vector_status"] == "ready", result.json().get("meta")
    expect(panel.locator("[data-semantic-results]")).to_contain_text("شقة الشرفة الواسعة")
    checked("semantic-suggestions-with-ordinary-results")

    go(page, f"platform/listing-edit/{ids['draft']}")
    assistant = page.locator("[data-listing-assistant]")
    assistant.locator("summary").click()
    voice = assistant.locator("[data-web-voice]")
    voice.locator("[data-voice-check]").click()
    approve(page, voice)
    voice.locator("[data-voice-check]").click()
    # The approved microphone starts on this same trigger after consent.
    expect(voice.locator("[data-voice-check]")).to_have_attribute("aria-pressed", "true")
    expect(voice.locator("[data-voice-start]")).to_be_hidden()
    expect(voice.locator("[data-voice-status]")).to_contain_text("الميكروفون يسجّل")
    page.wait_for_timeout(500)
    voice.locator("[data-voice-check]").click()
    expect(voice.locator("[data-voice-send]")).to_be_visible()
    spoken = post(page, "/api/ai/transcribe", voice.locator("[data-voice-send]").click)
    assert spoken.ok and spoken.json()["data"]["complete"]
    expect(voice.locator("[data-voice-text]")).to_have_value("شقة قريبة من الحديقة")
    voice.locator("[data-voice-apply]").click()
    checked("microphone-wav-upload-and-review")

    notes = assistant.locator("[data-assistant-notes]")
    expect(notes).to_have_value("شقة قريبة من الحديقة")
    notes.fill("شقة للبيع فيها ثلاث غرف وموقف للسيارة")
    extract = assistant.locator('[data-assistant-request="prepare"]')
    assert post(page, "/api/ai/listing-draft", extract.click).status == 428
    approve(page, assistant)
    proposal = post(page, "/api/ai/listing-draft", extract.click)
    assert proposal.ok and proposal.json()["data"]["source"] == "ai"
    expect(assistant.locator("[data-assistant-proposals]")).to_contain_text("غرف")
    bedrooms = page.locator('[data-web-form="platform:listing-save"] [name="bedrooms"]')
    expect(bedrooms).to_have_value("1")
    assistant.locator('[data-assistant-proposals] label').filter(has_text="غرف").locator('input[type="checkbox"]').check()
    assistant.get_by_role("button", name="طبّق الحقول المحددة").click()
    expect(bedrooms).to_have_value("3")
    checked("listing-extraction-with-existing-category-facts")

    description = post(page, "/api/ai/listing-description", assistant.locator('[data-assistant-request="description"]').click)
    assert description.ok and description.json()["data"]["description"]
    expect(page.get_by_role("dialog", name="خصوصية المساعد الذكي")).to_have_count(0)
    checked("description-uses-existing-listing-consent")

    go(page, f"live-property/{ids['ordinary']}")
    question = page.locator("[data-ai-property-question]")
    submit = question.get_by_role("button", name="عرض الإجابة")
    question.locator("input").fill("هل الشقة فيها شرفة؟")
    ask_path = f"/api/properties/{ids['ordinary']}/ask"
    assert post(page, ask_path, submit.click).status == 428
    approve(page, question)
    assert post(page, ask_path, submit.click).ok
    expect(question.locator("[data-ai-status]")).to_contain_text("شرفة واسعة")
    for turn in range(2, 6):
        question.locator("input").fill(f"هل الشرفة واسعة في الإعلان {turn}؟")
        assert post(page, ask_path, submit.click).ok
    question.locator("input").fill("هل يمكنني الاطلاع على الشرفة بالتفصيل؟")
    limited = post(page, ask_path, submit.click)
    assert limited.status == 429 and limited.json()["code"] == "ai_feature_quota_exceeded"
    expect(question.locator("[data-ai-status]")).to_contain_text("محاولاتك الخمس")
    checked("property-answer-and-sixth-use-limit")

    for purpose in ("support_text", "support_image"):
        approve(page, purpose=purpose)
    (root / "provider-mode").write_text("support-clarify")
    go(page, "help-assistant")
    support = page.locator("[data-web-form='platform:new-help']")
    support.locator("textarea").fill("بعد ترتيب الشاشة ظهر لون بنفسجي ولا أعرف سبب المشكلة في هذه الواجهة.")
    opened = post(page, "/api/support/interactions", support.locator("[type=submit]").click)
    assert opened.status == 201
    clarification = "في أي شاشة ظهر اللون، وماذا فعلت قبله؟"
    expect(page.get_by_text(clarification, exact=True)).to_be_visible()
    case_id = opened.json()["data"]["id"]
    saved = page.request.get(f"{origin}/api/support/cases/{case_id}", headers={"Origin": origin, "Accept": "application/json"})
    assert saved.ok
    messages = saved.json()["data"]["messages"]
    assert len(messages) == 2 and messages[-1]["actor_role"] == "assistant"
    assert messages[-1]["body"] == clarification and messages[-1].get("ai_receipt")
    assert not messages[0]["attachments"], "Text-only support must not transfer an image"
    checked("support-text-specific-clarification-and-receipt")

    (root / "provider-mode").write_text("ok")
    go(page, "server-catalog?mode=list&type=apartment&purpose=sale")
    go(page, "help-assistant")
    support = page.locator("[data-web-form='platform:new-help']")
    support.locator("textarea").fill("بعد ترتيب الشاشة ظهر لون بنفسجي ولا أعرف سبب المشكلة في هذه الواجهة.")
    support.locator('[name="attachment"]').set_input_files(
        {"name": "synthetic-screen.png", "mimeType": "image/png", "buffer": screenshot_fixture()})
    opened = post(page, "/api/support/interactions", support.locator("[type=submit]").click)
    assert opened.ok
    expect(page.get_by_text("راجع إعدادات التطبيق من صفحة حسابي.")).to_be_visible()
    checked("support-assistant-and-private-image")

    (root / "provider-mode").write_text("503")
    go(page, "server-catalog?mode=list&type=apartment&purpose=sale")
    page.get_by_role("button", name="حسّن البحث بالوصف").click()
    search.locator("#smart-text").fill("أريد عقارًا هادئًا بالقرب من الخدمات")
    assert post(page, "/api/ai/search", search.locator('button[type="submit"]').click).status == 503
    expect(search.locator("#smart-text")).to_have_value("أريد عقارًا هادئًا بالقرب من الخدمات")
    (root / "provider-mode").write_text("ok")
    checked("provider-failure-keeps-manual-search-input")

    page.evaluate("AqerAuth.action('auth-logout')")
    page.wait_for_function("AqerAuth.accountId() === 0")
    sign_in(page, 2, ids["second"], otp)
    go(page, f"live-property/{ids['ordinary']}")
    question.locator("input").fill("هل تظهر الشرفة في الإعلان؟")
    assert post(page, ask_path, submit.click).status == 428
    expect(question.get_by_role("button", name="راجع الموافقة")).to_be_visible()
    checked("second-account-cannot-inherit-consent")
    context.close()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--php", default="php")
    parser.add_argument("--out", type=Path, required=True)
    options = parser.parse_args()
    options.out.mkdir(parents=True, exist_ok=True)
    results = []

    def checked(case):
        results.append(case)
        print(f"PASS {case}", flush=True)

    with local_site(options.php) as (origin, ids, otp, root), sync_playwright() as playwright:
        audio = root / "voice.wav"
        sound(audio)
        browser = playwright.chromium.launch(
            executable_path=options.chromium, headless=True,
            args=["--no-sandbox", "--use-fake-ui-for-media-stream", "--use-fake-device-for-media-stream",
                  f"--use-file-for-fake-audio-capture={audio}",
                  "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        exercise(browser, origin, ids, otp, root, checked)
        browser.close()
        transfers = (root / "transfers").read_text().splitlines()
        for task in ("embedding_listing", "search", "embedding_query", "transcribe", "listing_extract",
                     "listing_description", "property_question", "support", "support_image"):
            assert task in transfers, f"Missing simulated provider transfer for {task}"
        result = {"passed": len(results), "failed": 0, "cases": results, "tasks": sorted(set(transfers))}
        (options.out / "results.json").write_text(json.dumps(result, indent=2) + "\n")
        print(json.dumps(result), flush=True)


if __name__ == "__main__":
    main()
