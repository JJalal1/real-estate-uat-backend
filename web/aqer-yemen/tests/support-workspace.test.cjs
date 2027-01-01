const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');
const dist=path.join(__dirname,'../dist');

function environment(role='support') {
  const registrations=new Map(),storage=new Map(),calls=[];
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const user={id:17,name:'Synthetic support',email:'support@example.test',contact:'support@example.test',suspended:false,
    owner:role==='owner',roles:role==='support'?['support_agent']:[],permissions:role==='support'?['support.handle_reports']:role==='limited'?['users.view']:[]};
  const p={esc,text:(...values)=>values.find(v=>v!==null&&v!==undefined&&String(v).trim())??'',id:v=>/^[1-9]\d*$/.test(String(v??''))?String(v):'',
    plain:(f,k)=>String(f.get(k)??'').trim(),valueError:message=>new Error(message),
    register:(key,spec)=>registrations.set(key,spec),list:(data,keys=[])=>Array.isArray(data)?data:keys.map(k=>data?.[k]).find(Array.isArray)??[],
    form:(op,body,title)=>`<form data-operation="${op}">${body}<button>${esc(title)}</button></form>`,
    field:(label,name,opts)=>`<label>${esc(label)}<input name="${name}" value="${esc(opts?.value)}"></label>`,
    button:(op,label)=>`<button data-op="${op}">${esc(label)}</button>`,details:()=>'',
    documentLink:(route,label)=>`<a href="#${esc(route)}">${esc(label)}</a>`};
  const select=(label,name,choices,value)=>`<label>${label}<select name="${name}">${choices.map(([v,n])=>`<option value="${esc(v)}"${v===value?' selected':''}>${esc(n)}</option>`).join('')}</select></label>`;
  const document={querySelector:()=>null,querySelectorAll:()=>[],addEventListener(){},documentElement:{dataset:{theme:'dark'}}};
  const window={AqerPlatform:p,AqerWeb:{notice:v=>`<p>${esc(v)}</p>`,anchor:(route,label)=>`<a href="#${esc(route)}">${esc(label)}</a>`},
    AqerAuth:{account:()=>user,accountId:()=>user.id,onChange(){}},aqUI:{select,esc,cityOptions:[['صنعاء','صنعاء'],['عدن','عدن']]},
    aqIcon:()=>'<svg></svg>',matchMedia:()=>({matches:true}),
    AqerLive:{chooseFilters:input=>({...input}),scopedMapPage:(filters,choices)=>{calls.push({filters,choices});return '<div data-scoped-map></div>';}}};
  const context=vm.createContext({window,document,Intl,Date,URL,URLSearchParams,FormData,Blob,console,crypto:require('node:crypto').webcrypto,
    localStorage:{getItem:k=>storage.get(k)??null,setItem:(k,v)=>storage.set(k,v)}});
  for(const file of ['admin-console.js','support-ui.js','admin-home.js','admin-support.js'])
    vm.runInContext(fs.readFileSync(path.join(dist,file),'utf8'),context,{filename:file});
  const ctx=(route,api=async()=>({}))=>({route,key:route,root:{},api,active:()=>true});
  return {registrations,window,user,storage,calls,ctx,document};
}

test('support shell keeps five root tabs without redundant back; details retain their parent',()=>{
  const e=environment(),a=e.window.AqerAdmin;
  for(const key of ['admin-support','admin-inbox','admin-map','admin-support-messages','admin-account']) {
    const html=a.chrome(e.ctx(key),'body');
    assert.match(html,/support-shell/);assert.doesNotMatch(html,/data-admin-back=/);
    assert.equal((html.match(/<nav class="admin-nav"[^>]*>([\s\S]*?)<\/nav>/)[1].match(/<a /g)??[]).length,5);
  }
  assert.match(a.chrome(e.ctx('admin-staff-message'),'body'),/data-admin-back="admin-support-messages"/);
});
test('ordinary and limited accounts cannot gain support access through presentation helpers',()=>{
  for(const role of ['ordinary','limited']) {
    const e=environment(role);
    for(const key of ['admin-support','admin-inbox','admin-map','admin-support-messages','admin-language']) assert.equal(e.registrations.get(key).allowed(),false);
    assert.doesNotMatch(e.window.AqerAdmin.chrome(e.ctx('admin-account'),''),/support-shell/);
  }
  assert.doesNotMatch(environment('owner').window.AqerAdmin.chrome({key:'admin-account'},''),/support-shell/);
});
test('dashboard keeps actual six counts, unavailable differs from zero, and receivables precede tiles',async()=>{
  const e=environment(),spec=e.registrations.get('admin-support');
  e.window.AqerAdmin.screens.set('admin-support-receivables',{allowed:()=>true});
  e.window.AqerAdmin.screens.set('admin-content-moderation',{allowed:()=>true});
  const html=await spec.show(e.ctx('admin-support',async()=>({assigned:4,received:0,open_tickets:2,waiting_user:1,completed:9})));
  assert.equal((html.match(/class="support-tile"/g)??[]).length,6);
  assert.ok(html.indexOf('support-primary')<html.indexOf('support-totals'));
  assert.match(html,/<b>0<\/b>/);assert.match(html,/<b>—<\/b>/);assert.match(html,/الرقابة على المحتوى/);
});
test('refresh reloads the current authorized route without performing a write',()=>{
  const e=environment();let calls=0;
  assert.deepEqual(JSON.parse(JSON.stringify(e.registrations.get('admin-support').action(e.ctx('admin-support',()=>calls++),'refresh'))),{reload:true});
  assert.equal(calls,0);
});
test('support receivables require payments.review as in Laravel and native 2341',async()=>{
  const e=environment(),screen=e.registrations.get('admin-support-receivables');
  assert.equal(screen.allowed(),false);
  const dashboard=e.registrations.get('admin-support');
  assert.doesNotMatch(await dashboard.show(e.ctx('admin-support')),/href="#admin-support-receivables"/);
  e.user.permissions.push('payments.review');
  assert.equal(screen.allowed(),true);
  const html=await dashboard.show(e.ctx('admin-support'));
  assert.match(html,/href="#admin-support-receivables"/);
  assert.ok(html.indexOf('support-primary')<html.indexOf('support-totals'));
});
test('all six dashboard metrics open their exact inbox bucket and remove stale filters',()=>{
  const e=environment(),a=e.window.AqerAdmin,screen=e.registrations.get('admin-support'),inbox=e.ctx('admin-inbox');
  for(const scope of ['assigned','received','open_tickets','waiting_user','completed','unreceived_overdue']) {
    Object.assign(a.pages(inbox),{scope:'all',page:7,type:'report',priority:'urgent',created_from:'2026-12-01'});
    const result=screen.action(e.ctx('admin-support'),'support-bucket/'+scope);
    assert.equal(result.route,'admin-inbox');assert.equal(a.pages(inbox).scope,scope);assert.equal(a.pages(inbox).page,1);
    assert.equal(a.pages(inbox).type,undefined);assert.equal(a.pages(inbox).priority,undefined);assert.equal(a.pages(inbox).created_from,undefined);
  }
  assert.throws(()=>screen.action(e.ctx('admin-support'),'support-bucket/not-allowed'),/غير متاح/);
});
test('receivables team403 hides its dashboard action with an explicit denial, while transient failures remain errors',async()=>{
  const e=environment();e.user.permissions.push('payments.review');
  const screen=e.registrations.get('admin-support');
  const context=status=>e.ctx('admin-support',async path=>{
    if(path.endsWith('/receivables')) throw Object.assign(new Error('synthetic denied'),{status});
    return {assigned:3,received:0,completed:1};
  });
  const html=await screen.show(context(403));
  assert.doesNotMatch(html,/href="#admin-support-receivables"/);
  assert.match(html,/غير متاحة لهذا الحساب وفق تفويض الخادم/);
  assert.equal((html.match(/class="support-tile"/g)??[]).length,6);
  await assert.rejects(screen.show(context(500)),/synthetic denied/);
});
test('support map joins native governorate codes with actual governorate/label fields and Sanaa alias',async()=>{
  const e=environment(),screen=e.registrations.get('admin-map'),requests=[];
  const c=e.ctx('admin-map',async path=>{requests.push(path);return path.startsWith('/admin/')?{governorate_codes:['AMANAT_AL_ASIMAH']}:
    [{governorate_code:'SANAA',governorate:'صنعاء',label:'صنعاء'},{governorate_code:'ADEN',governorate:'عدن',label:'عدن'}];});
  assert.match(await screen.show(c),/data-scoped-map/);
  assert.equal(e.calls[0].filters.governorate_code,'SANAA');
  assert.equal(e.calls[0].choices.length,1);assert.equal(e.calls[0].choices[0][0],'صنعاء');
  assert.equal(requests.length,2);
  const forged=new FormData();forged.set('governorate','عدن');
  assert.throws(()=>screen.submit(c,'map-filter',forged),/محافظة متاحة/);
});
test('a legitimately empty support map never falls through to public city choices',async()=>{
  const e=environment(),screen=e.registrations.get('admin-map');
  const c=e.ctx('admin-map',async path=>path.startsWith('/admin/')?{governorate_codes:[]}:[{governorate_code:'SANAA',governorate:'صنعاء'}]);
  const html=await screen.show(c);assert.match(html,/لا توجد محافظات متاحة الآن/);assert.equal(e.calls.length,0);
});
test('support scope denial stays a rejected request rather than an empty successful map',async()=>{
  const e=environment();await assert.rejects(e.registrations.get('admin-map').show(e.ctx('admin-map',async()=>{throw Object.assign(new Error('denied'),{status:403});})),/denied/);
});
test('inbox chips preserve advanced date, priority and scope filters; reset restores defaults',async()=>{
  const e=environment(),a=e.window.AqerAdmin,spec=e.registrations.get('admin-inbox'),c=e.ctx('admin-inbox');
  Object.assign(a.pages(c),{scope:'assigned',priority:'urgent',created_from:'2026-12-01',created_to:'2026-12-31'});
  await spec.action(c,'task-type/report');
  assert.equal(a.pages(c).scope,'assigned');assert.equal(a.pages(c).priority,'urgent');assert.equal(a.pages(c).type,'report');
  assert.equal(a.pages(c).created_from,'2026-12-01');assert.equal(a.pages(c).page,1);
  await assert.rejects(spec.action(c,'task-type/not-permitted'),/غير متاح/);
  await spec.action(c,'clear-filters');assert.equal(a.pages(c,{defaults:{scope:'inbox'}}).scope,'inbox');assert.equal(a.pages(c).priority,undefined);
});
test('customer support tab never reads internal contacts or staff threads and exposes one empty state',async()=>{
  const e=environment(),spec=e.registrations.get('admin-support-messages'),requests=[];
  const html=await spec.show(e.ctx('admin-support-messages',async path=>{requests.push(path);return [];}));
  assert.deepEqual(requests,['/admin/workspace/support-messages?acting_as_agent=1']);
  assert.equal((html.match(/class="support-empty"/g)??[]).length,1);assert.doesNotMatch(html,/data-operation="new-thread"/);
});
test('internal tab loads only its authorized contracts; permission failures are not silently empty',async()=>{
  const e=environment(),spec=e.registrations.get('admin-support-messages'),requests=[],c=e.ctx('admin-support-messages',async path=>{requests.push(path);return [];});
  spec.action(c,'message-tab/staff');await spec.show(c);
  assert.deepEqual(requests.sort(),['/admin/workspace/staff-contacts','/admin/workspace/staff-messages']);
  spec.action(c,'message-tab/support');c.api=async()=>{throw Object.assign(new Error('permission'),{status:403});};
  await assert.rejects(spec.show(c),/permission/);
});
test('support account retains local language, appearance and account actions without changing the owner shell',()=>{
  const e=environment(),c=e.ctx('admin-language'),spec=e.registrations.get('admin-language');
  const input=new FormData();input.set('locale','en');spec.submit(c,'support-language',input);
  assert.equal(e.window.AqerSupportUI.locale(),'en');
  const html=e.window.AqerSupportUI.account(e.user);assert.match(html,/Account and preferences/);assert.match(html,/Dark/);assert.match(html,/Sign out/);assert.match(html,/payments-live/);
  const chrome=e.window.AqerAdmin.chrome(e.ctx('admin-account'),html);assert.match(chrome,/lang="en" dir="ltr"/);
  input.set('locale','invalid');assert.throws(()=>spec.submit(c,'support-language',input));
});
test('thread bubbles escape server content, keep timestamps and identify only the authorized sender',()=>{
  const e=environment(),html=e.window.AqerSupportUI.messages([{body:'<script>test</script>',sender_name:'<b>staff</b>',sender_user_id:18,created_at:'2026-12-31T18:00:00Z'},
    {body:'reply',sender_user_id:17,created_at:'2026-12-31T18:01:00Z'}]);
  assert.doesNotMatch(html,/<script>/);assert.match(html,/&lt;script&gt;/);assert.equal((html.match(/is-mine/g)??[]).length,1);assert.match(html,/2026-12-31 18:01/);
});
