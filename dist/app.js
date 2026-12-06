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
  const categories = [['شقق', 'apartment'], ['منازل', 'house'], ['فلل', 'villa'], ['عمائر', 'building'],
    ['أراضٍ', 'land'], ['محلات', 'shop'], ['مكاتب', 'office'], ['مزارع', 'farm']];
  const cities = ['أمانة العاصمة', 'صنعاء', 'عدن', 'تعز', 'حضرموت', 'إب', 'الحديدة', 'مأرب', 'لحج', 'ذمار',
    'عمران', 'البيضاء', 'أبين', 'شبوة', 'صعدة', 'حجة', 'الجوف', 'المهرة', 'الضالع', 'المحويت', 'ريمة', 'أرخبيل سقطرى'];
  const cityOptions = [['', 'كل المحافظات'], ...cities.map(city => [city, city])];
  const typeOptions = [['', 'كل الأنواع'], ...categories.map(([type]) => [type, type])];
  const purposeOptions = [['', 'الكل'], ['بيع', 'للبيع'], ['إيجار', 'للإيجار']];
  const number = new Intl.NumberFormat('ar-YE');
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
  let saves = readIds(savedKey), compareIds = readIds(compareKey).slice(0, 2), recentIds = readIds(recentKey);
  let homeCity = read('aqer.location', 'صنعاء');
  if (!cities.includes(homeCity)) homeCity = 'صنعاء';
  let homeType = '';
  let categoryPurpose = 'إيجار', categoryType = '';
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
    home: 'عقار اليمن', categories: 'الأقسام', messages: 'الرسائل', account: 'حسابي',
    search: 'البحث عن عقار', latest: 'أحدث العقارات', spotlight: 'عقارات تستحق نظرة',
    recent: 'شوهد مؤخرًا', saved: 'المفضلة', notifications: 'الإشعارات',
    map: 'خريطة العقارات', projects: 'المشاريع العقارية', brokers: 'دليل الدلالين والمكاتب',
    'web-document': 'التفاصيل', 'not-found': 'الصفحة غير متاحة', ...auth.views, ...web.views, ...workspace.views, ...platform.views,
  };
  const menu = ['home', 'categories', 'messages', 'account'];
  const dialog = byId('panel');
  let focusBefore, panelBack, toastTimer;

  function toast(text) {
    byId('toast').textContent = text;
    byId('toast').classList.add('on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => byId('toast').classList.remove('on'), 2200);
  }

  function open(title, html, options = {}) {
    panelBack = options.onBack;
    byId('close-panel').setAttribute('aria-label', options.backLabel || 'إغلاق اللوحة');
    byId('dialog-title').textContent = title;
    const toolbar = document.querySelector('[data-detail-toolbar]');
    toolbar.innerHTML = options.actions || '';
    toolbar.onclick = null;
    byId('dialog-body').innerHTML = html;
    for (const style of ['wide', 'sheet', 'screen']) dialog.classList.toggle(style, Boolean(options[style]));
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
    renderedHash = location.hash;
    backScroll = null;
  }

  function dismissPanel(restoreFocus) {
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
    const profile = window.AqerAndroidBrokers.detail(id);
    if (profile) open('ملف الدلال', profile, { wide: true, screen: true });
  }

  window.aqUI = {
    open, close, icon, esc, toast, refresh: render, price: item => number.format(item.price), detail,
    isSaved: id => saves.includes(id), toggleSaved, toggleCompare,
    compared: () => rowsFor(compareIds),
    all: () => listings, title: view => views[view], select: selectLabel, cities, cityOptions, typeOptions,
    view: () => currentView, authNavigation, catalogAddress,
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

  function typeRow(selected, isHome) {
    const types = isHome ? categories : [categories[0], categories[1], categories[2], categories[3],
      categories[4], categories[7], categories[5], categories[6]];
    const button = ([label, asset], value = label) =>
      '<button class="type-button" data-type="' + esc(value) + '" aria-pressed="' + (value === selected)
      + '">' + (asset ? art(asset) : '') + esc(label) + '</button>';
    return (isHome ? '' : button(['الكل', null], '')) + types.map(type => button(type)).join('');
  }

  function modelHome() {
    const regional = matching({ city: homeCity, type: homeType });
    const recent = rowsFor(recentIds).slice(0, 6);
    const options = { savedIds: saves, compareIds };
    const brokerRail = homeType ? '' : (window.AqerAndroidBrokers?.rail(homeCity) || '');
    const previousWrap = byId('home-feed');
    const scrollPositions = [...previousWrap.querySelectorAll('.android-rail-row, .android-broker-row')]
      .map(row => row.scrollLeft);
    byId('header-city').textContent = homeCity;
    const desktopSearch = byId('wide-home-search');
    if (!desktopSearch.hasChildNodes()) {
      desktopSearch.classList.add('is-search');
      desktopSearch.innerHTML = searchFields({ ...defaultCriteria, city: homeCity });
    }
    byId('home-types').querySelectorAll('[data-type]').forEach(btn => {
      btn.setAttribute('aria-pressed', String(btn.dataset.type === homeType));
    });
    const latest = regional.length ? rails.rail('أحدث عقارات المعاينة', regional.slice(0, 8), { ...options, actionId: 'latest' }) : '';
    const worth = regional.length > 1 ? rails.rail('عقارات تستحق نظرة', regional.filter((_,i) => i % 2 === 0).slice(0, 6),
      { ...options, actionId: 'spotlight', wide: true }) : '';
    previousWrap.innerHTML = brokerRail + latest + worth + (regional.length ? '' : empty('لا توجد عقارات مطابقة الآن', 'اختر نوع عقار أو محافظة أخرى.'))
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
    const row = (action, label, glyph, note = '') => '<button class="account-link" ' + action + '>'
      + icon(glyph, 20) + '<span>' + label + '</span>' + note + icon('chevron-left', 17) + '</button>';
    return '<div class="account-banner"><h1>حسابي</h1></div><div class="account-content"><div class="account-welcome">'
      + '<div class="account-avatar">' + art('account', 30) + '</div><div><h2>حسابي</h2><p>يمكنك الدخول بحساب عقار اليمن، وتجربة القوائم والرسائل المحفوظة في هذا المتصفح.</p></div></div>'
      + auth.accountCard()
      + (window.AqerAdmin?.entry() ? '<div class="web-actions admin-entry">' + window.AqerAdmin.entry() + '</div>' : '')
      + '<section class="account-links"><h2>تصفّح العقارات</h2>'
      + row('data-smart', 'البحث الذكي', 'sparkles')
      + row('data-view="saved"', 'المفضلة', 'heart', saves.length ? '<small>' + number.format(saves.length) + '</small>' : '')
      + row('data-view="recent"', 'شوهد مؤخرًا', 'clock')
      + row('data-view="saved-searches"', 'البحوث المحفوظة', 'bookmark')
      + row('data-view="property-journey"', 'رحلة البحث عن عقار', 'home')
      + row('data-view="compare"', 'المقارنة', 'compare') + '</section>'
      + '<section class="account-links"><h2>الحساب والخدمات</h2>'
      + row('data-view="account-profile"', 'الملف الشخصي', 'account')
      + row('data-view="profile"', 'التفضيلات', 'layers') + row('data-view="safety"', 'الخصوصية والبيانات', 'bookmark')
      + row('data-view="account-privacy"', 'أمان الحساب', 'bookmark') + row('data-view="appearance"', 'المظهر', 'layers')
      + row('data-view="account-verification"', 'متابعة التوثيق', 'account')
      + row('data-view="notifications"', 'الإشعارات', 'inbox') + row('data-view="messages"', 'الرسائل', 'chat')
      + row('data-view="notification-preferences"', 'تفضيلات الإشعارات', 'inbox')
      + row('data-view="services"', 'الخدمات العقارية', 'grid') + row('data-view="my-listings"', 'إعلاناتي ومسوداتي', 'edit')
      + row('data-view="support"', 'مركز المساعدة', 'inbox') + row('data-view="directory"', 'كل صفحات الموقع', 'menu')
      + row('data-view="work-center"', 'المدفوعات ومساحات العمل', 'grid')
      + '</section></div>';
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

  function summary(rows, title, filter = false) {
    return '<section class="results">'
      + (title ? '<div class="results-head"><h2>' + esc(title) + '</h2>'
        + '<div class="results-tools">' + (filter ? '<button class="filter-toggle" data-filter>' + art('filter', 14) + 'تصفية</button>' : '')
        + (filter || currentView === 'search' ? sortControl() : '') + '</div></div>' : '')
      + cards(rows) + '</section>';
  }

  function categoriesView() {
    const purposes = [['إيجار', 'للإيجار', 'key'], ['بيع', 'للبيع', 'tag']];
    const pair = purposes.map(([purpose, label, glyph]) => '<button class="purpose-button" data-purpose="'
      + purpose + '" aria-pressed="' + (purpose === categoryPurpose) + '">' + icon(glyph, 20) + label + '</button>').join('');
    const rows = matching({ ...categoryFilters, purpose: categoryPurpose, type: categoryType });
    const title = categoryType || (categoryPurpose === 'إيجار' ? 'عقارات للإيجار' : 'عقارات للبيع');
    return '<div class="purpose-row">' + pair + '</div><div class="type-rail" role="group" aria-label="أنواع العقارات">'
      + typeRow(categoryType, false) + '</div>' + summary(rows, title, true);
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
      messages: ['account-inbox','رسائل حساب عقار اليمن'],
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
    const option = supplementLinks[currentView];
    if (supplemental !== null && option) {
      return '<div class="web-actions platform-links platform-entry">' + web.anchor(...option,'primary') + '</div>' + supplemental;
    }
    if (supplemental !== null) return supplemental;
    const rows = matching({ city: homeCity, type: homeType });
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
    if (currentView === 'server-catalog') address(live.catalogRoute());
  }

  function render() {
    explore.disposeMap();
    window.AqerDisposeListingMap?.();
    const home = currentView === 'home';
    const inAdmin = platform.isAdmin(currentView === 'web-document' ? documentRoute : currentView);
    document.body.classList.toggle('admin-open', inAdmin);
    const showTabs = menu.includes(currentView);
    const boxed = !home && currentView !== 'account';
    byId('home-bar').hidden = byId('home').hidden = !home;
    byId('sub-bar').hidden = !boxed || inAdmin;
    byId('back').hidden = showTabs;
    const title = currentView === 'web-document' ? resolveDocument(documentRoute)?.[0] ?? views[currentView] : views[currentView];
    byId('screen-title').textContent = title;
    document.title = home ? 'عقار اليمن' : title + ' · عقار اليمن';
    authNavigation();
    byId('desktop-city').textContent = homeCity;
    byId('demo-note').hidden = currentView === 'server-catalog' || Object.hasOwn(auth.views,currentView) ||
      Object.hasOwn(platform.views,currentView) || (currentView === 'web-document' && /^(live-property|platform)\//.test(documentRoute));
    byId('other-view').hidden = home;
    byId('bottom-nav').hidden = !showTabs || inAdmin;
    document.body.classList.toggle('standalone', !showTabs);
    document.querySelector('.float-actions').hidden = !home;
    const navItems = { home: ['home', 'home_active'], categories: ['dashboard', 'dashboard'],
      messages: ['chat', 'chat_active'], account: ['account', 'account'] };
    document.querySelectorAll('.nav-inner a').forEach(link => {
      const view = link.dataset.view;
      const isActive = view === currentView;
      if (isActive) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
      link.querySelector('i').style.setProperty('--art', 'url(assets/android/' + navItems[view][Number(isActive)] + '.svg)');
    });
    document.querySelectorAll('.desktop-navigation a[data-view]').forEach(link => {
      if (link.dataset.view === currentView) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    });
    if (home) {
      byId('other-view').replaceChildren();
      modelHome();
    }
    else byId('other-view').innerHTML = otherView();
    if (currentView === 'map') explore.mountMap(matching(mapCriteria));
    live.mount();
    platform.mount();
    byId('comparison-tray').hidden = compareIds.length === 0;
    byId('compare-button').textContent = compareIds.length === 2 ? 'قارن العقارين (٢/٢)' : 'اختر العقار الثاني (١/٢)';
    byId('compare-button').disabled = compareIds.length < 2;
  }

  function go(view, push = true) {
    const requested = view;
    if (view === 'admin' || view === 'admin-live') view = window.AqerAdmin.initial();
    if (view === 'support-workspace') view = 'admin-support';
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
    if (!resolveDocument(path)) return false;
    documentRoute = path;
    if (push) address(path);
    go('web-document', false);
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
      const desktopCityField = byId('wide-home-search').elements.namedItem('city');
      if (desktopCityField) desktopCityField.value = selected;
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
    const hints = ['شقة للبيع في صنعاء', 'فيلا للإيجار في بيت بوس', 'أرض في السنينة'];
    open('بحث ذكي', '<form id="smart-form" class="form-stack"><label>صف العقار اللي تبحث عنه بكلماتك'
      + '<input id="smart-text" required placeholder="مثال، شقة للبيع في صنعاء"></label><div class="suggestions">'
      + hints.map((hint,i) => '<button class="chip" type="button" data-hint="' + i + '">' + hint + '</button>').join('')
      + '</div><button class="primary" type="submit">تنفيذ</button></form>', {screen:true});
    const form = byId('smart-form');
    form.onclick = e => {
      const button = e.target.closest('[data-hint]');
      if (button) byId('smart-text').value = hints[button.dataset.hint];
    };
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

  function openMap(listingId) {
    const listing = listings.find(item => item.id === listingId);
    if (listing) mapCriteria = { ...defaultCriteria, city: listing.city, query: listing.title };
    else if (currentView === 'search') mapCriteria = { ...criteria };
    else if (currentView === 'categories') mapCriteria = { ...categoryFilters, type: categoryType, purpose: categoryPurpose };
    else mapCriteria = { ...defaultCriteria, city: homeCity, type: homeType };
    go('map');
  }

  function navigate(hash) {
    if (live.restoreRoute(hash)) {
      go('server-catalog', false);
    } else if (panelRoute.test(hash)) {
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
    if (platform.parent(currentView)) return platform.parent(currentView);
    return ['saved', 'recent', 'login', 'profile'].includes(currentView) ? 'account' : 'home';
  }

  byId('home-types').innerHTML = typeRow('', true);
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
  byId('notifications').onclick = () => go('notifications');
  byId('start-search').onclick = () => {
    criteria = { ...defaultCriteria };
    go('search');
    byId('query')?.focus();
  };
  byId('quick-search').onclick = byId('float-search').onclick = smart;
  byId('back').onclick = () => goBack(pageBackTarget());
  byId('close-panel').onclick = close;
  byId('compare-button').onclick = () => window.AqerPanels.compare();
  byId('compare-clear').onclick = () => { compareIds = []; write(compareKey, compareIds); render(); };

  document.addEventListener('submit', event => {
    const form = event.target;
    const webAction = form.dataset.webForm;
    if (!webAction && !['search-form', 'wide-home-search', 'map-filters', 'project-filters', 'broker-filters'].includes(form.id)) return;
    event.preventDefault();
    const values = Object.fromEntries(new FormData(form));
    if (webAction) {
      const result = auth.submit(webAction, values) || platform.submit(webAction, form) || live.submit(webAction, values)
        || workspace.submit(webAction, values) || web.submit(webAction, values);
      if (result === true) render();
      else if (typeof result === 'string' && result !== 'handled') openDocument(result);
      return;
    }
    if (form.id === 'wide-home-search') {
      live.startBrowse(values);
      go('server-catalog');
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
  document.addEventListener('change', event => {
    if (!event.target.matches('[data-results-sort]')) return;
    const filters = currentView === 'categories' ? categoryFilters : criteria;
    filters.sort = event.target.value;
    page = 1;
    render();
    document.querySelector('[data-results-sort]')?.focus({ preventScroll: true });
  });
  function closeMenus(except = null) {
    document.querySelectorAll('.site-menu[open]').forEach(menu => { if (menu !== except) menu.open = false; });
  }

  document.addEventListener('click', e => {
    const elements = '[data-view],[data-type],[data-purpose],[data-detail],[data-save],[data-compare],[data-rail-action],[data-open-map],[data-map-listing],'
      + '[data-smart],[data-drafts],[data-new-draft],[data-edit-draft],[data-filter],[data-more],[data-regions],[data-open-broker],'
      + '[data-project],[data-clear-map],[data-search-city],[data-web-detail],[data-open-compare],[data-web-action],[data-catalog-map],[data-reset-search]';
    const button = e.target.closest(elements);
    closeMenus(button ? null : e.target.closest('.site-menu'));
    if (!button || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    const data = button.dataset;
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
    if (data.project) { e.preventDefault(); rememberDetail('project', data.project); explore.showProject(data.project); return; }
    if (data.save) { toggleSaved(data.save); return; }
    if (data.compare) { toggleCompare(data.compare); return; }
    if ('type' in data) {
      if (currentView === 'home') homeType = homeType === data.type ? '' : data.type;
      else categoryType = data.type;
      page = 1;
      render();
      return;
    }
    if (data.purpose) { categoryPurpose = data.purpose; page = 1; render(); return; }
    if (data.railAction === 'brokers') {
      brokerCity = homeCity;
      brokerRole = brokerQuery = '';
      go('brokers');
      return;
    }
    if (data.railAction) { go(data.railAction); return; }
    if (data.openBroker) {
      e.preventDefault();
      rememberDetail('broker', data.openBroker);
      showBroker(data.openBroker);
      return;
    }
    if ('openMap' in data) { e.preventDefault(); openMap(); return; }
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
  if (location.hash && location.hash !== '#home') navigate(location.hash.slice(1));
  else render();
})();
