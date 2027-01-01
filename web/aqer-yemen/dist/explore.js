(() => {
  'use strict';

  // Locations describe neighborhoods for the sample catalog. They are not property addresses.
  const locations = {
    'صنعاء': { 'بيت بوس': [15.282, 44.211], 'حدة': [15.326, 44.180], 'السنينة': [15.366, 44.174], 'السبعين': [15.325, 44.214] },
    'إب': { 'الحي الأول': [13.975, 44.182], 'الحي الرابع': [13.966, 44.179], 'الحي الخامس': [13.988, 44.169], 'الحي السادس': [13.997, 44.195] },
    'ذمار': { 'الحي الثاني': [14.546, 44.389], 'الحي الثالث': [14.539, 44.396], 'الحي السادس': [14.569, 44.410], 'الحي الثامن': [14.551, 44.416] },
  };
  const projects = [
    { id: 'hadda-residences', name: 'مساكن حدة', city: 'صنعاء', district: 'حدة', stage: 'قيد الإنشاء',
      photo: 'assets/photos/apartment.jpg', about: 'مشروع سكني تجريبي يضم شققًا عائلية ومساحات مشتركة.', listings: ['sanaa-apartment', 'sanaa-house'] },
    { id: 'beit-baws-homes', name: 'منازل بيت بوس', city: 'صنعاء', district: 'بيت بوس', stage: 'قريبًا',
      photo: 'assets/photos/villa.jpg', about: 'معاينة لمشروع فلل سكنية بحدائق ومواقف سيارات.', listings: ['sanaa-villa'] },
    { id: 'ibb-center', name: 'مركز إب العقاري', city: 'إب', district: 'الحي الرابع', stage: 'جاهز',
      photo: 'assets/photos/building.jpg', about: 'نموذج لمشروع يضم وحدات سكنية وتجارية بالقرب من الخدمات.', listings: ['ibb-building', 'ibb-apartment'] },
  ];

  let activeMap, savedCamera, leafletRequest;
  const number = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const esc = value => window.aqUI.esc(value);
  const icon = (name, size) => window.aqIcon(name, size);

  function listingLink(item) {
    return `<a class="explore-result" data-detail="${esc(item.id)}" href="#property/${esc(encodeURIComponent(item.id))}">
      <img src="${esc(item.photo)}" alt="" width="76" height="60" loading="lazy">
      <span><strong>${esc(item.title)}</strong><small>${esc(item.city)}، ${esc(item.district)}</small></span>
      <span class="explore-result-price"><bdi>${window.aqUI.price(item)}</bdi><small>ريال${item.purpose === 'إيجار' ? ' شهريًا' : ''}</small></span>
    </a>`;
  }

  function mapScreen(rows, fields) {
    const list = rows.map(listingLink).join('');
    const count = rows.length ? `${number.format(rows.length)} عقار` : 'لا توجد نتائج';
    return `<section class="explore-page">
      <form id="map-filters" class="explore-filters" aria-label="تصفية عقارات الخريطة">${fields}</form>
      <p class="explore-note">المواقع تقريبية على مستوى الحي. العقارات تجريبية.</p>
      <div class="map-layout">
        <div class="explore-map" id="property-map" aria-label="خريطة الأحياء" ${rows.length ? '' : 'hidden'}></div>
        <div class="map-results" aria-label="العقارات على الخريطة"><h2>${count}</h2>
          ${list || '<p>غيّر المحافظة أو خيارات التصفية لعرض عقارات أخرى.</p>'}
        </div>
      </div>
    </section>`;
  }

  function disposeMap(forgetCamera = false) {
    if (activeMap) {
      savedCamera = { key: activeMap.key, center: activeMap.map.getCenter(), zoom: activeMap.map.getZoom() };
      activeMap.cleanup?.();
      activeMap.map.remove();
      activeMap = undefined;
    }
    if (forgetCamera) savedCamera = undefined;
  }

  function loadLeaflet() {
    if (window.L) return Promise.resolve(window.L);
    if (!leafletRequest) {
      if (!document.getElementById('leaflet-style')) {
        const style = document.createElement('link');
        style.id = 'leaflet-style';
        style.rel = 'stylesheet';
        style.href = 'vendor/leaflet/leaflet.css';
        document.head.append(style);
      }
      leafletRequest = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'vendor/leaflet/leaflet.js';
        script.onload = () => {
          if (window.L) resolve(window.L);
          else { script.remove(); reject(new Error('Leaflet failed to initialize')); }
        };
        script.onerror = () => { script.remove(); reject(new Error('Leaflet failed to load')); };
        document.head.append(script);
      }).catch(error => { leafletRequest = undefined; throw error; });
    }
    return leafletRequest;
  }

  function mapFeedback(element, retry, showList) {
    const feedback = document.createElement('div');
    feedback.className = 'map-feedback';
    feedback.innerHTML = '<p role="status" aria-atomic="true"></p>'
      + '<div class="web-actions" hidden><button type="button" class="secondary">إعادة المحاولة</button>'
      + (showList ? '<button type="button" class="secondary">عرض القائمة</button>' : '') + '</div>';
    element.prepend(feedback);
    if (element.classList.contains('leaflet-container')) window.L.DomEvent.disableClickPropagation(feedback);
    const status = feedback.querySelector('[role="status"]');
    const actions = feedback.querySelector('.web-actions');
    actions.firstElementChild.addEventListener('click', retry);
    if (showList) actions.lastElementChild.addEventListener('click', showList);
    return (message, canRetry = false) => {
      const hadFocus = feedback.contains(document.activeElement);
      feedback.hidden = !message;
      actions.hidden = !canRetry;
      status.textContent = message;
      if (hadFocus && !canRetry) element.focus({ preventScroll: true });
    };
  }

  function mountBackground(map, { maxZoom = 18, showList } = {}) {
    const element = map.getContainer();
    let background, timer;
    const announce = mapFeedback(element, load, showList);
    const stopWaiting = () => { clearTimeout(timer); timer = undefined; };
    function load() {
      stopWaiting();
      background?.remove();
      let failed = false;
      const layer = window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        referrerPolicy: 'strict-origin-when-cross-origin',
      });
      background = layer;
      const current = () => background === layer && element.isConnected;
      const showFailure = () => {
        if (current()) announce('تعذّر تحميل خلفية الخريطة بالكامل.', true);
      };
      const loading = () => {
        if (!current()) return;
        failed = false;
        stopWaiting();
        announce('جارٍ تحميل خلفية الخريطة…');
        // A stalled tile request must not hide the list and retry choices.
        // Keep pending tiles alive so a late successful load can recover.
        timer = setTimeout(showFailure, 15000);
      };
      layer.on({
        loading,
        tileerror: () => {
          const firstFailure=!failed;
          failed = true;
          if (firstFailure) window.AqerGoogleMaps?.diagnostic?.(element,'osm_tile',null);
          showFailure();
        },
        load: () => {
          if (current()) {
            stopWaiting();
            announce(failed ? 'تعذّر تحميل خلفية الخريطة بالكامل.' : '', failed);
          }
        },
        remove: () => { if (background === layer) stopWaiting(); },
      });
      loading();
      layer.addTo(map);
    }
    load();
  }

  function mountMap(rows, options = {}) {
    const element = document.getElementById('property-map');
    if (!element || (!rows.length && !options.loadViewport) || activeMap?.element === element || element.dataset.mapLoading) return;
    const draw = leaflet => options.loadViewport
      ? drawViewportMap(element, options, leaflet) : drawMap(element, rows, options, leaflet);
    if (window.L && !options.loadViewport) { draw(window.L); return; }
    element.dataset.mapLoading = 'true';
    element.replaceChildren();
    const announce = mapFeedback(element, () => mountMap(rows, options), options.showList);
    announce('جارٍ تحميل الخريطة…');
    mount().catch(() => {
      if (element.isConnected) {
        element.replaceChildren();
        mapFeedback(element, () => mountMap(rows, options), options.showList)('تعذّر تحميل الخريطة الآن.', true);
        options.onUnavailable?.();
      }
    }).finally(() => { delete element.dataset.mapLoading; });

    async function mount() {
      if (options.loadViewport) {
        const map = await createInteractiveMap(element, {
          showList: options.showList, fallbackOnly: options.fallbackOnly,
          catalog: Boolean(options.catalog),
          onFailure: () => {
            if (!element.isConnected || activeMap?.element !== element) return;
            disposeMap();
            mountMap(rows, { ...options, fallbackOnly: true });
          },
        });
        if (map) drawViewportMap(element, options, map);
        return;
      }
      const leaflet = await loadLeaflet();
      if (!element.isConnected) return;
      element.replaceChildren();
      draw(leaflet);
    }
  }

  async function createInteractiveMap(element, options = {}) {
    const google = !options.fallbackOnly && await window.AqerGoogleMaps?.create(element, options);
    if (google) return google;
    const leaflet = await loadLeaflet();
    if (!element.isConnected) return null;
    element.replaceChildren();
    const maxZoom = options.picker ? 19 : 18;
    const map = leaflet.map(element, { scrollWheelZoom: false, minZoom: 5, maxZoom, zoomSnap: options.catalog ? 0.5 : 1 });
    const pins = leaflet.layerGroup().addTo(map);
    let outline, pin, initialized = false;

    function background() {
      if (initialized) return;
      initialized = true;
      mountBackground(map, { showList: options.showList, maxZoom });
    }

    return {
      provider: 'leaflet',
      getCenter: () => map.getCenter(),
      getZoom: () => map.getZoom(),
      getBounds: () => map.getBounds(),
      project: coords => map.project(coords),
      setView(coords, zoom) { map.setView(coords, zoom); background(); },
      fitBounds(coords, options) { map.fitBounds(coords, options); background(); },
      clearPins: () => pins.clearLayers(),
      cluster(coords, count, label, contents, expand, price) {
        const width = price ? Math.max(67, price.text.length * 8 + 16) : 38;
        const labelIcon = price
          ? leaflet.divIcon({ className: 'aq-map-price' + (price.rent ? ' aq-map-price-rent' : ''),
            html: esc(price.text), iconSize: [width, 26], iconAnchor: [width / 2, 31] })
          : leaflet.divIcon({ className: 'aq-map-marker', html: count, iconSize: [38, 38] });
        const marker = leaflet.marker(leaflet.latLngBounds(coords).getCenter(), { icon: labelIcon, title: label, alt: label })
          .addTo(pins);
        if (expand) marker.on('click', expand);
        else marker.bindPopup(contents(), { maxWidth: 310, autoPan: false });
      },
      setPoint(coords, color) {
        pin?.remove();
        pin = leaflet.circleMarker(coords, { radius: 7, weight: 2, color: '#fff', fillColor: color,
          fillOpacity: 1, interactive: false }).addTo(map);
      },
      setArea(corners) {
        outline?.remove();
        if (corners.length) outline = (corners.length >= 3 ? leaflet.polygon : leaflet.polyline)(
          corners, { color: '#087c7c', interactive: false }).addTo(map);
      },
      onMove(start, end) { map.on('movestart', start); map.on('moveend', end); },
      onClick(callback) { map.on('click', ({ latlng }) => callback([latlng.lat, latlng.lng])); },
      invalidateSize: () => map.invalidateSize(),
      remove: () => map.remove(),
    };
  }

  function drawMap(element, rows, options, leaflet) {
    const locate = options.locate || (item => locations[item.city]?.[item.district]);
    const caption = options.caption || (item => item.district);
    const link = options.link || listingLink;

    const map = leaflet.map(element, { scrollWheelZoom: false, minZoom: 5, maxZoom: 18 });

    const neighborhoods = new Map();
    for (const item of rows) {
      const point = locate(item);
      if (!point) continue;
      const key = point.join(',');
      if (!neighborhoods.has(key)) neighborhoods.set(key, { point, items: [] });
      neighborhoods.get(key).items.push(item);
    }
    const positions = [];
    for (const {point, items} of neighborhoods.values()) {
      positions.push(point);
      const place = caption(items[0]);
      const label = `${place} · ${number.format(items.length)} عقار`;
      const labelIcon = leaflet.divIcon({
        className: 'aq-map-marker', html: number.format(items.length), iconSize: [38, 38],
      });
      leaflet.marker(point, { icon: labelIcon, title: label, alt: label })
        .bindPopup(`<div dir="rtl" class="map-popup"><strong>${esc(place)}</strong>${items.map(link).join('')}</div>`, { maxWidth: 310, autoPan: true })
        .addTo(map);
    }

    const key = (options.catalog || 'demo') + ':' + rows.map(item => item.id).sort().join('|');
    if (savedCamera?.key === key) {
      map.setView(savedCamera.center, savedCamera.zoom);
    } else if (positions.length > 1) {
      map.fitBounds(positions, { padding: [30, 30], maxZoom: 13 });
    } else {
      map.setView(positions[0] ?? [15.75, 47.8], positions.length ? 13 : 6);
    }
    activeMap = { map, key, element };
    mountBackground(map, { showList: options.showList });
  }

  function viewportBounds(bounds) {
    const west = bounds.getWest(), east = bounds.getEast();
    const wrap = longitude => ((longitude + 180) % 360 + 360) % 360 - 180;
    // Round outwards to avoid clipping a listing on a visible edge.
    const floor = value => Math.floor(value * 1e5) / 1e5;
    const ceil = value => Math.ceil(value * 1e5) / 1e5;
    return {
      south: floor(Math.max(-90, bounds.getSouth())), north: ceil(Math.min(90, bounds.getNorth())),
      west: east - west >= 360 ? -180 : floor(wrap(west)), east: east - west >= 360 ? 180 : ceil(wrap(east)),
    };
  }

  function viewportLoader(load, { loading, loaded, failed }, delay = 250) {
    let current, timer, appliedBounds;
    function cancel() {
      clearTimeout(timer);
      current?.controller.abort();
      current = undefined;
    }
    function schedule(bounds, page = 1, force = false) {
      const boundsKey = JSON.stringify(bounds);
      const key = JSON.stringify([boundsKey, page]);
      if (!force && ((page === 1 && boundsKey === appliedBounds) || key === current?.key)) return false;
      cancel();
      const task = current = { key, controller: new AbortController() };
      timer = setTimeout(async () => {
        if (page === 1) appliedBounds = undefined;
        loading(page);
        try {
          const result = await load(bounds, page, task.controller.signal);
          if (current !== task) return;
          appliedBounds = boundsKey;
          loaded(result, page);
        } catch (error) {
          if (current === task) failed(error, page);
        } finally {
          if (current === task) current = undefined;
        }
      }, delay);
      return true;
    }
    return { schedule, cancel };
  }

  function clusterViewport(items, project, centerLongitude, zoom) {
    const grouped = new Map();
    for (const item of items) {
      if (!item.location) continue;
      const [lat, lon] = item.location;
      const point = [lat, lon + 360 * Math.round((centerLongitude - lon) / 360)];
      const pixel = project(point);
      const key = zoom >= 18 ? point.join(',') : Math.floor(pixel.x / 58) + ':' + Math.floor(pixel.y / 58);
      if (!grouped.has(key)) grouped.set(key, { points: [], items: [] });
      const cluster = grouped.get(key);
      cluster.items.push(item);
      cluster.points.push(point);
    }
    return grouped.values();
  }

  function closedArea(corners) {
    if (corners.length < 3 || corners.length > 80) return null;
    const ring = corners.map(([lat, lon]) => [Number(lon.toFixed(6)), Number(lat.toFixed(6))]);
    if (new Set(ring.map(point => point.join(','))).size !== ring.length) return null;
    const [x0, y0] = ring[0];
    ring.push(ring[0]);
    const area = ring.slice(1).reduce((sum, [x, y], i) => {
      const [a, b] = ring[i];
      return sum + (a - x0) * (y - y0) - (b - y0) * (x - x0);
    }, 0);
    return Math.abs(area) > 1e-12 ? ring : null;
  }

  function drawViewportMap(element, options, map) {
    if (savedCamera?.key === options.catalog) {
      map.setView(savedCamera.center, savedCamera.zoom);
    } else if (options.initialBounds) {
      const [south, west, north, east] = options.initialBounds;
      map.fitBounds([[south, west], [north, east < west ? east + 360 : east]], { maxZoom: 14, padding: [22, 22] });
    } else if (options.initialCenter) {
      map.setView(options.initialCenter, options.initialZoom);
    } else {
      map.fitBounds([[12.1, 42.4], [19.1, 54.7]], { maxZoom: 7 });
    }
    let rows = [], visibleBounds, total, nextPage = 0, retryPage = 1, locating = false;
    let live = true;

    function drawPins() {
      map.clearPins();
      for (const { points, items } of clusterViewport(rows, point => map.project(point), map.getCenter().lng, map.getZoom())) {
        const caption = options.caption(items[0]);
        const label = items.length === 1 ? items[0].title : `${number.format(items.length)} عقار`;
        const price = items.length === 1 && options.markerPrice ? options.markerPrice(items[0]) : undefined;
        const expand = map.getZoom() < 18 && points.some(point => point[0] !== points[0][0] || point[1] !== points[0][1])
          ? () => map.fitBounds(points, { maxZoom: 18, padding: [42, 42] }) : null;
        map.cluster(points, number.format(items.length), label,
          () => `<div dir="rtl" class="map-popup"><strong>${esc(caption)}</strong>${items.map(options.link).join('')}</div>`, expand, price);
      }
    }

    const loader = viewportLoader(options.loadViewport, {
      loading(page) {
        retryPage = page;
        if (page === 1) { rows = []; nextPage = 0; map.clearPins(); }
        options.onRows({ rows, loading: true });
      },
      loaded(data, page) {
        rows = page === 1 ? data.rows : [...new Map([...rows, ...data.rows].map(item => [item.id, item])).values()];
        nextPage = page < data.lastPage ? page + 1 : 0;
        total = data.total;
        drawPins();
        options.onRows({ rows, total, more: nextPage > 0 });
      },
      failed() {
        options.onRows({ rows, failed: true });
      },
    });
    function moveEnded() {
      const bounds = map.getBounds();
      if (!bounds) return;
      visibleBounds = viewportBounds(bounds);
      if (!loader.schedule(visibleBounds) && nextPage) options.onRows({ rows, total, more: true });
    }
    const more = () => { if (nextPage) loader.schedule(visibleBounds, nextPage); };
    const retry = () => loader.schedule(visibleBounds, retryPage, true);
    function locate() {
      if (!window.isSecureContext || !navigator.geolocation) {
        options.onLocation('تحديد الموقع يحتاج متصفحًا واتصالًا آمنًا يدعمان هذه الميزة.');
        return;
      }
      if (locating) return;
      locating = true;
      options.onLocation('جارٍ تحديد موقعك…');
      navigator.geolocation.getCurrentPosition(({ coords }) => {
        if (!live) return;
        locating = false;
        const point = [coords.latitude, coords.longitude];
        if (!point.every(Number.isFinite)) {
          options.onLocation('تعذّر تحديد موقعك. يمكنك تحريك الخريطة يدويًا.');
          return;
        }
        map.setPoint(point, '#1565c0');
        // The exact location stays on the device. Inventory receives a
        // viewport centred on a rounded position, never a GPS point.
        map.setView(point.map(value => Number(value.toFixed(2))), 13);
        options.onLocation('');
      }, error => {
        if (!live) return;
        locating = false;
        options.onLocation(error.code === 1 ? 'لم تسمح بتحديد الموقع. يمكنك تحريك الخريطة يدويًا.'
          : 'تعذّر تحديد موقعك. يمكنك تحريك الخريطة يدويًا.');
      }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 0 });
    }

    options.controls.more.addEventListener('click', more);
    options.controls.retry.addEventListener('click', retry);
    options.controls.location.addEventListener('click', locate);
    map.onMove(loader.cancel, moveEnded);
    const unbindTools = options.bindTools?.(map);
    activeMap = { map, key: options.catalog, element, cleanup() {
      live = false;
      unbindTools?.();
      loader.cancel();
      options.controls.more.removeEventListener('click', more);
      options.controls.retry.removeEventListener('click', retry);
      options.controls.location.removeEventListener('click', locate);
    } };
    moveEnded();
  }

  function projectList(city, stage, fields) {
    const cards = projects.filter(project => (!city || project.city === city) && (!stage || project.stage === stage))
      .map(project => `<a class="project-card" href="#project/${project.id}" data-project="${project.id}">
        <div class="project-photo"><img src="${esc(project.photo)}" alt="" width="400" height="210" loading="lazy"><span>${esc(project.stage)}</span></div>
        <div class="project-summary"><h2>${esc(project.name)}</h2><p>${icon('pin', 17)} ${esc(project.city)}، ${esc(project.district)}</p></div>
      </a>`).join('');
    return `<section class="explore-page"><form id="project-filters" class="explore-filters" aria-label="تصفية المشاريع">${fields}</form>
      <p class="explore-note">مشاريع افتراضية لتجربة التصفح.</p>
      ${cards ? `<div class="project-grid">${cards}</div>` : '<p class="explore-empty">لا توجد مشاريع مطابقة لهذه الخيارات.</p>'}</section>`;
  }

  function showProject(id) {
    const project = projects.find(item => item.id === id);
    if (!project) return;
    const related = window.AqerData.filter(item => project.listings.includes(item.id));
    window.aqUI.open(project.name, `<article class="project-detail">
      <img class="project-detail-photo" src="${esc(project.photo)}" alt="">
      <p class="project-meta"><span>${esc(project.stage)}</span>${icon('pin', 18)} ${esc(project.city)}، ${esc(project.district)}</p>
      <p>${esc(project.about)}</p><h3>عقارات في المنطقة</h3><div class="related-list">${related.map(listingLink).join('')}</div>
    </article>`, { wide: true, screen: true });
  }

  window.AqerExplore = {
    mapScreen, mountMap, disposeMap, loadLeaflet, mountBackground, listingLink, projectList, showProject,
    viewportBounds, viewportLoader, clusterViewport, createInteractiveMap, closedArea,
    hasProject: id => projects.some(item => item.id === id),
  };
})();
