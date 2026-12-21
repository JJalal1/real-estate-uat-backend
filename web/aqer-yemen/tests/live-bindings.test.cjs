const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const dist = path.join(__dirname, '../dist');
const flush = () => new Promise(resolve => setImmediate(resolve));
const response = payload => new Response(JSON.stringify(payload), {
  headers:{'Content-Type':'application/json','Cache-Control':'no-store'},
});

function environment({hostname='127.0.0.1',preview=false,request,fetch}={}) {
  const storage = new Map(), requests = [], routes = [], notices = [], buttons = [];
  let account = 0, scope = 0, view = 'server-catalog';
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const target = {dataset:{liveContent:'list'},innerHTML:'',isConnected:true,closest:()=>null,removeAttribute(){}};
  const home = {dataset:{},innerHTML:'',isConnected:true,closest:()=>null};
  const document = {querySelector:s=>s==='[data-live-content]'?target:null,
    querySelectorAll:()=>buttons,getElementById:id=>id==='home-uat-feed'?home:null,
    body:{classList:{toggle(){}}},addEventListener(){}};
  const ui = {esc,icon:()=>'',view:()=>view,cities:['صنعاء','عدن'],cityOptions:[],homeCity:()=> 'صنعاء',
    select:()=>'',toast:message=>notices.push(message),openWebRoute:route=>routes.push(route),catalogAddress(){},
    all:()=>[],compared:()=>[],title:x=>x,refresh(){}};
  const window = {location:{hostname},AQER_API_BASE:'https://api.example/api',AQER_PREVIEW:preview,aqUI:ui,
    AqerWeb:{notice:x=>`<p>${esc(x)}</p>`,page:x=>x,anchor:(route,label)=>`<a href="#${route}">${label}</a>`},
    AqerPlatform:{render:route=>`CONNECTED:${route}`},AqerExplore:{mountMap(){}},aqIcon:()=>''};
  window.AqerAuth = {ready:async()=>{},signedIn:()=>account>0,accountId:()=>account,scope:()=>scope,
    request:async (url,options={})=>{
      requests.push({url,options});
      if (request) return request(url,options);
      return {data:{property_ids:[]}};
    }};
  const context = vm.createContext({window,document,URL,URLSearchParams,Intl,Date,AbortController,
    setTimeout,clearTimeout,Response,console,fetch:fetch??(async()=>response({data:[],meta:{total:0,last_page:1}})),
    localStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value)}});
  const run = file => vm.runInContext(fs.readFileSync(path.join(dist,file),'utf8'),context,{filename:file});
  run('web-api.js');
  const login = id => {account=id;scope++;window.AqerLive?.clearAccount();};
  const button = (id='42') => {
    const attributes = new Map();
    const result = {dataset:{webAction:'live-saved/'+id},disabled:false,textContent:'',isConnected:true,
      setAttribute:(key,value)=>attributes.set(key,value),getAttribute:key=>attributes.get(key)};
    buttons.push(result); return result;
  };
  return {window,document,target,home,ui,storage,requests,routes,notices,run,login,button,setView:value=>{view=value;}};
}

test('legacy account routes resolve to existing connected pages by default',()=>{
  const env=environment();env.run('web-workspaces.js');
  const expected={messages:'account-inbox',notifications:'account-alerts',saved:'favorites-account',
    projects:'live-projects',brokers:'live-brokers','add-listing':'listing-create',
    'broker-workspace':'broker-live',receivables:'account-dues',agreements:'agreements-live',rentals:'rentals-live'};
  for (const [from,to] of Object.entries(expected)) assert.equal(env.window.AqerWorkspace.connectedRoute(from),to);
  assert.equal(env.window.AqerWorkspace.render('messages'),'CONNECTED:account-inbox');
  assert.equal(env.window.AqerWorkspace.render('notifications'),'CONNECTED:account-alerts');
});

test('preview fixtures require both explicit opt-in and a loopback host',()=>{
  for (const [hostname,preview,allowed] of [['127.0.0.1',false,false],['localhost',true,true],['[::1]',true,true],
    ['aqer.example',false,false],['aqer.example',true,false]]) {
    const env=environment({hostname,preview});env.run('web-workspaces.js');
    assert.equal(env.window.AqerWorkspace.previewEnabled(),allowed);
    assert.equal(env.window.AqerWorkspace.connectedRoute('messages'),allowed?'messages':'account-inbox');
    if (allowed) assert.match(env.window.AqerWorkspace.render('messages'),/استفسار عن عقار/);
  }
});

test('stored legacy messages and operational records cannot appear as real account data',()=>{
  const env=environment({hostname:'aqer.example',preview:true});
  env.storage.set('aqer.web.threads.1',JSON.stringify([{id:'old',title:'PRIVATE_OLD_FIXTURE',messages:[]}]));
  env.run('web-workspaces.js');
  for (const route of ['thread/old','thread-info/old','record/broker-finance/sai']) {
    const content=env.window.AqerWorkspace.detail(route)[1];
    assert.match(content,/بيانات معاينة قديمة/);assert.doesNotMatch(content,/PRIVATE_OLD_FIXTURE/);
  }
  assert.equal(env.window.AqerWorkspace.submit('thread/old',{body:'do not write'}),false);
  assert.equal(env.window.AqerWorkspace.action('read-all'),false);
  assert.equal(env.storage.size,1);
});

test('legacy draft actions reach account drafts and preserve local draft storage without presenting it',()=>{
  const env=environment();env.storage.set('aqer-web-property-drafts-v1','[{"id":"old"}]');
  env.run('web-workspaces.js');env.run('panels.js');
  env.window.AqerPanels.drafts();env.window.AqerPanels.newDraft();env.window.AqerPanels.editDraft('old');
  assert.deepEqual(env.routes,['account-drafts','listing-create','account-drafts']);
  assert.equal(env.window.AqerPanels.allDrafts().length,0);
  assert.equal(env.storage.get('aqer-web-property-drafts-v1'),'[{"id":"old"}]');
});

test('price indicators remain unavailable in production even with a preview flag',()=>{
  const env=environment({hostname:'aqer.example',preview:true});env.run('web-workspaces.js');env.run('web-pages.js');
  const page=env.window.AqerWeb.render('market');
  assert.match(page,/غير متاح|غير متاحة/);assert.doesNotMatch(page,/<table/);
});

test('guest favorite action opens login and never writes local account favorites',async()=>{
  const env=environment();env.run('web-live.js');const button=env.button();
  assert.equal(env.window.AqerLive.action('live-saved/42',button),'handled');await flush();
  assert.deepEqual(env.routes,['login']);assert.equal(env.requests.length,0);assert.equal(env.storage.size,0);
});

test('favorite toggles use server status and confirmed PUT/DELETE, never local storage',async()=>{
  let saved=false;
  const env=environment({request:async(url,{method='GET'})=>{
    if(url==='/favorites/ids')return {data:{property_ids:saved?[42]:[]}};
    assert.equal(url,'/properties/42/favorite');
    if(method==='PUT')saved=true;if(method==='DELETE')saved=false;
    return {data:{property_id:42,is_favorited:saved}};
  }});
  env.run('web-live.js');env.login(1);const button=env.button();
  env.window.AqerLive.action('live-saved/42',button);await flush();
  assert.equal(saved,true);assert.equal(button.getAttribute('aria-pressed'),'true');
  env.window.AqerLive.action('live-saved/42',button);await flush();
  assert.equal(saved,false);assert.equal(button.getAttribute('aria-pressed'),'false');
  assert.deepEqual(env.requests.map(x=>x.options.method??'GET'),['GET','PUT','GET','DELETE']);
  assert.ok(env.requests.every(x=>x.options.authorized===true));assert.equal(env.storage.size,0);
});

test('a late favorite status from a previous session cannot issue a write for a new account',async()=>{
  let finish;
  const env=environment({request:()=>new Promise(resolve=>{finish=resolve;})});
  env.run('web-live.js');env.login(1);const button=env.button();
  env.window.AqerLive.action('live-saved/42',button);await flush();env.login(2);
  finish({data:{property_id:42,is_favorited:false}});await flush();
  assert.equal(env.requests.length,1);assert.equal(button.getAttribute('aria-pressed'),'false');
  assert.equal(env.notices.length,0);
});

test('a stale favorites index cannot undo a later confirmed write',async()=>{
  let finishIds;
  const env=environment({request:async(url,{method='GET'})=>{
    if(url==='/favorites/ids')return new Promise(resolve=>{finishIds=resolve;});
    return {data:{property_id:42,is_favorited:method==='PUT'}};
  }});
  env.run('web-live.js');env.login(1);const button=env.button();
  await env.window.AqerLive.mount();
  env.window.AqerLive.action('live-saved/42',button);await flush();
  assert.equal(button.getAttribute('aria-pressed'),'true');
  finishIds({data:{property_ids:[]}});await flush();
  assert.equal(button.getAttribute('aria-pressed'),'true');
});

test('malformed or denied favorite receipts do not announce a successful save',async()=>{
  for (const failure of ['receipt','status',403,429]) {
    const env=environment({request:async(url,{method='GET'})=>{
      if(typeof failure==='number')throw {status:failure,retryAfterSeconds:17};
      if(failure==='status')return {data:{property_id:99,is_favorited:false}};
      return method==='GET'?{data:{property_id:42,is_favorited:false}}:{data:{}};
    }});
    env.run('web-live.js');env.login(1);const button=env.button();
    env.window.AqerLive.action('live-saved/42',button);await flush();
    assert.ok(env.notices.length);assert.ok(env.notices.every(x=>!x.includes('حُفظ العقار')));
    assert.equal(button.disabled,false);assert.equal(env.storage.size,0);
    if(failure==='status')assert.equal(env.requests.length,1);
  }
});

test('normal smart search uses the existing public contract and supports a single types value',async()=>{
  const env=environment({request:async()=>({data:{revision:7,filters:{types:['apartment'],purpose:'sale',search:'صنعاء',max_price:2000000}}})});
  env.run('web-live.js');const filters=await env.window.AqerLive.refineSearch(' شقة للبيع في صنعاء ',7);
  assert.equal(filters.type,'apartment');assert.equal(filters.max_price,'2000000');
  assert.equal(env.requests[0].url,'/ai/search');assert.equal(env.requests[0].options.method,'POST');
  assert.equal(env.requests[0].options.authorized,undefined);
  assert.equal(env.requests[0].options.body.message,'شقة للبيع في صنعاء');
  assert.equal(env.requests[0].options.body.revision,7);
});

test('smart search refuses unsupported criteria and mismatched revisions instead of silently widening results',async()=>{
  for(const filters of [{unrecognized_rule:true},{types:['land','land']},{min_bedrooms:51},{type:'unknown'},{search:'x'.repeat(121)}]) {
    const env=environment({request:async()=>({data:{revision:1,filters}})});env.run('web-live.js');
    await assert.rejects(env.window.AqerLive.refineSearch('وصف',1));
    assert.equal(env.window.AqerLive.filters().search,'');
  }
  const env=environment({request:async()=>({data:{revision:2,filters:{search:'wrong'}}})});env.run('web-live.js');
  await assert.rejects(env.window.AqerLive.refineSearch('وصف',1),/Invalid/);
});

test('home requests the selected governorate and a failure offers retry without preview fallback',async()=>{
  const paths=[];let offline=true;
  const env=environment({fetch:async url=>{paths.push(url);if(offline)throw new Error('offline');return response({data:[]});}});
  env.setView('home');env.document.querySelector=()=>null;env.run('web-live.js');
  await env.window.AqerLive.mount();await flush();
  assert.match(env.home.innerHTML,/live-home-retry/);
  assert.equal(new URL(paths[0]).searchParams.get('governorate'),'صنعاء');
  assert.equal(new URL(paths[0]).searchParams.get('per_page'),'6');
  offline=false;env.window.AqerLive.action('live-home-retry',{});await flush();
  assert.equal(env.home.dataset.homeState,'empty');
  assert.match(env.home.innerHTML,/لا توجد عقارات في هذه المنطقة الآن/);
  assert.match(env.home.innerHTML,/data-regions>تغيير المنطقة/);
  assert.equal(paths.length,2);
});
