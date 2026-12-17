#!/usr/bin/env python3
"""Isolated Chromium coverage for semantic suggestions and executive streaming."""

import argparse
import json
import re
import runpy
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


integration = runpy.run_path(str(Path(__file__).with_name('ab-integration-browser.py')))


class Fixture(integration['Fixture']):
    def __init__(self):
        super().__init__()
        self.semantic_unavailable = False
        self.semantic_denial = None
        self.search_accepted = False
        self.ai_decision = None
        self.policy_version = 'review'
        self.privacy_reads = 0
        self.question_exhausted = False
        self.ai_reported = False
        self.support_state = None
        self.support_answers = 0

    def user(self, actor):
        user = super().user(actor)
        if actor == 1:
            user['roles'] = ['super_admin']
        return user

    def reply(self, request, payload):
        path = request['path']
        if path == '/api/admin/workspace/general-manager/operations':
            if request['headers'].get('authorization') != integration['SECRET_HEADER'](1):
                return 403, {'message': 'Forbidden'}, {}
            return 200, {'data': {'assistant_available': True, 'totals': {}, 'decisions': 0}}, {}
        if path == '/api/properties':
            row = {**self.property, 'id': 42, 'title': 'دكان مطابق في حدة', 'status': 'published', 'type': 'shop'}
            return 200, {'data': [row], 'meta': {'last_page': 1, 'total': 1, 'semantic_experiment': True}}, {}
        if path == '/api/properties/42':
            return 200, {'data': {**self.property, 'id': 42, 'title': 'دكان مطابق في حدة',
                'status': 'published', 'type': 'shop'}}, {}
        if path in ('/api/ai/privacy', '/api/ai/privacy/property_question', '/api/ai/privacy/search_text', '/api/properties/42/ask',
                    '/api/ai/feedback/12345678-1234-1234-1234-123456789abc'):
            assert request['headers'].get('authorization') == integration['SECRET_HEADER'](2)
            digest = ('a' if self.policy_version == 'review' else 'b') * 64
            document = {'url': f'https://fixture.example.test/legal/ai/{self.policy_version}',
                        'version': self.policy_version, 'sha256': digest}
            if path == '/api/ai/privacy':
                self.privacy_reads += 1
            if path == '/api/ai/privacy/property_question':
                if payload['decision'] == 'revoked':
                    assert payload == {'decision': 'revoked'}
                else:
                    assert payload['version'] == self.policy_version and payload['sha256'] == digest
                self.ai_decision = payload['decision']
            if path == '/api/ai/privacy/search_text':
                if self.policy_version != payload['version'] or digest != payload['sha256']:
                    return 409, {'message': 'راجع الإصدار الحالي للموافقة.'}, {}
                assert payload['decision'] == 'accepted'
                self.search_accepted = True
            if path.startswith('/api/ai/privacy'):
                return 200, {'data': {'eligible': True, 'document': document,
                    'purposes': [{'key': 'property_question', 'label': 'سؤال عن الإعلان',
                                  'accepted': self.ai_decision == 'accepted', 'decision': self.ai_decision},
                                 {'key': 'search_text', 'label': 'نص البحث', 'accepted': self.search_accepted,
                                  'disclosure': 'قد يُرسل وصف البحث لفهم طلبك.'}]}}, {}
            if path.startswith('/api/ai/feedback'):
                assert payload == {'reason': 'incorrect'}
                self.ai_reported = True
                return 200, {'data': {'reference': 'CASE-TEST'}}, {}
            if self.ai_decision != 'accepted':
                return 428, {'code': 'ai_consent_required',
                    'consent': {'purpose': 'property_question', 'document': document}}, {}
            assert re.fullmatch(r'[0-9a-f]{32}', request['headers'].get('x-aqari-ai-operation', ''))
            if self.question_exhausted:
                return 429, {'code': 'ai_feature_quota_exceeded', 'feature': 'property_question'}, {'Retry-After': '120'}
            return 200, {'data': {'answer': 'الموقع مذكور في الإعلان.',
                'ai_receipt': '12345678-1234-1234-1234-123456789abc'}}, {}
        if path == '/api/ai/property-matches':
            assert re.fullmatch(r'[0-9a-f]{32}', request['headers'].get('x-aqari-ai-operation', ''))
            assert payload['filters']['search'] == 'حدة'
            assert payload['filters']['type'] == 'shop'
            assert payload['filters']['max_price'] == 100000
            assert payload['exclude'] == [42]
            assert payload['mode'] == 'semantic'
            if self.semantic_denial == 'consent' and not self.search_accepted:
                return 428, {'code': 'ai_consent_required', 'consent': {'purpose': 'search_text'}}, {}
            if self.semantic_denial == 'quota':
                return 429, {'code': 'ai_unavailable'}, {'Retry-After': '19'}
            if self.semantic_denial == 'feature_quota':
                return 429, {'code': 'ai_feature_quota_exceeded', 'feature': 'semantic_search'}, {'Retry-After': '120'}
            rows = [] if self.semantic_unavailable else [{**self.property, 'id': 43, 'title': 'محل مقترح في حدة',
                'status': 'published', 'match': 'semantic', 'match_reason': 'وصف قريب', 'type': 'shop'}]
            return 200, {'data': rows, 'meta': {'vector_status': 'unavailable' if self.semantic_unavailable else 'ready'}}, {}
        if path == '/api/ai/search':
            assert request['headers'].get('authorization') == integration['SECRET_HEADER'](2)
            assert payload['message'] == 'أبحث عن دكان'
            if not self.search_accepted:
                return 428, {'code': 'ai_consent_required', 'consent': {'purpose': 'search_text'}}, {}
            return 200, {'data': {'filters': {'type': 'shop'}, 'revision': payload['revision']}}, {}
        if path.startswith('/api/support/'):
            assert request['headers'].get('authorization') == integration['SECRET_HEADER'](2)
            if path == '/api/support/help':
                return 200, {'data': []}, {}
            if path == '/api/support/interactions':
                assert payload['channel'] == 'assistant' and payload['defer_assistant'] == '1'
                assert payload['body'] == 'يا خبير، حوّلني لموظف عشان أراجع هذي المشكلة.'
                self.support_state = 'pending'
                return 201, {'data': self.support_case()}, {}
            if path == '/api/support/cases/63/assistant-reply':
                assert 'x-aqari-ai-operation' not in request['headers']
                assert payload == {'message_id': 77}
                self.support_answers += 1
                self.support_state = 'offered'
                return 200, {'data': self.support_case()}, {}
            if path == '/api/support/cases/63/handoff':
                assert payload == {'offer_message_id': 78, 'accepted': True}
                self.support_state = 'waiting'
                return 200, {'data': self.support_case()}, {}
            if path == '/api/support/cases/63':
                return 200, {'data': self.support_case()}, {}
        return super().reply(request, payload)

    def support_case(self):
        messages = [{'id': 77, 'actor_role': 'requester', 'body': 'أحتاج مساعدة بخصوص إعلاني.'}]
        if self.support_state in ('offered', 'waiting'):
            messages.append({'id': 78, 'actor_role': 'assistant', 'body': 'هل تريد التحويل إلى موظف؟'})
        if self.support_state == 'waiting':
            messages.append({'id': 79, 'actor_role': 'assistant', 'body': 'بانتظار موظف الدعم.'})
        return {'id': 63, 'title': 'محادثة اصطناعية للدعم', 'status': 'open', 'messages': messages,
                'assistant_pending_message_id': 77 if self.support_state == 'pending' else None,
                'assistant_handoff_state': self.support_state,
                'assistant_handoff_offer_message_id': 78 if self.support_state == 'offered' else None}


MOCK_STREAM = """(() => {
  const fetchActual = window.fetch.bind(window);
  const encode = new TextEncoder();
  window.assistantTransfers = [];
  window.fetch = (url, options) => {
    if (!String(url).endsWith('/general-manager/assistant')) return fetchActual(url, options);
    return Promise.resolve(new Response(new ReadableStream({ start(controller) {
      window.assistantTransfers.push({ options, controller });
      options.signal.addEventListener('abort', () => controller.error(new DOMException('Aborted','AbortError')), {once: true});
      controller.enqueue(encode.encode('{"event":"ready","data":{}}\\n'));
    }}), {headers: {'content-type': 'application/x-ndjson'}}));
  };
  window.deliverAssistant = (event, data) => {
    const {controller} = window.assistantTransfers.at(-1);
    const bytes = encode.encode(JSON.stringify({event,data}) + '\\n');
    const middle = Math.floor(bytes.length / 2);
    controller.enqueue(bytes.slice(0,middle));
    controller.enqueue(bytes.slice(middle));
  };
})();"""


def exercise(browser, fixture, api, width):
    context, page, _ = integration['setup'](browser, fixture, api, width)
    page.evaluate(MOCK_STREAM)
    integration['sign_in'](page)
    page.evaluate("location.hash = 'admin-home'")
    panel = page.locator('[data-manager-assistant]')
    expect(panel).to_be_visible()
    panel.locator('textarea').fill('كم الصفقات اليوم؟')
    panel.get_by_text('اعرض الإجابة').click()
    page.wait_for_function('assistantTransfers.length === 1')
    assert page.evaluate("assistantTransfers[0].options.headers.Accept") == 'application/x-ndjson'
    assert page.evaluate("assistantTransfers[0].options.headers.Authorization") == integration['SECRET_HEADER'](1)
    page.evaluate("deliverAssistant('facts', {period:{from:'2026-12-11',to:'2026-12-11',timezone:'Asia/Aden'},"
                  "facts:[{label:'الصفقات المؤكدة',value:7,source:'تقرير موثق اصطناعي'}],comparison:[]})")
    expect(page.locator('[data-manager-assistant-facts]')).to_contain_text('تقرير موثق اصطناعي')
    expect(page.locator('[data-manager-assistant-notes]')).to_be_empty()
    page.evaluate("deliverAssistant('complete', {observations:['تمت قراءة التقرير'],proposals:[]})")
    expect(page.locator('[data-manager-assistant-notes]')).to_contain_text('تمت قراءة التقرير')
    panel.get_by_text('اعرض الإجابة').click()
    page.wait_for_function('assistantTransfers.length === 2')
    panel.get_by_text('إلغاء الطلب').click()
    page.wait_for_function('assistantTransfers[1].options.signal.aborted')
    expect(page.locator('[data-manager-assistant-status]')).to_have_text('أُلغي الطلب.')

    panel.get_by_text('اعرض الإجابة').click()
    page.wait_for_function('assistantTransfers.length === 3')
    page.evaluate("location.hash = 'login'")
    page.wait_for_function('assistantTransfers[2].options.signal.aborted')
    page.locator('[data-web-action="auth-logout"]').click()
    page.wait_for_function('AqerAuth.accountId() === 0')
    fixture.actor = 2
    integration['sign_in'](page, 2)
    page.evaluate("location.hash = 'admin-home'")
    expect(panel).to_have_count(0)

    page.evaluate("location.hash = 'server-catalog?mode=list&type=shop&search=%D8%AD%D8%AF%D8%A9&max_price=100000'")
    catalog = page.locator('[data-live-content]')
    expect(catalog).to_contain_text('دكان مطابق في حدة')
    catalog.get_by_text('اقترح عقارات حسب المعنى').click()
    expect(catalog.locator('[data-semantic-results]')).to_contain_text('محل مقترح في حدة')
    expect(catalog.locator('[data-semantic-results] a')).to_have_attribute('href', '#live-property/43')
    fixture.semantic_unavailable = True
    catalog.get_by_text('اقترح عقارات حسب المعنى').click()
    expect(catalog.locator('[data-semantic-status]')).to_contain_text('تعذّرت الاقتراحات')
    expect(catalog).to_contain_text('دكان مطابق في حدة')
    fixture.semantic_unavailable = False
    fixture.semantic_denial = 'consent'
    consent = page.get_by_role('dialog', name='خصوصية المساعد الذكي')
    semantic_status = catalog.locator('[data-semantic-status]')
    for _ in range(2):
        catalog.get_by_text('اقترح عقارات حسب المعنى').click()
        expect(semantic_status.get_by_role('button', name='راجع الموافقة')).to_have_count(1)
        expect(consent).to_have_count(0)
    assert fixture.privacy_reads == 0
    expect(catalog).to_contain_text('دكان مطابق في حدة')
    semantic_status.get_by_role('button', name='راجع الموافقة').click()
    expect(consent.get_by_text('نص البحث', exact=True)).to_be_visible()
    expect(consent.get_by_text('قد يُرسل وصف البحث لفهم طلبك.')).to_be_visible()
    fixture.policy_version = 'review-2'
    consent.get_by_role('button', name='أوافق على الإرسال').click()
    expect(consent.get_by_role('status')).to_contain_text('تغيّر إصدار السياسة')
    expect(consent.get_by_role('link')).to_have_attribute('href', 'https://fixture.example.test/legal/ai/review-2')
    assert not fixture.search_accepted
    consent.get_by_role('button', name='أوافق على الإرسال').click()
    expect(consent.get_by_role('status')).to_contain_text('حُفظ اختيارك')
    consent.get_by_role('button', name='إغلاق').click()
    expect(catalog.locator('[data-semantic-results]')).to_be_empty()
    catalog.get_by_text('اقترح عقارات حسب المعنى').click()
    expect(catalog.locator('[data-semantic-results]')).to_contain_text('محل مقترح في حدة')
    expect(consent).to_have_count(0)
    fixture.semantic_denial = 'quota'
    catalog.get_by_text('اقترح عقارات حسب المعنى').click()
    expect(catalog.locator('[data-semantic-status]')).to_contain_text('يمكنك متابعة البحث الحالي')
    expect(catalog).to_contain_text('دكان مطابق في حدة')
    fixture.semantic_denial = 'feature_quota'
    catalog.get_by_text('اقترح عقارات حسب المعنى').click()
    expect(catalog.locator('[data-semantic-status]')).to_contain_text('محاولاتك الخمس اليوم من البحث حسب المعنى')
    expect(catalog).to_contain_text('دكان مطابق في حدة')
    page.evaluate("location.hash = 'live-property/42'")
    ask = page.locator('[data-ai-property-question]')
    ask.locator('input').fill('أين يقع الدكان؟')
    ask.get_by_role('button', name='عرض الإجابة').click()
    expect(consent).to_have_count(0)
    ask.get_by_role('button', name='راجع الموافقة').click()
    expect(consent.get_by_text('سؤال عن الإعلان')).to_be_visible()
    consent.get_by_role('button', name='أرفض').click()
    expect(consent.get_by_role('status')).to_contain_text('حُفظ اختيارك')
    assert fixture.ai_decision == 'declined'
    consent.get_by_role('button', name='أوافق على الإرسال').click()
    expect(consent.get_by_role('button', name='اسحب الموافقة')).to_be_visible()
    consent.get_by_role('button', name='إغلاق').click()
    expect(ask.locator('input')).to_have_value('أين يقع الدكان؟')
    ask.get_by_role('button', name='عرض الإجابة').click()
    expect(ask.locator('[data-ai-status]')).to_contain_text('الموقع مذكور')
    ask.get_by_role('button', name='أبلغ عن الإجابة').click()
    report = page.get_by_role('dialog', name='الإبلاغ عن الإجابة')
    report.get_by_role('button', name='معلومة غير صحيحة').click()
    expect(report.get_by_role('status')).to_have_text('وصل البلاغ إلى الدعم.')
    assert fixture.ai_reported
    report.get_by_role('button', name='إغلاق').click()
    fixture.question_exhausted = True
    ask.get_by_role('button', name='عرض الإجابة').click()
    expect(ask.locator('[data-ai-status]')).to_contain_text('يمكنك مراجعة تفاصيل العقار أو التواصل مع المعلن')
    expect(ask.locator('input')).to_have_value('أين يقع الدكان؟')
    page.evaluate("AqerAiPrivacy.openPreferences(AqerAuth.scope(), 'property_question')")
    consent.get_by_role('button', name='اسحب الموافقة').click()
    expect(consent.get_by_role('status')).to_contain_text('حُفظ اختيارك')
    assert fixture.ai_decision == 'revoked'
    consent.get_by_role('button', name='إغلاق').click()
    ask.get_by_role('button', name='عرض الإجابة').click()
    expect(ask.get_by_role('button', name='راجع الموافقة')).to_be_visible()
    expect(consent).to_have_count(0)
    ask.get_by_role('button', name='راجع الموافقة').click()
    expect(consent).to_be_visible()
    page.evaluate("AqerAuth.action('auth-logout')")
    page.wait_for_function('AqerAuth.accountId() === 0')
    expect(consent).to_have_count(0)
    expect(page.locator('[data-ai-consent-prompt]')).to_have_count(0)
    integration['sign_in'](page, 2)

    fixture.search_accepted = False
    page.evaluate("location.hash = 'server-catalog?mode=list&type=shop'")
    page.get_by_role('button', name='حسّن البحث بالوصف').click()
    smart = page.locator('#smart-form')
    smart.locator('#smart-text').fill('أبحث عن دكان')
    smart.get_by_role('button', name='تنفيذ').click()
    expect(smart.get_by_role('button', name='راجع الموافقة')).to_be_visible()
    expect(consent).to_have_count(0)
    expect(smart.locator('#smart-text')).to_have_value('أبحث عن دكان')
    smart.get_by_role('button', name='راجع الموافقة').click()
    consent.get_by_role('button', name='أوافق على الإرسال').click()
    expect(consent.get_by_role('status')).to_contain_text('حُفظ اختيارك')
    consent.get_by_role('button', name='إغلاق').click()
    expect(smart.locator('#smart-text')).to_have_value('أبحث عن دكان')
    smart.get_by_role('button', name='تنفيذ').click()
    expect(smart).not_to_be_visible()
    expect(page.locator('[data-live-content]')).to_contain_text('دكان مطابق في حدة')

    page.evaluate("location.hash = 'help-assistant'")
    form = page.locator("[data-web-form='platform:new-help']")
    form.locator('textarea').fill('يا خبير، حوّلني لموظف عشان أراجع هذي المشكلة.')
    form.locator('[type=submit]').click()
    expect(page.get_by_text('أحتاج مساعدة بخصوص إعلاني.')).to_be_visible()
    handoff = page.get_by_role('button', name='التحويل إلى موظف')
    expect(handoff).to_be_visible()
    assert fixture.support_answers == 1
    handoff.click()
    expect(page.get_by_text('بانتظار موظف الدعم.')).to_be_visible()
    expect(handoff).to_have_count(0)
    assert fixture.support_answers == 1

    context.close()
    return 9


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--chromium', required=True)
    parser.add_argument('--out', type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    total = 0
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chromium, headless=True,
            args=['--no-sandbox', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1'])
        for width in (390, 1280):
            with integration['local_servers'](Fixture) as (fixture, api):
                total += exercise(browser, fixture, api, width)
            print(f'PASS {width} executive stream, session boundary, semantic consent/quota, property AI feedback and support handoff', flush=True)
    summary = {'passed': total, 'failed': 0}
    (args.out / 'results.json').write_text(json.dumps(summary))
    print(json.dumps(summary), flush=True)


if __name__ == '__main__':
    main()
