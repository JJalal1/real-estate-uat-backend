(() => {
  'use strict';

  const byId = id => document.getElementById(id);
  const icon = window.aqIcon;
  const listings = window.AqerData;
  const rails = window.AqerAndroidRails;
  const explore = window.AqerExplore;
  const web = window.AqerWeb;
  const workspace = window.AqerWorkspace;
  const live = window.AqerLive;
  const auth = window.AqerAuth;
  const platform = window.AqerPlatform;
  const previewEnabled = () => workspace.previewEnabled();
  const connectedRoute = view => workspace.connectedRoute(view);
  const categories = [['شقق', 'apartment'], ['منازل', 'house'], ['فلل', 'villa'], ['عمائر', 'building'],
    ['أراضٍ', 'land'], ['محلات', 'shop'], ['مكاتب', 'office'], ['مزارع', 'farm']];
  const homeTypes = new Set();
  const cities = ['أمانة العاصمة', 'صنعاء', 'عدن', 'تعز', 'حضرموت', 'إب', 'الحديدة', 'مأرب', 'لحج', 'ذمار',
    'عمران', 'البيضاء', 'أبين', 'شبوة', 'صعدة', 'حجة', 'الجوف', 'المهرة', 'الضالع', 'المحويت', 'ريمة', 'أرخبيل سقطرى'];
  const cityOptions = [['', 'كل المحافظات'], ...cities.map(city => [city, city])];
  const typeOptions = [['', 'كل الأنواع'], ...categories.map(([type]) => [type, type])];
  const purposeOptions = [['', 'الكل'], ['بيع', 'للبيع'], ['إيجار', 'للإيجار']];
  const number = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const esc = text => String(text ?? '').replace(/[&<>"']/g, c =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const normalize = text => String(text || '').replace(/[\u064b-\u065f\u0670\u0640]/g, '')
    .replace(/[أإآ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه')
    .replace(/[\p{P}\p{S}]+/gu, ' ').trim().toLowerCase();
  const art = (name, size = 18) =>
    '<i class="art" aria-hidden="true" style="--size:' + size + 'px;--art:url(assets/android/' + name + '.svg)"></i>';
  const hasListing = id => listings.some(item => item.id === id);

  const read = (key, fallback) => {
    try { return JSON.parse(localStorage.getItem(key)) ?? fallback; }
    catch { return fallback; }
  };
  const write = (key, value) => {
    try { localStorage.setItem(key, JSON.stringify(value)); }
    catch { /* Changes are kept in memory for the current session. */ }
  };
  const readIds = key => {
    const ids = read(key, []);
    return Array.isArray(ids) ? ids.filter(hasListing) : [];
  };

  const savedKey = 'aqer.saved.1', compareKey = 'aqer.compare.1', recentKey = 'aqer.recent.1';
  let saves = previewEnabled() ? readIds(savedKey) : [],
    compareIds = previewEnabled() ? readIds(compareKey).slice(0, 2) : [],
    recentIds = previewEnabled() ? readIds(recentKey) : [];
  let homeCity = read('aqer.location', 'صنعاء');
  if (!cities.includes(homeCity)) homeCity = 'صنعاء';
  let categoryPurpose = '', categoryType = '';
  let categoryLiveFilters, catalogMapParent;
  let currentView = 'home';
  let page = 1;
  let searchStarted = false;
  const defaultCriteria = { query: '', city: '', type: '', purpose: '', min: '', max: '', beds: '', sort: '' };
  let criteria = { ...defaultCriteria };
  let categoryFilters = { ...defaultCriteria };
  let mapCriteria = { ...defaultCriteria };
  let projectCity = '', projectStage = '';
  let brokerCity = '', brokerRole = '', brokerQuery = '';
  const panelRoute = /^(?:property|project|broker)\//;
  const documentRoutes = /^(?:guide|live-property|thread|thread-info|record|platform)\//;
  let documentRoute = '', renderedHash = location.hash, backScroll = null;
  const views = {
    home: 'عقاري', categories: 'الأقسام', messages: 'الرسائل', account: 'حسابي',
    search: 'البحث عن عقار', latest: 'أحدث العقارات', spotlight: 'عقارات تستحق نظرة',
    recent: 'شوهد مؤخرًا', saved: 'المفضلة', notifications: 'الإشعارات',
    map: 'خريطة العقارات', projects: 'المشاريع العقارية', brokers: 'دليل الدلالين والمكاتب',
    'web-document': 'التفاصيل', 'not-found': 'الصفحة غير متاحة', ...auth.views, ...web.views, ...workspace.views, ...platform.views,
  };
  const menu = ['home', 'categories', 'messages', 'account'];
  const dialog = byId('panel');
  const routeAssets = [
    [/^(?:platform\/)?admin(?:-|$)/, ['admin-console.css','support-ui.css','support-ui.js','web-content-moderation.js','admin-home.js',
      'admin-infrastructure.js','admin-accounts.js','admin-listings.js','admin-support.js','admin-finance.js']],
    [/^(?:listing-create(?:-assisted)?|account-drafts)$|^platform\/(?:listing-edit|account-draft)\//,
      ['account-drafts.css','web-voice.js','web-listing-assistant.js','web-account-drafts.js']],
  ];
  const loadedRoutes = new Set();
  let navigationRevision = 0;
  let focusBefore, panelBack, toastTimer, smartTransfer, smartDraft;

  function toast(text) {
    byId('toast').textContent = text;
    byId('toast').classList.add('on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => byId('toast').classList.remove('on'), 2200);
  }

  function open(title, html, options = {}) {
    smartTransfer?.abort();
    panelBack = options.onBack;
    byId('close-panel').setAttribute('aria-label', options.backLabel || 'إغلاق اللوحة');
    byId('dialog-title').textContent = title;
    const toolbar = document.querySelector('[data-detail-toolbar]');
    toolbar.innerHTML = options.actions || '';
    toolbar.onclick = null;
    byId('dialog-body').innerHTML = html;
    for (const style of ['wide', 'sheet', 'screen', 'smart-search']) dialog.classList.toggle(style, Boolean(options[style]));
    if (!dialog.open) {
      focusBefore = document.activeElement;
      dialog.showModal();
    } else if (!dialog.contains(document.activeElement)) {
      byId('close-panel').focus({ preventScroll: true });
    }
    dialog.scrollTop = 0;
  }

  function address(hash, { replace = false, base } = {}) {
    if (location.hash === '#' + hash) return;
    const aqer = replace ? null : { from: location.hash.slice(1) || 'home', scroll: window.scrollY, base };
    history[replace ? 'replaceState' : 'pushState']({ aqer }, '', '#' + hash);
    window.AqerWebPush?.routeChanged();
    renderedHash = location.hash;
    backScroll = null;
  }

  function dismissPanel(restoreFocus) {
    smartTransfer?.abort();
    if (!dialog.open) return;
    const previous = focusBefore;
    focusBefore = panelBack = null;
    dialog.close();
    if (restoreFocus) (previous?.isConnected ? previous : byId('main')).focus({ preventScroll: true });
  }

  function panelBase(hash) {
    if (hash.startsWith('project/')) return 'projects';
    if (hash.startsWith('broker/')) return 'brokers';
    return 'search';
  }

  function close() {
    if (panelBack) return panelBack();
    const hash = location.hash.slice(1);
    if (panelRoute.test(hash)) return goBack(panelBase(hash));
    dismissPanel(true);
  }

  function goBack(fallback) {
    if (backScroll !== null) return;
    const previous = history.state?.aqer;
    if (previous?.from) {
      backScroll = previous.scroll;
      history.back();
      return;
    }
    navigate(fallback, false);
    address(fallback, { replace: true });
  }

  function toggleSaved(id) {
    if (!previewEnabled()) return false;
    if (!hasListing(id)) return false;
    const already = saves.includes(id);
    saves = already ? saves.filter(value => value !== id) : [...saves, id];
    write(savedKey, saves);
    const focused = document.activeElement?.dataset.save === id;
    render();
    if (focused) document.querySelector('[data-save="' + id + '"]')?.focus({ preventScroll: true });
    toast(already ? 'أُزيل العقار من المفضلة' : 'حُفظ العقار في المفضلة');
    return !already;
  }

  function toggleCompare(id) {
    if (!previewEnabled()) return false;
    if (!hasListing(id)) return false;
    const already = compareIds.includes(id);
    if (!already && compareIds.length === 2) {
      toast('يمكنك مقارنة عقارين في المرة الواحدة.');
      return false;
    }
    compareIds = already ? compareIds.filter(value => value !== id) : [...compareIds, id];
    write(compareKey, compareIds);
    const focused = document.activeElement?.dataset.compare === id;
    render();
    if (focused) document.querySelector('[data-compare="' + id + '"]')?.focus({ preventScroll: true });
    return !already;
  }

  function detail(id, updateUrl = true) {
    if (!previewEnabled()) { go('server-catalog'); return; }
    const item = listings.find(row => row.id === id);
    if (!item) return;
    if (updateUrl) rememberDetail('property', id);
    recentIds = [id, ...recentIds.filter(value => value !== id)].slice(0, 14);
    write(recentKey, recentIds);
    window.AqerPanels.details(item);
  }

  function rememberDetail(kind, id) {
    const hash = location.hash.slice(1) || 'home';
    const base = panelRoute.test(hash) ? history.state?.aqer?.base || panelBase(hash) : hash;
    address(kind + '/' + id, { base });
  }

  function showBroker(id) {
    if (!previewEnabled()) { go('live-brokers'); return; }
    const profile = window.AqerAndroidBrokers.detail(id);
    if (profile) open('ملف الدلال', profile, { wide: true, screen: true });
  }

  window.aqUI = {
    open, close, dismissPanel: (restoreFocus = true)=>dismissPanel(restoreFocus), icon, esc, toast, refresh: render, price: item => number.format(item.price), detail,
    isSaved: id => saves.includes(id), toggleSaved, toggleCompare,
    compared: () => previewEnabled() ? rowsFor(compareIds) : [],
    all: () => previewEnabled() ? listings : [], title: view => views[view], select: selectLabel, cities, cityOptions, typeOptions,
    view: () => currentView, homeCity: () => homeCity, homeTypes: () => [...homeTypes], authNavigation, catalogAddress,
    openWebRoute: path => documentRoutes.test(path) ? openDocument(path) : go(path),
    goBack,
  };

  function rowsFor(ids) {
    return ids.map(id => listings.find(row => row.id === id)).filter(Boolean);
  }

  function matching(filter, source = listings) {
    const words = normalize(filter.query).split(/\s+/).filter(Boolean);
    const matches = source.filter(item => {
      const haystack = normalize([item.title, item.city, item.district, item.type, item.purpose,
        item.description, ...item.highlights].join(' '));
      return (!filter.city || item.city === filter.city)
        && (!filter.type || item.type === filter.type)
        && (!filter.purpose || item.purpose === filter.purpose)
        && (!filter.min || item.price >= Number(filter.min))
        && (!filter.max || item.price <= Number(filter.max))
        && (!filter.beds || item.beds >= Number(filter.beds))
        && words.every(word => haystack.includes(word));
    });
    if (filter.sort === 'price-asc') matches.sort((a, b) => a.price - b.price);
    if (filter.sort === 'price-desc') matches.sort((a, b) => b.price - a.price);
    if (filter.sort === 'area-desc') matches.sort((a, b) => b.area - a.area);
    return matches;
  }

  function typeRow(selected) {
    const types = [categories[0], categories[1], categories[2], categories[3],
      categories[4], categories[7], categories[5], categories[6]];
    const button = ([label, asset], value = label) =>
      '<button class="type-button" data-type="' + esc(value) + '" aria-pressed="' + (value === selected)
      + '">' + (asset ? art(asset) : '') + esc(label) + '</button>';
    const all = '<button class="type-button" data-type="" aria-pressed="' + (selected === '') + '">'
      + icon('grid', 18) + 'الكل</button>';
    if (currentView === 'categories' && categoryPurpose === 'إيجار' && !previewEnabled()) {
      const selectedTypes = live.filters().types?.length ? live.filters().types : [live.filters().type];
      const rental = types.filter(([,key]) => ['apartment','house'].includes(key)).map(([label,key]) =>
        '<button class="type-button" data-rental-type="' + key + '" aria-pressed="' + selectedTypes.includes(key)
        + '">' + art(key) + esc(label) + '</button>').join('');
      return all + '<span class="rental-type-group" role="group" aria-label="مجموعة إيجار الشقق والمنازل">' + rental + '</span>'
        + types.filter(([,key]) => !['apartment','house'].includes(key)).map(type => button(type)).join('');
    }
    return all + types.map(type => button(type)).join('');
  }

  function modelHome() {
    byId('header-city').textContent = homeCity;
    const types = byId('home-types');
    types.closest('section').hidden = previewEnabled();
    types.querySelectorAll('[data-home-type]').forEach(button => {
      button.setAttribute('aria-pressed', String(homeTypes.has(button.dataset.homeType)));
    });
    if (!previewEnabled()) {
      byId('home-feed').innerHTML = '<section class="web-page-section home-directory"><h2>تصفّح عقاري</h2><div class="web-actions">'
        + web.anchor('categories','الأقسام','secondary') + web.anchor('live-projects','المشاريع المنشورة','secondary')
        + web.anchor('live-brokers','دليل الدلالين والمكاتب','secondary') + web.anchor('recent','شوهد مؤخرًا','secondary')
        + '</div></section>';
      return;
    }
    const regional = matching({ city: homeCity });
    const recent = rowsFor(recentIds).slice(0, 6);
    const options = { savedIds: saves, compareIds };
    const brokerRail = window.AqerAndroidBrokers?.rail(homeCity) || '';
    const previousWrap = byId('home-feed');
    const scrollPositions = [...previousWrap.querySelectorAll('.android-rail-row, .android-broker-row')]
      .map(row => row.scrollLeft);
    byId('header-city').textContent = homeCity;
    const latest = regional.length ? rails.rail('أحدث عقارات المعاينة', regional.slice(0, 8), { ...options, actionId: 'latest' }) : '';
    const worth = regional.length > 1 ? rails.rail('عقارات تستحق نظرة', regional.filter((_,i) => i % 2 === 0).slice(0, 6),
      { ...options, actionId: 'spotlight', wide: true }) : '';
    previousWrap.innerHTML = brokerRail + latest + worth + (regional.length ? '' : empty('لا توجد عقارات مطابقة الآن', 'اختر محافظة أخرى.'))
      + (recent.length ? rails.rail('شوهد مؤخرًا', recent, { ...options, actionId: 'recent' }) : '');
    [...previousWrap.querySelectorAll('.android-rail-row, .android-broker-row')].forEach((row, i) => {
      if (scrollPositions[i]) row.scrollLeft = scrollPositions[i];
    });
  }

  function empty(title, description) {
    return '<div class="empty"><i>' + icon('home', 34) + '</i><strong>' + esc(title)
      + '</strong><p>' + esc(description) + '</p></div>';
  }

  function account() {
    return window.AqerAccountView.render({
      user: auth.account(),
      canRegister: auth.canRegister(),
      theme: document.documentElement.dataset.theme,
      adminEntry: window.AqerAdmin?.entry(),
    });
  }

  function cards(rows) {
    if (!rows.length) return empty('لا توجد عقارات مطابقة الآن', 'جرّب نصًا آخر أو غيّر خيارات التصفية.');
    const count = page * 8;
    return '<div class="result-stack">' + rows.slice(0, count).map((item, index) => rails.card(item,
      { index, saved: saves.includes(item.id), compared: compareIds.includes(item.id), compact: true })).join('')
      + '</div>' + (count < rows.length ? '<button class="secondary" data-more>المزيد من العقارات</button>' : '');
  }

  function sortControl() {
    const values = [['', 'الترتيب الافتراضي'], ['price-asc', 'السعر الأقل'], ['price-desc', 'السعر الأعلى'], ['area-desc', 'المساحة الأكبر']];
    const sort = currentView === 'categories' ? categoryFilters.sort : criteria.sort;
    return '<label class="results-sort">الترتيب<select data-results-sort>' + options(values, sort) + '</select></label>';
  }

  function summary(rows, title) {
    return '<section class="results">'
      + (title ? '<div class="results-head"><h2>' + esc(title) + '</h2>'
        + '<div class="results-tools">' + (['categories', 'search'].includes(currentView) ? sortControl() : '') + '</div></div>' : '')
      + cards(rows) + '</section>';
  }

  function categoriesView() {
    if (!previewEnabled()) {
      const selected = live.filters();
      categoryLiveFilters = selected;
      categoryPurpose = selected.purpose === 'sale' ? 'بيع' : selected.purpose === 'rent' ? 'إيجار' : '';
      categoryType = selected.types?.length ? '__multiple__' : categories.find(([,type]) => type === selected.type)?.[0] ?? '';
    }
    const purposes = [['', 'كل أغراض العرض', 'grid'], ['إيجار', 'للإيجار', 'key'], ['بيع', 'للبيع', 'tag']];
    const pair = purposes.map(([purpose, label, glyph]) => '<button class="purpose-button" data-purpose="'
      + purpose + '" aria-pressed="' + (purpose === categoryPurpose) + '">' + icon(glyph, 20) + label + '</button>').join('');
    if (!previewEnabled()) {
      const typeLabel = categoryType === '__multiple__' ? 'أنواع عقارية متعددة' : categoryType || 'عقارات';
      const purposeLabel = purposes.find(([purpose]) => purpose === categoryPurpose)?.[1];
      return '<div class="purpose-row" role="group" aria-label="غرض الإعلان">' + pair
        + '</div><div class="type-rail" data-category-types role="group" aria-label="أنواع العقارات">'
        + typeRow(categoryType)
        + (live.mode === 'map' ? '' : '<button type="button" class="type-button category-filter-button" data-web-action="live-category-filter" aria-expanded="false" aria-controls="catalog-category-filter">'
          + icon('sliders', 18) + 'تصفية</button>')
        + '</div>' + live.listPage({
          categoryTitle: [typeLabel, purposeLabel].filter(Boolean).join(' '),
        });
    }
    const rows = matching({ ...categoryFilters, purpose: categoryPurpose, type: categoryType });
    const title = categoryType || (categoryPurpose === 'إيجار' ? 'عقارات للإيجار' : 'عقارات للبيع');
    return '<div class="purpose-row">' + pair + '</div><div class="type-rail" data-category-types role="group" aria-label="أنواع العقارات">'
      + typeRow(categoryType) + '<button type="button" class="type-button category-filter-button" data-filter>'
      + icon('sliders', 18) + 'تصفية</button></div>' + summary(rows, title);
  }

  function searchFields(selection, inputId = '') {
    return '<label>الكلمات الرئيسية<input ' + (inputId ? 'id="' + inputId + '" ' : '') + 'name="query" type="search" placeholder="ابحث عن عقار أو منطقة…" value="' + esc(selection.query) + '"></label>'
      + selectLabel('بيع أو إيجار', 'purpose', purposeOptions, selection.purpose)
      + selectLabel('نوع العقار', 'type', typeOptions, selection.type)
      + selectLabel('المحافظة', 'city', cityOptions, selection.city)
      + '<button class="primary" type="submit">بحث</button>';
  }

  function searchView() {
    const title = criteria.query ? 'نتائج «' + criteria.query + '»' : 'نتائج البحث';
    const rows = searchStarted ? matching(criteria) : [];
    const filtered = Object.keys(defaultCriteria).some(key => criteria[key] !== defaultCriteria[key]);
    return '<div class="search-layout"><aside class="search-screen search-sidebar" aria-label="فلاتر العقارات">'
      + '<form id="search-form" class="search-form-grid" role="search">' + searchFields(criteria, 'query') + '</form><div class="search-meta">'
      + '<button class="see-map" data-open-map>' + art('material-map', 18) + 'عرض على الخريطة</button><button class="filter-toggle" data-filter>' + art('filter', 14)
      + 'تصفية متقدمة</button>' + (filtered ? '<button type="button" class="filter-toggle" data-reset-search>مسح الفلاتر</button>' : '')
      + '</div>' + criteriaTags(criteria) + '</aside><div class="search-main">'
      + (searchStarted ? summary(rows, title + ' · ' + number.format(rows.length)) : '') + '</div></div>';
  }

  function criteriaTags(selection) {
    const values = [
      selection.city, selection.type, selection.purpose,
      selection.min && 'من ' + number.format(Number(selection.min)) + ' ريال',
      selection.max && 'حتى ' + number.format(Number(selection.max)) + ' ريال',
      selection.beds && number.format(Number(selection.beds)) + ' غرف فأكثر',
    ].filter(Boolean);
    return values.length ? '<div class="criteria-tags" aria-label="التصفية الحالية">' + values.map(value => '<span>' + esc(value) + '</span>').join('') + '</div>' : '';
  }

  function mapView() {
    const fields = '<label>الكلمات الرئيسية<input name="query" type="search" value="' + esc(mapCriteria.query) + '"></label>'
      + selectLabel('المحافظة', 'city', cityOptions, mapCriteria.city)
      + selectLabel('نوع العقار', 'type', typeOptions, mapCriteria.type)
      + selectLabel('بيع أو إيجار', 'purpose', purposeOptions, mapCriteria.purpose)
      + '<button class="primary" type="submit">عرض العقارات</button><button class="secondary" type="button" data-clear-map>مسح التصفية</button>';
    return criteriaTags(mapCriteria) + explore.mapScreen(matching(mapCriteria), fields);
  }

  function projectsView() {
    const stages = [['', 'كل المراحل'], ['قريبًا', 'قريبًا'], ['قيد الإنشاء', 'قيد الإنشاء'], ['جاهز', 'جاهز']];
    const fields = selectLabel('المحافظة', 'city', cityOptions, projectCity)
      + selectLabel('مرحلة المشروع', 'stage', stages, projectStage) + '<button class="primary" type="submit">عرض المشاريع</button>';
    return explore.projectList(projectCity, projectStage, fields);
  }

  function brokersView() {
    const roles = [['', 'دلالون ومكاتب'], ['دلال', 'دلالون'], ['مكتب عقاري', 'مكاتب عقارية']];
    const words = normalize(brokerQuery).split(/\s+/).filter(Boolean);
    const matchesName = name => words.every(word => normalize(name).includes(word));
    return '<section class="explore-page"><form id="broker-filters" class="explore-filters" aria-label="تصفية دليل الدلالين">'
      + '<label>الاسم<input name="query" type="search" placeholder="ابحث باسم الدلال أو المكتب" value="' + esc(brokerQuery) + '"></label>'
      + selectLabel('المحافظة', 'city', cityOptions, brokerCity) + selectLabel('النوع', 'role', roles, brokerRole)
      + '<button class="primary" type="submit">بحث</button></form>'
      + window.AqerAndroidBrokers.list(brokerCity, brokerRole, matchesName) + '</section>';
  }

  function otherView() {
    if (currentView === 'categories') return categoriesView();
    if (currentView === 'account') return account();
    if (Object.hasOwn(auth.views, currentView)) return auth.render();
    if (currentView === 'search') return searchView();
    if (currentView === 'map') return mapView();
    if (currentView === 'projects') return '<div class="web-actions platform-entry">' + web.anchor('live-projects','المشاريع المنشورة','primary') + '</div>' + projectsView();
    if (currentView === 'brokers') return '<div class="web-actions platform-entry">' + web.anchor('live-brokers','افتح دليل الدلالين من خادم الاختبار','primary') + '</div>' + brokersView();
    if (currentView === 'saved' || currentView === 'recent') {
      if (!previewEnabled()) return live.collection(currentView)
        || empty('لا توجد عقارات شوهدت مؤخرًا', 'تظهر العقارات هنا بعد فتح تفاصيل الإعلانات المنشورة.');
      const items = currentView === 'saved' ? saves : recentIds;
      const remote = live.collection(currentView);
      const link = currentView === 'saved' ? '<div class="web-actions platform-links">' + web.anchor('favorites-account','مفضلة الحساب','secondary') + '</div>' : '';
      if (items.length || remote) return link + (items.length ? summary(rowsFor(items), '') : '') + remote;
      return currentView === 'saved' ? link + empty('لا توجد عقارات في المفضلة', 'اضغط على القلب في بطاقة العقار لحفظه.')
        : empty('لا توجد عقارات شوهدت مؤخرًا', 'تظهر العقارات هنا بعد فتح تفاصيلها.');
    }
    if (currentView === 'server-catalog') return live.listPage();
    if (currentView === 'web-document') return resolveDocument(documentRoute)?.[1] ?? unavailablePage();
    if (currentView === 'not-found') return unavailablePage();
    const supplementLinks = {
      messages: ['account-inbox','رسائل حساب عقاري'],
      notifications: ['account-alerts','إشعارات الحساب'],
      support: ['help-assistant','مساعد الدعم المرتبط بالحساب'],
      'support-cases': ['help-cases','طلبات الدعم من الخادم'],
      'add-listing': ['listing-create','أضف إعلانًا إلى حسابك'],
      'my-listings': ['account-listings','إعلانات الحساب على خادم الاختبار'],
      'broker-workspace': ['broker-live','افتح لوحة الدلال من الخادم'],
      'support-workspace': ['staff-tasks','افتح مهام الدعم من الخادم'],
      admin: ['admin-live','افتح لوحة الإدارة من الخادم'],
      agreements: ['agreements-live','اتفاقات الحساب'],
      rentals: ['rentals-live','عقود الحساب'],
      receivables: ['account-dues','الحساب المالي'],
    };
    const supplemental = platform.render(currentView) ?? web.render(currentView) ?? workspace.render(currentView);
    const option = previewEnabled() ? supplementLinks[currentView] : null;
    if (supplemental !== null && option) {
      return '<div class="web-actions platform-links platform-entry">' + web.anchor(...option,'primary') + '</div>' + supplemental;
    }
    if (supplemental !== null) return supplemental;
    if (!previewEnabled()) return unavailablePage();
    const rows = matching({ city: homeCity });
    return summary(currentView === 'spotlight' ? rows.filter((_, i) => i % 2 === 0) : rows, '');
  }

  function authNavigation() {
    const link = byId('desktop-account-link');
    const signedIn = auth.signedIn();
    const target = signedIn ? 'account' : 'login';
    link.dataset.view = target;
    link.href = '#' + target;
    link.querySelector('span').textContent = signedIn ? 'حسابي' : 'تسجيل الدخول';
    if (currentView === target) link.setAttribute('aria-current', 'page');
    else link.removeAttribute('aria-current');
  }

  function catalogAddress() {
    if (currentView === 'server-catalog' || (!previewEnabled() && currentView === 'categories')) {
      address(live.catalogRoute());
      desktopNavigation();
    }
  }

  function desktopNavigation() {
    const catalogOpen = !previewEnabled() && ['categories', 'server-catalog'].includes(currentView);
    const mapOpen = currentView === 'map' || (catalogOpen && live.mode === 'map');
    for (const link of document.querySelectorAll('.desktop-navigation a')) {
      let active = connectedRoute(link.dataset.view) === currentView;
      if (link.hasAttribute('data-open-map')) active = mapOpen;
      if (link.dataset.view === 'categories' && catalogOpen) active = !mapOpen;
      if (active) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    }
  }

  function render() {
    if (currentView === 'register' && auth.signedIn()) {
      currentView = 'account';
      address('account', { replace: true });
    }
    live.cancelSemantic();
    explore.disposeMap();
    window.AqerDisposeListingMap?.();
    const home = currentView === 'home';
    live.cancelPageLoad?.(home);
    const inAdmin = platform.isAdmin(currentView === 'web-document' ? documentRoute : currentView);
    const mapOpen = !previewEnabled() && ['server-catalog','categories'].includes(currentView) && live.mode === 'map';
    document.body.classList.toggle('admin-open', inAdmin);
    document.body.classList.toggle('home-open', home);
    document.body.classList.toggle('catalog-map-open', mapOpen);
    document.body.classList.toggle('categories-open', currentView === 'categories');
    document.body.classList.toggle('messages-open', connectedRoute('messages') === currentView);
    const showTabs = menu.some(view => connectedRoute(view) === currentView);
    const boxed = !home && currentView !== 'account';
    byId('home-bar').hidden = byId('home').hidden = !home;
    rotateHome(home);
    byId('sub-bar').hidden = !boxed || inAdmin;
    byId('back').hidden = showTabs;
    const title = mapOpen ? 'خريطة العقارات'
      : currentView === 'web-document' ? resolveDocument(documentRoute)?.[0] ?? views[currentView] : views[currentView];
    byId('screen-title').textContent = title;
    document.title = home ? 'عقاري' : title + ' · عقاري';
    authNavigation();
    byId('desktop-city').textContent = homeCity;
    byId('demo-note').hidden = !previewEnabled();
    byId('other-view').hidden = home;
    byId('bottom-nav').hidden = !showTabs || inAdmin;
    document.body.classList.toggle('standalone', !showTabs);
    const navItems = { home: ['home', 'home_active'], categories: ['dashboard', 'dashboard'],
      messages: ['chat', 'chat_active'], account: ['account', 'account'] };
    document.querySelectorAll('.nav-inner > a').forEach(link => {
      const view = link.dataset.view;
      const isActive = connectedRoute(view) === currentView;
      if (isActive) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
      link.querySelector('i').style.setProperty('--art', 'url(assets/android/' + navItems[view][Number(isActive)] + '.svg)');
    });
    desktopNavigation();
    const other = byId('other-view');
    const categoryScroll = other.querySelector('[data-category-types]')?.scrollLeft ?? 0;
    if (home) {
      other.replaceChildren();
      modelHome();
    } else other.innerHTML = otherView();
    const categoryRail = other.querySelector('[data-category-types]');
    if (categoryRail) categoryRail.scrollLeft = categoryScroll;
    other.querySelector('[data-map-back]')?.addEventListener('click', leaveCatalogMap);
    if (currentView === 'account') void window.AqerAccountView.mount();
    if (previewEnabled() && currentView === 'map') explore.mountMap(matching(mapCriteria));
    live.mount();
    platform.mount();
    byId('comparison-tray').hidden = !previewEnabled() || compareIds.length === 0;
    byId('compare-button').textContent = compareIds.length === 2 ? 'قارن العقارين (2/2)' : 'اختر العقار الثاني (1/2)';
    byId('compare-button').disabled = compareIds.length < 2;
  }

  function go(view, push = true) {
    navigationRevision += 1;
    const requested = view;
    if (!previewEnabled()) {
      view = connectedRoute(view);
      if (['search','latest','spotlight'].includes(view)) {
        live.applyFilters(view === 'search' ? connectedFilters(criteria)
          : {governorate:homeCity,types:currentView === 'home' ? [...homeTypes] : [],sort:'latest'});
        live.applyMode('grid'); view = 'server-catalog';
      } else if (view === 'map') {
        live.applyFilters(connectedFilters(mapCriteria)); live.applyMode('map'); view = 'server-catalog';
      } else if (view === 'categories' && currentView !== 'categories') {
        live.applyFilters(categoryLiveFilters ?? connectedFilters({...categoryFilters,purpose:categoryPurpose,type:categoryType}));
        if (live.mode === 'map') live.applyMode('grid');
      }
    }
    if (view === 'support-workspace') view = 'admin-support';
    if (prepareRoute(view, () => go(requested, push))) return;
    if (view === 'admin' || view === 'admin-live') view = window.AqerAdmin.initial();
    if (!Object.hasOwn(views, view)) view = 'not-found';
    dismissPanel(!push && currentView === view);
    currentView = view;
    page = 1;
    if (view === 'search') searchStarted = true;
    if (push) {
      if (view === 'server-catalog') catalogAddress();
      else address(view === 'not-found' ? requested : view);
    }
    render();
    window.scrollTo(0, 0);
    byId('main').focus({ preventScroll: true });
  }

  function connectedFilters(selection) {
    return {
      search:selection.query ?? '',governorate:selection.city ?? '',
      type:categories.find(([label]) => label === selection.type)?.[1] ?? '',
      purpose:selection.purpose === 'بيع' ? 'sale' : selection.purpose === 'إيجار' ? 'rent' : '',
      min_price:String(selection.min ?? ''),max_price:String(selection.max ?? ''),
      min_bedrooms:String(selection.beds ?? ''),
      sort:selection.sort === 'price-asc' ? 'price_asc' : selection.sort === 'price-desc' ? 'price_desc' : 'latest',
    };
  }

  function unavailablePage() {
    return web.page('<div class="web-surface web-article"><h2>ما قدرنا نفتح هذه الصفحة</h2>'
      + '<p>جرّب الرابط مرة ثانية، أو اختر صفحة من الدليل.</p>' + web.anchor('directory', 'كل صفحات الموقع', 'primary') + '</div>');
  }

  function resolveDocument(path) {
    if (path.startsWith('guide/')) return web.guide(path.slice(6));
    if (path.startsWith('live-property/')) return live.detail(path.slice(14));
    if (path.startsWith('platform/')) return platform.detail(path);
    return workspace.detail(path);
  }

  function openDocument(path, push = true) {
    navigationRevision += 1;
    if (prepareRoute(path, () => openDocument(path,push))) return true;
    if (!resolveDocument(path)) return false;
    documentRoute = path;
    if (push) address(path);
    go('web-document', false);
    return true;
  }

  function prepareRoute(path, resume) {
    const match = routeAssets.find(([pattern]) => pattern.test(path));
    if (!match || loadedRoutes.has(match)) return false;
    const revision = navigationRevision;
    toast('جارٍ تجهيز الصفحة…');
    void Promise.all(match[1].map(window.AqerApi.loadAsset)).then(() => {
      loadedRoutes.add(match);
      Object.assign(views,platform.views);
      if (revision === navigationRevision) resume();
    }).catch(() => {
      if (revision !== navigationRevision) return;
      toast('تعذّر تحميل أدوات الصفحة. أعد فتحها للمحاولة.');
      if (!byId('other-view').hidden || byId('home-bar').hidden) {
        byId('other-view').hidden = false;
        byId('other-view').innerHTML = web.page(web.notice('تعذّر تجهيز الصفحة.') + '<button class="secondary" type="button" data-route-retry>أعد المحاولة</button>');
        byId('other-view').querySelector('[data-route-retry]').onclick = resume;
      }
    });
    return true;
  }

  function picker() {
    let selected = homeCity;
    open('أين تبحث؟', '<label class="lookup-field">' + art('material-search', 20) + '<input class="lookup-search" id="region-query" type="search" placeholder="ابحث عن محافظة" aria-label="ابحث عن محافظة"></label>'
      + '<div class="region-options" id="region-options"></div><button class="primary" id="region-confirm">تطبيق الاختيار</button>', {sheet: true});
    function update() {
      const query = normalize(byId('region-query').value);
      byId('region-options').innerHTML = cities.filter(city => normalize(city).includes(query)).map(city =>
        '<button class="region-option" data-city="' + esc(city) + '" aria-pressed="' + (city === selected) + '">'
        + art('location', 19) + esc(city) + (city === selected ? '<i class="region-check">' + icon('check', 19) + '</i>' : '') + '</button>').join('')
        || '<p class="small-print">لا توجد محافظات مطابقة.</p>';
    }
    const options = byId('region-options');
    options.onclick = e => {
      const target = e.target.closest('[data-city]');
      if (!target) return;
      selected = target.dataset.city;
      update();
      options.querySelector('[aria-pressed="true"]')?.focus();
    };
    byId('region-query').oninput = update;
    byId('region-confirm').onclick = () => {
      homeCity = selected;
      write('aqer.location', homeCity);
      close();
      render();
    };
    update();
  }

  function options(values, current) {
    return values.map(([value, text]) => '<option value="' + esc(value) + '"' + (String(value) === String(current) ? ' selected' : '')
      + '>' + esc(text) + '</option>').join('');
  }

  function selectLabel(label, name, values, selected) {
    return '<label>' + label + '<select name="' + name + '">' + options(values, selected) + '</select></label>';
  }

  function filters() {
    const inCategories = currentView === 'categories';
    const selected = inCategories ? categoryFilters : criteria;
    const field = (label, name, choices) => selectLabel(label, name, choices, selected[name]);
    const priceField = (label, name) => '<label>' + label + '<input name="' + name
      + '" type="number" min="0" step="1" value="' + esc(selected[name]) + '"></label>';
    open('تصفية', '<form id="filters" class="form-stack">' + field('المحافظة', 'city', cityOptions)
      + (inCategories ? '' : field('نوع العقار','type',typeOptions) + field('الغرض','purpose',purposeOptions))
      + '<div class="pair">' + priceField('أقل سعر (ريال)', 'min') + priceField('أعلى سعر (ريال)', 'max') + '</div>'
      + field('عدد الغرف', 'beds', [['', 'أي عدد'], ...[1,2,3,4,5].map(n => [n, number.format(n) + ' أو أكثر'])])
      + '<div class="form-tasks"><button type="submit" class="primary">عرض النتائج</button>'
      + '<button type="button" id="reset-filters" class="secondary">إعادة ضبط</button></div></form>', {sheet:true});
    const form = byId('filters');
    function showResults() {
      page = 1;
      close();
      render();
      document.querySelector('#other-view [data-filter]')?.focus({ preventScroll: true });
    }
    form.oninput = () => form.elements.max.setCustomValidity('');
    form.onsubmit = e => {
      e.preventDefault();
      const values = Object.fromEntries(new FormData(form));
      if (values.min && values.max && Number(values.max) < Number(values.min)) {
        form.elements.max.setCustomValidity('أعلى سعر يجب أن يساوي أقل سعر أو يزيد عنه');
        form.elements.max.reportValidity();
        return;
      }
      if (inCategories) categoryFilters = { ...categoryFilters, ...values };
      else criteria = { ...criteria, ...values };
      searchStarted = true;
      showResults();
    };
    byId('reset-filters').onclick = () => {
      if (inCategories) categoryFilters = { ...defaultCriteria };
      else criteria = { ...defaultCriteria, query: criteria.query };
      showResults();
    };
  }

  function smart() {
    const currentFilters = ['server-catalog', 'categories'].includes(currentView) ? live.filters() : {};
    const hints = ['شقة للبيع في صنعاء', 'فيلا للإيجار في بيت بوس', 'أرض في السنينة'];
    const scope = auth.scope();
    const voice = !previewEnabled() ? window.AqerWebVoice?.markup({ iconOnly: true }) ?? '' : '';
    open('البحث الذكي', `<form id="smart-form" class="smart-form">
      <div class="smart-intro"><h3>مكان يناسبك</h3><p>صف ما تبحث عنه، ثم أكمل طلبك أو عدّل أي شرط.</p></div>
      <div class="smart-card">
        <textarea id="smart-text" aria-label="وصف العقار المطلوب" required maxlength="5000" rows="3"
          placeholder="شقة للإيجار في صنعاء، ثلاث غرف…" dir="auto">${esc(smartDraft?.scope === scope ? smartDraft.text : '')}</textarea>
        <p>اكتب طلبك ثم اضغط البحث، أو أملِ الوصف وراجع النص قبل البحث.</p>
        <div class="smart-controls">
          <button class="primary" type="submit">ابحث لي</button>${voice}
          <button type="button" class="secondary" data-smart-cancel hidden>إلغاء الطلب</button>
          <p class="web-status" data-smart-status role="status" aria-live="polite"></p>
        </div>
      </div>
      <details class="smart-examples"><summary>${icon('sparkles', 19)} أمثلة جاهزة ${icon('chevron-down', 18)}</summary>
        <div>${hints.map((hint, index) => `<button class="secondary" type="button" data-hint="${index}">${icon('search', 17)}${hint}</button>`).join('')}</div>
      </details>
    </form>`, {
      screen: true, 'smart-search': true, backLabel: 'رجوع',
      actions: '<button type="button" class="square flat" data-smart-reset aria-label="بدء بحث جديد" title="بدء بحث جديد">' + icon('restart', 22) + '</button>',
    });
    const form = byId('smart-form');
    const input = byId('smart-text');
    const submit = form.querySelector('[type=submit]');
    const updateDraft = () => {
      smartDraft = { scope, text: input.value };
      submit.disabled = input.readOnly || !input.value.trim();
    };
    updateDraft();
    input.addEventListener('input', updateDraft);
    dialog.querySelector('[data-smart-reset]').addEventListener('click', () => {
      smartTransfer?.abort();
      smartDraft = null;
      smart();
      byId('smart-text').focus();
    });
    form.onclick = e => {
      const button = e.target.closest('[data-hint]');
      if (!button || input.readOnly) return;
      input.value = hints[button.dataset.hint];
      updateDraft();
      input.focus();
    };
    if (!previewEnabled()) {
      const active = () => dialog.open && byId('smart-form') === form && auth.scope() === scope;
      if (window.AqerWebVoice) window.AqerWebVoice.bind(form,input,active);
      else void window.AqerApi.loadAsset('web-voice.js').then(() => {
        if (!active()) return;
        submit.insertAdjacentHTML('afterend',window.AqerWebVoice.markup({iconOnly:true}));
        window.AqerWebVoice.bind(form,input,active);
      }).catch(() => {
        if (active() && !input.readOnly) form.querySelector('[data-smart-status]').textContent = 'تعذّر فتح الإملاء. يمكنك كتابة وصف البحث.';
      });
      let revision = 0, pending = false;
      const cancel = form.querySelector('[data-smart-cancel]');
      cancel.addEventListener('click', () => smartTransfer?.abort());
      form.onsubmit = async e => {
        e.preventDefault();
        if (pending) return;
        const text = input.value.trim();
        if (!text) return;
        const status = form.querySelector('[data-smart-status]');
        const requestRevision = ++revision;
        const scope = window.AqerAuth.scope();
        updateDraft();
        const transfer = smartTransfer = new AbortController();
        pending = true; submit.disabled = true; input.readOnly = true; cancel.hidden = false;
        status.textContent = 'جارٍ فهم شروط البحث…';
        try {
          const filters = await live.refineSearch(text,requestRevision,currentFilters,transfer.signal);
          if (transfer.signal.aborted || scope !== window.AqerAuth.scope() || !form.isConnected || !dialog.open || byId('smart-form') !== form) return;
          live.applyFilters(filters); live.useSemanticQuery(text); live.applyMode('grid'); go('server-catalog');
        } catch (error) {
          if (scope !== window.AqerAuth.scope() || !form.isConnected || !dialog.open || byId('smart-form') !== form) return;
          if (transfer.signal.aborted) { status.textContent = 'أُلغي الطلب. يمكنك تعديل وصف البحث.'; return; }
          if (window.AqerAiPrivacy?.showRequired(status, error.consentPurpose, scope)) return;
          status.textContent = error.inputMessage || window.AqerApi.moderationMessage(error)
            || (error.status === 429 ? window.AqerApi.retryMessage(error) + ' يمكنك متابعة البحث والفلاتر.'
            : error.status === 422 ? window.AqerApi.validationText(error) || 'راجع وصف العقار وحاول مرة أخرى.'
            : 'تعذّر إكمال البحث الذكي الآن. احتفظنا بوصفك؛ أعد المحاولة أو استخدم البحث والفلاتر.');
        } finally {
          if (smartTransfer === transfer) smartTransfer = null;
          pending = false;
          if (form.isConnected) { input.readOnly = false; cancel.hidden = true; updateDraft(); }
        }
      };
      return;
    }
    form.onsubmit = e => {
      e.preventDefault();
      const text = normalize(byId('smart-text').value);
      let terms = text;
      criteria = { ...defaultCriteria };
      const types = [['شقق','شقة','شقق'], ['منازل','منزل','منازل'], ['فلل','فيلا','فلل'], ['عمائر','عمارة','عمائر'],
        ['أراضٍ','أرض','أراضي'], ['محلات','محل','محلات'], ['مكاتب','مكتب','مكاتب'], ['مزارع','مزرعة','مزارع']];
      const type = types.find(([, ...names]) => names.some(name => text.split(' ').includes(normalize(name))));
      const city = cities.find(name => text.includes(normalize(name)));
      const remove = word => { terms = terms.replace(normalize(word), ' '); };
      if (type) { criteria.type = type[0]; type.slice(1).forEach(remove); }
      if (city) { criteria.city = city; remove(city); }
      if (text.includes('ايجار')) { criteria.purpose = 'إيجار'; ['للإيجار', 'الإيجار', 'إيجار'].forEach(remove); }
      if (text.includes('بيع') || text.includes('شراء')) { criteria.purpose = 'بيع'; ['للبيع', 'البيع', 'بيع', 'للشراء', 'شراء'].forEach(remove); }
      criteria.query = terms.split(/[\s،,]+/).filter(word => word && !['في','عن','اريد','ابحث','عقار'].includes(word)).join(' ');
      searchStarted = true;
      go('search');
    };
  }

  const homeRotators=[...document.querySelectorAll('[data-home-rotation]')];
  const homeCards=['المساعد الذكي','استكشف الخريطة','نصيحة عقارية'];
  let homeSlide=0, rotationTimer=null, rotationHome=null;
  let rotationPaused=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
  function showHomeSlide(index) {
    homeSlide=index;
    for (const group of homeRotators) {
      [...group.querySelectorAll('[data-home-slide]')].forEach((slide,position)=>{
        slide.toggleAttribute('inert',position!==index);
        slide.setAttribute('aria-hidden',String(position!==index));
      });
      [...group.querySelectorAll('[data-home-slide-number]')].forEach((control,position)=>{
        control.setAttribute('aria-pressed',String(position===index));
      });
      group.querySelector('[data-home-pause]').textContent=rotationPaused ? 'شغّل التبديل' : 'أوقف التبديل';
    }
  }
  function rotateHome(home) {
    if (rotationHome === home || !homeRotators.length) return;
    rotationHome=home;
    clearInterval(rotationTimer);
    if (!home) return;
    showHomeSlide(0);
    rotationTimer=setInterval(()=>{
      if (!rotationPaused && !document.hidden && !dialog.open && !homeRotators.some(group=>group.matches(':hover,:focus-within'))) {
        showHomeSlide((homeSlide+1)%homeCards.length);
      }
    },5000);
  }
  for (const group of homeRotators) {
    group.insertAdjacentHTML('beforeend','<div class="home-rotation-controls">'
      +homeCards.map((label,index)=>`<button class="rotation-dot" type="button" data-home-slide-number="${index}" aria-label="${label}"></button>`).join('')
      +'<button type="button" data-home-pause></button></div>');
    group.querySelector('.home-rotation-controls').addEventListener('click',event=>{
      const item=event.target.closest('button');
      if (!item) return;
      if (item.hasAttribute('data-home-pause')) {
        rotationPaused=!rotationPaused;
        showHomeSlide(homeSlide);
      } else {
        showHomeSlide(Number(item.dataset.homeSlideNumber));
      }
    });
  }

  function openMap(listingId, trigger) {
    if (!previewEnabled()) {
      const form = trigger?.closest('[data-web-form="live-search"]');
      if (form) {
        const data = new FormData(form), values = Object.fromEntries(data);
        values.types = data.getAll('types');
        try { live.applyFilters(values); }
        catch (error) { toast(error.inputMessage || 'راجع شروط البحث قبل فتح الخريطة.'); return; }
      }
      if (!['server-catalog','categories'].includes(currentView)) {
        live.applyFilters({governorate:homeCity,types:currentView === 'home' ? [...homeTypes] : []});
      }
      catalogMapParent = {view:currentView === 'categories' ? 'categories' : 'server-catalog', scroll:window.scrollY};
      live.applyMode('map'); go('server-catalog'); return;
    }
    const listing = listings.find(item => item.id === listingId);
    if (listing) mapCriteria = { ...defaultCriteria, city: listing.city, query: listing.title };
    else if (currentView === 'search') mapCriteria = { ...criteria };
    else if (currentView === 'categories') mapCriteria = { ...categoryFilters, type: categoryType, purpose: categoryPurpose };
    else mapCriteria = { ...defaultCriteria, city: homeCity };
    go('map');
  }

  function leaveCatalogMap() {
    if (previewEnabled() || live.mode !== 'map') { goBack('home'); return; }
    const parent = catalogMapParent ?? {view:'server-catalog',scroll:0};
    catalogMapParent = undefined;
    if (parent.view === 'categories') categoryLiveFilters = live.filters();
    live.applyMode('grid');
    go(parent.view, false);
    address(parent.view === 'categories' ? 'categories' : live.catalogRoute(), {replace:true});
    window.scrollTo(0,parent.scroll);
  }

  function navigate(hash) {
    navigationRevision += 1;
    if (catalogMapParent && live.mode === 'map' && !hash.includes('mode=map')
        && (hash === 'categories' || hash.startsWith('server-catalog'))) { leaveCatalogMap(); return; }
    if (live.restoreRoute(hash)) {
      go('server-catalog', false);
    } else if (panelRoute.test(hash)) {
      if (!previewEnabled()) {
        go('not-found',false);
        byId('other-view').innerHTML = web.page(web.notice('هذا رابط من المعاينة المحلية القديمة، وليس معرّف إعلان أو حساب منشور.')
          + '<div class="web-actions">' + web.anchor('server-catalog','تصفح الإعلانات المنشورة','primary')
          + web.anchor('live-projects','المشاريع','secondary') + web.anchor('live-brokers','دليل الدلالين','secondary') + '</div>');
        return;
      }
      const separator = hash.indexOf('/');
      const kind = hash.slice(0, separator), id = hash.slice(separator + 1);
      const valid = kind === 'property' ? hasListing(id) : kind === 'project' ? explore.hasProject(id)
        : window.AqerAndroidBrokers.hasProfile(id);
      if (!valid) { go(hash, false); return; }
      const base = history.state?.aqer?.base || panelBase(hash);
      const visible = currentView === 'web-document' ? documentRoute : currentView;
      if (base !== visible) {
        if (live.restoreRoute(base)) go('server-catalog', false);
        else if (!documentRoutes.test(base) || !openDocument(base, false)) go(base, false);
      }
      if (kind === 'property') detail(id, false);
      else if (kind === 'project') explore.showProject(id);
      else showBroker(id);
    } else if (currentView === hash) {
      dismissPanel(true);
    } else if (documentRoutes.test(hash) && openDocument(hash, false)) {
      return;
    } else go(hash, false);
  }

  function route() {
    if (renderedHash === location.hash && backScroll === null) return;
    const scroll = backScroll;
    renderedHash = location.hash;
    backScroll = null;
    closeMenus();
    navigate(location.hash.slice(1) || 'home');
    if (scroll !== null) window.scrollTo(0, scroll);
  }

  function pageBackTarget() {
    if (currentView === 'web-document') {
      if (platform.parent(documentRoute)) return platform.parent(documentRoute);
      const [kind, reference] = documentRoute.split('/');
      if (kind === 'record' && Object.hasOwn(views, reference)) return reference;
      return { guide: 'guides', 'live-property': 'server-catalog', thread: 'messages', 'thread-info': 'messages' }[kind] || 'directory';
    }
    if (platform.parent(currentView)) {
      const target = connectedRoute(platform.parent(currentView));
      return target === currentView ? 'account' : target;
    }
    if (currentView === 'compare') return 'categories';
    return ['saved', 'recent', 'login', 'profile'].includes(currentView) ? 'account' : 'home';
  }

  document.querySelectorAll('[data-art]').forEach(node => {
    node.classList.add('art');
    node.style.setProperty('--art', 'url(assets/android/' + node.dataset.art + '.svg)');
    node.style.setProperty('--size', (node.dataset.size || 18) + 'px');
  });
  document.querySelectorAll('[data-icon]').forEach(node => {
    node.innerHTML = icon(node.dataset.icon, Number(node.dataset.size) || 18);
  });
  document.querySelector('.skip').onclick = event => { event.preventDefault(); byId('main').focus(); };
  byId('region-top').onclick = picker;
  byId('home-types').innerHTML = categories.map(([label, type]) =>
    `<button class="type-button" type="button" data-home-type="${type}" aria-pressed="false">${art(type, 20)}${esc(label)}</button>`
  ).join('');
  byId('home-search').onsubmit = event => {
    event.preventDefault();
    const search = String(new FormData(event.currentTarget).get('home_query') ?? '').trim();
    if (previewEnabled()) {
      criteria = { ...defaultCriteria, query: search, city: homeCity };
      go('search');
    } else {
      live.applyFilters({search,governorate:homeCity,types:[...homeTypes]});
      live.applyMode('grid');
      go('server-catalog');
    }
  };
  byId('notifications').onclick = () => go('notifications');
  byId('quick-search').onclick = byId('float-search').onclick = smart;
  const homeShortcuts = document.querySelector('.home-shortcuts');
  const bottomNav = byId('bottom-nav');
  const comparisonTray = byId('comparison-tray');
  function positionHomeShortcuts() {
    const tray = comparisonTray.getBoundingClientRect();
    const clearance = Math.max(bottomNav.getBoundingClientRect().height,
      tray.height ? window.innerHeight - tray.top : 0);
    if (clearance > 0) homeShortcuts.style.setProperty('--home-shortcuts-clearance', clearance + 'px');
    else homeShortcuts.style.removeProperty('--home-shortcuts-clearance');
  }
  const homeClearanceObserver = new ResizeObserver(positionHomeShortcuts);
  homeClearanceObserver.observe(bottomNav);
  homeClearanceObserver.observe(comparisonTray);
  window.addEventListener('resize', positionHomeShortcuts);
  positionHomeShortcuts();
  document.querySelector('.nav-create-scrim').onclick = event => {
    const menu = event.currentTarget.closest('details');
    menu.open = false;
    menu.querySelector('summary').focus({ preventScroll: true });
  };
  byId('back').onclick = () => goBack(pageBackTarget());
  byId('close-panel').onclick = close;
  byId('compare-button').onclick = () => window.AqerPanels.compare();
  byId('compare-clear').onclick = () => { compareIds = []; write(compareKey, compareIds); render(); };

  document.addEventListener('submit', event => {
    if (event.defaultPrevented) return;
    const form = event.target;
    const webAction = form.dataset.webForm;
    if (!webAction && !['search-form', 'map-filters', 'project-filters', 'broker-filters'].includes(form.id)) return;
    event.preventDefault();
    const values = Object.fromEntries(new FormData(form));
    if (webAction === 'live-search') values.types = new FormData(form).getAll('types');
    if (webAction) {
      const result = auth.submit(webAction, values) || platform.submit(webAction, form) || live.submit(webAction, values)
        || workspace.submit(webAction, values) || web.submit(webAction, values);
      if (result === true) render();
      else if (typeof result === 'string' && result !== 'handled') openDocument(result);
      return;
    }
    if (form.id === 'search-form') {
      criteria = { ...criteria, ...values, query: values.query.trim() };
      searchStarted = true;
      page = 1;
    } else if (form.id === 'map-filters') {
      mapCriteria = { ...mapCriteria, ...values, query: values.query.trim() };
    } else if (form.id === 'project-filters') {
      projectCity = values.city;
      projectStage = values.stage;
    } else {
      brokerCity = values.city;
      brokerRole = values.role;
      brokerQuery = values.query.trim();
    }
    render();
  });
  document.addEventListener('input', event => {
    if (previewEnabled()) return;
    if (event.target.matches('[name=home_query]')) live.suggest(event.target, {governorate:homeCity,types:[...homeTypes]});
    else live.suggest(event.target);
  });
  document.addEventListener('change', event => {
    if (live.changeFilter(event.target)) return;
    if (!event.target.matches('[data-results-sort]')) return;
    const filters = currentView === 'categories' ? categoryFilters : criteria;
    filters.sort = event.target.value;
    page = 1;
    render();
    document.querySelector('[data-results-sort]')?.focus({ preventScroll: true });
  });
  document.addEventListener('invalid', event => {
    for (let disclosure = event.target.closest('details'); disclosure; disclosure = disclosure.parentElement.closest('details')) {
      if (!disclosure.closest('form[data-web-form]')) break;
      disclosure.open = true;
    }
  }, true);
  function closeMenus(except = null) {
    document.querySelectorAll('.site-menu[open]').forEach(menu => { if (menu !== except) menu.open = false; });
  }

  document.addEventListener('click', e => {
    const elements = '[data-view],[data-type],[data-rental-type],[data-purpose],[data-detail],[data-save],[data-compare],[data-rail-action],[data-open-map],[data-map-listing],'
      + '[data-smart],[data-drafts],[data-new-draft],[data-edit-draft],[data-filter],[data-more],[data-regions],[data-open-broker],'
      + '[data-project],[data-clear-map],[data-search-city],[data-web-detail],[data-open-compare],[data-web-action],[data-catalog-map],[data-reset-search],[data-home-type]';
    const button = e.target.closest(elements);
    closeMenus(button ? null : e.target.closest('.site-menu'));
    if (!button || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    const data = button.dataset;
    if (data.homeType && categories.some(([, type]) => type === data.homeType)) {
      if (!homeTypes.delete(data.homeType)) homeTypes.add(data.homeType);
      button.setAttribute('aria-pressed', String(homeTypes.has(data.homeType)));
      void live.mount();
      return;
    }
    if ('catalogMap' in data) {
      e.preventDefault();
      live.applyMode('map');
      go('server-catalog');
      return;
    }
    if (data.webDetail) { e.preventDefault(); openDocument(data.webDetail); return; }
    if (data.webAction) {
      e.preventDefault();
      const result = auth.action(data.webAction) || platform.action(data.webAction, button) || live.action(data.webAction, button) || workspace.action(data.webAction);
      if (result === true) render();
      return;
    }
    if (data.searchCity) { e.preventDefault(); criteria = { ...defaultCriteria, city: data.searchCity }; go('search'); return; }
    if (data.view) { e.preventDefault(); go(data.view); return; }
    if (data.detail) { e.preventDefault(); detail(data.detail); return; }
    if (data.project) { e.preventDefault(); if (!previewEnabled()) { go('live-projects'); return; } rememberDetail('project', data.project); explore.showProject(data.project); return; }
    if (data.save) { toggleSaved(data.save); return; }
    if (data.compare) { toggleCompare(data.compare); return; }
    if (data.rentalType && !previewEnabled()) {
      const active = live.filters(), selected = new Set(active.types?.length ? active.types : [active.type].filter(Boolean));
      if (!selected.delete(data.rentalType)) selected.add(data.rentalType);
      live.applySelection({type:'',types:[...selected].filter(type=>['apartment','house'].includes(type))});
      render(); return;
    }
    if ('type' in data) {
      categoryType = data.type;
      if (!previewEnabled()) {
        live.applySelection({type:categories.find(([label]) => label === categoryType)?.[1] ?? ''});
      }
      page = 1;
      render();
      return;
    }
    if ('purpose' in data) {
      categoryPurpose = data.purpose;
      if (!previewEnabled()) live.applySelection({purpose:categoryPurpose === 'بيع' ? 'sale' : categoryPurpose === 'إيجار' ? 'rent' : ''});
      page = 1; render(); return;
    }
    if (data.railAction === 'brokers') {
      brokerCity = homeCity;
      brokerRole = brokerQuery = '';
      go('brokers');
      return;
    }
    if (data.railAction) { go(data.railAction); return; }
    if (data.openBroker) {
      e.preventDefault();
      if (!previewEnabled()) { go('live-brokers'); return; }
      rememberDetail('broker', data.openBroker);
      showBroker(data.openBroker);
      return;
    }
    if ('openMap' in data) { e.preventDefault(); openMap(undefined, button); return; }
    if (data.mapListing) { openMap(data.mapListing); return; }
    if ('clearMap' in data) { mapCriteria = { ...defaultCriteria }; render(); return; }
    if ('resetSearch' in data) { criteria = { ...defaultCriteria }; page = 1; render(); byId('query')?.focus(); return; }
    if ('filter' in data) { filters(); return; }
    if ('smart' in data) { smart(); return; }
    if ('openCompare' in data) { window.AqerPanels.compare(); return; }
    if ('newDraft' in data) { window.AqerPanels.newDraft(); return; }
    if (data.editDraft) { window.AqerPanels.editDraft(data.editDraft); return; }
    if ('drafts' in data) { window.AqerPanels.drafts(); return; }
    if ('regions' in data) { picker(); return; }
    if ('more' in data) { page += 1; render(); return; }
  });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || dialog.open) return;
    const activeMenu = document.activeElement?.closest('.site-menu[open]');
    closeMenus();
    activeMenu?.querySelector('summary')?.focus({ preventScroll: true });
  });
  document.addEventListener('error', event => {
    const image = event.target;
    if (!image.matches?.('[data-live-image]')) return;
    const thumbnail = image.parentElement?.querySelector('[data-live-thumbnail]');
    if (thumbnail && image.currentSrc !== image.src) {
      thumbnail.remove();
      return;
    }
    image.removeAttribute('data-live-image');
    image.setAttribute('data-missing-image', '');
    image.src = 'assets/aqer-mark.svg';
  }, true);

  dialog.addEventListener('cancel', e => { e.preventDefault(); close(); });
  dialog.addEventListener('click', e => {
    if (e.target !== dialog) return;
    const bounds = dialog.getBoundingClientRect();
    if (e.clientX < bounds.left || e.clientX > bounds.right || e.clientY < bounds.top || e.clientY > bounds.bottom) close();
  });
  window.addEventListener('popstate', route);
  window.addEventListener('hashchange', route);
  workspace.init();
  auth.onChange?.(({reason} = {}) => {
    smartDraft = null;
    live.cancelSemantic(true);
    explore.disposeMap(true);
    live.clearAccount();
    dismissPanel(false);
    if (currentView === 'login' && ['signed-in','cookie-restored'].includes(reason) && window.AqerAdmin.mode()) {
      go('admin-live');
      return;
    }
    render();
  });
  if (location.hash && location.hash !== '#home') navigate(location.hash.slice(1));
  else render();
  void auth.ready?.();
})();
