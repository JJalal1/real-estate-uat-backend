const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const dist = path.join(__dirname, '../dist');
const json = (payload, status = 200, headers = {}) => new Response(JSON.stringify(payload), {
  status, headers: { 'Content-Type': 'application/json', ...headers },
});
const flush = () => new Promise(resolve => setImmediate(resolve));
function environment({ base = 'http://127.0.0.1:8765/api', hostname = '127.0.0.1', fetch, privateOrigin, meta, legacyMedia } = {}) {
  const target = { dataset: { liveContent: 'list' }, isConnected: true, innerHTML: '',
    closest: () => null, removeAttribute() {} };
  const ui = { view: () => 'login', refresh() {}, authNavigation() {},
    cities: ['صنعاء'], cityOptions: [['صنعاء', 'صنعاء']],
    esc: value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])),
    select: () => '', catalogAddress() {} };
  const storage = new Map();
  const document = { querySelector: selector => selector === '[data-live-content]' ? target
    : selector === 'meta[name="aqer-api-base"]' && meta != null ? {content:meta} : null,
    getElementById: () => null, addEventListener() {} };
  const window = { AQER_API_BASE: base, location: { hostname, origin: 'https://' + hostname }, aqUI: ui,
    AQARI_PRIVATE_IAP_ORIGIN: privateOrigin, AQER_LEGACY_MEDIA_ORIGINS: legacyMedia,
    AqerWeb: { notice: value => `<p>${ui.esc(value)}</p>`, anchor: () => '', page: value => value },
    AqerExplore: { mountMap() {} } };
  const context = vm.createContext({ window, document, console, URL, URLSearchParams, Intl, Date, AbortController, AbortSignal, crypto: webcrypto,
    FormData, File, Blob, Response, setTimeout, clearTimeout, fetch: fetch ?? (() => { throw new Error('Unexpected fetch'); }),
    localStorage: { getItem: key => storage.get(key) ?? null, setItem: (key,value) => storage.set(key,value) } });
  const run = filename => vm.runInContext(fs.readFileSync(path.join(dist, filename), 'utf8'), context, { filename });
  run('web-api.js');
  return { window, document, context, target, ui, run };
}
async function signIn(env, actor = 1) {
  env.ui.view = () => 'login';
  env.window.AqerAuth.submit('auth-start', { contact: '+96770000000' + actor });
  await flush();
  env.window.AqerAuth.submit('auth-verify', { code: '123456' });
  await flush();
  assert.equal(env.window.AqerAuth.signedIn(), true);
}

test('finance workspace opens the verified post-erasure dispute and submits only an authorized staff decision', async () => {
  const env = environment();
  const routes = new Map();
  const requests = [];
  const detail = '/admin/finance/post-erasure-disputes/19';
  let financeManager = true;
  env.window.AqerAdmin = {
    register: (key, value) => routes.set(key, value), collection() {}, rootPath: '/support/workspace',
    section: (title, body) => `${title} ${body}`, table: (rows, _, {detail, idFrom}) =>
      rows.map(row => idFrom(row) == null ? '' : `${detail}/${idFrom(row)}`).join(' '),
    list: (data, key) => data?.[key] ?? [], facts: (row, fields) =>
      fields.map(([label, key]) => `${label}: ${typeof key === 'function' ? key(row) : row[key]}`).join(' '),
    select: () => '', note: () => '', prettyDate: () => '', actionForm: (key, label) => `${key} ${label}`,
    pages: () => ({period:'all', ledger:'disputes'}), has: key => key === 'finance.manage' && financeManager,
    member: (input, key) => input[key], required: (input, key) => input[key],
    change: (_ctx, _input, path, method, body) => requests.push([path, method, body]),
  };
  env.window.AqerPlatform = {
    id: value => Number(value) || 0, text: (...args) => args.find(Boolean) || '', form: () => '',
  };
  env.run('admin-finance.js');
  const ctx = {id:19, api: async path => {
    if (path.startsWith('/admin/finance/workspace?')) return {disputes:[{id:19,post_erasure:true},{id:20,post_erasure:false}]};
    assert.equal(path, detail);
    return {reference:'DSP-19',status:'open',reason:'فرق في المستحق',can_resolve:true};
  }};

  const ledger = await routes.get('admin-finance-ledger').show(ctx);
  assert.match(ledger, /admin-post-erasure-dispute\/19/);
  assert.doesNotMatch(ledger, /admin-post-erasure-dispute\/20/);
  const dispute = routes.get('admin-post-erasure-dispute');
  assert.match(await dispute.show(ctx), /سجّل قرار الاعتراض/);
  assert.match(await dispute.show(ctx), /فرق في المستحق/);
  dispute.submit(ctx, 'resolution', {decision:'resolved',resolution:'رُوجع القيد'});
  assert.deepEqual(JSON.parse(JSON.stringify(requests)), [[detail+'/resolution','POST',{decision:'resolved',resolution:'رُوجع القيد'}]]);

  financeManager = false;
  assert.doesNotMatch(await dispute.show(ctx), /سجّل قرار الاعتراض/);
  dispute.submit(ctx, 'resolution', {decision:'dismissed',resolution:'غير مخوّل'});
  assert.equal(requests.length, 1);
});
function authReply(url) {
  if (url.endsWith('/auth/whatsapp/start')) return json({ data: {} });
  if (url.endsWith('/auth/whatsapp/verify')) return json({ data: {
    token: 'synthetic-acceptance-token', user: { id: 1, name: 'اختبار اصطناعي', roles: [], permissions: [] },
  }});
}

test('private report receipt keeps its reference and opens authenticated tracking', async () => {
  const env = environment();
  const routes = new Map();
  const reference = 'SUP-261213-FIXTURE';
  env.window.AqerPlatform = {
    register: (key, definition) => routes.set(key, definition),
    surface: (title, body) => `${title} ${body}`,
    links: (...links) => links.map(([route]) => `#${route}`).join(' '),
    details: values => values.flat().join(' '),
    plain: (input, key) => input.get(key),
    esc: env.ui.esc,
  };
  env.run('platform-messages.js');
  const requests = [];
  const output = {innerHTML:''};
  const ctx = {
    id: '17-32', active: () => true, root: {querySelector: () => output},
    api: async (url, options) => {
      requests.push({url, options});
      if (options?.method === 'POST') {
        throw Object.assign(new Error('duplicate'), {code:'report_already_received', reference});
      }
      return {reference, status:'in_review'};
    },
  };
  await routes.get('report-conversation').submit(ctx, 'report-private', new Map([
    ['reason','extortion'], ['details','تفاصيل اصطناعية عن الرسالة.'],
  ]));
  assert.equal(requests[0].url, '/messages/threads/17/report');
  assert.equal(requests[0].options.body.message_id, 32);
  assert.match(output.innerHTML, /#platform\/report-status\/SUP-261213-FIXTURE/);

  const track = routes.get('report-status');
  assert.notEqual(track.authorized, false);
  assert.match(await track.show({...ctx,id:reference}), /البلاغ قيد المراجعة/);
  assert.equal(requests[1].url, `/reports/${reference}/status`);
});

test('deployment URL is shared and loopback HTTP is restricted to local previews', () => {
  const local = environment();
  assert.equal(local.window.AqerApi.baseUrl, 'http://127.0.0.1:8765/api');
  assert.equal(local.window.AqerApi.mediaUrl('/api/property-media/7?variant=card'),
    'http://127.0.0.1:8765/api/property-media/7?variant=card');
  const shipped = environment({ base: null, hostname: 'approved.example.test' });
  assert.equal(shipped.window.AqerApi.baseUrl, 'https://approved.example.test/api');
  for (const base of ['http://example.org/api','https://user:password@example.org/api',
    'https://example.org/api?token=secret','https://example.org/other','https://example.org/api#secret']) {
    assert.throws(() => environment({ base }), /Invalid Aqer API/);
  }
  assert.throws(() => environment({ hostname: 'site.example' }), /Invalid Aqer API/);
});

test('public release binds API and policy links to Doha and rejects stale deployment overrides', () => {
  const canonical = 'https://aqariye.com';
  const official = environment({base:null, hostname:'aqariye.com'}).window.AqerApi;
  assert.equal(official.baseUrl, canonical + '/api');
  assert.equal(official.publicPolicyUrl('/legal/reports#appeal'), canonical + '/legal/reports#appeal');
  assert.equal(official.publicPolicyUrl('/account-deletion'), canonical + '/account-deletion');
  assert.equal(environment({base:null, hostname:'www.aqariye.com'}).window.AqerApi.baseUrl, canonical + '/api');
  for (const base of ['https://retired.onrender.com/api','https://retired.supabase.co/api','https://preview.example.test/api']) {
    assert.throws(() => environment({base, hostname:'aqariye.com'}), /Invalid Aqer API/);
    assert.throws(() => environment({base:null, meta:base, hostname:'aqariye.com'}), /Invalid Aqer API/);
  }
  for (const base of ['https://retired.onrender.com/api','https://retired.supabase.co/api']) {
    const preview = environment({base, hostname:'preview.example.test'});
    assert.equal(preview.window.AqerApi.publicPolicyUrl('/legal'), '');
  }
  const legacy = 'https://retired.onrender.com';
  assert.equal(environment({base:null, hostname:'aqariye.com', legacyMedia:[legacy]})
    .window.AqerApi.mediaUrl(legacy + '/property.jpg'), '');
  assert.equal(environment({base:null, hostname:'preview.example.test', legacyMedia:[legacy]})
    .window.AqerApi.mediaUrl(legacy + '/property.jpg'), legacy + '/property.jpg');
});

test('canonical property shares require a public official site and API, with IAP remaining private', () => {
  const official = environment({base:null, hostname:'aqariye.com'}).window.AqerApi;
  assert.equal(official.publicListingUrl(42), 'https://aqariye.com/l/properties/42');
  assert.equal(official.publicListingUrl('42?redirect=anywhere'), '');
  assert.equal(environment({base:null,hostname:'preview.example.test'}).window.AqerApi.publicListingUrl(42), '');
  assert.equal(environment({base:null, hostname:'aqariye.com', privateOrigin:'https://aqariye.com'}).window.AqerApi.publicListingUrl(42), '');
});

test('validation preserves individual nested field messages and retry headers', () => {
  const { window } = environment();
  const failure = window.AqerApi.failure(json({},422), { errors: {
    'images.0': ['اختر صورة صالحة.'], price: ['السعر مطلوب.'], '<script>': ['ignored'],
  }});
  assert.deepEqual(Array.from(failure.invalidFields), ['images','price']);
  assert.equal(window.AqerApi.validationText(failure), 'اختر صورة صالحة. السعر مطلوب.');
  const limited = window.AqerApi.failure(json({},429, { 'Retry-After': '50' }));
  assert.equal(limited.retryAfterSeconds,50);
  assert.match(window.AqerApi.retryMessage(limited), /50/);
  const dated = window.AqerApi.failure(json({},429, { 'Retry-After': new Date(Date.now()+60000).toUTCString() }));
  assert.ok(dated.retryAfterSeconds >= 59 && dated.retryAfterSeconds <= 60);
  const trace = window.AqerApi.failure(json({},403,{'X-Request-ID':'ab-cors-403'}),{code:'ACCOUNT_MODERATED',reason:'سبب اصطناعي'});
  assert.equal(trace.requestId,'ab-cors-403');
  assert.match(window.AqerApi.restrictionMessage(trace),/سبب اصطناعي/);
  assert.equal(window.AqerApi.failure(json({},403,{'X-Request-ID':'<unsafe>'})).requestId,undefined);
});

test('quota responses give each feature an Arabic message and preserve provider retry handling', () => {
  const { AqerApi } = environment().window;
  const labels = {
    smart_search: 'البحث الذكي', semantic_search: 'البحث حسب المعنى', voice_transcription: 'تفريغ الصوت',
    listing_assistant: 'تجهيز الإعلان', listing_description: 'إنشاء الوصف', property_question: 'سؤال العقار',
  };
  for (const [feature, label] of Object.entries(labels)) {
    const error = AqerApi.failure(json({}, 429), { code: 'ai_feature_quota_exceeded', feature, message: 'untrusted detail' });
    assert.match(AqerApi.moderationMessage(error), /محاولاتك الخمس/);
    assert.ok(AqerApi.moderationMessage(error).includes(label));
    assert.ok(AqerApi.moderationMessage(error).includes('يمكنك'));
    assert.ok(!AqerApi.moderationMessage(error).includes('untrusted detail'));
  }
  const unrelated = AqerApi.failure(json({}, 429, {'Retry-After':'19'}), {code:'ai_unavailable'});
  assert.equal(AqerApi.moderationMessage(unrelated), '');
  assert.match(AqerApi.retryMessage(unrelated), /19/);
  assert.equal(AqerApi.moderationMessage(AqerApi.failure(json({}, 429),
    {code:'ai_feature_quota_exceeded', feature:'constructor'})), '');
});

test('AI retry reuses an in-memory operation ID and exempt requests carry none', async () => {
  const requests = [];
  const env = environment({fetch: async (url, options) => {
    requests.push({url, headers: options.headers});
    return json({data:{}});
  }});
  env.run('web-auth.js');
  const post = (path, body) => env.window.AqerAuth.request(path, {method:'POST', body});
  const clip = new FormData();
  clip.append('audio', 'synthetic bytes');
  await post('/ai/transcribe', clip);
  await post('/ai/transcribe', clip);
  await post('/ai/search', {message:'اختبار'});
  await post('/ai/listing-draft', {mode:'copy'});
  await post('/ai/property-matches', {mode:'lexical'});
  await post('/support/cases/42/assistant-reply', {message_id:2});
  const ids = requests.map(request => request.headers['X-Aqari-AI-Operation']);
  assert.match(ids[0], /^[a-f0-9]{32}$/);
  assert.equal(ids[1], ids[0]);
  assert.match(ids[2], /^[a-f0-9]{32}$/);
  assert.notEqual(ids[2], ids[0]);
  assert.deepEqual(ids.slice(3), [undefined, undefined, undefined]);
  assert.ok(requests.every(request => request.url.startsWith('http://127.0.0.1:8765/api/')));
});

test('authenticated JSON and private files use configured API and no-store, 403 retains session, 401 clears it', async () => {
  const calls = [];
  let privateStatus = 403;
  const env = environment({ fetch: async (url, options) => {
    calls.push({url, options});
    return authReply(url) ?? json({}, privateStatus);
  }});
  env.run('web-auth.js');
  await signIn(env);
  await assert.rejects(env.window.AqerAuth.file('/listing-documents/41'), error => error.status === 403);
  assert.equal(env.window.AqerAuth.signedIn(), true);
  assert.equal(calls.at(-1).options.cache, 'no-store');
  assert.equal(calls.at(-1).options.headers.Authorization, 'Bearer synthetic-acceptance-token');
  privateStatus = 401;
  await assert.rejects(env.window.AqerAuth.file('/listing-documents/41'), error => error.status === 401);
  assert.equal(env.window.AqerAuth.signedIn(), false);
  assert.ok(calls.every(call => call.url.startsWith('http://127.0.0.1:8765/api/')));
});

test('a scoped moderation refusal preserves the session and validates the appeal destination', async () => {
  const env = environment({fetch: async url => authReply(url) ?? json({
    code:'ACCOUNT_MODERATED', scope:'messaging', notice_id:27, expires_at:'2027-01-10T00:00:00Z',
  },403)});
  env.run('web-auth.js');
  await signIn(env);
  await assert.rejects(env.window.AqerAuth.request('/messages/threads/8/messages',{authorized:true,method:'POST'}), error => {
    assert.equal(error.moderationNoticeId,27);
    assert.match(env.window.AqerApi.restrictionMessage(error),/إرسال الرسائل/);
    assert.doesNotMatch(env.window.AqerApi.restrictionMessage(error),/حسابك محظور|حسابك موقوف/);
    return true;
  });
  assert.equal(env.window.AqerAuth.signedIn(),true);
  for (const payload of [
    {scope:'<unsafe>',notice_id:27}, {scope:'publication',notice_id:'27'},
    {scope:{toString:'invalid shape'},notice_id:27},
    {scope:'publication',notice_id:-1}, {scope:'publication',notice_id:1e13},
  ]) {
    const result = env.window.AqerApi.failure(json({},403),{code:'ACCOUNT_MODERATED',...payload});
    assert.equal(result.moderationNoticeId,undefined);
  }
});

test('private file bytes and supported MIME are returned without persistent storage', async () => {
  const env = environment({ fetch: async url => authReply(url) ?? new Response('synthetic pdf', {
    headers: { 'Content-Type': 'application/pdf', 'Cache-Control':'private, no-store' },
  }) });
  env.run('web-auth.js');
  await signIn(env);
  const result = await env.window.AqerAuth.file('/listing-documents/41');
  assert.equal(result.type,'application/pdf');
  assert.equal(await result.text(),'synthetic pdf');
});

test('JSON errors expose detailed 422 fields and Retry-After through existing request API', async () => {
  let status = 422;
  const env = environment({ fetch: async url => authReply(url) ?? json({ errors:{ title:['العنوان مطلوب.'] } }, status,
    {'Retry-After':'17'}) });
  env.run('web-auth.js');
  await signIn(env);
  await assert.rejects(env.window.AqerAuth.request('/properties',{method:'POST',body:{},authorized:true}), error =>
    error.status === 422 && error.validationErrors.title[0] === 'العنوان مطلوب.');
  status = 429;
  await assert.rejects(env.window.AqerAuth.request('/properties',{authorized:true}), error => error.retryAfterSeconds === 17);
});

test('public list never retains no-store/private responses in its memory cache', async () => {
  let count = 0;
  const env = environment({ fetch: async () => { count++; return json({ data:[], meta:{total:0,last_page:1} },200,
    {'Cache-Control':'private, no-store'}); } });
  env.ui.view = () => 'server-catalog';
  env.run('web-live.js');
  await env.window.AqerLive.mount();
  await env.window.AqerLive.mount();
  assert.equal(count,2);
  assert.match(env.target.innerHTML,/لا توجد عقارات/);
});

test('public cache coalesces allowed responses, but malformed success is a retryable failure', async () => {
  let count = 0;
  const env = environment({ fetch: async () => { count++; return json({data:[],meta:{total:0,last_page:1}}); } });
  env.ui.view = () => 'server-catalog'; env.run('web-live.js');
  await Promise.all([env.window.AqerLive.mount(),env.window.AqerLive.mount()]);
  await env.window.AqerLive.mount();
  assert.equal(count,1);
  const invalid = environment({ fetch: async () => new Response('<html>Bad gateway</html>', {status:200}) });
  invalid.ui.view = () => 'server-catalog'; invalid.run('web-live.js');
  await invalid.window.AqerLive.mount();
  assert.match(invalid.target.innerHTML,/أعد المحاولة/);
  assert.doesNotMatch(invalid.target.innerHTML,/لا توجد عقارات/);
});

test('comparison revalidates local property IDs and reads current display prices for visible listings', async () => {
  const stored = [
    { id:'17', title:'archived fixture', photos:['https://excluded.test/old.jpg'] },
    { id:'18', title:'local fixture', price:110000, area:25 },
  ];
  const key = 'aqer.web.live-compare.1';
  const paths = [];
  let unavailable = false;
  const env = environment({fetch: async (raw, options) => {
    const request = new URL(raw);
    assert.equal(options.credentials,'omit');
    paths.push(request.pathname);
    if (request.pathname === '/api/properties/18') {
      return json({data:{id:18, title:'current fixture', status:'published', purpose:'sale', currency:'YER',
        price:89000, display_price:90000, previous_price:99000, previous_display_price:100000}});
    }
    if (request.pathname === '/api/properties/18/sai') return json({data:{sai:{display_text:'السعي ٢٪'}}});
    assert.equal(request.pathname,'/api/properties/visible');
    assert.deepEqual(request.searchParams.getAll('ids[]'), unavailable ? ['18'] : ['17','18']);
    return unavailable ? json({},503) : json({data:{property_ids:[18]}},200,{'Cache-Control':'no-store'});
  }});
  const target = {dataset:{liveStored:'compare'},isConnected:true,innerHTML:'',
    setAttribute() {}, removeAttribute() {}};
  env.ui.view = () => 'compare';
  env.document.querySelector = selector => selector === '[data-live-stored]' ? target : null;
  env.context.localStorage.setItem(key,JSON.stringify(stored));
  env.run('web-listing-sai.js');
  env.run('web-listing-schema.js');
  env.run('web-live.js');
  assert.doesNotMatch(env.window.AqerLive.comparison(), /archived fixture|local fixture/);
  await env.window.AqerLive.mount();
  await flush();
  assert.match(target.innerHTML,/current fixture/);
  assert.match(target.innerHTML,/<del[^>]*aria-label="السعر السابق 100,000"/);
  assert.match(target.innerHTML,/<bdi>90,000<\/bdi>/);
  assert.match(target.innerHTML,/السعي 2٪/);
  assert.doesNotMatch(target.innerHTML,/archived fixture|local fixture|excluded\.test|99,000/);
  assert.deepEqual(paths,['/api/properties/visible','/api/properties/18','/api/properties/18/sai']);
  assert.deepEqual(JSON.parse(env.context.localStorage.getItem(key)).map(row => row.id),['18']);
  unavailable = true;
  await env.window.AqerLive.mount();
  await flush();
  assert.doesNotMatch(target.innerHTML,/current fixture/);
  assert.match(target.innerHTML,/تعذّر التحقق/);
  assert.deepEqual(paths,['/api/properties/visible','/api/properties/18','/api/properties/18/sai','/api/properties/visible']);
});

test('public amounts use Western digits, with the existing currency and monthly labels', () => {
  const env = environment();
  env.run('web-live.js');
  const { formatPrice } = env.window.AqerLive;
  assert.match(formatPrice(0, 'YER'), /<bdi>0<\/bdi> ريال يمني/);
  assert.match(formatPrice(1234.5, 'SAR', true), /<bdi>1,234\.5<\/bdi> ريال سعودي شهريًا/);
  assert.match(formatPrice(-12.5, 'USD'), /-12\.5<\/bdi> دولار أمريكي/);
});

test('public forbidden/not-found/rate-limit states remain distinct and escape server validation text', async () => {
  for (const [status, expected] of [[401,/سجّل الدخول/],[403,/صلاحية حسابك/],[404,/غير متاح حاليًا/],[429,/50/],
    [422,/&lt;img/]]) {
    const env = environment({ fetch: async () => json({errors:{search:['<img src=x onerror=alert(1)>'] }},status,
      {'Retry-After':'50'}) });
    env.ui.view = () => 'server-catalog'; env.run('web-live.js');
    await env.window.AqerLive.mount();
    assert.match(env.target.innerHTML, expected);
    assert.doesNotMatch(env.target.innerHTML, /<img src=x/);
  }
});

test('detail gallery renders all twelve images with detail derivatives and small thumbnails', async () => {
  const origin = 'http://127.0.0.1:8765/api/property-media/';
  const item = { id:42, status:'published', title:'عقار اختبار', type:'house', purpose:'sale', price:100,
    main_image:origin+'1?variant=card', image_urls:Array.from({length:12},(_,i)=>origin+(i+1)+'?variant=card'),
    images:Array.from({length:12},(_,i)=>({id:i+1,url:origin+(i+1),variants:{
      card:origin+(i+1)+'?variant=card',thumb:origin+(i+1)+'?variant=thumb',detail:origin+(i+1)+'?variant=detail',
    }})) };
  const env = environment({fetch:async()=>json({data:item})});
  env.window.AqerPlatform = {links:()=>''};
  env.document.getElementById = id => id === 'screen-title' ? {textContent:''} : null;
  env.target.dataset.liveContent = '42';
  env.ui.view = () => 'live-property/42';
  env.run('web-live.js');
  await env.window.AqerLive.mount();
  assert.match(env.target.innerHTML, /1\?variant=detail/);
  assert.match(env.target.innerHTML, /12\?variant=thumb/);
  assert.equal((env.target.innerHTML.match(/data-web-action="live-photo\/42\//g)||[]).length,12);
  const panel = {innerHTML:'',querySelector:()=>({focus(){}})};
  env.window.AqerLive.action('live-photo/42/11',{closest:()=>panel});
  assert.match(panel.innerHTML,/12\?variant=detail/);
  assert.match(panel.innerHTML,/aria-pressed="true" data-web-action="live-photo\/42\/11/);
});

function marketEnvironment() {
  const env = environment();
  const definitions = new Map();
  env.window.AqerPlatform = {
    register:(key,definition)=>definitions.set(key,definition), esc:env.ui.esc,
    surface:(title,content)=>title+content, links:()=>'', text:(...values)=>values.find(value=>value!=null&&value!=='')||'',
    rows:values=>values.join(''), row:(title)=>title,
    field:(title,name,{value=''}={})=>`<label>${env.ui.esc(title)}<input name="${name}" value="${env.ui.esc(value)}"></label>`,
    form:(operation,fields)=>`<form>${fields}</form>`, paragraph:()=>'',
    id:value=>/^[1-9]\d{0,11}$/.test(String(value??''))?String(value):'',
    list:(data,keys=[])=>Array.isArray(data)?data:keys.map(key=>data?.[key]).find(Array.isArray)||[],
    plain:(form,key)=>String(form.get(key)??'').trim(), digits:value=>String(value).replace(/[٠-٩]/g,c=>c.charCodeAt(0)-1632),
    valueError:message=>Object.assign(new Error(message),{inputMessage:message}),
    button:(operation,title)=>`<button data-op="${operation}">${title}</button>`,
  };
  env.run('web-listing-sai.js');
  env.run('web-listing-schema.js');
  env.run('platform-market.js');
  return {...env,definitions};
}

test('my listings requests workspace projection and can reach the second page', async () => {
  const {definitions} = marketEnvironment();
  const paths = [];
  const ctx = {root:{},raw:async path=>{paths.push(path);return {data:[],meta:{last_page:2}};},
    api:async path=>{paths.push(path);return [];}};
  const spec = definitions.get('account-listings');
  const first = await spec.show(ctx);
  assert.equal(paths[0],'/properties/mine/list?view=workspace&per_page=25&page=1&collection=active');
  assert.match(first,/listings-next/); assert.doesNotMatch(first,/listings-prev/);
  assert.equal(spec.action(ctx,'listings-next').reload,true);
  const second = await spec.show(ctx);
  assert.equal(paths[1],'/properties/mine/list?view=workspace&per_page=25&page=2&collection=active');
  assert.match(second,/listings-prev/); assert.doesNotMatch(second,/listings-next/);
});

test('listing 422 focuses field and preserves selected images and entered values for retry', async () => {
  const {window,document,definitions} = marketEnvironment();
  document.createElement=()=>({dataset:{}});
  const section = {open:false}; let focused = false;
  const control = {name:'title', labels:[{firstChild:{textContent:'عنوان الإعلان'}}],
    closest:selector=>selector==='details' ? section : null,
    hasAttribute(name){return Object.hasOwn(this,name);},getAttribute(name){return this[name]??null;},
    setAttribute(name,value){this[name]=value;},after(node){this.nextElementSibling=node;},focus(){focused=true;}};
  const editor = listingEditor([control]);
  const input = new FormData();
  for (const [key,value] of Object.entries({title:'عنوان مسودتي',type:'house',purpose:'sale',governorate:'صنعاء',
    address:'عنوان اصطناعي',price:'100',currency:'YER',description:'وصف عقاري',latitude:'15.3',longitude:'44.2',area_value:'100',area_unit:'sqm',tenure_type:'freehold',bedrooms:'3',bathrooms:'2',has_parking:'0',building_facade:'east',floors_count:'2',units_per_floor:'1,1'})) input.append(key,value);
  input.append('images',new File(['synthetic image'],'test.jpg',{type:'image/jpeg'}));
  let received;
  const ctx = {root:{querySelector:()=>editor},api:async(path,options)=>{
    received={path,options};
    throw window.AqerApi.failure(json({},422),{errors:{title:['عنوان الإعلان يحتاج توضيحًا.']}});
  }};
  await assert.rejects(definitions.get('listing-create').submit(ctx,'listing-save',input),
    error=>error.inputMessage.includes('عنوان الإعلان يحتاج توضيحًا.'));
  assert.equal(received.path,'/properties');
  assert.equal(received.options.body.getAll('images[]').length,1);
  assert.equal(input.get('title'),'عنوان مسودتي');
  assert.equal(input.getAll('images').length,1);
  assert.equal(control['aria-invalid'],'true'); assert.equal(focused,true); assert.equal(section.open,true);
  assert.equal(control.nextElementSibling.textContent,'عنوان الإعلان يحتاج توضيحًا.');
});

function listingEditor(elements = []) {
  return {querySelector:()=>null,querySelectorAll:()=>[],elements};
}

test('editing title preserves original area value and Yemeni unit without a silent sqm conversion', async () => {
  const {definitions} = marketEnvironment();
  const editor = listingEditor();
  const saved = {id:42,title:'العنوان القديم',type:'land',purpose:'sale',governorate:'صنعاء',address:'عنوان اصطناعي',price:'100',currency:'YER',description:'وصف عقاري',area_value:100,area_unit:'libna_sanaani',area_m2:4444};
  let sent;
  const ctx = {id:'42',root:{querySelector:()=>editor},api:async(path,options)=>{
    if (!options) return saved;
    sent=options.body; return {id:42};
  }};
  const spec=definitions.get('listing-edit');
  const markup=await spec.show(ctx);
  assert.match(markup,/المساحة/);
  assert.match(markup,/name="area_value" value="100\.00"/);
  assert.equal(saved.area_unit,'libna_sanaani');
  const input=new FormData();
  for(const [key,value] of Object.entries({title:'العنوان الجديد',type:'land',purpose:'sale',governorate:'صنعاء',
    address:'عنوان اصطناعي',price:'100',currency:'YER',description:'وصف عقاري',area_value:'100',area_unit:'libna_sanaani'})) input.append(key,value);
  await spec.submit(ctx,'listing-save',input);
  assert.equal(sent.has('area_value'),false); assert.equal(sent.has('area_unit'),false);
  assert.equal(saved.area_value,100); assert.equal(saved.area_unit,'libna_sanaani');
  assert.equal(sent.get('title'),'العنوان الجديد');
  input.set('area_unit','unknown_unit');
  await assert.rejects(spec.submit(ctx,'listing-save',input),error=>error.inputMessage.includes('وحدة المساحة'));
});

test('malformed successful JSON is uncertain while a legitimate 204 remains usable', async () => {
  let status=200;
  const env=environment({fetch:async()=>status===200 ? new Response('<html>unexpected</html>') : new Response(null,{status:204})});
  env.run('web-auth.js');
  await assert.rejects(env.window.AqerAuth.request('/properties',{method:'POST',body:{}}),error=>error.uncertainResponse===true);
  status=204;
  const result=await env.window.AqerAuth.request('/properties/42',{method:'DELETE'});
  assert.equal(Object.keys(result).length,0);
});

function listingInput(overrides={}) {
  const input=new FormData();
  for(const [key,value] of Object.entries({title:'عنوان مسودتي',type:'house',purpose:'sale',governorate:'صنعاء',
    address:'عنوان اصطناعي',price:'100',currency:'YER',description:'وصف عقاري',latitude:'15.3',longitude:'44.2',area_value:'100',area_unit:'sqm',tenure_type:'freehold',bedrooms:'3',bathrooms:'2',has_parking:'0',building_facade:'east',floors_count:'2',units_per_floor:'1,1',...overrides})) input.append(key,value);
  input.append('images',new File(['synthetic image'],'test.jpg',{type:'image/jpeg'}));
  return input;
}

test('unconfirmed create or update keeps entered fields and files without reporting saved or retrying automatically', async () => {
  const {definitions}=marketEnvironment();
  const editor=listingEditor();
  let calls=0, result={};
  const ctx={root:{querySelector:()=>editor},api:async(path,options)=>{if(!options)return {id:42,...Object.fromEntries(listingInput())};calls++;if(result instanceof Error) throw result;return result;}};
  const input=listingInput();
  for(const output of [{},{id:'invalid'},null,Object.assign(new Error('invalid response'),{uncertainResponse:true})]) {
    result=output;
    await assert.rejects(definitions.get('listing-create').submit(ctx,'listing-save',input),
      error=>error.inputMessage.includes('راجع إعلانات حسابك قبل إعادة الحفظ'));
  }
  ctx.id='42'; result={};
  await definitions.get('listing-edit').show(ctx);
  await assert.rejects(definitions.get('listing-edit').submit(ctx,'listing-save',input),
    error=>error.inputMessage.includes('تعذّر تأكيد'));
  assert.equal(calls,5);
  assert.equal(input.get('title'),'عنوان مسودتي'); assert.equal(input.getAll('images').length,1);
});

test('rental duration and advance use canonical conditions and preserve every other saved condition', async () => {
  const {definitions}=marketEnvironment();
  const original=[{kind:'guarantor'},{kind:'duration',months:12},{kind:'deposit'},
    {kind:'special',text:'شرط محفوظ <ولا يتم حذفه>'},{kind:'advance',months:3}];
  const editor=listingEditor(); let sent;
  const ctx={id:'42',root:{querySelector:()=>editor},api:async(path,options)=>{
    if(!options)return {id:42,listing_input_version:9,...Object.fromEntries(listingInput({purpose:'rent',monthly_rent:'100'})),rental_conditions:original};
    sent=options.body; return {id:42};
  }};
  const spec=definitions.get('listing-edit');
  const markup=await spec.show(ctx);
  assert.match(markup,/name="rental_term_months" value="12"/);
  assert.match(markup,/name="advance_months" value="3"/);
  assert.match(markup,/&lt;ولا يتم حذفه&gt;/);
  const input=listingInput({purpose:'rent',monthly_rent:'100',rental_term_months:'6',advance_months:'2'});
  await spec.submit(ctx,'listing-save',input);
  assert.deepEqual(JSON.parse(sent.get('rental_conditions')), [
    {kind:'guarantor'},{kind:'duration',months:6},{kind:'deposit'},
    {kind:'special',text:'شرط محفوظ <ولا يتم حذفه>'},{kind:'advance',months:2},
  ]);
  assert.equal(original[1].months,12); assert.equal(original[4].months,3);
  assert.equal(sent.has('monthly_rent'),false); assert.equal(sent.has('price'),false);
  input.set('advance_months','7');
  await assert.rejects(spec.submit(ctx,'listing-save',input),error=>error.inputMessage.includes('لا يمكن أن يتجاوز'));
  input.set('advance_months',''); input.set('rental_term_months','');
  await spec.submit(ctx,'listing-save',input);
  assert.deepEqual(JSON.parse(sent.get('rental_conditions')),[{kind:'guarantor'},{kind:'deposit'},
    {kind:'special',text:'شرط محفوظ <ولا يتم حذفه>'}]);
});

test('new rental serializes selected months and no unselected terms', async () => {
  const {definitions}=marketEnvironment();
  const editor=listingEditor(); let sent;
  const ctx={root:{querySelector:()=>editor},api:async(path,options)=>{sent=options.body;return{id:43};}};
  const input=listingInput({purpose:'rent',monthly_rent:'100',rental_term_months:'١٢',advance_months:'٣'});
  await definitions.get('listing-create').submit(ctx,'listing-save',input);
  assert.deepEqual(JSON.parse(sent.get('rental_conditions')),[{kind:'duration',months:12},{kind:'advance',months:3}]);
  input.set('rental_term_months','25');
  await assert.rejects(definitions.get('listing-create').submit(ctx,'listing-save',input),
    error=>error.inputMessage.includes('24'));
});
