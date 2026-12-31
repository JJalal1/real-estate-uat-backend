const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function maps() {
  const context = { window: {}, setTimeout, clearTimeout, AbortController };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../dist/explore.js'), 'utf8'), context);
  return context.window.AqerExplore;
}

const bounds = south => ({ south, west: 44, north: south + 1, east: 45 });

test('viewport debounces bursts, aborts work on moves, and drops late delivery', async () => {
  const { viewportLoader } = maps();
  const started = [], applied = [], waiters = [];
  const loader = viewportLoader((range, page, signal) => new Promise(resolve => {
    started.push({ range, page, signal, resolve });
    waiters.shift()?.();
  }), { loading() {}, loaded: result => applied.push(result), failed: assert.fail }, 2);
  const next = () => new Promise(resolve => waiters.push(resolve));
  const first = next();
  for (let i = 0; i < 30; i++) loader.schedule(bounds(i));
  await first;
  assert.equal(started.length, 1);
  assert.equal(started[0].range.south, 29);
  loader.cancel();
  assert.equal(started[0].signal.aborted, true);
  const fresh = next();
  loader.schedule(bounds(30));
  await fresh;
  started[0].resolve('obsolete');
  started[1].resolve('current');
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(applied, ['current']);
  assert.equal(loader.schedule(bounds(30)), false);
  const more = next();
  loader.schedule(bounds(30), 2);
  await more;
  started[2].resolve('next page');
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(loader.schedule(bounds(30)), false);
  loader.cancel();
});

test('the viewport wraps the date line and clusters listings on the visible world copy', () => {
  const { viewportBounds, clusterViewport } = maps();
  const result = viewportBounds({
    getWest: () => 178, getEast: () => 188, getSouth: () => 14.121234, getNorth: () => 15.109876,
  });
  assert.deepEqual({ ...result }, { west: 178, east: -172, south: 14.12123, north: 15.10988 });
  const items = [{ location: [15, 179.95] }, { location: [15, -179.95] }, { location: [17, -176] }];
  const project = ([lat, lon]) => ({ x: (lon - 179) * 30, y: (lat - 15) * 30 });
  const groups = [...clusterViewport(items, project, 180, 11)];
  assert.equal(groups.length, 2);
  assert.equal(groups[0].items.length, 2);
  assert.ok(groups[0].points[1][1] > 180);
  assert.equal([...clusterViewport(items, project, 180, 18)].length, 3);
});

function googleStartup() {
  // Deterministic startup timing; no contact with Maps or billing.
  const timers = new Map();
  let timerId = 0;
  let clock = 0;
  const scripts = [], maps = [], markers = [];
  const window = {};
  class FakeMap {
    constructor(_element, options) { maps.push(options); }
    addListener() { return { remove() {} }; }
  }
  const api = {
    importLibrary: async name => name === 'maps'
      ? { Map: FakeMap, InfoWindow: class {}, Polyline: class {}, Polygon: class {} }
      : { Marker: class {
        constructor(options) { markers.push(options); }
        addListener() {}
      } },
    SymbolPath: { CIRCLE: 'circle' },
    ControlPosition: { RIGHT_CENTER: 9 },
    Point: class { constructor(x, y) { this.x = x; this.y = y; } },
  };
  const context = {
    window, URL, URLSearchParams, location: { origin: 'https://example.test' },
    performance:{getEntriesByType:()=>[]},console:{warn(){}},
    setTimeout(fn, delay) {
      const id = ++timerId;
      timers.set(id, { fn, due: clock + delay });
      return id;
    },
    clearTimeout(id) { timers.delete(id); },
    document: {
      createElement: () => ({ remove() {} }),
      querySelector:()=>null,
      head: { append: script => scripts.push(script) },
    },
  };
  window.isSecureContext = true;
  window.AQER_GOOGLE_MAPS_WEB = { origin: 'https://example.test', browserKey: 'test_only_fake_maps_configuration' };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../dist/web-google-maps.js'), 'utf8'), context);
  const el = () => ({ isConnected: true, dataset:{}, classList: { add() {}, remove() {} }, replaceChildren() {} });
  return {
    scripts, window, el, api, maps, markers,
    advance(ms) {
      clock += ms;
      for (const [id, timer] of timers) {
        if (timer.due <= clock) { timers.delete(id); timer.fn(); }
      }
    },
    ready() {
      window.google = { maps: api };
      window.aqerGoogleMapsReady();
    },
  };
}

test('Google Maps accepts a legitimate SDK startup on a slower connection', async () => {
  const fixture = googleStartup();
  const map = fixture.window.AqerGoogleMaps.create(fixture.el());
  assert.equal(fixture.scripts.length, 1);
  fixture.advance(12204);
  assert.equal(typeof fixture.window.aqerGoogleMapsReady, 'function');
  fixture.ready();
  assert.equal((await map).provider, 'google');
});

test('Google Maps safely falls back if the SDK cannot load', async () => {
  const fixture = googleStartup();
  const map = fixture.window.AqerGoogleMaps.create(fixture.el());
  fixture.advance(20001);
  assert.equal(await map, null);
  const failed = googleStartup();
  const fastFallback = failed.window.AqerGoogleMaps.create(failed.el());
  failed.scripts[0].onerror();
  assert.equal(await fastFallback, null);
});

test('the existing Leaflet fallback is an explicit user option without changing Google as the default',async()=>{
  const fixture=googleStartup();let selected=0;
  const created=fixture.window.AqerGoogleMaps.create(fixture.el(),{catalog:true,onFailure:()=>selected++});
  fixture.ready();const map=await created;
  assert.equal(fixture.maps[0].mapTypeId,'roadmap');assert.equal(selected,0);
  map.useFallback();assert.equal(selected,1);
});

test('map diagnostics retain stage and provider status while discarding keys, queries and raw error text',()=>{
  const lines=[],element={isConnected:true,dataset:{}};
  const context={window:{},console:{warn:value=>lines.push(value)},URL,
    performance:{getEntriesByType:()=>[
      {name:'https://places.googleapis.com/$rpc/google.maps.places.v1.Places/AutocompletePlaces?key=synthetic-secret&input=private-search',responseStatus:403,duration:2810},
      {name:'https://tile.openstreetmap.org/13/5078/3741.png',responseStatus:0,duration:6500},
      {name:'https://private.example.test/files/customer-id',responseStatus:200,duration:50},
    ]}};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../dist/web-google-maps.js'),'utf8'),context);
  const data=context.window.AqerGoogleMaps.diagnostic(element,'places_autocomplete',{status:'REQUEST_DENIED',message:'private@example.test private-search synthetic-secret'});
  assert.equal(data.code,'REQUEST_DENIED');assert.equal(data.resources.length,2);
  assert.equal(data.resources[0].status,403);assert.equal(data.resources[1].path,'/[tile].png');
  const log=lines.join('')+element.dataset.mapDiagnostic;
  assert.doesNotMatch(log,/synthetic-secret|private-search|private@example|customer-id|5078/);
});

function placesFixture(reject=false) {
  const fixture=googleStartup(),query={value:'جامعة صنعاء'},button={},status={textContent:''};
  const results={children:[],replaceChildren(){this.children=[];},append(node){this.children.push(node);},get childElementCount(){return this.children.length;}};
  const nodes={'[data-place-query]':query,'[data-place-find]':button,'[data-place-status]':status,'[data-place-results]':results};
  const box={isConnected:true,hidden:true,dataset:{},querySelector:key=>nodes[key]};
  const moves=[];
  fixture.api.importLibrary=async()=>({AutocompleteSessionToken:class{},AutocompleteSuggestion:{fetchAutocompleteSuggestions:async()=>{
    if(reject)throw Object.assign(new Error('provider rejected synthetic request'),{code:7});
    return {suggestions:[{placePrediction:{text:'جامعة صنعاء، اليمن',toPlace:()=>({location:{lat:()=>15.37,lng:()=>44.19},fetchFields:async()=>{}})}}]};
  }}});
  fixture.window.AqerGoogleMaps.bindPlaces({querySelector:()=>box},{provider:'leaflet',setView:(coords,zoom)=>moves.push({coords,zoom})});
  return {...fixture,box,button,status,results,moves};
}

test('explicit Google Places search can center the existing Leaflet fallback without changing provider or filters',async()=>{
  const fixture=placesFixture();assert.equal(fixture.box.hidden,false);
  const request=fixture.button.onclick();fixture.ready();await request;
  assert.equal(fixture.results.children.length,1);
  await fixture.results.children[0].onclick();
  assert.equal(fixture.moves.length,1);assert.equal(fixture.moves[0].coords[0],15.37);assert.equal(fixture.moves[0].zoom,15);
  assert.match(fixture.status.textContent,/تم تحديد المكان/);
});

test('Places denial on the fallback retains manual map use and exposes only a classified diagnostic',async()=>{
  const fixture=placesFixture(true);const request=fixture.button.onclick();fixture.ready();await request;
  assert.equal(fixture.moves.length,0);assert.equal(fixture.results.children.length,0);assert.equal(fixture.button.disabled,false);
  const diagnostic=JSON.parse(fixture.box.dataset.mapDiagnostic);
  assert.equal(diagnostic.stage,'places_autocomplete');assert.equal(diagnostic.code,'PERMISSION_DENIED');
  assert.match(fixture.status.textContent,/يمكنك تحديد الموقع/);
});

test('the catalogue uses the Arabic road map, fractional zoom and distinct price and cluster markers', async () => {
  const fixture = googleStartup();
  const created = fixture.window.AqerGoogleMaps.create(fixture.el(), { catalog: true });
  assert.equal(new URL(fixture.scripts[0].src).searchParams.get('language'), 'ar');
  fixture.ready();
  const map = await created;
  assert.equal(fixture.maps[0].mapTypeId, 'roadmap');
  assert.equal(fixture.maps[0].isFractionalZoomEnabled, true);
  assert.equal(fixture.maps[0].gestureHandling, 'greedy');
  map.cluster([[15, 44]], '١', 'House', () => '', null, { text: 'بيع ٩ مليون', rent: false });
  map.cluster([[15, 44], [15, 45]], '٢', 'Cluster', () => '');
  assert.equal(fixture.markers[0].label.text, 'بيع ٩ مليون');
  assert.equal(fixture.markers[0].icon.fillColor, '#fff');
  assert.equal(fixture.markers[1].label.text, '٢');
  assert.equal(fixture.markers[1].icon.path, 'circle');
});

test('Leaflet exposes retry for stalled tiles, then recovers on a successful load', () => {
  const timers = new Map(), layers = [];
  let serial = 0;
  const feedback = { contains: () => false };
  const status = { textContent: '' };
  const retry = { addEventListener: (_, fn) => { retry.click = fn; } };
  const actions = { firstElementChild: retry, lastElementChild: {}, hidden: false };
  feedback.querySelector = selector => selector === '.web-actions' ? actions : status;
  const element = { prepend() {}, classList: { contains: () => true }, isConnected: true };
  const L = {
    DomEvent: { disableClickPropagation() {} },
    tileLayer() {
      const item = { on(events) { item.events = events; },
        addTo() { layers.push(item); item.events.loading(); },
        remove() { item.events.remove(); } };
      return item;
    },
  };
  const ctx = { window: { L }, document: { createElement: () => feedback },
    setTimeout: (fn, delay) => { const id = ++serial; timers.set(id, {fn, delay}); return id; },
    clearTimeout: id => timers.delete(id) };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../dist/explore.js'), 'utf8'), ctx);
  ctx.window.AqerExplore.mountBackground({ getContainer: () => element });
  assert.equal(actions.hidden, true);
  assert.equal(timers.size, 1);
  const delayed = [...timers.values()][0];
  assert.equal(delayed.delay, 15000);
  delayed.fn();
  assert.equal(actions.hidden, false);
  assert.match(status.textContent, /تعذّر/);
  layers[0].events.load();
  assert.equal(feedback.hidden, true);
  assert.equal(timers.size, 0);
  layers[0].events.loading();
  layers[0].events.tileerror();
  assert.equal(actions.hidden, false);
  retry.click();
  assert.equal(layers.length, 2);
  layers[0].events.load(); // an obsolete layer must not overwrite feedback
  assert.equal(feedback.hidden, false);
  layers[1].events.load();
  assert.equal(feedback.hidden, true);
  assert.equal(timers.size, 0);
});
