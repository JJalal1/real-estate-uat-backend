#!/usr/bin/env python3
"""Run the policy gate in Chromium against a disposable Laravel database."""

import argparse
import json
import os
from pathlib import Path
import runpy
import sqlite3

from playwright.sync_api import expect, sync_playwright


LOCAL = runpy.run_path(str(Path(__file__).with_name("content-moderation-browser.py")))


def exercise(browser, origin, api, ids, db, otp, width):
    context, page = LOCAL["site_context"](browser, origin, api, width)
    LOCAL["login"](page, 1, otp)
    LOCAL["go"](page, f"platform/listing-engagement/{ids['property']}")
    form = LOCAL["editor"](page, "comment")
    body = form.locator("[name=body]")
    message = "تعليق اصطناعي محفوظ في النموذج"
    body.fill(message)
    submit = form.locator("button[type=submit]")
    gate = page.get_by_role("dialog").filter(has_text="شروط الاستخدام وقواعد النشر")

    submit.click()
    expect(gate).to_be_visible()
    expect(gate.get_by_role("link", name="شروط الاستخدام")).to_have_attribute(
        "href", "https://example.test/synthetic-1/terms")
    gate.get_by_role("button", name="ليس الآن").click()
    expect(gate).not_to_be_visible()
    expect(body).to_have_value(message)
    with sqlite3.connect(db) as connection:
        assert connection.execute("select count(*) from ugc_policy_acceptances").fetchone() == (0,)
        assert connection.execute("select count(*) from listing_comments where body = ?", (message,)).fetchone() == (0,)

    submit.click()
    gate.get_by_role("button", name="أوافق وأتابع").click()
    expect(gate).to_contain_text("تم تسجيل الموافقة")
    with sqlite3.connect(db) as connection:
        assert connection.execute("select count(*) from listing_comments where body = ?", (message,)).fetchone() == (0,)
    gate.get_by_role("button", name="إغلاق").click()
    LOCAL["submit"](page, "comment", "POST", f"/api/properties/{ids['property']}/comments", 201)
    expect(page.locator("#other-view")).to_contain_text(message)

    # The public gallery must submit the selected image ID, not the listing ID
    # or the position of the image among its derivatives.
    listing = ids["property"]
    photo_dir = db.parent / "storage/app/private/listing-originals" / str(listing)
    photo_dir.mkdir(parents=True)
    with sqlite3.connect(db) as connection:
        for index in (0, 1):
            filename = f"fixture-{index}.png"
            (photo_dir / filename).write_bytes(LOCAL["PHOTO"])
            image_id = connection.execute(
                "insert into property_images (property_id,path,sort_order,is_primary) values (?,?,?,?)",
                (listing, f"listing-originals/{listing}/{filename}", index, int(index == 0)),
            ).lastrowid
    LOCAL["go"](page, f"live-property/{listing}")
    page.locator(f'[data-web-action="live-photo/{listing}/1"]').click()
    page.get_by_role("link", name="أبلغ عن الصورة المعروضة").click()
    report = LOCAL["editor"](page, "report")
    report.locator("[name=reason]").select_option("intellectual_property")
    report.locator("[name=details]").fill("بلاغ اصطناعي عن الصورة الثانية")
    LOCAL["submit"](page, "report", "POST", "/api/reports", 201)
    expect(page.locator("#other-view")).to_contain_text("رقم البلاغ")
    with sqlite3.connect(db) as connection:
        assert connection.execute(
            "select target_type,target_id,context_property_id from support_cases where kind='report'"
        ).fetchone() == ("listing_image", image_id, listing)

    conversation = LOCAL["wire"](page, f"/properties/{listing}/conversation", "POST", {})
    thread = conversation["data"]["id"]
    private_text = "رسالة اصطناعية خاصة لفحص دليل البلاغ"
    with sqlite3.connect(db) as connection:
        connection.execute(
            "insert into private_messages (thread_id,sender_user_id,body,created_at) values (?,?,?, CURRENT_TIMESTAMP)",
            (thread, ids["owner"], private_text),
        )
    LOCAL["go"](page, f"platform/message/{thread}")
    page.get_by_role("link", name="أبلغ عن الرسالة", exact=True).click()
    private_form = LOCAL["editor"](page, "report-private")
    private_form.locator("[name=reason]").select_option("privacy")
    private_form.locator("[name=details]").fill("بلاغ مصطنع عن رسالة محددة")
    LOCAL["submit"](page, "report-private", "POST", f"/api/messages/threads/{thread}/report", 201)
    expect(page.locator("#other-view")).to_contain_text("رقم البلاغ")
    with sqlite3.connect(db) as connection:
        evidence, = connection.execute(
            "select event.metadata from support_cases as c join support_case_events as event on c.id=event.support_case_id "
            "where c.target_type='conversation_thread' and event.event='report_evidence_captured'"
        ).fetchone()
        assert set(json.loads(evidence)) == {"encrypted_snapshot"}
        assert private_text not in evidence

    context.close()
    print(f"PASS {width} decline, explicit consent, retained comment, and resend", flush=True)
    print(f"PASS {width} report the selected gallery image and display its receipt", flush=True)
    print(f"PASS {width} report a selected private message and seal its evidence", flush=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--chromium", required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    os.environ.update(AQER_UGC_POLICY_ENABLED="true", AQER_UGC_POLICY_VERSION="synthetic-1",
                      AQER_UGC_POLICY_EFFECTIVE_AT="2026-01-01T00:00:00+03:00", AQER_UGC_POLICY_LOCALE="ar",
                      AQER_UGC_TERMS_URL="https://example.test/synthetic-1/terms",
                      AQER_UGC_RULES_URL="https://example.test/synthetic-1/rules",
                      AQER_UGC_POLICY_APPROVAL_REFERENCE="synthetic-browser-test")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True, args=[
            "--no-sandbox", "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1"])
        for width in (390, 1280):
            with LOCAL["local_site"](args.php) as fixture:
                exercise(browser, *fixture, width)
        browser.close()


if __name__ == "__main__":
    main()
