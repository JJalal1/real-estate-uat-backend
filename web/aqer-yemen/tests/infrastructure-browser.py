"""Desktop console acceptance with synthetic accounts/financial records only.

All provider/cloud traffic is blocked. This does not prove live billing access.
"""
import argparse,importlib.util,json,copy,re
from pathlib import Path
from urllib.parse import urlsplit,parse_qs
from http.server import SimpleHTTPRequestHandler,ThreadingHTTPServer
from functools import partial
from threading import Thread
from playwright.sync_api import sync_playwright,expect

HERE=Path(__file__).parent
spec=importlib.util.spec_from_file_location('existing_browser_fixture',HERE/'browser-acceptance.py')
fixture=importlib.util.module_from_spec(spec);spec.loader.exec_module(fixture)
KEYS=['cloudflare','google-cloud','firebase','google-maps','gemini','render','supabase']
PROVIDERS=[{'id':i+1,'key':key,'name':key+' — اختبار معزول','billing_parent':'google-cloud' if key in ('firebase','google-maps') else None,
    'sync_status':'partial' if key=='cloudflare' else 'ok','status_code':'BILLING_OR_RESOURCE_READ_REQUIRED' if key=='cloudflare' else None,
    'last_synced_at':'2026-12-22T09:00:00Z','last_cost_at':None,'last_usage_at':None,'cost_totals':[]} for i,key in enumerate(KEYS)]
def row(identifier,kind,**fields):
    return dict({'id':identifier,'provider_id':1,'provider':PROVIDERS[0],'kind':kind,'external_id':'synthetic-'+str(identifier),
      'title':'سجل اختبار اصطناعي '+str(identifier),'source':'بيانات اختبار اصطناعية، ليست فاتورة فعلية',
      'period_start':'2026-12-01','period_end':'2026-12-01','environment':'doha','platform':'shared','currency':'USD',
      'cost':None,'credit':None,'invoice_due':None,'paid':None,'quantity':None,'unit':None,'service_key':'synthetic-workers','estimated':False},**fields)
ROWS=[row(1,'service',billing_method='free',details={'plan_name':'Free Website'}),
      row(2,'subscription',cost='5.00',details={'plan_name':'خطة اختبار اصطناعية','frequency':'monthly'}),
      row(3,'invoice',cost='5.00',invoice_due='0.00',status='paid'),
      row(4,'payment',paid='5.00',subscription_ref='synthetic-2'),
      row(5,'usage',quantity='100',unit='request'),
      row(6,'cost',cost='0.10',credit='-0.01'),
      row(7,'cost',cost='0.15',period_start='2026-12-02',period_end='2026-12-02'),
      row(8,'usage',quantity='150',unit='request',platform='web')]

class Api(fixture.SyntheticApi):
    def __init__(self,origin):
        super().__init__(origin);self.verify_status=200;self.role='owner';self.infra_calls=[]
    def account(self):
        return {'id':9001,'name':'مدير اختبار معزول — الأرقام اصطناعية','account_status':'active','phone_verified_at':'2026-12-01T00:00:00Z',
            'roles':['super_admin'] if self.role=='owner' else ['support_agent'],'permissions':['infrastructure.billing.read'] if self.role=='owner' else ['support.handle_reports'],
            'is_platform_owner':self.role=='owner'}
    def handle(self,route):
        parsed=urlsplit(route.request.url)
        if not parsed.path.startswith('/api/admin/infrastructure'):return super().handle(route)
        self.infra_calls.append({'path':parsed.path,'query':parsed.query,'method':route.request.method})
        def reply(data,status=200):route.fulfill(status=status,content_type='application/json',body=json.dumps(data),headers={'Cache-Control':'private, no-store'})
        if self.role!='owner':return reply({'message':'Forbidden'},403)
        path=parsed.path.removeprefix('/api/admin/infrastructure');query=parse_qs(parsed.query)
        rows=copy.deepcopy(ROWS)
        for field in ('platform','environment'):
            chosen=query.get(field,['all'])[0]
            if chosen!='all':rows=[r for r in rows if r[field]==chosen]
        if not path or path=='/':return reply({'data':{'items':PROVIDERS,'totals':[]}})
        if path=='/series':return reply({'data':{'items':[r for r in rows if r['kind'] in ('usage','cost')],'truncated':False}})
        if path=='/records':
            kind=query.get('kind',['service'])[0];allowed=['invoice','payment'] if kind=='documents' else [kind]
            return reply({'data':{'items':[r for r in rows if r['kind'] in allowed]},'meta':{'current_page':1,'last_page':1}})
        match=re.fullmatch(r'/providers/([a-z-]+)(?:/records/(\d+)(/receipt)?)?',path)
        if not match:return reply({},404)
        provider,identifier,receipt=match.groups()
        if provider not in KEYS:return reply({},404)
        p=PROVIDERS[KEYS.index(provider)]
        if identifier:
            record=next((r for r in ROWS if r['id']==int(identifier)),None)
            if not record:return reply({},404)
            if receipt:return route.fulfill(status=200,content_type='application/pdf',body=b'%PDF-1.4\nSynthetic local receipt only',headers={'Cache-Control':'private, no-store'})
            linked=[r for r in rows if r.get('subscription_ref')==record['external_id']]
            return reply({'data':{'provider':p,'record':record,'linked':linked,'receipt_available':record['kind']=='invoice'}})
        return reply({'data':{'provider':p,'items':rows if provider=='cloudflare' else [],'totals':[],
            'series':[r for r in rows if r['kind'] in ('usage','cost')] if provider=='cloudflare' else []},'meta':{'current_page':1,'last_page':1}})

class QuietHandler(SimpleHTTPRequestHandler):
    def log_message(self,*args):pass

def main():
    args=argparse.ArgumentParser();args.add_argument('--chromium',required=True);args.add_argument('--out',type=Path,required=True);args=args.parse_args()
    args.out.mkdir(parents=True,exist_ok=True)
    server=ThreadingHTTPServer(('127.0.0.1',0),partial(QuietHandler,directory=str(HERE.parent/'dist')))
    Thread(target=server.serve_forever,daemon=True).start();origin='http://127.0.0.1:'+str(server.server_port)
    cases=[]
    def passed(name):cases.append({'case':name,'status':'PASS'})
    try:
        with sync_playwright() as pw:
            browser=pw.chromium.launch(executable_path=args.chromium,headless=True)
            context=browser.new_context(viewport={'width':1440,'height':1000},locale='ar-YE')
            context.add_init_script('window.AQER_API_BASE='+json.dumps(origin+'/api')+';')
            page=context.new_page();api=Api(origin);page.route('**/*',api.handle);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
            def login(role='owner'):
                api.role=role;page.goto(origin+'/#login');page.locator("[name='contact']").fill('+967700000099')
                page.locator("[data-web-form='auth-start'] button[type='submit']").click()
                page.locator("[name='code']").fill('123456')
                page.locator("[data-web-form='auth-verify'] button[type='submit']").click()
                page.wait_for_function('window.AqerAuth.signedIn()')
            login();page.goto(origin+'/#admin-tools')
            try:page.locator('a.admin-shortcut[data-view="admin-infrastructure"]').click(timeout=8000)
            except Exception:
                page.screenshot(path=str(args.out/'failure.png'),full_page=True)
                (args.out/'DEBUG.json').write_text(json.dumps({'body':page.locator('body').inner_text()[:12000],'errors':errors,'state':page.evaluate('({signed:window.AqerAuth.signedIn(),account:window.AqerAuth.account(),route:location.hash})')},ensure_ascii=False,indent=2),encoding='utf-8');raise
            expect(page.locator('.admin-table tbody tr')).to_have_count(7);passed('desktop_owner_console_entry')
            page.screenshot(path=str(args.out/'01-providers.png'),full_page=True)
            page.get_by_role('link',name=PROVIDERS[0]['name'],exact=True).click()
            expect(page.locator('.admin-main-content')).to_contain_text('سجل اختبار اصطناعي');passed('provider_services_and_source_details')
            page.screenshot(path=str(args.out/'02-provider-services.png'),full_page=True)
            page.goto(origin+'/#platform/admin-infrastructure-record/cloudflare--2')
            expect(page.locator('.admin-main-content')).to_contain_text('خطة اختبار اصطناعية')
            expect(page.locator('.admin-main-content')).to_contain_text('الدفعات المثبتة');passed('subscription_linked_payment_graph')
            page.goto(origin+'/#admin-infrastructure-usage');expect(page.locator('.infra-chart')).not_to_have_count(0)
            page.screenshot(path=str(args.out/'03-usage.png'),full_page=True);passed('usage_and_currency_separated_charts')
            page.locator("select[name='platform']").select_option('web');page.locator("select[name='environment']").select_option('doha')
            page.locator("[data-web-form='platform:infrastructure-filter'] button[type='submit']").click()
            page.wait_for_function("document.querySelector('select[name=platform]')?.value==='web'")
            page.goto(origin+'/#admin-infrastructure-subscriptions');expect(page.locator("select[name='platform']")).to_have_value('web')
            assert any('platform=web' in c['query'] and 'environment=doha' in c['query'] for c in api.infra_calls);passed('shared_filters_across_pages')
            page.goto(origin+'/#platform/admin-infrastructure-record/cloudflare--3')
            page.get_by_role('button',name='افتح الإيصال الرسمي',exact=True).click()
            expect(page.locator('#panel')).to_be_visible();expect(page.locator('#panel a[download]')).to_be_visible();passed('authenticated_private_receipt_panel')
            page.screenshot(path=str(args.out/'04-receipt.png'),full_page=True)
            page.evaluate("window.AqerAuth.action('auth-logout')");page.wait_for_function('!window.AqerAuth.signedIn()')
            expect(page.locator('#panel a[download]')).to_have_count(0);passed('logout_clears_private_receipt')
            page.set_viewport_size({'width':390,'height':844});login();page.goto(origin+'/#admin-tools')
            expect(page.locator('a.admin-shortcut[data-view="admin-infrastructure"]')).to_have_count(0);passed('mobile_console_entry_hidden')
            page.screenshot(path=str(args.out/'05-mobile-admin.png'),full_page=True)
            context.close();browser.close()
            (args.out/'RESULTS.json').write_text(json.dumps({'synthetic_only':True,'production_requests':0,'live_billing_acceptance':False,'cases':cases,'requests':api.infra_calls,'blocked_external_requests':len(api.blocked)},ensure_ascii=False,indent=2),encoding='utf-8')
    except Exception as exc:
        (args.out/'FAILURE.json').write_text(json.dumps({'cases':cases,'error_type':type(exc).__name__,'detail':str(exc)[:2000]},ensure_ascii=False,indent=2),encoding='utf-8');raise
    finally:server.shutdown();server.server_close()

if __name__=='__main__':main()
