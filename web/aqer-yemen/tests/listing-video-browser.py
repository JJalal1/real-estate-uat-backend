#!/usr/bin/env python3
"""Exercise video playback and the on-device browser encoder using synthetic media."""
import argparse
import base64
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import json
import subprocess
from tempfile import TemporaryDirectory
from threading import Thread
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

VIDEO = "/api/listing-videos/12345678-1234-1234-1234-123456789abc"
MODULE = Path(__file__).resolve().parents[1] / "dist" / "web-listing-video.js"


def read_facts(path):
    data = subprocess.check_output([
        "ffprobe", "-v", "error", "-show_entries",
        "stream=codec_name,codec_type,width,height", "-of", "json", str(path),
    ])
    return json.loads(data)["streams"]


class Fixture(SimpleHTTPRequestHandler):
    def __init__(self, root, *args):
        super().__init__(*args, directory=str(root))

    def log_message(self, *_args):
        pass


def run(chromium, output):
    output.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory() as directory:
        root = Path(directory)
        clip = root / "synthetic.mp4"
        subprocess.run([
            "ffmpeg", "-v", "error", "-f", "lavfi", "-i", "testsrc2=size=960x540:rate=24",
            "-f", "lavfi", "-i", "sine=frequency=400", "-c:v", "libx264", "-threads", "1",
            "-c:a", "aac", "-movflags", "+faststart", "-t", "2.4", str(clip),
        ], check=True)
        browser_codec = root / "play.mp4"
        browser_codec.write_bytes(clip.read_bytes())
        (root / "video.js").write_bytes(MODULE.read_bytes())
        server = ThreadingHTTPServer(("127.0.0.1", 0), partial(Fixture, root))
        thread = Thread(target=server.serve_forever, daemon=True)
        thread.start()
        origin = f"http://127.0.0.1:{server.server_port}"
        (root / "index.html").write_text("""
            <!doctype html><meta charset="utf-8"><title>Aqari video acceptance</title>
            <dialog id="panel"><div id="private"></div></dialog>
            <div id="watch"></div><div id="draft"></div>
            <script>
            window.AqerApi = {baseUrl:location.origin+'/api'};
            window.AqerAuth = {accountId:()=>17,onChange(){}};
            </script><script src="/video.js"></script>
        """)
        try:
            with sync_playwright() as playwright:
                browser = playwright.chromium.launch(executable_path=chromium, args=["--no-sandbox"])
                page = browser.new_page(viewport={"width": 390, "height": 770})
                errors, ranges = [], []
                page.on("pageerror", lambda error: errors.append(str(error)))

                def playback(route):
                    request = route.request
                    path = urlsplit(request.url).path
                    if path == VIDEO + "/poster":
                        route.fulfill(status=404)
                    elif path == VIDEO + "/economy":
                        data = browser_codec.read_bytes()
                        raw_range = request.headers.get("range", "")
                        ranges.append(raw_range)
                        if not raw_range:
                            route.fulfill(body=data, content_type="video/mp4")
                            return
                        begin, end = raw_range.removeprefix("bytes=").split("-")
                        first = int(begin)
                        last = min(int(end) if end else len(data) - 1, len(data) - 1)
                        route.fulfill(status=206, body=data[first:last + 1], content_type="video/mp4",
                                      headers={"accept-ranges": "bytes", "content-range": f"bytes {first}-{last}/{len(data)}"})
                    elif request.url.startswith(origin + "/"):
                        route.continue_()
                    else:
                        route.abort()

                page.route("**/*", playback)
                page.goto(origin)
                data = {"id": VIDEO.split("/")[-1], "poster_url": origin+VIDEO+"/poster",
                        "renditions": [{"quality": "economy", "url": origin+VIDEO+"/economy"}]}
                page.evaluate("data=>AqariVideo.mount(document.querySelector('#watch'), data)", data)
                assert not ranges and page.locator("video").count() == 0
                assert page.evaluate("AqariVideo.safeUrl('https://example.invalid/api/listing-videos/12345678-1234-1234-1234-123456789abc/economy')") == ""
                page.get_by_text("تشغيل بجودة اقتصادية").click()
                page.wait_for_function("document.querySelector('#watch video')?.readyState >= 2")
                assert ranges and ranges[0].startswith("bytes=0-"), ranges
                page.evaluate("document.querySelector('#watch video').currentTime=1.1")
                page.wait_for_function("document.querySelector('#watch video').currentTime >= 1.1")
                page.get_by_text("أوقف الفيديو").click()
                expect(page.locator("#watch video")).to_have_count(0)

                page.evaluate("""() => {
                  window.blocks = false;
                  window.AqariVideo.editor(document.querySelector('#draft'),
                    {key:'12345678-1234-1234-1234-123456789abc',video_limits:{max_bytes:52428800,max_seconds:90}},
                    {active:()=>true,api:async()=>({})}, value=>{blocks=value;});
                }""")
                page.locator('#draft input[type=file]').set_input_files(clip)
                expect(page.locator('#draft input[type=number]').nth(1)).to_be_visible()
                assert page.evaluate("blocks")
                page.locator('#draft input[type=number]').nth(0).fill("0.3")
                page.locator('#draft input[type=number]').nth(1).fill("1.5")
                page.get_by_text("قص المقطع أو جهّز نسخة أخف").click()
                page.wait_for_function(
                    "document.querySelector('#draft [role=status]').textContent.startsWith('1.2 ث')"
                )
                recording = page.evaluate('''async () => {
                  const blob = await (await fetch(document.querySelector('#draft video').src)).blob();
                  return new Promise(resolve => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(reader.result.split(',')[1]);
                    reader.readAsDataURL(blob);
                  });
                }''')
                saved = output / "prepared.webm"
                saved.write_bytes(base64.b64decode(recording))
                facts = read_facts(saved)
                picture = next(stream for stream in facts if stream["codec_type"] == "video")
                assert picture["codec_name"] == "vp8"
                assert (picture["width"], picture["height"]) == (960, 540)
                assert any(stream["codec_name"] == "opus" for stream in facts), facts
                assert not errors, errors
                print(json.dumps({"passed": 6, "range_requests": ranges,
                                  "source_bytes": clip.stat().st_size,
                                  "trimmed_bytes": saved.stat().st_size, "codecs": facts}))
                browser.close()
        finally:
            server.shutdown()
            server.server_close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--out", required=True, type=Path)
    args = parser.parse_args()
    run(args.chromium, args.out)
