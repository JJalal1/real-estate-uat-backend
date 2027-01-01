const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');
const dist=path.join(__dirname,'../dist');
function environment({width=1440,owner=true,support=false}={}) {
  const registrations=new Map(),changes=[];
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const p={esc,text:(...v)=>v.find(Boolean)||'',id:v=>/^\d+$/.test(String(v))?Number(v):0,plain:(f,k)=>String(f.get(k)??''),
    form:(name,body)=>`<form data-kind="${name}">${body}</form>`,field:(label,name,opts)=>`<input name="${name}" value="${esc(opts?.value)}">`,
    valueError:message=>new Error(message),register:(key,spec)=>registrations.set(key,spec),
    details:items=>items.map(([k,v])=>esc(k)+': '+esc(v)).join('<br>'),button:(key,label)=>`<button data-op="${key}">${esc(label)}</button>`,
    documentLink:(route,label)=>`<a href="#${esc(route)}">${esc(label)}</a>`,list:()=>[],select:(label,name,options,value)=>`<select name="${name}">${options.map(([v,n])=>`<option value="${v}"${v===value?' selected':''}>${esc(n)}</option>`).join('')}</select>`};
  const user={id:1,name:'Synthetic administrator',owner,roles:support?['support_agent']:[],permissions:owner?['infrastructure.billing.read']:[],suspended:false};
  const web={notice:message=>`<p>${esc(message)}</p>`,anchor:(route,label)=>`<a href="#${route}">${esc(label)}</a>`};
  const window={AqerPlatform:p,AqerWeb:web,AqerAuth:{account:()=>user,accountId:()=>1,onChange:fn=>changes.push(fn)},matchMedia:()=>({matches:width>=1000}),aqUI:{select:p.select,esc}};
  const document={querySelector:()=>null,addEventListener(){}};
  const context=vm.createContext({window,document,URL,URLSearchParams,Intl,Date,FormData,Blob,console});
  for(const file of ['admin-console.js','admin-infrastructure.js'])vm.runInContext(fs.readFileSync(path.join(dist,file),'utf8'),context,{filename:file});
  return {registrations,window,changes};
}
test('the protected admin entry selects the registered console and preserves deep links',()=>{
  const env=environment();
  const runtime=fs.readFileSync(path.join(__dirname,'../../../infra/doha/web-public/runtime.js'),'utf8');
  const origin='https://aqariye.com';
  for(const [path,hash] of [
    ['/admin.html','#admin-infrastructure'],
    ['/admin.html#platform/admin-infrastructure','#admin-infrastructure'],
    ['/admin.html#platform/admin-infrastructure-provider/firebase','#platform/admin-infrastructure-provider/firebase'],
    ['/#server-catalog','#server-catalog'],
    ['/',''],
  ]) {
    const location=new URL(path,origin);
    const history={state:null,replaceState:(state,title,target)=>{location.hash=target;}};
    vm.runInNewContext(runtime,{window:{},location,history});
    assert.equal(location.hash,hash);
    if(hash==='#admin-infrastructure')assert.equal(env.registrations.get(hash.slice(1)).allowed(),true);
  }
});
test('infrastructure is a desktop administration surface and is absent for support and small screens',()=>{
  for(const options of [{width:390},{support:true,owner:false}]) {
    const env=environment(options);assert.equal(env.registrations.get('admin-infrastructure').allowed(),false);
  }
  assert.equal(environment().registrations.get('admin-infrastructure').allowed(),true);
  assert.match(environment({width:900}).registrations.get('admin-infrastructure').deniedMessage(),/1000/);
  assert.equal(environment({support:true,owner:false}).registrations.get('admin-infrastructure').deniedMessage(),'');
});
test('provider view renders missing money as unavailable, escapes names and retains source times',async()=>{
  const env=environment();let requested;
  const html=await env.registrations.get('admin-infrastructure').show({api:async path=>{requested=path;return {items:[{key:'cloudflare',name:'<script>unsafe</script>',sync_status:'needs_permission',last_synced_at:'2026-12-23T00:26:51Z',cost_totals:[]}],totals:[]};}});
  assert.match(requested,/^\/admin\/infrastructure\?/);assert.match(html,/تحتاج صلاحية/);assert.match(html,/غير متاح/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>unsafe/);
  assert.match(html,/2026-12-23 00:26/);
});
test('the provider overview and details both display the pending Google billing export',async()=>{
  const env=environment();
  const provider={key:'google-cloud',name:'Google Cloud',sync_status:'partial',status_code:'BILLING_EXPORT_PENDING'};
  const overview=env.registrations.get('admin-infrastructure');
  const detail=env.registrations.get('admin-infrastructure-provider');
  const html=await overview.show({api:async()=>({items:[provider],totals:[{currency:'USD',cost:'5'}]})});
  assert.match(html,/بانتظار بيانات الفوترة/);
  assert.match(html,/USD/);
  const details=await detail.show({id:'google-cloud',raw:async()=>({data:{provider}})});
  assert.match(details,/بانتظار بيانات الفوترة/);
});
test('platform filters persist across sections and the services tab shows shared services explicitly',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure'),form=new FormData();
  for(const [k,v] of Object.entries({from:'2026-12-01',until:'2026-12-22',environment:'doha',service:''}))form.set(k,v);
  const route='admin-infrastructure-services';
  const shared={id:9,provider:{key:'firebase',name:'Firebase'},title:'Firebase Cloud Messaging',kind:'service',platform:'shared'};
  let params;
  const ctx={route,raw:async path=>{
    params=new URL(path,'https://aqariye.test').searchParams;
    return {data:{items:params.get('platform')==='all'?[shared]:[]}};
  }};
  for(const platform of ['all','web','android','ios']) {
    form.set('platform',platform);
    screen.submit({},'infrastructure-filter',form);
    const html=await env.registrations.get(route).show(ctx);
    assert.equal(params.get('kind'),'service');
    assert.equal(params.get('environment'),'doha');
    assert.equal(params.get('platform'),platform);
    assert.equal(params.get('from'),'2026-12-01');
    assert.match(html,/#admin-infrastructure-services/);
    if(platform==='all')assert.match(html,/data-label="المنصة">مشتركة<\/td>/);
    else assert.doesNotMatch(html,/Firebase Cloud Messaging/);
  }
  form.set('platform','untrusted');assert.throws(()=>screen.submit({},'infrastructure-filter',form));
});
test('provider pagination advances within its route and other record lists start at page one',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-provider');let url;
  const ctx={id:'cloudflare',route:'platform/admin-infrastructure-provider/cloudflare',raw:async path=>{url=path;return {data:{provider:{key:'cloudflare',name:'Cloudflare'},items:[],totals:[],series:[]},meta:{current_page:1,last_page:2}};}};
  const html=await screen.show(ctx);assert.match(html,/التالي/);screen.action(ctx,'next');await screen.show(ctx);assert.match(url,/page=2/);
  await env.registrations.get('admin-infrastructure-invoices').show({
    route:'admin-infrastructure-invoices',raw:async path=>{url=path;return {data:{items:[]}};},
  });
  assert.match(url,/page=1/);
});
test('record detail uses provider and record scope and exposes no invented payment',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-record');let url;
  const html=await screen.show({id:'cloudflare--9',api:async path=>{url=path;return {provider:{key:'cloudflare'},record:{id:9,title:'Synthetic invoice',kind:'invoice',paid:null,cost:'2',currency:'USD'},linked:[],receipt_available:false};}});
  assert.equal(url,'/admin/infrastructure/providers/cloudflare/records/9');assert.match(html,/لا يوجد إيصال رسمي/);assert.match(html,/غير متاح/);
  const payment=await screen.show({id:'cloudflare--10',api:async()=>({
    provider:{key:'cloudflare'},
    record:{id:10,title:'Synthetic confirmed payment',kind:'payment',status:'paid',paid:'17',currency:'USD'},
    linked:[],receipt_available:false,
  })});
  const formatted=new Intl.NumberFormat('ar-YE-u-nu-latn').format(17);
  assert.ok(payment.includes('المدفوع المثبت: '+formatted+' USD'));
});
test('graphs keep unlike currencies separate and include only supplied values',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-usage');
  const rows=[{period_start:'2026-12-01',kind:'cost',currency:'USD',cost:'1',service_key:'cloud-run'},{period_start:'2026-12-01',kind:'cost',currency:'YER',cost:'100',service_key:'synthetic'}];
  const html=await screen.show({api:async()=>({items:rows}),raw:async()=>({data:{items:[]}})});
  assert.match(html,/USD/);assert.match(html,/YER/);assert.match(html,/<svg/);assert.match(html,/cloud-run/);
});
test('account changes clear platform and service filters',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure');const form=new FormData();
  for(const [k,v] of Object.entries({from:'2026-12-01',until:'2026-12-22',environment:'doha',platform:'ios',service:'synthetic'}))form.set(k,v);
  screen.submit({},'infrastructure-filter',form);for(const callback of env.changes)callback();let url;
  await screen.show({api:async path=>{url=path;return {items:[],totals:[]};}});assert.match(url,/platform=all/);assert.match(url,/environment=all/);assert.doesNotMatch(url,/service=synthetic/);
});

test('usage chart retains its measurement unit when a record also has a currency',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-usage');
  const html=await screen.show({api:async()=>({items:[{period_start:'2026-12-01',kind:'usage',unit:'request',currency:'USD',quantity:'42',service_key:'synthetic-service'}]}),raw:async()=>({data:{items:[]}})});
  assert.match(html,/<figcaption>synthetic-service — request<\/figcaption>/);
  assert.doesNotMatch(html,/<figcaption>synthetic-service — USD<\/figcaption>/);
});

test('overview renders four independent measures, cumulative cost and ranked services',async()=>{
  const env=environment();
  const data={
    items:[{id:1,key:'cloudflare',name:'Cloudflare'}],
    totals:[{currency:'USD',cost:'27',credit:'-8'}],
    overview:{
      document_totals:[{currency:'USD',invoice_due:'12',paid:'7'},{currency:'YER',invoice_due:null,paid:'20'}],
      daily_costs:[{currency:'USD',period_start:'2026-12-01',cost:'10'},{currency:'USD',period_start:'2026-12-05',cost:'17'}],
      top_services:[{currency:'USD',provider_id:1,service_key:'workers',title:'Workers',cost:'17'}],
      latest_payment:{id:31,provider:{key:'cloudflare',name:'Cloudflare'},period_start:'2026-12-05',paid:'7',currency:'USD'},
    },
  };
  const html=await env.registrations.get('admin-infrastructure').show({api:async()=>data});
  for(const [label,amount] of [['تكلفة الاستخدام',27],['غطّاه الرصيد',-8],['المستحق حسب الفواتير',12],['المدفوع فعليًا',7]]) {
    const formatted=new Intl.NumberFormat('ar-YE-u-nu-latn',{maximumFractionDigits:6}).format(amount);
    assert.ok(html.includes(`<h2>${label}</h2><strong><bdi>${formatted} USD</bdi></strong>`));
  }
  const formatted=new Intl.NumberFormat('ar-YE-u-nu-latn').format(27);
  assert.ok(html.includes(`<title>2026-12-05: ${formatted} USD</title>`));
  assert.match(html,/<h2>أعلى الخدمات تكلفة<\/h2>/);
  assert.match(html,/<meter [^>]+value="17"/);
  assert.match(html,/admin-infrastructure-record\/cloudflare--31/);
  const empty=await env.registrations.get('admin-infrastructure').show({api:async()=>({items:[]})});
  assert.equal([...empty.matchAll(/infra-metric-empty/g)].length,4);
  assert.doesNotMatch(empty,/<svg/);
});

test('provider tabs keep the selected provider and filter records before pagination',async()=>{
  const env=environment();
  const provider={key:'cloudflare',name:'Cloudflare'};
  for(const [page,kind] of [['subscriptions','subscription'],['services','service'],['usage','usage'],['invoices','documents']]) {
    const key='admin-infrastructure-provider-'+page;
    const screen=env.registrations.get(key);
    assert.equal(screen.allowed(),true);
    assert.equal(environment({owner:false,support:true}).registrations.get(key).allowed(),false);
    let requested;
    const html=await screen.show({id:provider.key,route:`platform/${key}/${provider.key}`,raw:async path=>{
      requested=new URL(path,'https://aqariye.test');
      return {data:{provider,items:[]}};
    }});
    assert.equal(requested.pathname,'/admin/infrastructure/providers/cloudflare');
    assert.equal(requested.searchParams.get('kind'),kind);
    assert.equal(requested.searchParams.get('page'),'1');
    assert.match(html,/admin-infrastructure-provider-subscriptions\/cloudflare/);
    assert.match(html,/admin-infrastructure-provider-usage\/cloudflare/);
  }
});
