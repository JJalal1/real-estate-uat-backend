#!/usr/bin/env python3
"""Chromium over a disposable HTTPS origin with synthetic IAP and C02 cookies."""
import argparse
import datetime as dt
import json
import re
import runpy
import ssl
import subprocess
from http.cookies import SimpleCookie
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from tempfile import TemporaryDirectory
from threading import Thread
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1] / "dist"
SHARED = runpy.run_path(str(Path(__file__).with_name("browser-acceptance.py")))
PNG = SHARED["PNG"]
VIDEO = "/api/listing-videos/12345678-1234-1234-1234-123456789abc"
IAP = "__Host-aqari_iap_fixture"
SESSION = "__Host-aqer_web_session"
STORAGE = "https://storage.googleapis.com/upload/storage/v1/b/fixture/o?upload_id=test"


class Fixture(SimpleHTTPRequestHandler):
    def __init__(self, *args):
        super().__init__(*args, directory=str(ROOT))

    def log_message(self, *_args):
        pass

    def _send(self, data, status=200, mime="application/json", headers=None):
        content = json.dumps(data).encode() if mime == "application/json" else data
        self.send_response(status)
        self.send_header("Content-Type", mime)
        self.send_header("Content-Length", str(len(content)))
        self.send_header("Cache-Control", "private, no-store")
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        if self.command != "HEAD":
            try:
                self.wfile.write(content)
            except (BrokenPipeError, ConnectionResetError):
                pass

    def _receipt(self, actor):
        return {"user": {"id": actor, "name": "حساب القبول الاصطناعي", "roles": [], "permissions": [],
                         "account_status": "active"}, "web_session": {
            "expires_at": (dt.datetime.now(dt.timezone.utc) + dt.timedelta(minutes=10)).isoformat(),
            "csrf_token": "a" * 64, "transport": "http_only_cookie"}}

    def _api(self, uri):
        if self.command in {"POST", "PUT"}:
            self.rfile.read(int(self.headers.get("Content-Length", "0")))
        cookies = SimpleCookie(self.headers.get("Cookie", ""))
        self.server.observed.append((self.command, uri.path, uri.query, self.headers.get("Range")))
        if IAP not in cookies or cookies[IAP].value != "fixture":
            return self._send({}, 401, headers={"X-Goog-IAP-Generated-Response": "true"})
        actor = self.server.sessions.get(cookies[SESSION].value) if SESSION in cookies else None
        path = uri.path
        if path == "/api/auth/whatsapp/start":
            return self._send({"data": {}})
        if path == "/api/auth/whatsapp/verify":
            return self._send({"data": {"token": "fixture-laravel-bearer", "user": self._receipt(17)["user"]}})
        if path == "/api/auth/web-session":
            assert self.headers.get("Authorization") == "Bearer fixture-laravel-bearer"
            self.server.sessions["fixture-17"] = 17
            return self._send({"data": self._receipt(17)}, headers={
                "Set-Cookie": f"{SESSION}=fixture-17; Path=/; Secure; HttpOnly; SameSite=Strict"})
        if path == "/api/auth/me":
            return self._send({"data": self._receipt(actor)} if actor else {}, 200 if actor else 401)
        if path == "/api/auth/logout" or path == "/api/fixture/protected-write":
            if not actor:
                return self._send({}, 401)
            if self.headers.get("X-Aqer-CSRF-Token") != "a" * 64:
                return self._send({}, 419)
            if path.endswith("logout"):
                self.server.sessions.pop(cookies[SESSION].value)
            return self._send({"data": {"ok": True}})
        if path == "/api/fixture/redirect":
            return self._send({}, 307, headers={"Location": "https://foreign.invalid/capture"})
        if path == "/api/listing-documents/31":
            if actor in {17, 18}:
                return self._send(b"%PDF-fixture", mime="application/pdf")
            return self._send({}, 403 if actor else 401)
        if path.startswith("/api/property-media/") or path == VIDEO + "/poster":
            return self._send(PNG, mime="image/png")
        if path == VIDEO + "/economy":
            if actor not in {17, 18}:
                return self._send({}, 404)
            clip = self.server.clip
            length = len(clip)
            value = self.headers.get("Range", "")
            match = re.fullmatch(r"bytes=(\d+)-(\d*)", value)
            if match:
                first = int(match[1]); last = min(int(match[2] or length - 1), length - 1)
                if first > last:
                    return self._send(b"", 416, "video/mp4", {"Content-Range": f"bytes */{length}"})
                return self._send(clip[first:last + 1], 206, "video/mp4", {
                    "Content-Range": f"bytes {first}-{last}/{length}", "Accept-Ranges": "bytes"})
            return self._send(clip, mime="video/mp4")
        row = self.server.fixture.listing()
        if path == "/api/properties/42":
            return self._send({"data": row})
        if path == "/api/properties":
            return self._send({"data": [row], "meta": {"total": 1, "current_page": 1, "last_page": 1}})
        return self._send({"data": []})

    def do_GET(self):
        uri = urlsplit(self.path)
        if uri.path.startswith("/api/"):
            return self._api(uri)
        return super().do_GET()

    def do_POST(self):
        self._api(urlsplit(self.path))


def run(chromium):
    checks = []
    with TemporaryDirectory() as temp:
        root = Path(temp)
        cert, key, video = root / "cert.pem", root / "key.pem", root / "fixture.mp4"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=127.0.0.1", "-addext", "subjectAltName=IP:127.0.0.1",
                        "-keyout", str(key), "-out", str(cert)], check=True, capture_output=True)
        subprocess.run(["ffmpeg", "-v", "error", "-f", "lavfi", "-i", "testsrc2=size=320x180:rate=20",
                        "-threads", "1", "-c:v", "libx264", "-movflags", "+faststart", "-t", "2", str(video)], check=True)
        server = ThreadingHTTPServer(("127.0.0.1", 0), Fixture)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert, key)
        server.socket = tls.wrap_socket(server.socket, server_side=True)
        origin = f"https://127.0.0.1:{server.server_port}"
        server.clip, server.sessions, server.observed = video.read_bytes(), {}, []
        server.fixture = SHARED["SyntheticApi"](origin)
        Thread(target=server.serve_forever, daemon=True).start()
        try:
            with sync_playwright() as playwright:
                browser = playwright.chromium.launch(executable_path=chromium, args=["--no-sandbox"])
                context = browser.new_context(ignore_https_errors=True, service_workers="block")
                context.add_init_script("""(() => {
                  window.AQARI_PRIVATE_IAP_ORIGIN = location.origin;
                  window.AQER_WEB_SESSION = {enabled:true, siteOrigin:location.origin, apiOrigin:location.origin};
                })()""")
                context.add_cookies([{"name": IAP, "value": "fixture", "url": origin,
                                       "secure": True, "httpOnly": True, "sameSite": "Strict"}])
                storage = []
                unwanted = []

                def network(route):
                    url = route.request.url
                    if url.startswith(origin + "/"):
                        return route.continue_()
                    if url.startswith(STORAGE):
                        headers = route.request.all_headers()
                        cors = {"Access-Control-Allow-Origin": origin, "Access-Control-Allow-Methods": "PUT",
                                "Access-Control-Allow-Headers": "content-range, content-type",
                                "Access-Control-Expose-Headers": "Range"}
                        if route.request.method == "OPTIONS":
                            return route.fulfill(status=204, headers=cors)
                        storage.append((headers.get("cookie"), headers.get("authorization"),
                                        headers.get("proxy-authorization"), headers.get("content-range")))
                        return route.fulfill(status=308 if len(storage) == 1 else 200, headers=cors)
                    if url == "https://foreign.invalid/capture":
                        unwanted.append(url)
                    route.abort()

                context.route("**/*", network)
                page = context.new_page()
                page.goto(origin + "/#server-catalog?search=fixture")
                expect(page.locator("[data-live-content=list]")).to_contain_text("منزل القبول الاصطناعي")
                assert any(parse_qs(query).get("search") == ["fixture"] for _, _, query, _ in server.observed)
                page.locator("[data-live-content=list] a[data-web-detail='live-property/42']").first.click()
                page.wait_for_function("document.querySelector('.live-photo-stage img')?.naturalWidth > 0")
                checks.append("listing search detail and image over IAP")

                page.evaluate("location.hash='login'")
                page.locator("[name=contact]").fill("+967700000099")
                page.locator("[data-web-form=auth-start] button[type=submit]").click()
                page.locator("[name=code]").fill("123456")
                page.locator("[data-web-form=auth-verify] button[type=submit]").click()
                page.wait_for_function("AqerAuth.cookieSession()")
                page.reload()
                page.wait_for_function("AqerAuth.accountId() === 17")
                cookies = {cookie['name']: cookie for cookie in context.cookies()}
                assert cookies[SESSION]["secure"] and cookies[SESSION]["httpOnly"] and cookies[SESSION]["sameSite"] == "Strict"
                assert page.evaluate("document.cookie") == ""
                checks.append("login bridge and C02 restoration")

                assert page.evaluate("async () => (await AqerAuth.file('/listing-documents/31')).size") > 0
                assert page.evaluate("async () => (await AqerApi.apiFetch('/fixture/protected-write',{method:'POST'})).status") == 419
                assert page.evaluate("async () => (await AqerAuth.request('/fixture/protected-write',{method:'POST',authorized:true})).data.ok")
                assert page.evaluate("async () => { try {await AqerApi.apiFetch('/fixture/redirect'); return false;} catch {return true;} }")
                assert not unwanted
                context.clear_cookies(name=IAP)
                assert page.evaluate("async () => {try {await AqerAuth.request('/auth/me',{authorized:true});} catch (error) {return error.code;} }") == "IAP_ACCESS_REQUIRED"
                assert page.evaluate("AqerAuth.accountId()") == 17
                context.add_cookies([{"name": IAP, "value": "fixture", "url": origin,
                                      "secure": True, "httpOnly": True, "sameSite": "Strict"}])
                checks.append("CSRF protection with isolated gateway denial and redirect")

                data = {"poster_url": origin + VIDEO + "/poster",
                        "renditions": [{"quality": "economy", "url": origin + VIDEO + "/economy"}]}
                page.evaluate("""async data => {
                    const root = document.body.appendChild(document.createElement('div'));
                    root.id = 'private-video';
                    (await AqerApi.loadListingVideo()).mount(root,data,true);
                }""", data)
                page.locator("#private-video").get_by_text("تشغيل بجودة اقتصادية").click()
                page.wait_for_function("document.querySelector('#private-video video')?.readyState >= 2")
                assert any(path == VIDEO + "/economy" and value for _, path, _, value in server.observed)
                assert page.evaluate("""async path => (await AqerApi.apiFetch(path,{headers:{Range:'bytes=9999999-'}})).status""", VIDEO[4:] + "/economy") == 416
                page.evaluate("AqerAuth.action('auth-logout')")
                page.wait_for_function("AqerAuth.accountId() === 0")
                expect(page.locator("#private-video video")).to_have_count(0)
                page.wait_for_function("localStorage.getItem('aqer.web.logout-pending') === null")
                assert page.evaluate("async () => (await AqerApi.apiFetch('/listing-documents/31')).status") == 401
                checks.append("native browser playback by Range and logout revocation")

                server.sessions.update({"fixture-18": 18, "fixture-19": 19})
                for actor, expected_status in [(18, 200), (19, 403)]:
                    context.add_cookies([{"name": SESSION, "value": f"fixture-{actor}", "url": origin,
                                           "secure": True, "httpOnly": True, "sameSite": "Strict"}])
                    page.reload()
                    page.wait_for_function(f"AqerAuth.accountId() === {actor}")
                    assert page.evaluate("""async () => {try {await AqerAuth.file('/listing-documents/31'); return 200;}
                      catch (error) {return error.status;} }""") == expected_status
                checks.append("reviewer and unrelated account isolation")

                page.evaluate("""url => AqerListingDrafts.sendResumable(url,
                    new File(['fixture'], 'fixture.png',{type:'image/png'}),
                    new AbortController().signal, () => {}, async () => 0)""", STORAGE)
                assert storage == [(None, None, None, "bytes */7"), (None, None, None, "bytes 0-6/7")], storage
                checks.append("isolated GCS upload without gateway or Laravel credentials")
                browser.close()
        finally:
            server.shutdown()
            server.server_close()
    print(json.dumps({"passed": len(checks), "checks": checks}))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", default="/usr/bin/chromium")
    run(parser.parse_args().chromium)
