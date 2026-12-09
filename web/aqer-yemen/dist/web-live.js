(() => {
  'use strict';

  const endpoint = window.AqerApi.baseUrl;
  const types = [
    ['', 'كل أنواع العقارات'], ['apartment', 'شقة'], ['house', 'منزل'], ['villa', 'فيلا'],
    ['building', 'عمارة'], ['floor', 'دور'], ['land', 'أرض'], ['shop', 'محل'], ['office', 'مكتب'], ['farm', 'مزرعة'],
  ];
  const typeNames = new Map(types);
  const purposes = [['', 'الكل'], ['sale', 'للبيع'], ['rent', 'للإيجار']];
  const currencies = new Map([['YER','ريال يمني'],['YER_NEW','ريال يمني جديد'],['SAR','ريال سعودي'],['USD','دولار أمريكي']]);
  const sorts = [['latest', 'الأحدث'], ['price_asc', 'السعر الأقل'], ['price_desc', 'السعر الأعلى']];
  const defaults = { search: '', governorate: '', type: '', purpose: '', currency: '', sort: 'latest', min_price: '', max_price: '', min_bedrooms: '' };
  const collectionKeys = { saved: 'aqer.web.live-saved.1', recent: 'aqer.web.live-recent.1', compare: 'aqer.web.live-compare.1' };
  const modes = new Map([['grid', 'شبكة'], ['list', 'قائمة'], ['map', 'خريطة']]);
  const placeholder = 'assets/aqer-mark.svg';
  const web = window.AqerWeb;
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  const number = new Intl.NumberFormat('ar-YE', { maximumFractionDigits: 2 });
  const cache = new Map();
  const inFlight = new Map();
  const displayed = new Map();
  let parameters = { ...defaults };
  let page = 1, lastPage = 1, mode = readMode();
  let gallery = { id: '', index: 0 };

  function readMode() {
    try {
      const stored = localStorage.getItem('aqer.web.live-display.1');
      if (modes.has(stored)) return stored;
    } catch { /* Grid is the default when storage is unavailable. */ }
    return 'grid';
  }

  function applyMode(next) {
    if (!modes.has(next)) return;
    mode = next;
    try { localStorage.setItem('aqer.web.live-display.1', next); } catch { /* The session selection still works. */ }
  }

  function chooseFilters(input) {
    const approved = (key, choices) => choices.includes(input[key]) ? input[key] : defaults[key];
    const price = key => {
      const value = input[key];
      return typeof value === 'string' && /^\d{1,12}(?:\.\d{1,2})?$/.test(value) ? value : '';
    };
    return {
      search: typeof input.search === 'string' ? input.search.trim().slice(0, 120) : '',
      governorate: approved('governorate', ui().cities),
      type: approved('type', [...typeNames.keys()]),
      purpose: approved('purpose', ['sale','rent']),
      currency: approved('currency', [...currencies.keys()]),
      sort: approved('sort', sorts.map(([key]) => key)),
      min_price: price('min_price'),
      max_price: price('max_price'),
      min_bedrooms: approved('min_bedrooms', ['1','2','3','4','5']),
    };
  }

  function catalogRoute() {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(parameters)) if (value && value !== defaults[key]) query.set(key, value);
    if (page > 1) query.set('page', page);
    if (mode !== 'grid') query.set('mode', mode);
    const serialized = query.toString();
    return 'server-catalog' + (serialized ? '?' + serialized : '');
  }

  function restoreRoute(hash) {
    if (hash !== 'server-catalog' && !hash.startsWith('server-catalog?')) return false;
    const query = new URLSearchParams(hash.slice('server-catalog'.length));
    parameters = chooseFilters(Object.fromEntries(query));
    if (parameters.min_price && parameters.max_price && Number(parameters.min_price) > Number(parameters.max_price)) {
      parameters.min_price = parameters.max_price = '';
    }
    const requestedPage = query.get('page') || '';
    page = /^\d{1,3}$/.test(requestedPage) ? Math.max(1, Number(requestedPage)) : 1;
    mode = modes.has(query.get('mode')) ? query.get('mode') : 'grid';
    return true;
  }

  function listPage() {
    const opened = window.matchMedia?.('(min-width: 900px)')?.matches ? 'open' : '';
    return web.page(`<div class="catalog-layout">
      <details class="catalog-filter" ${opened}><summary>تصفية الإعلانات</summary>
        <form class="explore-filters" data-web-form="live-search">
          <label>الكلمات الرئيسية<input name="search" type="search" maxlength="120" value="${esc(parameters.search)}"></label>
          ${ui().select('المحافظة', 'governorate', ui().cityOptions, parameters.governorate)}
          ${ui().select('نوع العقار', 'type', types, parameters.type)}
          ${ui().select('الغرض', 'purpose', purposes, parameters.purpose)}
          ${ui().select('العملة', 'currency', [['', 'كل العملات'], ...currencies], parameters.currency)}
          ${ui().select('الترتيب', 'sort', sorts, parameters.sort)}
          <label>السعر الأدنى<input name="min_price" type="number" min="0" step="0.01" value="${esc(parameters.min_price)}"></label>
          <label>السعر الأعلى<input name="max_price" type="number" min="0" step="0.01" value="${esc(parameters.max_price)}"></label>
          ${ui().select('غرف النوم', 'min_bedrooms', [['', 'أي عدد'], ['1', '١ فأكثر'], ['2', '٢ فأكثر'], ['3', '٣ فأكثر'], ['4', '٤ فأكثر'], ['5', '٥ فأكثر']], parameters.min_bedrooms)}
          <div class="filter-actions"><button class="primary" type="submit">عرض النتائج</button><button type="button" class="secondary" data-web-action="live-reset">مسح الفلاتر</button></div>
        </form>
        <p class="web-status catalog-validation" data-live-validation role="status"></p>
      </details>
      <div class="web-page-section" data-live-content="list" aria-live="polite" aria-busy="true">
        <p>جارٍ تحميل الإعلانات المنشورة…</p>
        <div class="catalog-placeholders" aria-hidden="true"><div></div><div></div><div></div></div>
      </div>
    </div>`, 'إعلانات منشورة من خادم عقار اليمن التجريبي.');
  }

  function detail(id) {
    if (!/^\d{1,14}$/.test(id)) return null;
    const known = displayed.get(id);
    return [known?.title || 'تفاصيل العقار', web.page(`<div data-live-content="${id}" aria-live="polite" aria-busy="true">
      ${web.notice('جارٍ تحميل تفاصيل الإعلان…')}
    </div>`)];
  }

  const picture = value => window.AqerApi.mediaUrl(value);

  function approximateCoordinates(item) {
    if (item.latitude == null || item.longitude == null) return null;
    const latitude = Number(item.latitude), longitude = Number(item.longitude);
    if (latitude < 11 || latitude > 20.5 || longitude < 40 || longitude > 56 || !Number.isFinite(latitude + longitude)) return null;
    return [Number(latitude.toFixed(2)), Number(longitude.toFixed(2))];
  }

  function normalize(item) {
    if (!item || item.status !== 'published' || !/^\d{1,14}$/.test(String(item.id)) || typeof item.title !== 'string') return null;
    const imageRows = Array.isArray(item.images) ? item.images.filter(image => image && typeof image === 'object') : [];
    const preferred = (image, variants) => [...variants.map(key => image.variants?.[key]), image.url].map(picture).find(Boolean) || '';
    const cardPhotos = [item.main_image, ...(Array.isArray(item.image_urls) ? item.image_urls : [])].map(picture).filter(Boolean);
    const photos = [...new Set(cardPhotos.length ? cardPhotos : imageRows.map(image => preferred(image, ['card'])).filter(Boolean))].slice(0, 12);
    const galleryImages = imageRows.map(image => ({
      full: preferred(image, ['gallery', 'detail', 'preview']),
      thumb: preferred(image, ['thumb', 'card', 'preview']),
    })).filter(image => image.full).slice(0, 12);
    const galleryPhotos = galleryImages.length ? galleryImages.map(image => image.full) : photos;
    const thumbnailPhotos = galleryImages.length ? galleryImages.map(image => image.thumb || image.full) : photos;
    return {
      id: String(item.id), title: item.title, purpose: item.purpose,
      type: typeNames.get(item.type) || 'عقار', address: typeof item.address === 'string' ? item.address : '',
      price: item.display_price ?? item.price, currency: currencies.get(item.currency) || item.currency || 'ريال',
      bedrooms: item.bedrooms, bathrooms: item.bathrooms, area: item.area_m2, photos, galleryPhotos, thumbnailPhotos, location: approximateCoordinates(item),
      description: typeof item.description === 'string' ? item.description : '',
    };
  }

  function amount(item) {
    if (item.price === null || item.price === undefined || !Number.isFinite(Number(item.price))) return 'السعر حسب الإعلان';
    return `${number.format(Number(item.price))} ${esc(item.currency)}${item.purpose === 'rent' ? ' شهريًا' : ''}`;
  }

  function measure(value, unit = '') {
    return Number(value) > 0 ? number.format(Number(value)) + unit : '—';
  }

  function stored(view) {
    try {
      const value = JSON.parse(localStorage.getItem(collectionKeys[view]));
      if (Array.isArray(value)) return value.filter(entry => entry && /^\d{1,14}$/.test(entry.id) && typeof entry.title === 'string');
    } catch { /* An empty collection is safe. */ }
    return [];
  }

  function remember(view, items) {
    try { localStorage.setItem(collectionKeys[view], JSON.stringify(items)); return true; }
    catch { return false; }
  }

  function brief(item) {
    const { id, title, purpose, type, address, price, currency, bedrooms, bathrooms, area, photos } = item;
    return { id, title, purpose, type, address, price, currency, bedrooms, bathrooms, area, photos };
  }

  function rememberDisplayed(items) {
    for (const item of items) displayed.set(item.id, item);
    while (displayed.size > 120) displayed.delete(displayed.keys().next().value);
    return items;
  }

  function media(src, alt = '', lazy = true) {
    const safe = picture(src);
    return `<img src="${esc(safe || placeholder)}" ${safe ? 'data-live-image' : 'data-missing-image'} alt="${esc(alt)}" width="560" height="400" ${lazy ? 'loading="lazy"' : ''} decoding="async">`;
  }

  function liveLink(item) {
    return `<a class="web-row" href="#live-property/${esc(item.id)}" data-web-detail="live-property/${esc(item.id)}">
      <span class="web-row-title"><strong>${esc(item.title)}</strong><small>${amount(item)}</small></span></a>`;
  }

  function toggleButton(item, key, label, checkedLabel) {
    const active = stored(key).some(record => record.id === item.id);
    return `<button type="button" data-web-action="live-${key}/${esc(item.id)}" aria-pressed="${active}">${active ? checkedLabel : label}</button>`;
  }

  function card(item, options = {}) {
    const badge = item.purpose === 'rent' ? 'إيجار' : 'بيع';
    const photo = Array.isArray(item.photos) ? item.photos[0] : '';
    const facts = [
      Number(item.area) > 0 ? measure(item.area,' م²') : '',
      Number(item.bedrooms) > 0 ? measure(item.bedrooms,' غرف') : '',
    ].filter(Boolean);
    return `<article class="web-card live-card">
      <a class="live-card-main" href="#live-property/${esc(item.id)}" data-web-detail="live-property/${esc(item.id)}">
        <span class="live-card-media">${media(photo)}</span>
        <span class="live-card-tags"><span class="web-pill">${badge}</span> <small>${esc(item.type)}</small></span>
        <div><h3>${esc(item.title)}</h3>${item.address ? `<small class="live-address">${esc(item.address)}</small>` : ''}</div>
        <div><span class="web-listing-price">${amount(item)}</span>${facts.length ? `<div class="live-facts">${facts.map(esc).join(' · ')}</div>` : ''}</div>
      </a>
      ${options.actions === false ? '' : `<div class="live-card-actions">
        ${toggleButton(item,'saved','احفظ','محفوظ')}${toggleButton(item,'compare','قارن','مضاف للمقارنة')}
      </div>`}
    </article>`;
  }

  function toolbar(total) {
    return `<div class="live-toolbar"><h2>${number.format(total)} إعلان مطابق</h2>
      <div class="live-toolbar-actions" role="group" aria-label="طريقة عرض العقارات">
        ${[...modes].map(([key,label]) => `<button type="button" data-web-action="live-mode/${key}" aria-pressed="${mode === key}">${label}</button>`).join('')}
        <button type="button" data-web-action="live-share/catalog">شارك البحث</button>
        <button type="button" data-web-action="live-save-search">احفظ البحث</button>
      </div>
    </div><div class="live-share-fallback" data-live-share-fallback></div>`;
  }

  function compareTray() {
    const selected = stored('compare');
    return selected.length ? `<div class="live-compare-tray"><span>المقارنة · ${number.format(selected.length)} من ٢</span>
      ${web.anchor('compare', 'افتح المقارنة', 'secondary')}
    </div>` : '';
  }

  function mapList(items) {
    const located = items.filter(item => item.location);
    return `<div class="live-map-panel">
      <p class="privacy-note">الخريطة تعرض المواقع التقريبية لإعلانات هذه الصفحة.</p>
      <div class="map-layout">
        ${located.length ? '<div class="explore-map" id="property-map" aria-label="خريطة الإعلانات المنشورة"></div>' : web.notice('لا توجد مواقع متاحة لإعلانات هذه الصفحة.')}
        <div class="map-results"><h2>إعلانات الصفحة</h2><div class="live-map-list">${items.map(liveLink).join('')}</div></div>
      </div>
    </div>`;
  }

  function drawList(payload, items) {
    lastPage = Math.max(1, Number.isInteger(payload.meta?.last_page) ? payload.meta.last_page : 1);
    const total = Number.isInteger(payload.meta?.total) ? payload.meta.total : items.length;
    return `${toolbar(total)}${compareTray()}
      ${items.length ? (mode === 'map' ? mapList(items)
        : `<div class="live-cards ${mode === 'list' ? 'live-list-mode' : ''}">${items.map(item => card(item)).join('')}</div>`)
        : web.notice('لا توجد عقارات تطابق هذه التصفية. جرّب محافظة أخرى أو مسح الفلاتر.')}
      ${lastPage > 1 || page > 1 ? `<nav class="live-pager" aria-label="صفحات العقارات">
        <button class="secondary" data-web-action="live-prev" ${page <= 1 ? 'disabled' : ''}>السابقة</button>
        <span>صفحة ${number.format(page)} من ${number.format(lastPage)}</span>
        <button class="secondary" data-web-action="live-next" ${page >= lastPage ? 'disabled' : ''}>التالية</button>
      </nav>` : ''}`;
  }

  function galleryBody(item) {
    const photos = item.galleryPhotos ?? item.photos;
    const thumbnails = item.thumbnailPhotos ?? photos;
    if (!photos.length) return web.notice('لا توجد صور متاحة لهذا الإعلان.');
    const index = gallery.id === item.id && gallery.index < photos.length ? gallery.index : 0;
    return `<div class="live-photo-stage">${media(photos[index], 'صورة العقار ' + number.format(index + 1), false)}</div>
      ${photos.length > 1 ? `<div class="live-thumbnails" role="group" aria-label="صور العقار">
        ${photos.map((photo,i) => `<button type="button" aria-label="عرض الصورة ${number.format(i+1)}" aria-pressed="${i === index}" data-web-action="live-photo/${item.id}/${i}">${media(thumbnails[i])}</button>`).join('')}
      </div>` : ''}`;
  }

  function drawDetail(payload) {
    const item = normalize(payload.data);
    if (!item) return web.notice('الإعلان غير متاح للتصفح.');
    document.getElementById('screen-title').textContent = item.title;
    document.title = item.title + ' · عقار اليمن';
    const related = rememberDisplayed((Array.isArray(payload.data.similar) ? payload.data.similar : []).map(normalize).filter(Boolean).slice(0, 4));
    rememberDisplayed([item]);
    const recent = stored('recent').filter(entry => entry.id !== item.id);
    remember('recent', [brief(item), ...recent].slice(0, 12));
    const facts = [['المساحة', item.area, ' م²'], ['غرف النوم', item.bedrooms, ''], ['الحمّامات', item.bathrooms, '']]
      .filter(([, value]) => Number(value) > 0).map(([label, value, unit]) => web.stat(label, measure(value, unit)));
    return `<article class="web-listing-body">
      <div class="live-gallery" data-live-gallery="${item.id}">${galleryBody(item)}</div>
      <section class="web-surface">
        <h2>${esc(item.title)}</h2>
        <p class="web-listing-price">${amount(item)}</p>
        <p class="web-meta">${esc(item.type)}${item.address ? ' · ' + esc(item.address) : ''}</p>
        ${facts.length ? `<div class="web-stat-grid">${facts.join('')}</div>` : ''}
        ${item.description ? `<p>${esc(item.description)}</p>` : ''}
        <div class="live-card-actions">
          ${toggleButton(item,'saved','احفظ في المفضلة','إزالة من المفضلة')}
          ${toggleButton(item,'compare','أضف للمقارنة','مضاف للمقارنة')}
          <button type="button" data-web-action="live-share/${item.id}">شارك الإعلان</button>
        </div>
        <div class="live-share-fallback" data-live-share-fallback></div>
        ${compareTray()}
        ${web.anchor('server-catalog', 'جميع الإعلانات المنشورة', 'web-link')}
        <div class="web-actions platform-links">${window.AqerPlatform.links(
          ['platform/listing-engagement/' + item.id, 'التعليقات ومفضلة الحساب'],
          ['platform/contact-property/' + item.id, 'تواصل مع المعلن'],
          ['platform/report-property/' + item.id, 'أبلغ عن الإعلان'])}</div>
      </section>
    </article>${related.length ? `<section class="web-page-section"><h2>عقارات مشابهة</h2><div class="live-cards">${related.map(item => card(item)).join('')}</div></section>` : ''}`;
  }

  function normalizeRows(payload) {
    return rememberDisplayed((Array.isArray(payload.data) ? payload.data : []).map(normalize).filter(Boolean));
  }

  function request(path) {
    const saved = cache.get(path);
    if (saved && Date.now() < saved.expires) return Promise.resolve(saved.data);
    const pending = inFlight.get(path);
    if (pending) return pending;
    const promise = fetchData(path).then(({ data, cacheable }) => {
      if (cacheable) {
        if (cache.size >= 12) cache.delete(cache.keys().next().value);
        cache.set(path, { data, expires: Date.now() + 60000 });
      }
      return data;
    }).finally(() => { inFlight.delete(path); });
    inFlight.set(path, promise);
    return promise;
  }

  async function fetchData(path) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 16000);
    try {
      const response = await fetch(endpoint + path, { signal: controller.signal, credentials: 'omit', headers: { Accept: 'application/json' } });
      let data;
      try { data = await response.json(); }
      catch (error) { if (response.ok) throw error; data = {}; }
      if (!response.ok) throw window.AqerApi.failure(response, data);
      return { data, cacheable: !/\b(private|no-store)\b/i.test(response.headers.get('Cache-Control') || '') };
    } finally {
      clearTimeout(timeout);
    }
  }

  async function mountHome() {
    const target = document.getElementById('home-uat-feed');
    if (!target || target.dataset.filled || target.dataset.loading) return;
    target.dataset.loading = 'true';
    try {
      const items = normalizeRows(await request('/properties?page=1&per_page=3&sort=latest')).slice(0, 3);
      target.innerHTML = items.length ? `<div class="web-cards">${items.map(item => card(item,{actions:false})).join('')}</div>`
        : web.notice('لا توجد إعلانات منشورة للعرض حاليًا.');
      target.dataset.filled = 'true';
    } catch {
      target.innerHTML = web.notice('تعذّر تحميل أحدث الإعلانات الآن.') + web.anchor('server-catalog','افتح الإعلانات المنشورة','web-link');
    } finally {
      delete target.dataset.loading;
    }
  }

  async function mount() {
    if (ui().view() === 'home') void mountHome();
    const target = document.querySelector('[data-live-content]');
    if (!target || target.closest('[hidden]')) return;
    const id = target.dataset.liveContent;
    const query = new URLSearchParams({ page: String(page), per_page: '12' });
    for (const [key, value] of Object.entries(parameters)) {
      if (value) query.set(key, key === 'search' ? value.toLowerCase() : value);
    }
    try {
      const payload = await request(id === 'list' ? '/properties?' + query : '/properties/' + id);
      if (!target.isConnected) return;
      if (id !== 'list') { target.innerHTML = drawDetail(payload); return; }
      const items = normalizeRows(payload);
      target.innerHTML = drawList(payload, items);
      if (mode === 'map') window.AqerExplore.mountMap(items, {
        locate: item => item.location, caption: item => item.type, link: liveLink, catalog: 'uat',
      });
    } catch (error) {
      if (!target.isConnected) return;
      const message = error.status === 401 ? 'سجّل الدخول من جديد لفتح هذا الإعلان.'
        : error.status === 403 ? 'هذا الإعلان غير متاح لصلاحية حسابك.'
        : error.status === 429 ? window.AqerApi.retryMessage(error)
        : error.status === 422 ? window.AqerApi.validationText(error) || 'راجع قيم البحث وحاول مرة أخرى.'
        : 'تعذّر جلب إعلانات خادم الاختبار.';
      target.innerHTML = error.status === 404 ? web.notice('الإعلان غير متاح حاليًا.')
        : `${web.notice(message)}<div class="web-actions"><button type="button" class="primary" data-web-action="live-retry">أعد المحاولة</button>${web.anchor('search','تصفّح كتالوج المعاينة','secondary')}</div>`;
    } finally {
      if (target.isConnected) target.removeAttribute('aria-busy');
    }
  }

  function collection(view) {
    const rows = rememberDisplayed(stored(view));
    return rows.length ? web.page(`<section class="web-page-section"><h2>عقارات خادم الاختبار</h2><div class="live-cards">${rows.map(item => card(item)).join('')}</div></section>`) : '';
  }

  function comparison() {
    const rows = rememberDisplayed(stored('compare'));
    if (!rows.length) return '<p>اختر إعلانين منشورين لعرض تفاصيلهما جنبًا إلى جنب.</p>';
    const columns = [
      ['السعر', item => amount(item)], ['النوع', item => esc(item.type)],
      ['المساحة', item => measure(item.area, ' م²')], ['غرف النوم', item => measure(item.bedrooms)],
      ['الحمّامات', item => measure(item.bathrooms)], ['الموقع', item => esc(item.address || '—')],
    ];
    return `${rows.length < 2 ? web.notice('أضف إعلانًا ثانيًا لإكمال المقارنة.') : ''}<div class="web-table-wrap">
      <table class="web-table live-compare-table"><caption class="aq-visually-hidden">مقارنة الإعلانات المنشورة</caption>
        <thead><tr><th scope="col">المواصفات</th>${rows.map(item => `<th scope="col">
          ${media(item.photos?.[0])}${liveLink(item)}<button type="button" class="filter-toggle" data-web-action="live-compare/${item.id}">إزالة من المقارنة</button>
        </th>`).join('')}</tr></thead>
        <tbody>${columns.map(([label, value]) => `<tr><th scope="row">${label}</th>${rows.map(item => `<td>${value(item)}</td>`).join('')}</tr>`).join('')}</tbody>
      </table>
    </div>`;
  }

  function submit(action, values) {
    if (action !== 'live-search') return false;
    if (values.min_price && values.max_price && Number(values.min_price) > Number(values.max_price)) {
      document.querySelector('[data-live-validation]').textContent = 'السعر الأعلى يجب أن يساوي السعر الأدنى أو يزيد عنه.';
      return 'handled';
    }
    parameters = chooseFilters(values);
    page = 1;
    ui().catalogAddress();
    return true;
  }

  function toggleCollection(view, id, trigger) {
    const item = displayed.get(id);
    if (!item) return 'handled';
    const entries = stored(view);
    const exists = entries.some(entry => entry.id === id);
    if (!exists && view === 'compare' && entries.length === 2) {
      ui().toast('أزل عقارًا من المقارنة قبل إضافة آخر.');
      return 'handled';
    }
    const next = exists ? entries.filter(entry => entry.id !== id) : [brief(item), ...entries];
    if (!remember(view, next.slice(0, view === 'compare' ? 2 : 100))) {
      ui().toast('تعذّر حفظ التغيير في هذا المتصفح.');
      return 'handled';
    }
    ui().toast(view === 'compare' ? (exists ? 'أُزيل من المقارنة.' : 'أُضيف للمقارنة.')
      : (exists ? 'أُزيل العقار من المفضلة.' : 'حُفظ العقار في المفضلة.'));
    if (ui().view() === 'server-catalog' || ui().view() === 'compare' || ui().view() === 'saved') return true;
    trigger.setAttribute('aria-pressed', String(!exists));
    trigger.textContent = view === 'compare' ? (exists ? 'أضف للمقارنة' : 'مضاف للمقارنة')
      : (exists ? 'احفظ في المفضلة' : 'إزالة من المفضلة');
    const tray = trigger.closest('.web-listing-body')?.querySelector('.live-compare-tray');
    if (view === 'compare' && tray) tray.outerHTML = compareTray();
    else if (view === 'compare') trigger.closest('.web-surface')?.insertAdjacentHTML('beforeend', compareTray());
    return 'handled';
  }

  async function share(target, trigger) {
    const url = new URL(window.location.href);
    url.hash = target === 'catalog' ? catalogRoute() : 'live-property/' + target;
    try {
      if (!navigator.clipboard?.writeText) throw new Error('Clipboard is unavailable');
      await navigator.clipboard.writeText(url.href);
      ui().toast('تم نسخ الرابط.');
    } catch {
      const slot = trigger.closest('[data-live-content]')?.querySelector('[data-live-share-fallback]');
      if (!slot) return;
      slot.innerHTML = `<label>رابط المشاركة<input dir="ltr" readonly value="${esc(url.href)}"></label>`;
      const input = slot.querySelector('input');
      input.focus();
      input.select();
    }
  }

  function action(value, trigger) {
    const [key,id,index] = value.split('/');
    if (key === 'live-reset') { parameters = { ...defaults }; page = 1; }
    else if (key === 'live-mode') applyMode(id);
    else if (key === 'live-next') page = Math.min(lastPage, page + 1);
    else if (key === 'live-prev') page = Math.max(1, page - 1);
    else if (key === 'live-save-search') {
      window.AqerSaveWebSearch(catalogRoute());
      return 'handled';
    }
    else if (key === 'live-saved' || key === 'live-save') return toggleCollection('saved', id, trigger);
    else if (key === 'live-compare') return toggleCollection('compare', id, trigger);
    else if (key === 'live-photo') {
      const item = displayed.get(id);
      const panel = trigger.closest('[data-live-gallery]');
      if (item && panel && /^\d{1,2}$/.test(index) && Number(index) < (item.galleryPhotos ?? item.photos).length) {
        gallery = { id, index: Number(index) };
        panel.innerHTML = galleryBody(item);
        panel.querySelector('[aria-pressed=true]')?.focus({ preventScroll: true });
      }
      return 'handled';
    } else if (key === 'live-share') { void share(id, trigger); return 'handled'; }
    else if (key !== 'live-retry') return false;
    ui().catalogAddress();
    return true;
  }

  window.AqerLive = { listPage, detail, mount, collection, comparison, submit, action, applyMode, catalogRoute, restoreRoute };
})();
