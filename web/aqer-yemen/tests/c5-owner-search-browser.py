"""Owner decisions: all purposes, rental pair, map return and property-only suggestions."""
import argparse
import importlib.util
import json
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import sync_playwright, expect

spec=importlib.util.spec_from_file_location('w1',Path(__file__).with_name('w1-web-ui-browser.py'))
w1=importlib.util.module_from_spec(spec);spec.loader.exec_module(w1)
ux=w1.UX

class Api(w1.GoogleMapApi):
    def __init__(self, origin):
        super().__init__(origin)
        self.catalog=[];self.places=0;self.suggestion_error=False
    def handle(self,route):
        u=urlsplit(route.request.url)
        if u.hostname=='places.googleapis.com':
            self.places+=1;return route.abort()
        if f'{u.scheme}://{u.netloc}'==self.origin and u.path=='/api/properties':
            q=parse_qs(u.query);self.catalog.append(q)
            suggestions=q.get('per_page')==['6']
            if suggestions and self.suggestion_error:return route.fulfill(status=503,json={})
            rows=[]
            for i,purpose,kind in [(42,'sale','house'),(43,'rent','apartment'),(44,'rent','house')]:
                row=self.listing(i);row.update(id=i,purpose=purpose,type=kind,status='published',title=f'عقار اصطناعي قرب مدرسة {i}',bedrooms=3,currency='YER')
                if 'purpose' in q and purpose!=q['purpose'][0]:continue
                selected=q.get('types[]',q.get('type',[]))
                if selected and kind not in selected:continue
                rows.append(row)
            if suggestions:
                private=self.listing(45);private.update(id=45,status='draft',title='Must never be suggested')
                rows.append(private)
            return route.fulfill(json={'data':rows,'meta':{'total':len(rows),'last_page':1}},headers={'Cache-Control':'no-store'})
        return super().handle(route)

def run(browser,origin,width,out):
    api=Api(origin)
    with ux.make_context(browser,origin,width,900,api) as context:
        context.add_init_script("window.AQER_GOOGLE_MAPS_WEB={origin:location.origin,browserKey:'fixture-maps-browser-configuration'};window.launchFixture={markers:0};")
        page=context.new_page();errors=[];page.on('pageerror',lambda error:errors.append(str(error)))
        ux.go(page,origin,'categories')
        expect(page.locator('.live-card')).to_have_count(3)
        assert 'purpose' not in api.catalog[-1]
        expect(page.locator('[data-purpose=""]')).to_have_attribute('aria-pressed','true')
        page.screenshot(path=out/f'c5-all-{width}.png')
        page.locator('[data-type="منازل"]').click()
        page.locator('.category-filter-button').click()
        page.locator('.catalog-extra').evaluate('el=>el.open=true')
        page.locator('[name=min_area_m2]').fill('100')
        page.get_by_role('button',name='عرض النتائج',exact=True).click()
        page.locator('[data-purpose="إيجار"]').click()
        page.locator('[data-rental-type=apartment]').click()
        expect(page.locator('.live-card')).to_have_count(2)
        assert sorted(page.evaluate('window.AqerLive.filters().types'))==['apartment','house']
        assert page.evaluate('window.AqerLive.filters().min_area_m2')==''
        expect(page.locator('.rental-type-group')).to_have_count(1)
        page.locator('.category-filter-button').click()
        page.locator('[name=governorate]').select_option('صنعاء')
        page.locator('[name=currency]').select_option('YER')
        page.locator('[name=min_price]').fill('100')
        page.locator('[name=min_bedrooms]').fill('3')
        page.get_by_role('button',name='الموقع',exact=True).click()
        try:
            expect(page.locator('#property-map [data-google-fixture]')).to_be_visible()
        except AssertionError:
            page.screenshot(path=out/f'c5-map-failure-{width}.png')
            print(json.dumps({'errors':errors,'url':page.url,'mode':page.evaluate('window.AqerLive.mode'),
                'status':page.locator('[data-live-validation]').all_text_contents(),'toast':page.locator('#toast').inner_text()},ensure_ascii=False))
            raise
        assert page.evaluate('window.AqerLive.filters().currency')=='YER'
        assert page.evaluate('window.AqerLive.filters().min_price')=='100'
        page.get_by_role('button',name='البحث على الخريطة',exact=True).click()
        dialog=page.locator('#catalog-map-options')
        expect(dialog.locator('[data-map-places]')).to_have_count(0)
        dialog.locator('.catalog-filter').evaluate('el=>el.open=true')
        dialog.locator('[name=max_price]').fill('100000000')
        dialog.get_by_role('button',name='عرض النتائج',exact=True).click()
        page.locator('[data-map-back]').click()
        expect(page.locator('.category-filter-button')).to_be_visible()
        assert page.evaluate('window.AqerLive.filters().max_price')=='100000000'
        assert sorted(page.evaluate('window.AqerLive.filters().types'))==['apartment','house']
        page.locator('.category-filter-button').click()
        search=page.locator('#catalog-category-filter [name=search]')
        search.fill('مدرسة')
        suggestions=page.locator('[data-published-suggestions]')
        expect(suggestions.locator('a')).to_have_count(2)
        expect(suggestions).not_to_contain_text('Must never')
        assert api.catalog[-1]['purpose']==['rent']
        assert sorted(api.catalog[-1]['types[]'])==['apartment','house']
        assert api.catalog[-1]['governorate']==['صنعاء']
        page.screenshot(path=out/f'c5-rental-suggestions-{width}.png')
        api.suggestion_error=True
        search.fill('خطأ قراءة')
        expect(suggestions).to_contain_text('تعذّر جلب اقتراحات')
        expect(suggestions).not_to_contain_text('لا توجد عقارات')
        assert api.places==0
        assert not errors,errors
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
        print(f'PASS {width} all purposes, two rental types, stale area, map roundtrip, filtered published suggestions and failure distinction')

def main():
    p=argparse.ArgumentParser();p.add_argument('--chromium',required=True);p.add_argument('--out',type=Path,required=True);a=p.parse_args();a.out.mkdir(parents=True,exist_ok=True)
    with ux.serve(ux.SITE) as origin,sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path=a.chromium,args=['--no-sandbox'])
        try:
            for width in (390,1440):run(browser,origin,width,a.out)
        finally:browser.close()
if __name__=='__main__':main()
