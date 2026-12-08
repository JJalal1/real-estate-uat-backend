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
  const number = new Intl.NumberFormat('ar-YE');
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

  function disposeMap() {
    if (!activeMap) return;
    savedCamera = { key: activeMap.key, center: activeMap.map.getCenter(), zoom: activeMap.map.getZoom() };
    activeMap.map.remove();
    activeMap = undefined;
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
        script.onload = () => window.L ? resolve(window.L) : reject(new Error('Leaflet failed to initialize'));
        script.onerror = () => { script.remove(); reject(new Error('Leaflet failed to load')); };
        document.head.append(script);
      }).catch(error => { leafletRequest = undefined; throw error; });
    }
    return leafletRequest;
  }

  function mountMap(rows, options = {}) {
    const element = document.getElementById('property-map');
    if (!element || !rows.length || activeMap?.element === element || element.dataset.mapLoading) return;
    if (window.L) { drawMap(element, rows, options, window.L); return; }
    element.dataset.mapLoading = 'true';
    element.textContent = 'جارٍ تحميل الخريطة…';
    loadLeaflet().then(leaflet => {
      if (!element.isConnected) return;
      element.textContent = '';
      drawMap(element, rows, options, leaflet);
    }).catch(() => {
      if (element.isConnected) element.textContent = 'الخريطة غير متاحة حاليًا. يمكنك تصفّح قائمة العقارات.';
    }).finally(() => { delete element.dataset.mapLoading; });
  }

  function drawMap(element, rows, options, leaflet) {
    const locate = options.locate || (item => locations[item.city]?.[item.district]);
    const caption = options.caption || (item => item.district);
    const link = options.link || listingLink;

    const map = leaflet.map(element, { scrollWheelZoom: false, minZoom: 5, maxZoom: 18 });
    leaflet.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 18,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
      referrerPolicy: 'strict-origin-when-cross-origin',
    }).addTo(map);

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
    mapScreen, mountMap, disposeMap, loadLeaflet, listingLink, projectList, showProject,
    hasProject: id => projects.some(item => item.id === id),
  };
})();
