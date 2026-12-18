"""Synthetic address draft round trips. Every non-local request is blocked."""
import argparse
import importlib.util
import json
import sys
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Thread

from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("address_fixture", Path(__file__).with_name("browser-acceptance.py"))
FIXTURE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(FIXTURE)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True)
    parser.add_argument("--chromium", default="/usr/bin/chromium")
    args = parser.parse_args()
    output = Path(args.out)
    output.mkdir(parents=True, exist_ok=True)

    class Quiet(SimpleHTTPRequestHandler):
        def log_message(self, *args):
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(Quiet, directory=str(Path(__file__).parents[1] / "dist")))
    Thread(target=server.serve_forever, daemon=True).start()
    origin = f"http://127.0.0.1:{server.server_port}"
    results = []
    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=["--no-sandbox"])
            for name, width, height in [("phone", 390, 844), ("desktop", 1440, 1000)]:
                context = browser.new_context(viewport={"width": width, "height": height}, locale="ar-YE")
                context.add_init_script("window.AQER_API_BASE = " + json.dumps(origin + "/api") + ";")
                api = FIXTURE.SyntheticApi(origin)
                api.verify_status = 200
                context.route("**/*", api.handle)
                page = context.new_page()
                page.set_default_timeout(7000)
                errors = []
                page.on("pageerror", lambda error: errors.append(str(error)))
                page.goto(origin, wait_until="networkidle")

                def go(route):
                    page.evaluate("route => { if (location.hash === '#' + route) window.aqUI.refresh(); else location.hash = route; }", route)

                def read():
                    return page.locator("[data-web-form='platform:listing-save']").evaluate("form => window.AqerListingEditor.read(form)")

                def checkpoint():
                    before = sum(row["revision"] for row in api.drafts.values())
                    page.locator("[data-draft-op='save']").click()
                    expect(page.locator("[data-draft-feedback]")).to_contain_text("حُفظت مسودة الحساب")
                    assert sum(row["revision"] for row in api.drafts.values()) > before
                    return list(api.drafts.values())[-1]

                def check(label, operation):
                    try:
                        operation()
                        results.append({"viewport": name, "case": label, "passed": True})
                    except Exception as error:
                        results.append({"viewport": name, "case": label, "passed": False, "error": str(error)[:2000]})
                        page.screenshot(path=str(output / f"{name}-{len(results)}-failure.png"), full_page=True)
                    print(("PASS" if results[-1]["passed"] else "FAIL"), name, label, results[-1].get("error", "")[:300], flush=True)

                go("login")
                page.locator("[name='contact']").fill("+967700000099")
                page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                page.locator("[name='code']").fill("123456")
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                page.wait_for_function("window.AqerAuth.signedIn()")
                active_key = [None]

                def free_text():
                    go("listing-create")
                    page.locator("[name='title']").fill("عنوان مسودة نصية")
                    raw = "تفاصيل كاملة قرب البوابة - علامة لا تحدد محافظة"
                    page.locator("[name='governorate']").fill("عدن")
                    page.locator("[name='address']").fill(raw)
                    values = read()
                    assert values["street"] == raw and values["address"] == raw
                    assert values["governorate"] == "عدن"
                    assert all(values[key] == "" for key in ["city", "district", "neighborhood"])
                    row = checkpoint()
                    assert row["payload"]["fields"]["street"] == raw
                    assert row["payload"]["fields"]["governorate"] == "عدن"
                    active_key[0] = row["key"]
                    go("platform/account-draft/" + row["key"])
                    expect(page.locator("[name='address']")).to_have_value(raw)
                    expect(page.locator("[name='address_mode']")).to_have_value("free")

                def structured():
                    page.locator("[data-editor-address]").evaluate("node => node.open = true")
                    page.locator("[name='address_mode']").select_option("structured")
                    fields = {"governorate": "عدن", "city": "عدن", "district": "المعلا", "neighborhood": "حي اصطناعي", "street": "شارع جديد"}
                    for key, value in fields.items():
                        page.locator(f"[name='{key}']").fill(value)
                    combined = "المحافظة: عدن - المدينة: عدن - المديرية: المعلا - الحي: حي اصطناعي - الشارع: شارع جديد"
                    expect(page.locator("[name='address']")).to_have_value(combined)
                    expect(page.locator("[name='address']")).not_to_be_editable()
                    row = checkpoint()
                    for key, value in fields.items():
                        assert row["payload"]["fields"][key] == value
                    assert row["payload"]["location_context"]["formatted_address"] == combined
                    go("account-drafts")
                    page.locator(f"a[data-web-detail='platform/account-draft/{active_key[0]}']").click()
                    expect(page.locator("[name='address']")).to_have_value(combined)
                    expect(page.locator("[name='address_mode']")).to_have_value("structured")
                    assert read()["street"] == fields["street"]
                    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
                    page.screenshot(path=str(output / f"{name}-structured-address.png"), full_page=True)

                def replace_text():
                    page.locator("[data-editor-address]").evaluate("node => node.open = true")
                    page.locator("[name='address_mode']").select_option("free")
                    raw = "نص جديد كامل بدل شارع المسودة السابق"
                    page.locator("[name='address']").fill(raw)
                    values = read()
                    assert values["street"] == raw and values["governorate"] == "عدن" and values["neighborhood"] == "حي اصطناعي"
                    row = checkpoint()
                    assert row["payload"]["fields"]["street"] == raw
                    assert row["payload"]["fields"]["district"] == "المعلا"
                    go("account-drafts")
                    page.locator(f"a[data-web-detail='platform/account-draft/{active_key[0]}']").click()
                    expect(page.locator("[name='address']")).to_have_value(raw)
                    assert read()["governorate"] == "عدن"
                    page.screenshot(path=str(output / f"{name}-free-address.png"), full_page=True)

                def legacy_title():
                    go("platform/listing-edit/42")
                    expected = api.listing()["address"]
                    expect(page.locator("[name='address']")).to_have_value(expected)
                    page.locator("[name='title']").fill("عنوان العقار فقط")
                    fields = page.locator("[data-web-form='platform:listing-save']").evaluate("form => Object.fromEntries(window.AqerListingEditor.serialize({root:form.closest('[data-platform-page]')},new FormData(form)))")
                    assert fields["title"] == "عنوان العقار فقط"
                    assert "address" not in fields
                    assert not errors, errors

                check("free address survives an incomplete account checkpoint and restore", free_text)
                check("explicit structured editing and restore match Flutter combined", structured)
                check("free text replacement updates street while preserving known geography", replace_text)
                check("legacy property title edit does not rewrite stored address", legacy_title)
                context.close()
            browser.close()
    finally:
        server.shutdown()
        server.server_close()
    (output / "results.json").write_text(json.dumps(results, ensure_ascii=False, indent=2))
    print(json.dumps({"passed": sum(row["passed"] for row in results), "total": len(results)}), flush=True)
    if not all(row["passed"] for row in results):
        raise SystemExit(1)


if __name__ == "__main__":
    main()
