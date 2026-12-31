(() => {
  'use strict';

  const defaults = [15.75, 47.8];
  const point = ([lat, lng]) => ({ lat, lng });
  const pair = value => [value.lat(), value.lng()];
  const validPoint = value => Array.isArray(value) && value.length === 2
    && value.every(Number.isFinite) && Math.abs(value[0]) <= 90 && Math.abs(value[1]) <= 180;
  const fallbacks = new Set();
  const diagnostics = new WeakMap();
  let loading, unavailable = false;

  function diagnostic(element, stage, error) {
    const codes=['TIMEOUT','REQUEST_DENIED','PERMISSION_DENIED','INVALID_REQUEST','INVALID_ARGUMENT','OVER_QUERY_LIMIT',
      'RESOURCE_EXHAUSTED','UNAUTHENTICATED','SDK_NETWORK_ERROR','SDK_AUTH_FAILURE','SDK_UNAVAILABLE','ZERO_RESULTS','API_KEY_SERVICE_BLOCKED','API_KEY_HTTP_REFERRER_BLOCKED','SERVICE_DISABLED','UNKNOWN_ERROR'];
    const candidate=[error?.code,error?.status].find(value=>codes.includes(value));
    const matched=codes.find(code=>String(error?.message ?? '').includes(code));
    const http=[error?.status,error?.code].find(value=>Number.isInteger(value) && value>=400 && value<=599);
    const rpc={3:'INVALID_ARGUMENT',4:'TIMEOUT',7:'PERMISSION_DENIED',8:'RESOURCE_EXHAUSTED',16:'UNAUTHENTICATED'};
    const code=candidate ?? matched ?? rpc[error?.code] ?? (http ? 'HTTP_'+http : error?.name==='TypeError' ? 'NETWORK_OR_TYPE_ERROR' : 'UNCLASSIFIED');
    const field=['includedRegionCodes','language','region','sessionToken','input','fetchFields','location'].find(value=>String(error?.message ?? '').includes(value));
    const hosts=new Set(['maps.googleapis.com','places.googleapis.com','tile.openstreetmap.org']);
    const resources=(performance.getEntriesByType?.('resource') ?? []).flatMap(entry=>{
      try {
        const url=new URL(entry.name);
        return hosts.has(url.hostname) ? [{host:url.hostname,path:url.hostname==='tile.openstreetmap.org'?'/[tile].png':url.pathname,status:Number(entry.responseStatus)||0,duration_ms:Math.round((Number(entry.duration)||0)/100)*100}] : [];
      } catch { return []; }
    }).slice(-5);
    // Never log query strings, key values, search text, coordinates or raw errors.
    const result={stage,code,...(field?{field}:{}),resources};
    if (element?.isConnected) {
      const history=[...(diagnostics.get(element) ?? []),result].slice(-6);
      diagnostics.set(element,history);
      element.dataset.mapDiagnostic=JSON.stringify(result);
      element.dataset.mapDiagnostics=JSON.stringify(history);
    }
    console.warn('[AQARI_MAP_DIAGNOSTIC] '+JSON.stringify(result));
    return result;
  }

  function configuration() {
    const config = window.AQER_GOOGLE_MAPS_WEB ?? {
      origin: document.querySelector('meta[name="aqer-maps-origin"]')?.content,
      browserKey: document.querySelector('meta[name="aqer-maps-browser-key"]')?.content,
    };
    return config?.origin === location.origin && window.isSecureContext
      && typeof config.browserKey === 'string' && /^[A-Za-z0-9_-]{20,100}$/.test(config.browserKey) ? config : null;
  }

  function load() {
    const config = configuration();
    if (!config || unavailable) return Promise.resolve(null);
    if (!loading) loading = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      const url = new URL('https://maps.googleapis.com/maps/api/js');
      url.search = new URLSearchParams({ key: config.browserKey, v: 'quarterly', loading: 'async',
        callback: 'aqerGoogleMapsReady', auth_referrer_policy: 'origin', language: 'ar', region: 'YE' });
      const finish = (ready, code='SDK_UNAVAILABLE') => {
        clearTimeout(timeout);
        delete window.aqerGoogleMapsReady;
        if (ready && !unavailable && window.google?.maps?.importLibrary) resolve(window.google.maps);
        else {
          script.remove();
          const error=Object.assign(new Error('Google Maps unavailable'),{code});
          diagnostic(document.querySelector('#property-map'),'maps_sdk',error);
          reject(error);
        }
      };
      // The initial Maps SDK is fetched over the visitor's connection. Allow
      // a bounded slower startup before falling back to Leaflet.
      const timeout = setTimeout(() => finish(false,'TIMEOUT'), 20000);
      window.aqerGoogleMapsReady = () => finish(true);
      window.gm_authFailure = () => {
        unavailable = true;
        finish(false,'SDK_AUTH_FAILURE');
        for (const fallback of [...fallbacks]) fallback('SDK_AUTH_FAILURE');
      };
      script.src = url.href;
      script.referrerPolicy = 'strict-origin';
      script.onerror = () => finish(false,'SDK_NETWORK_ERROR');
      document.head.append(script);
    }).catch(() => { unavailable = true; return null; });
    return loading;
  }

  function deadline(request, milliseconds) {
    let timer;
    return Promise.race([request, new Promise((_, reject) => {
      timer = setTimeout(() => reject(Object.assign(new Error('Google Maps request timed out'),{code:'TIMEOUT'})), milliseconds);
    })]).finally(() => clearTimeout(timer));
  }

  function markerOptions(api, count, price) {
    if (!price) return {
      label: { text: count, color: '#fff' },
      icon: { path: api.SymbolPath.CIRCLE, scale: 17, fillColor: '#087c7c',
        fillOpacity: 1, strokeColor: '#fff', strokeWeight: 2 },
    };
    const width = Math.max(67, price.text.length * 8 + 16);
    const middle = width / 2;
    const color = price.rent ? '#294f82' : '#087c7c';
    return {
      label: { text: price.text, color, fontSize: '13px', fontWeight: '600' },
      icon: {
        path: `M7 0H${width - 7}Q${width} 0 ${width} 7V17Q${width} 24 ${width - 7} 24H${middle + 5}L${middle} 29L${middle - 5} 24H7Q0 24 0 17V7Q0 0 7 0Z`,
        anchor: new api.Point(middle, 29), labelOrigin: new api.Point(middle, 12),
        scale: 1, fillColor: '#fff', fillOpacity: 1, strokeColor: color, strokeWeight: 2,
      },
    };
  }

  async function create(element, { onFailure, picker = false, catalog = false } = {}) {
    const api = await load();
    if (!api || !element.isConnected) return null;
    try {
      const [{ Map, InfoWindow, Polyline, Polygon }, { Marker }] = await deadline(
        Promise.all([api.importLibrary('maps'), api.importLibrary('marker')]), 6500);
      if (!element.isConnected || unavailable) return null;
      const surface = document.createElement('div');
      surface.className = 'aqer-google-map';
      element.classList.add('aqer-google-container');
      element.replaceChildren(surface);
      const map = new Map(surface, { center: point(defaults), zoom: 6, minZoom: 5, maxZoom: picker ? 19 : 18,
        mapTypeControl: false, streetViewControl: false, fullscreenControl: false, clickableIcons: false,
        mapTypeId: 'roadmap', gestureHandling: catalog ? 'greedy' : 'cooperative',
        ...(catalog ? { isFractionalZoomEnabled: true, zoomControlOptions: { position: api.ControlPosition.RIGHT_CENTER } } : {}) });
      const popup = new InfoWindow({ maxWidth: 310, disableAutoPan: true });
      const markers = [];
      const listeners = [];
      let pin, outline, zoomLimit, removed = false;
      const on = (event, callback) => listeners.push(map.addListener(event, callback));
      const stopWatch = () => { clearTimeout(timeout); fallbacks.delete(fail); };
      const fail = code => { if (!removed) { diagnostic(element,'google_tiles',{code}); stopWatch(); onFailure?.(); } };
      const timeout = setTimeout(()=>fail('TIMEOUT'), 9000);
      fallbacks.add(fail);
      on('tilesloaded', () => clearTimeout(timeout));
      on('idle', () => {
        if (zoomLimit != null && map.getZoom() > zoomLimit) map.setZoom(zoomLimit);
        zoomLimit = null;
      });
      return {
        provider: 'google',
        getCenter: () => ({ lat: map.getCenter()?.lat() ?? defaults[0], lng: map.getCenter()?.lng() ?? defaults[1] }),
        getZoom: () => map.getZoom(),
        getBounds: () => {
          const bounds = map.getBounds();
          return bounds && { getSouth: () => bounds.getSouthWest().lat(), getWest: () => bounds.getSouthWest().lng(),
            getNorth: () => bounds.getNorthEast().lat(), getEast: () => bounds.getNorthEast().lng() };
        },
        setView(coords, zoom) { map.setCenter(point(Array.isArray(coords) ? coords : [coords.lat, coords.lng])); map.setZoom(zoom); },
        setLayer(layer) { map.setMapTypeId(layer); },
        useFallback: onFailure ? () => { if (!removed) onFailure(); } : undefined,
        fitBounds(coords, { padding = [20, 20], maxZoom } = {}) {
          const latitudes = coords.map(value => value[0]);
          const longitudes = coords.map(value => value[1]);
          const wrap = value => value > 180 ? value - 360 : value < -180 ? value + 360 : value;
          zoomLimit = maxZoom;
          map.fitBounds({ south: Math.min(...latitudes), north: Math.max(...latitudes),
            west: wrap(Math.min(...longitudes)), east: wrap(Math.max(...longitudes)) }, padding[0]);
        },
        project(coords) {
          const projection = map.getProjection()?.fromLatLngToPoint(new api.LatLng(...coords, true));
          const scale = 2 ** map.getZoom();
          return projection ? { x: projection.x * scale, y: projection.y * scale } : { x: coords[1] * scale, y: coords[0] * scale };
        },
        clearPins() {
          popup.close();
          for (const marker of markers.splice(0)) {
            api.event.clearInstanceListeners(marker);
            marker.setMap(null);
          }
        },
        cluster(coords, count, label, contents, expand, price) {
          const center = [0, 1].map(index => {
            const values = coords.map(value => value[index]);
            return (Math.max(...values) + Math.min(...values)) / 2;
          });
          const marker = new Marker({ map, position: point(center), title: label, ...markerOptions(api, count, price) });
          markers.push(marker);
          marker.addListener('click', expand || (() => {
            popup.setContent(contents());
            popup.open({ map, anchor: marker });
          }));
        },
        setPoint(coords, color) {
          pin?.setMap(null);
          // This overlay stays in the client. Only the rounded browsing camera
          // is centred on a geolocation selection.
          pin = new Marker({ map, position: point(coords), clickable: false,
            icon: { path: api.SymbolPath.CIRCLE, scale: 7, fillColor: color,
              fillOpacity: 1, strokeColor: '#fff', strokeWeight: 2 } });
        },
        setArea(corners) {
          outline?.setMap(null);
          if (!corners.length) return;
          const stroke = { map, strokeColor: '#087c7c', strokeWeight: 3, clickable: false };
          outline = corners.length >= 3
            ? new Polygon({ ...stroke, paths: corners.map(point), fillColor: '#087c7c', fillOpacity: 0.16 })
            : new Polyline({ ...stroke, path: corners.map(point) });
        },
        onMove(start, end) { on('bounds_changed', start); on('idle', end); },
        onClick(callback) { on('click', event => { if (event.latLng) callback(pair(event.latLng)); }); },
        invalidateSize() { api.event.trigger(map, 'resize'); },
        remove() {
          removed = true;
          stopWatch();
          this.clearPins();
          pin?.setMap(null);
          outline?.setMap(null);
          listeners.forEach(listener => listener.remove());
          api.event.clearInstanceListeners(map);
          element.classList.remove('aqer-google-container');
          surface.remove();
        },
      };
    } catch (error) {
      diagnostic(element,'maps_library',error);
      element.classList.remove('aqer-google-container');
      element.replaceChildren();
      return null;
    }
  }

  function placesMarkup() {
    return configuration() ? `<div class="map-places" data-map-places hidden>
      <label>ابحث عن مكان<input type="search" data-place-query maxlength="120" autocomplete="off"></label>
      <button type="button" class="secondary" data-place-find>ابحث في Google Maps</button>
      <p role="status" data-place-status></p><div class="web-actions" data-place-results></div>
    </div>` : '';
  }

  function bindPlaces(root, map, select) {
    const box = root.querySelector('[data-map-places]');
    // Places is an explicit Google request, independent of the rendering engine.
    // Its reviewed coordinates can also center the existing Leaflet fallback.
    if (!box) return () => {};
    const query = box.querySelector('[data-place-query]');
    const button = box.querySelector('[data-place-find]');
    const status = box.querySelector('[data-place-status]');
    const results = box.querySelector('[data-place-results]');
    let epoch = 0, sessionToken;
    const current = value => value === epoch && box.isConnected;
    const reset = () => { epoch++; results.replaceChildren(); status.textContent = ''; button.disabled = false; };
    box.hidden = false;
    query.oninput = reset;
    query.onkeydown = event => {
      if (event.key === 'Enter') { event.preventDefault(); button.click(); }
    };
    button.onclick = async () => {
      const input = query.value.trim();
      if (input.length < 3) { status.textContent = 'أدخل ثلاثة أحرف على الأقل.'; return; }
      const revision = ++epoch;
      results.replaceChildren();
      status.textContent = 'جارٍ البحث عن أماكن…';
      button.disabled = true;
      let stage='places_library';
      try {
        const { AutocompleteSessionToken, AutocompleteSuggestion } = await deadline((await load()).importLibrary('places'), 6000);
        if (!current(revision)) return;
        sessionToken ??= new AutocompleteSessionToken();
        stage='places_autocomplete';
        const { suggestions } = await deadline(AutocompleteSuggestion.fetchAutocompleteSuggestions({
          input, includedRegionCodes: ['ye'], language: 'ar', sessionToken,
        }), 6500);
        if (!current(revision)) return;
        for (const { placePrediction: prediction } of suggestions.slice(0, 5)) {
          if (!prediction?.text) continue;
          const result = document.createElement('button');
          result.type = 'button';
          result.className = 'secondary';
          result.textContent = String(prediction.text);
          result.onclick = async () => {
            const selection = ++epoch;
            results.replaceChildren();
            sessionToken = undefined;
            status.textContent = 'جارٍ تحديد المكان…';
            const place = prediction.toPlace();
            try {
              await deadline(place.fetchFields({ fields: ['location'] }), 6500);
              if (!current(selection)) return;
              const coordinates = place.location && pair(place.location);
              if (!validPoint(coordinates)) throw new Error('Invalid location');
              map.setView(coordinates, 15);
              select?.(coordinates);
              status.textContent = 'تم تحديد المكان على الخريطة.';
            } catch (error) {
              if (current(selection)) {
                diagnostic(box,'places_details',error);
                status.textContent = 'تعذّر تحديد المكان. اختر نقطة من الخريطة.';
              }
            }
          };
          results.append(result);
        }
        status.textContent = results.childElementCount ? '' : 'لا توجد أماكن مطابقة. جرّب اسمًا آخر أو حرّك الخريطة.';
      } catch (error) {
        if (current(revision)) {
          diagnostic(box,stage,error);
          status.textContent = 'تعذّر البحث في الأماكن. يمكنك تحديد الموقع على الخريطة.';
        }
      } finally {
        if (current(revision)) button.disabled = false;
      }
    };
    return () => {
      reset();
      sessionToken = undefined;
      box.hidden = true;
      query.oninput = query.onkeydown = button.onclick = null;
    };
  }

  window.AqerGoogleMaps = Object.freeze({ create, placesMarkup, bindPlaces, diagnostic });
})();
