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
  const html=await env.registrations.get('admin-infrastructure').show({api:async path=>{requested=path;return {items:[{key:'cloudflare',name:'<script>unsafe</script>',sync_status:'needs_permission',cost_totals:[]}],totals:[]};}});
  assert.match(requested,/^\/admin\/infrastructure\?/);assert.match(html,/تحتاج صلاحية/);assert.match(html,/غير متاح/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>unsafe/);
});
test('common filters persist across provider and subscription pages and validate membership',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure'),form=new FormData();
  for(const [k,v] of Object.entries({from:'2026-12-01',until:'2026-12-22',environment:'doha',platform:'web',service:''}))form.set(k,v);
  screen.submit({},'infrastructure-filter',form);let url;
  await env.registrations.get('admin-infrastructure-subscriptions').show({raw:async path=>{url=path;return {data:{items:[]}};}});
  assert.match(url,/environment=doha/);assert.match(url,/platform=web/);assert.match(url,/from=2026-12-01/);
  form.set('platform','untrusted');assert.throws(()=>screen.submit({},'infrastructure-filter',form));
});
test('provider pagination reads raw metadata and next page updates the same cached scope',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-provider');let url;
  const ctx={id:'cloudflare',raw:async path=>{url=path;return {data:{provider:{key:'cloudflare',name:'Cloudflare'},items:[],totals:[],series:[]},meta:{current_page:1,last_page:2}};}};
  const html=await screen.show(ctx);assert.match(html,/التالي/);screen.action(ctx,'next');await screen.show(ctx);assert.match(url,/page=2/);
});
test('record detail uses provider and record scope and exposes no invented payment',async()=>{
  const env=environment(),screen=env.registrations.get('admin-infrastructure-record');let url;
  const html=await screen.show({id:'cloudflare--9',api:async path=>{url=path;return {provider:{key:'cloudflare'},record:{id:9,title:'Synthetic invoice',kind:'invoice',paid:null,cost:'2',currency:'USD'},linked:[],receipt_available:false};}});
  assert.equal(url,'/admin/infrastructure/providers/cloudflare/records/9');assert.match(html,/لا يوجد إيصال رسمي/);assert.match(html,/غير متاح/);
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
