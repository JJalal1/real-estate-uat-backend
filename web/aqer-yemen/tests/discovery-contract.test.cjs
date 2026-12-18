const assert=require('node:assert/strict');
const {test}=require('node:test');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const dist=path.join(__dirname,'../dist');
const plain=value=>JSON.parse(JSON.stringify(value));
const row=(id=17,filters={type:'apartment',purpose:'sale'})=>({id,name:'بحث حساب اصطناعي',filters,matching_count:3,is_active:true,alert_frequency:'off'});
const property=id=>({id,title:'عقار المفضلة '+id,status:'published',type:'house',purpose:'sale',price:100000,currency:'YER',image_urls:[]});

function environment(handler=async()=>({data:[]})) {
  const definitions=new Map(),calls=[],storage=new Map(),routes=[],listeners=[];
  let actor=9,scope=1;
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const field=(label,name,{value=''}={})=>`<label>${esc(label)}<input name="${name}" value="${esc(value)}"></label>`;
  const p={register:(key,definition)=>definitions.set(key,definition),id:value=>/^[1-9]\d{0,11}$/.test(String(value))?String(value):'',
    esc,plain:(form,key)=>String(form.get(key)??'').trim(),valueError:message=>Object.assign(new Error(message),{inputMessage:message}),
    surface:(title,content)=>`<section><h2>${esc(title)}</h2>${content}</section>`,rows:rows=>rows.join(''),
    button:(operation,label)=>`<button data-web-action="platform:${operation}">${esc(label)}</button>`,
    documentLink:(route,label)=>`<a href="#${route}">${esc(label)}</a>`,links:(...rows)=>rows.map(([route,label])=>`<a href="#${route}">${esc(label)}</a>`).join(''),
    form:(operation,fields,label)=>`<form data-web-form="platform:${operation}">${fields}<button>${label}</button></form>`,field};
  const target={dataset:{liveContent:'list'},isConnected:true,innerHTML:'',closest:()=>null,removeAttribute(){}};
  const ui={esc,cities:['صنعاء','عدن'],cityOptions:[['','الكل'],['صنعاء','صنعاء'],['عدن','عدن']],view:()=> 'server-catalog',
    select:(label,name,choices,selected)=>`<label>${label}<select name="${name}">${choices.map(([value,text])=>`<option value="${value}"${value===selected?' selected':''}>${text}</option>`).join('')}</select></label>`,
    toast:()=>{},openWebRoute:route=>routes.push(route),catalogAddress(){}};
  const window={AQER_API_BASE:'https://api.example/api',location:{hostname:'127.0.0.1'},AqerPlatform:p,aqUI:ui,
    AqerWeb:{page:value=>value,notice:value=>`<p>${esc(value)}</p>`,anchor:()=>''},AqerExplore:{mountMap(){}}};
  window.AqerAuth={ready:async()=>{},signedIn:()=>actor>0,accountId:()=>actor,scope:()=>scope,onChange:fn=>listeners.push(fn),
    request:async(url,options={})=>{calls.push({url,options,actor});return handler(url,options);}};
  const document={querySelector:selector=>selector==='[data-live-content]'?target:null,querySelectorAll:()=>[],getElementById:()=>null};
  const context=vm.createContext({window,document,console,URL,URLSearchParams,Intl,Date,FormData,Response,AbortController,setTimeout,clearTimeout,
    localStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value)},
    fetch:async(url,options={})=>{calls.push({url,options});return new Response(JSON.stringify({data:[],meta:{total:0,last_page:1}}),{headers:{'Cache-Control':'no-store'}});}});
  const run=name=>vm.runInContext(fs.readFileSync(path.join(dist,name),'utf8'),context,{filename:name});
  for(const file of ['web-api.js','web-listing-sai.js','web-listing-schema.js','web-live.js','platform-discovery.js'])run(file);
  const ctx=(id='')=>{
    const captured=scope;
    const raw=async(url,options={})=>{
      if(captured!==scope)throw Object.assign(new Error('Session changed'),{status:401});
      calls.push({url,options:{...options,authorized:true},actor});return handler(url,options);
    };
    return {id,root:{},active:()=>captured===scope,raw,api:async(url,options)=>{const value=await raw(url,options);return Object.hasOwn(value,'data')?value.data:value;}};
  };
  return {window,definitions,calls,storage,routes,ctx,target,login:id=>{actor=id;scope++;listeners.forEach(fn=>fn());}};
}

test('favorites paginator renders and requests the second page using raw meta',async()=>{
  const env=environment(async url=>{
    assert.match(url,/^\/favorites\?page=[12]&per_page=20$/);
    const page=Number(new URL('https://api.example'+url).searchParams.get('page'));
    return {data:[{property:property(page===1?42:43)}],meta:{current_page:page,last_page:2,total:21}};
  });
  const spec=env.definitions.get('favorites-account'),ctx=env.ctx();
  assert.match(await spec.show(ctx),/عقار المفضلة 42/);
  assert.equal(spec.action(ctx,'favorites-next').reload,true);
  const page=await spec.show(ctx);assert.match(page,/عقار المفضلة 43/);assert.match(page,/favorites-prev/);assert.doesNotMatch(page,/favorites-next/);
  spec.action(ctx,'favorites-prev');await spec.show(ctx);
  assert.deepEqual(env.calls.map(call=>call.url),['/favorites?page=1&per_page=20','/favorites?page=2&per_page=20','/favorites?page=1&per_page=20']);
});

test('malformed favorites pagination is a visible failure instead of an empty complete list',async()=>{
  const env=environment(async()=>({data:[],meta:{current_page:1,last_page:'2',total:21}}));
  await assert.rejects(env.definitions.get('favorites-account').show(env.ctx()),error=>/صفحات المفضلة/.test(error.inputMessage));
});

test('saved searches read authenticated account rows and do not confuse legacy browser links with them',async()=>{
  const env=environment(async(url)=>{assert.equal(url,'/saved-searches');return {data:[row()]};});
  env.storage.set('aqer.web.saved-searches',JSON.stringify([{name:'OLD_BROWSER_ONLY',route:'server-catalog?type=villa'}]));
  const spec=env.definitions.get('saved-searches'),ctx=env.ctx();
  const content=await spec.show(ctx);assert.match(content,/بحث حساب اصطناعي/);assert.doesNotMatch(content,/OLD_BROWSER_ONLY/);
  assert.notEqual(spec.authorized,false);assert.equal(env.calls[0].options.authorized,true);
  assert.equal(spec.action(ctx,'open-search/17').route,'server-catalog');assert.equal(env.window.AqerLive.filters().type,'apartment');
});

test('guest save-search asks for login and never writes a local account bookmark',async()=>{
  const env=environment();env.login(0);
  await env.window.AqerSaveWebSearch('server-catalog?type=house');
  assert.deepEqual(env.routes,['login']);assert.equal(env.calls.length,0);assert.equal(env.storage.size,0);
});

test('save-search POST preserves arrays false and numeric bounds while excluding UI sort',async()=>{
  let body;
  const env=environment(async(url,options)=>{assert.equal(url,'/saved-searches');assert.equal(options.method,'POST');body=options.body;return {data:{...row(18,body.filters),name:body.name}};});
  env.window.AqerLive.applyFilters({types:['villa','apartment'],purpose:'sale',has_parking:false,min_bedrooms:8,max_price:2000000,sort:'price_asc'});
  await env.window.AqerSaveWebSearch(env.window.AqerLive.catalogRoute());
  const spec=env.definitions.get('save-search'),ctx=env.ctx();spec.show(ctx);
  const fields=new FormData();fields.set('name','بحث ثمان غرف');
  assert.equal((await spec.submit(ctx,'save-account-search',fields)).route,'saved-searches');
  assert.deepEqual(plain(body),{name:'بحث ثمان غرف',filters:{purpose:'sale',max_price:2000000,min_bedrooms:8,has_parking:false,types:['apartment','villa']},alert_frequency:'off'});
  assert.equal(env.storage.size,0);
});

test('deduplicated POST receipt preserves the existing saved search rather than issuing an implicit PATCH',async()=>{
  const env=environment(async()=>({data:{...row(),name:'اسم البحث الأصلي',alert_frequency:'daily'}}));
  env.window.AqerLive.applyFilters({type:'apartment',purpose:'sale'});
  const spec=env.definitions.get('save-search'),ctx=env.ctx();spec.show(ctx);
  const fields=new FormData();fields.set('name','اسم جديد غير مطبق');
  assert.equal((await spec.submit(ctx,'save-account-search',fields)).route,'saved-searches');
  assert.equal(env.calls.length,1);assert.equal(env.calls[0].options.method,'POST');
});

test('unconfirmed save including category enum corruption preserves the save flow without claiming success',async()=>{
  for(const response of [{data:{}},{data:row(18,{type:'land',land_use:0})},{data:row(18,{type:'land'})}]) {
    const env=environment(async()=>response);env.window.AqerLive.applyFilters({type:'land',land_use:'residential'});
    const spec=env.definitions.get('save-search'),ctx=env.ctx();spec.show(ctx);
    const fields=new FormData();fields.set('name','بحث أرض');
    await assert.rejects(spec.submit(ctx,'save-account-search',fields),error=>/تعذّر تأكيد/.test(error.inputMessage));
    assert.equal(fields.get('name'),'بحث أرض');assert.equal(env.routes.length,0);assert.equal(env.calls.length,1);
  }
});

test('rename uses only name and never changes alert frequency or activation settings',async()=>{
  const env=environment(async(url,options)=>options.method==='PATCH'?{data:{...row(),name:options.body.name}}:{data:[row()]});
  const spec=env.definitions.get('saved-search'),ctx=env.ctx('17');await spec.show(ctx);
  const fields=new FormData();fields.set('name','اسم محدّث');
  assert.equal((await spec.submit(ctx,'rename-search',fields)).reload,true);
  assert.deepEqual(plain(env.calls.at(-1).options.body),{name:'اسم محدّث'});assert.equal(env.calls.at(-1).url,'/saved-searches/17');
});

test('C06 repairs corrupted enum values explicitly without removing the remaining saved criteria',async()=>{
  const before=row(17,{type:'farm',purpose:'sale',farm_water_source:0,farm_crop_type:'0',min_area_m2:70,spotlight:false});
  const expected={...before.filters,farm_water_source:'well',farm_crop_type:'fruit'};
  const env=environment(async(url,options)=> options.method==='PATCH' ? {data:{...before,filters:options.body.filters}} : {data:[before]});
  const index=env.definitions.get('saved-searches'), detail=env.definitions.get('saved-search'), ctx=env.ctx('17');
  assert.doesNotMatch(await index.show(env.ctx()),/open-search\/17/);
  const markup=await detail.show(ctx);
  assert.match(markup,/repair-search-enums/);
  assert.match(markup,/farm_water_source/);
  assert.match(markup,/farm_crop_type/);
  const fields=new FormData();
  fields.set('farm_water_source','well');
  await assert.rejects(detail.submit(ctx,'repair-search-enums',fields),/قيمة صريحة/);
  assert.equal(env.calls.filter(call=>call.options.method==='PATCH').length,0);
  fields.set('farm_crop_type','fruit');
  assert.equal((await detail.submit(ctx,'repair-search-enums',fields)).reload,true);
  assert.deepEqual(plain(env.calls.at(-1).options.body),{filters:expected});
});

test('C06 rejects a rename receipt that silently drops false or a saved type',async()=>{
  const original=row(17,{types:['apartment','office'],has_section_elevator:false,min_parking_spaces:2});
  const env=environment(async(url,options)=> options.method==='PATCH'
    ? {data:{...original,name:options.body.name,filters:{types:['apartment','office'],min_parking_spaces:2}}} : {data:[original]});
  const detail=env.definitions.get('saved-search'),ctx=env.ctx('17');
  await detail.show(ctx);
  const fields=new FormData();fields.set('name','اسم جديد');
  await assert.rejects(detail.submit(ctx,'rename-search',fields),/تعذّر تأكيد/);
  assert.deepEqual(plain(env.calls.at(-1).options.body),{name:'اسم جديد'});
});

test('C07 carries the current location and budget into AI, with false distinct from a missing elevator choice',async()=>{
  const filters={types:['apartment','office'],governorate:'صنعاء',purpose:'sale',max_price:50000000};
  const env=environment(async(url,options)=>{
    assert.equal(url,'/ai/search');
    assert.deepEqual(plain(options.body),{message:'بدون مصعد',filters,revision:7});
    return {data:{filters:{...filters,has_section_elevator:false},revision:7,changed:true}};
  });
  const live=env.window.AqerLive;
  const accepted=await live.refineSearch('بدون مصعد',7,{...filters,has_elevator:true});
  assert.match(live.routeForFilters(accepted),/has_section_elevator=0/);
  assert.equal(live.savedFilters(accepted).has_section_elevator,false);
  assert.equal(live.savedFilters(filters).has_section_elevator,undefined);
  assert.throws(()=>live.savedFilters({type:'land',min_street_width:1.234}),/عرض الشارع/);
  assert.throws(()=>live.savedFilters({types:['land','apartment'],has_section_elevator:false}),/لا ينطبق/);
  assert.equal(live.savedFilters({type:'land',min_street_width:1.25}).min_street_width,1.25);
});

test('editing a saved search through current filters PATCHes the owned record and preserves unrelated settings',async()=>{
  const original=row(17,{types:['apartment','villa'],purpose:'sale',has_parking:true});
  const env=environment(async(url,options)=>options.method==='PATCH'?{data:{...original,...options.body}}:{data:[original]});
  const detail=env.definitions.get('saved-search'),ctx=env.ctx('17');await detail.show(ctx);
  assert.equal(detail.action(ctx,'edit-search-filters').route,'server-catalog');
  env.window.AqerLive.applySelection({max_price:4000000});
  await env.window.AqerSaveWebSearch(env.window.AqerLive.catalogRoute());
  const save=env.definitions.get('save-search'),saveCtx=env.ctx();assert.match(save.show(saveCtx),/تحديث البحث/);
  const fields=new FormData();fields.set('name',original.name);await save.submit(saveCtx,'save-account-search',fields);
  const call=env.calls.at(-1);assert.equal(call.url,'/saved-searches/17');assert.equal(call.options.method,'PATCH');
  assert.equal(call.options.body.filters.max_price,4000000);assert.equal(call.options.body.filters.has_parking,true);
  assert.equal(call.options.body.alert_frequency,undefined);assert.equal(call.options.body.is_active,undefined);
});

test('delete requires the explicit form choice and verifies the server acknowledgement',async()=>{
  const env=environment(async(url,options)=>options.method==='DELETE'?{message:'تم حذف البحث المحفوظ.'}:{data:[row()]});
  const spec=env.definitions.get('saved-search'),ctx=env.ctx('17');await spec.show(ctx);
  const fields=new FormData();assert.equal(await spec.submit(ctx,'delete-search',fields),undefined);assert.equal(env.calls.length,1);
  fields.set('confirm','on');assert.equal((await spec.submit(ctx,'delete-search',fields)).route,'saved-searches');
  assert.equal(env.calls.at(-1).options.method,'DELETE');assert.equal(env.calls.at(-1).url,'/saved-searches/17');
});

test('local browser bookmarks stay distinctly labelled and never migrate without a user save',()=>{
  const env=environment();env.login(0);env.storage.set('aqer.web.saved-searches',JSON.stringify([{name:'OLD_LOCAL',route:'server-catalog?type=villa'}]));
  const spec=env.definitions.get('browser-searches'),ctx=env.ctx();assert.equal(spec.authorized,false);
  assert.match(spec.show(ctx),/OLD_LOCAL/);assert.match(spec.show(ctx),/محلية/);
  assert.equal(spec.action(ctx,'open-browser-search/0').route,'server-catalog');assert.equal(env.window.AqerLive.filters().type,'villa');
  assert.equal(env.calls.length,0);assert.equal(JSON.parse(env.storage.get('aqer.web.saved-searches')).length,1);
  assert.ok([...env.storage.keys()].every(key=>['aqer.web.saved-searches','aqer.web.live-display.1'].includes(key)));
});

test('multi-type AI filters and advanced bounds survive URL and request round trips without widening',async()=>{
  const filters={types:['villa','apartment'],purpose:'sale',has_parking:false,min_bedrooms:8,min_bathrooms:3,min_area_m2:80,max_price:2000000};
  const env=environment(async()=>({data:{revision:3,filters}}));
  const live=env.window.AqerLive,refined=await live.refineSearch('بحث اصطناعي',3);live.applyFilters(refined);
  const route=live.catalogRoute(),url=new URL('https://site.example/?'+route.split('?')[1]);
  assert.deepEqual(url.searchParams.getAll('types[]'),['apartment','villa']);assert.equal(url.searchParams.get('has_parking'),'0');
  assert.equal(live.restoreRoute(route),true);assert.deepEqual(plain(live.savedFilters()),{purpose:'sale',max_price:2000000,min_bedrooms:8,min_area_m2:80,min_bathrooms:3,has_parking:false,types:['apartment','villa']});
  await live.mount();const request=env.calls.find(call=>call.url.startsWith('https://api.example/api/properties?'));
  assert.ok(request);const query=new URL(request.url).searchParams;assert.deepEqual(query.getAll('types[]'),['apartment','villa']);assert.equal(query.get('min_bedrooms'),'8');
  assert.match(live.listPage(),/name="has_parking"/);assert.match(live.listPage(),/value="villa" checked/);
});

test('category changes preserve compatible bounds and remove only schema-inapplicable filters',()=>{
  const env=environment(),live=env.window.AqerLive;
  live.applyFilters({type:'apartment',purpose:'sale',min_area_m2:80,min_bedrooms:8,max_price:1000000,has_parking:true});
  live.applySelection({purpose:'rent'});assert.equal(live.filters().min_area_m2,'');assert.equal(live.filters().min_bedrooms,'8');assert.equal(live.filters().max_price,'1000000');
  live.applySelection({type:'land'});assert.equal(live.filters().min_bedrooms,'');assert.equal(live.filters().has_parking,'');assert.equal(live.filters().max_price,'1000000');
  assert.throws(()=>live.applyFilters({type:'land',has_parking:true}),/لا ينطبق/);
});

test('saved geographic context remains complete and incomplete or unknown links fail visibly before fetching',async()=>{
  const env=environment(),live=env.window.AqerLive;
  const filters={latitude:15.37,longitude:44.19,radius_km:8,governorate_code:'SANAA',has_parking:false};
  live.applyFilters(filters);assert.deepEqual(plain(live.savedFilters(live.readRouteFilters(live.catalogRoute()))),filters);
  assert.throws(()=>live.applyFilters({latitude:15.37}),/غير مكتمل/);
  live.restoreRoute('server-catalog?unknown_filter=1');assert.match(live.listPage(),/غير متاحة/);
  await live.mount();assert.ok(!env.calls.some(call=>call.url.includes('/properties?')));
});

test('changing accounts clears a pending saved-search edit intent',async()=>{
  const env=environment(async()=>({data:[row()]}));
  const spec=env.definitions.get('saved-search'),ctx=env.ctx('17');await spec.show(ctx);spec.action(ctx,'edit-search-filters');
  env.login(10);await env.window.AqerSaveWebSearch(env.window.AqerLive.catalogRoute());
  const content=env.definitions.get('save-search').show(env.ctx());assert.doesNotMatch(content,/تحديث البحث/);assert.match(content,/حفظ البحث في حسابك/);
});
