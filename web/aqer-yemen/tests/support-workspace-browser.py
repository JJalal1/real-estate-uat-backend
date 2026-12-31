"""AQ-016 isolated browser acceptance. Every API and external provider is synthetic.

Actual Doha/Maps acceptance is recorded separately; these fixtures never prove
real tiles, a real limited-admin identity, message delivery or cloud access.
"""
import argparse
import importlib.util
import sys
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import expect, sync_playwright

sys.dont_write_bytecode = True
spec=importlib.util.spec_from_file_location('messages',Path(__file__).with_name('messages-workspaces-browser.py'))
suite=importlib.util.module_from_spec(spec);spec.loader.exec_module(suite)
ux=suite.ux

class Api(suite.Api):
    def __init__(self,origin):
        super().__init__(origin)
        self.identity={'roles':['support_agent'],'permissions':['support.handle_reports']}
        self.scope=['AMANAT_AL_ASIMAH'];self.denied=False;self.empty=False;self.receivables_denied=False
        self.workspace_requests=[];self.viewport_test=True;self.tile_error=False;self.fail_message=False
        self.sent={};self.attempts=[]

    def handle(self,route):
        req=route.request;url=urlsplit(req.url);path=url.path
        if f'{url.scheme}://{url.netloc}' != self.origin:
            return super().handle(route)
        if path.startswith('/api/admin/workspace/'):
            self.workspace_requests.append((req.method,path,parse_qs(url.query)))
            assert req.headers.get('authorization')=='Bearer synthetic-browser-acceptance-only'
            if self.denied:return route.fulfill(status=403,json={'message':'Synthetic denied','code':'SUPPORT_SCOPE_DENIED'})
        if path.endswith('/dashboard'):
            return route.fulfill(json={'data':{'assigned':4,'received':2,'open_tickets':1,'waiting_user':1,'completed':8,'unreceived_overdue':0,'governorate_codes':self.scope}})
        if path=='/api/marketplace/locations':
            return route.fulfill(json={'data':[{'governorate_code':'SANAA','governorate':'صنعاء','label':'صنعاء','latitude':15.3694,'longitude':44.191},
                {'governorate_code':'ADEN','governorate':'عدن','label':'عدن','latitude':12.8,'longitude':45.03}]})
        if path.endswith('/tasks'):
            return route.fulfill(json={'data':[],'meta':{'current_page':1,'last_page':1,'total':0}})
        if path=='/api/admin/workspace/receivables':
            if self.receivables_denied:return route.fulfill(status=403,json={'code':'PAYMENT_TEAM_DENIED','message':'Synthetic team denial'})
            return route.fulfill(json={'data':[]})
        if path.endswith('/support-messages'):
            return route.fulfill(json={'data':[] if self.empty else [{'id':71,'title':'طلب دعم اصطناعي','status':'waiting_user','updated_at':self.stamp}]})
        if path.endswith('/staff-contacts'):
            return route.fulfill(json={'data':[{'id':81,'name':'عضو فريق اصطناعي','channel':'peer'}]})
        if path.endswith('/staff-messages'):
            return route.fulfill(json={'data':[] if self.empty else [{'id':72,'peer_name':'عضو فريق اصطناعي','last_message_preview':'رسالة اختبار معزولة','unread_count':2,'last_message_at':self.stamp}]})
        if path.endswith('/staff-messages/72'):
            if req.method=='POST':
                body=req.post_data_json;self.attempts.append(body)
                self.sent.setdefault(body['client_key'],{'id':80,'body':body['body'],'sender_user_id':self.actor,'created_at':self.stamp})
                if self.fail_message:
                    self.fail_message=False;return route.abort('internetdisconnected')
                return route.fulfill(json={'data':self.sent[body['client_key']]})
            return route.fulfill(json={'data':{'thread':{'id':72,'peer_name':'عضو فريق اصطناعي','can_reply':True},
                'messages':[{'id':79,'body':'رسالة اختبار واردة','sender_name':'عضو فريق اصطناعي','sender_user_id':81,'created_at':self.stamp},*self.sent.values()]}})
        return super().handle(route)

def ready(page,origin,route):
    ux.go(page,origin,route)
    expect(page.locator('[data-platform-body]')).not_to_have_attribute('aria-busy','true')

def readable_ink(page,selector):
    contrast=page.locator(selector).evaluate('''el=>{
      const rgb=value=>(value.match(/[\\d.]+/g)||[]).slice(0,3).map(Number);
      const luminance=values=>values.map(x=>x/255).map(x=>x<=0.04045?x/12.92:((x+0.055)/1.055)**2.4)
        .reduce((sum,x,i)=>sum+x*[0.2126,0.7152,0.0722][i],0);
      let node=el,bg;
      while(node){bg=getComputedStyle(node).backgroundColor;if(bg!=='rgba(0, 0, 0, 0)'&&bg!=='transparent')break;node=node.parentElement;}
      const a=luminance(rgb(getComputedStyle(el).color)),b=luminance(rgb(bg||'rgb(255,255,255)'));
      return (Math.max(a,b)+0.05)/(Math.min(a,b)+0.05);
    }''')
    assert contrast>=4.5,{'selector':selector,'contrast':contrast}

def checks(browser,origin,out,width):
    api=Api(origin);ctx=ux.make_context(browser,origin,width,844 if width<900 else 1000,api)
    page=ctx.new_page();page.set_default_timeout(7000)
    suite.sign_in(page,origin)
    expect(page.locator('.admin-header h1')).to_have_text('مركز الدعم')
    expect(page.locator('.support-tile')).to_have_count(6)
    expect(page.locator('[data-view=admin-support-receivables]')).to_have_count(0)
    expect(page.locator('#toast')).not_to_have_class('on')
    assert page.locator('.admin-nav a').count()==5
    assert not page.locator('[data-admin-back]').count()
    readable_ink(page,'.admin-nav a[aria-current]')
    page.screenshot(path=out/f'support-center-{width}.png')
    api.identity['permissions'].append('payments.review');api.receivables_denied=True
    page.get_by_role('button',name='تحديث',exact=True).click()
    expect(page.locator('[data-platform-body]')).to_contain_text('مستحقات المستخدمين غير متاحة لهذا الحساب وفق تفويض الخادم.')
    expect(page.locator('.support-primary [data-view=admin-support-receivables]')).to_have_count(0)
    expect(page.locator('.support-tile')).to_have_count(6)
    page.screenshot(path=out/f'support-receivables-team-denied-{width}.png')
    api.receivables_denied=False;page.get_by_role('button',name='تحديث',exact=True).click()
    expect(page.locator('.support-primary [data-view=admin-support-receivables]')).to_be_visible()
    page.screenshot(path=out/f'support-receivables-authorized-{width}.png')
    with page.expect_response(lambda response:urlsplit(response.url).path.endswith('/admin/workspace/tasks')
            and parse_qs(urlsplit(response.url).query).get('scope')==['assigned']):
        page.locator('[data-web-action="platform:support-bucket/assigned"]').click()
    expect(page.locator('[name=scope]')).to_have_value('assigned')
    ready(page,origin,'admin-inbox')
    with page.expect_response(lambda response:urlsplit(response.url).path.endswith('/admin/workspace/tasks')
            and parse_qs(urlsplit(response.url).query).get('type')==['report']):
        page.get_by_role('button',name='بلاغ',exact=True).click()
    expect(page.locator('[name=type]')).to_have_value('report')
    expect(page.locator('.support-empty')).to_contain_text('لا توجد مهام مطابقة لهذه الفلاتر.')
    page.locator('.support-advanced summary').click()
    page.locator('[name=priority]').select_option('urgent')
    page.locator('[name=created_from]').fill('2026-12-01')
    with page.expect_response(lambda response:urlsplit(response.url).path.endswith('/admin/workspace/tasks')
            and parse_qs(urlsplit(response.url).query).get('priority')==['urgent']):
        page.get_by_role('button',name='تطبيق الفلاتر',exact=True).click()
    assert any(query.get('type')==['report'] and query.get('priority')==['urgent'] and query.get('created_from')==['2026-12-01']
        for method,path,query in api.workspace_requests if path.endswith('/tasks')), api.workspace_requests
    page.screenshot(path=out/f'support-inbox-{width}.png')
    ready(page,origin,'admin-map')
    expect(page.locator('#property-map .leaflet-container, #property-map.leaflet-container')).to_have_count(1)
    assert not page.locator('.support-scoped-map [data-view=add-listing]').count()
    assert page.locator('.support-scoped-map [name=governorate] option').all_text_contents()==['صنعاء']
    page.get_by_role('button',name='شقق',exact=True).click()
    expect(page.locator('[data-web-action="platform:map-type/apartment"]')).to_have_attribute('aria-pressed','true')
    expect(page.locator('.map-result-bar strong')).not_to_contain_text('جارٍ')
    geometry=page.locator('.support-scoped-map').evaluate('''root=>{
      const nav=document.querySelector('.admin-nav').getBoundingClientRect();
      const bottom=getComputedStyle(document.querySelector('.admin-nav')).position==='fixed'?nav.top:innerHeight;
      return [...root.querySelectorAll('[data-map-location],[data-map-draw],.map-layers>summary,.map-result-bar')].map(el=>{
        const r=el.getBoundingClientRect(),x=r.left+r.width/2,y=r.top+r.height/2,hit=document.elementFromPoint(x,y);
        return {control:el.getAttribute('aria-label')||el.className,top:r.top,bottom:r.bottom,limit:bottom,
          visible:r.width>0&&r.height>0&&r.top>=0&&r.bottom<=bottom,uncovered:el===hit||el.contains(hit)};
      });}''')
    assert len(geometry)==4 and all(item['visible'] and item['uncovered'] for item in geometry),geometry
    page.screenshot(path=out/f'support-map-{width}.png')
    api.scope=[];page.get_by_role('button',name='تحديث',exact=True).click()
    expect(page.locator('.support-empty')).to_contain_text('لا توجد محافظات متاحة الآن.')
    assert not page.locator('#property-map').count()
    page.screenshot(path=out/f'support-map-no-scope-{width}.png')
    api.scope=['SANAA']
    ready(page,origin,'admin-support-messages')
    expect(page.locator('[data-platform-body]')).to_contain_text('طلب دعم اصطناعي')
    page.get_by_role('button',name='مراسلات الدعم',exact=True).click()
    expect(page.locator('[data-platform-body]')).to_contain_text('رسالة اختبار معزولة')
    page.screenshot(path=out/f'support-messages-{width}.png')
    page.locator('[data-web-detail="platform/admin-staff-message/72"]').click()
    expect(page.locator('.support-thread li')).to_have_count(1)
    field=page.locator('[name=body]');field.fill('رد معزول لا يغادر الاختبار')
    api.fail_message=True
    page.get_by_role('button',name='أرسل للفريق',exact=True).click()
    expect(field).to_have_value('رد معزول لا يغادر الاختبار')
    page.get_by_role('button',name='أرسل للفريق',exact=True).click()
    expect(page.locator('.support-thread li')).to_have_count(2)
    assert len(api.sent)==1 and len(api.attempts)==2 and api.attempts[0]==api.attempts[1]
    ready(page,origin,'admin-support-messages')
    expect(page.get_by_role('button',name='مراسلات الدعم',exact=True)).to_have_attribute('aria-pressed','true')
    api.empty=True;page.get_by_role('button',name='تحديث',exact=True).click()
    expect(page.locator('.support-empty')).to_have_count(1)
    ready(page,origin,'admin-account')
    expect(page.locator('.support-profile')).to_contain_text('حساب اصطناعي مخوّل')
    expect(page.locator('.support-preferences')).to_contain_text('الحساب والتفضيلات')
    page.screenshot(path=out/f'support-account-{width}.png')
    page.locator('.support-preferences [data-view=admin-language]').click()
    page.locator('[name=locale]').select_option('en')
    page.get_by_role('button',name='احفظ اللغة',exact=True).click()
    expect(page.locator('.support-shell')).to_have_attribute('dir','ltr')
    expect(page.locator('.support-preferences')).to_contain_text('Account and preferences')
    page.reload()
    suite.sign_in(page,origin)
    ready(page,origin,'admin-account')
    expect(page.locator('.support-preferences')).to_contain_text('Account and preferences')
    page.screenshot(path=out/f'support-account-en-{width}.png')
    page.evaluate("document.documentElement.dataset.theme='dark'")
    readable_ink(page,'.admin-nav a[aria-current]')
    readable_ink(page,'.support-preferences .support-account-row:first-of-type')
    page.screenshot(path=out/f'support-account-dark-{width}.png')
    assert page.locator('.support-shell').evaluate('el=>el.scrollWidth<=document.documentElement.clientWidth+1')
    ctx.close()
    print(f'PASS AQ016 A-F {width}px: scoped map, filters, privacy tabs, lost-reply idempotency, persistent locale, five-root navigation',flush=True)

def main():
    parser=argparse.ArgumentParser();parser.add_argument('--chromium',required=True);parser.add_argument('--out',required=True,type=Path)
    args=parser.parse_args();args.out.mkdir(parents=True,exist_ok=True)
    with ux.serve(ux.SITE) as origin,sync_playwright() as driver:
        browser=driver.chromium.launch(executable_path=args.chromium,args=['--no-sandbox'])
        try:
            for width in [320,390,430,1280]:checks(browser,origin,args.out,width)
        finally:browser.close()
if __name__=='__main__':main()
