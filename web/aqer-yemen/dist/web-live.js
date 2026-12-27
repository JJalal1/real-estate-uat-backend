(() => {
  'use strict';

  const types = [
    ['', 'كل أنواع العقارات'], ['apartment', 'شقة'], ['house', 'منزل'], ['villa', 'فيلا'],
    ['building', 'عمارة'], ['floor', 'دور'], ['land', 'أرض'], ['shop', 'محل'], ['office', 'مكتب'], ['farm', 'مزرعة'],
  ];
  const typeNames = new Map(types);
  const purposes = [['', 'الكل'], ['sale', 'للبيع'], ['rent', 'للإيجار']];
  const currencies = new Map([['YER','ريال يمني'],['YER_NEW','ريال يمني جديد'],['SAR','ريال سعودي'],['USD','دولار أمريكي']]);
  const sorts = [['latest', 'الأحدث'], ['price_asc', 'السعر الأقل'], ['price_desc', 'السعر الأعلى']];
  // PropertyDiscoveryFilterService + CategoryListingFeatures at 0120d7b2.
  // Keep one parser for typed search, AI results, shared links and saved searches.
  const extraFilters = {
    min_area_m2:{label:'المساحة الأدنى (م²)',kind:'number',scope:'area_value'},
    max_area_m2:{label:'المساحة الأعلى (م²)',kind:'number',scope:'area_value'},
    min_bathrooms:{label:'الحد الأدنى للحمامات',kind:'integer',max:50,scope:'bathrooms'},
    min_monthly_rent:{label:'الإيجار الشهري الأدنى',kind:'number',scope:'monthly_rent'},
    max_monthly_rent:{label:'الإيجار الشهري الأعلى',kind:'number',scope:'monthly_rent'},
    has_parking:{label:'موقف سيارة',kind:'boolean',scope:'has_parking'},
    floor_number:{label:'رقم الدور',kind:'text',max:32,scope:'floor_number'},
    unit_occupies_entire_floor:{label:'دور كامل',kind:'boolean',scope:'unit_occupies_entire_floor'},
    building_facade:{label:'واجهة العقار',kind:'enum',scope:'building_facade',choices:[['north','شمالية'],['south','جنوبية'],['east','شرقية'],['west','غربية'],['northeast','شمالية شرقية'],['northwest','شمالية غربية'],['southeast','جنوبية شرقية'],['southwest','جنوبية غربية'],['multiple','أكثر من واجهة']]},
    min_parking_spaces:{label:'الحد الأدنى للمواقف',kind:'integer',min:1,max:100,scope:'parking_spaces'},
    has_separate_majlis:{label:'مجلس مستقل',kind:'boolean',scope:'has_separate_majlis'},
    has_majlis_bathroom:{label:'حمام المجلس',kind:'boolean',scope:'has_majlis_bathroom'},
    land_use:{label:'استخدام الأرض',kind:'enum',scope:'land_use',choices:[['residential','سكني'],['commercial','تجاري'],['agricultural','زراعي'],['mixed','مختلط']]},
    min_street_width:{label:'عرض الشارع الأدنى (م)',kind:'number',min:0.01,max:1000,decimals:2,scope:'street_width_m'},
    has_yard:{label:'حوش',kind:'boolean',scope:'has_yard'},
    min_office_rooms:{label:'الحد الأدنى لغرف المكتب',kind:'integer',min:1,max:100,scope:'office_rooms'},
    farm_water_source:{label:'مصدر مياه المزرعة',kind:'enum',scope:'farm_water_source',choices:[['well','بئر'],['network','شبكة'],['rain','أمطار'],['other','آخر']]},
    farm_crop_type:{label:'محصول المزرعة',kind:'enum',scope:'farm_crop_type',choices:[['fruit','فواكه'],['vegetables','خضروات'],['grains','حبوب'],['mixed','مختلط'],['other','آخر']]},
    has_section_elevator:{label:'مصعد',kind:'boolean',scope:'section_elevator'},
    min_floors:{label:'الحد الأدنى للأدوار',kind:'integer',min:1,max:50,scope:'floors_count'},
    min_total_units:{label:'الحد الأدنى للوحدات',kind:'integer',min:1,max:5000,scope:'units_per_floor'},
    min_shop_openings:{label:'الحد الأدنى لفتحات المحل',kind:'integer',min:1,max:100,scope:'shop_openings'},
  };
  const contextFilters = {
    governorate_code:{label:'نطاق المحافظة المحفوظ',kind:'code'},advertiser_id:{label:'إعلانات المعلن',kind:'integer',min:1,max:999999999999},
    spotlight:{label:'إعلانات مميزة',kind:'boolean'},
    latitude:{label:'خط العرض',kind:'number',min:-90,max:90},longitude:{label:'خط الطول',kind:'number',min:-180,max:180},
    radius_km:{label:'نطاق البحث (كم)',kind:'number',min:0.1,max:100},
    south:{label:'حد الخريطة الجنوبي',kind:'number',min:-90,max:90},north:{label:'حد الخريطة الشمالي',kind:'number',min:-90,max:90},
    west:{label:'حد الخريطة الغربي',kind:'number',min:-180,max:180},east:{label:'حد الخريطة الشرقي',kind:'number',min:-180,max:180},
    area_polygon:{label:'منطقة مرسومة محفوظة',kind:'polygon'},
    has_elevator:{label:'شرط المصعد القديم',kind:'boolean',scope:'has_elevator'},
  };
  const definitions = {
    search:{label:'الكلمات',kind:'text',max:120},governorate:{label:'المحافظة',kind:'text',max:120},
    type:{label:'النوع',kind:'enum',choices:types},purpose:{label:'الغرض',kind:'enum',choices:purposes},
    currency:{label:'العملة',kind:'enum',choices:[...currencies]},sort:{label:'الترتيب',kind:'enum',choices:sorts},
    min_price:{label:'السعر الأدنى',kind:'number'},max_price:{label:'السعر الأعلى',kind:'number'},
    min_bedrooms:{label:'الحد الأدنى لغرف النوم',kind:'integer',max:50,scope:'bedrooms'},
    ...extraFilters,...contextFilters,
  };
  const defaults = {...Object.fromEntries(Object.keys(definitions).map(key=>[key,''])),sort:'latest',types:[]};
  const collectionKeys = { saved: 'aqer.web.live-saved.1', recent: 'aqer.web.live-recent.1', compare: 'aqer.web.live-compare.1' };
  const modes = new Map([['grid', 'شبكة'], ['list', 'قائمة'], ['map', 'خريطة']]);
  const placeholder = 'assets/aqer-mark.svg';
  const web = window.AqerWeb;
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  const icon = (name, size = 18) => window.aqIcon?.(name, size) ?? '';
  const number = new Intl.NumberFormat('ar-YE', { maximumFractionDigits: 2 });
  const cache = new Map();
  const inFlight = new Map();
  let pageLoad, homeLoad;
  const displayed = new Map();
  let parameters = { ...defaults };
  let page = 1, lastPage = 1, mode = readMode();
  let gallery = { id: '', index: 0 };
  let filterError = '';
  let semanticQuery = '', semanticTransfer;
  let favoriteScope = '', favoriteIds = null, favoritePending = null;
  let favoriteRevision = 0;
  const favoriteStates = new Map();
  const favoriteWrites = new Set();
  let homeRequest = 0;
  const accountScope = () => `${window.AqerAuth?.accountId?.() ?? 0}:${window.AqerAuth?.scope?.() ?? 0}`;

  function clearAccount() {
    favoriteScope = ''; favoriteIds = null; favoritePending = null; favoriteWrites.clear();
    favoriteRevision += 1; favoriteStates.clear();
    updateFavoriteButtons();
  }

  function updateFavoriteButtons() {
    const valid = favoriteScope === accountScope();
    document.querySelectorAll?.('[data-web-action^="live-saved/"]').forEach(button => {
      const id = button.dataset.webAction.split('/')[1];
      const active = valid && (favoriteStates.get(id) ?? favoriteIds?.has(id)) === true;
      button.setAttribute('aria-pressed',String(active));
      updateActionLabel(button, active ? 'إزالة من المفضلة' : 'احفظ في المفضلة');
    });
  }

  async function ensureFavorites() {
    const auth = window.AqerAuth;
    await auth?.ready?.();
    if (!auth?.signedIn()) { clearAccount(); return new Set(); }
    const scope = accountScope();
    if (favoriteScope === scope && favoriteIds) return favoriteIds;
    if (favoritePending?.scope === scope) return favoritePending.promise;
    const revision = favoriteRevision;
    const promise = auth.request('/favorites/ids',{authorized:true}).then(result => {
      if (scope !== accountScope() || !auth.signedIn() || revision !== favoriteRevision) throw new Error('Favorite state changed');
      const ids = result?.data?.property_ids;
      if (!Array.isArray(ids) || ids.some(id => !/^[1-9]\d{0,13}$/.test(String(id)))) throw new Error('Invalid favorites response');
      favoriteScope = scope; favoriteIds = new Set(ids.map(String)); favoriteStates.clear(); updateFavoriteButtons();
      return favoriteIds;
    }).finally(() => { if (favoritePending?.promise === promise) favoritePending = null; });
    favoritePending = {scope,promise};
    return promise;
  }

  async function toggleFavorite(id, trigger) {
    const auth = window.AqerAuth;
    await auth?.ready?.();
    if (!auth?.signedIn()) { ui().toast('سجّل الدخول لحفظ العقار في حسابك.'); ui().openWebRoute('login'); return; }
    const scope = accountScope(), key = `${scope}:${id}`;
    if (!/^[1-9]\d{0,13}$/.test(id) || favoriteWrites.has(key)) return;
    favoriteWrites.add(key); trigger.disabled = true;
    try {
      // Read the authoritative state before toggling, including changes on another device.
      const status = await auth.request('/properties/' + id + '/favorite',{authorized:true});
      if (scope !== accountScope()) return;
      const active = status?.data?.is_favorited;
      if (String(status?.data?.property_id) !== id || typeof active !== 'boolean') throw new Error('Invalid favorite state');
      const result = await auth.request('/properties/' + id + '/favorite',{
        authorized:true,method:active ? 'DELETE' : 'PUT',
      });
      if (scope !== accountScope()) return;
      if (String(result?.data?.property_id) !== id || result?.data?.is_favorited !== !active) {
        favoriteIds = null;
        throw new Error('Unconfirmed favorite change');
      }
      favoriteRevision += 1; favoritePending = null;
      if (favoriteScope !== scope) { favoriteScope = scope; favoriteIds = null; }
      favoriteStates.set(id,!active);
      if (favoriteIds) { if (active) favoriteIds.delete(id); else favoriteIds.add(id); }
      trigger.setAttribute('aria-pressed',String(!active));
      updateActionLabel(trigger, active ? 'احفظ في المفضلة' : 'إزالة من المفضلة');
      updateFavoriteButtons();
      ui().toast(active ? 'أُزيل العقار من مفضلة حسابك.' : 'حُفظ العقار في حسابك.');
    } catch (error) {
      if (scope !== accountScope()) return;
      ui().toast(error.status === 401 ? 'سجّل الدخول من جديد لحفظ العقار.'
        : error.status === 404 ? 'هذا العقار غير متاح للحفظ الآن.'
        : error.status === 429 ? window.AqerApi.retryMessage(error)
        : 'تعذّر تأكيد تغيير المفضلة. أعد فتح مفضلة حسابك للتحقق.');
    } finally {
      favoriteWrites.delete(key);
      if (trigger.isConnected) trigger.disabled = false;
    }
  }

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

  function applyFilters(input) {
    parameters = chooseFilters(input); page = 1; filterError = '';
  }

  function applySelection(selection) {
    const next={...parameters,...selection};
    if (Object.hasOwn(selection,'type')) next.types=[];
    for (const key of Object.keys(definitions)) if (!appliesFilter(key,next)) next[key]='';
    applyFilters(next);
  }

  let searchReceipt;
  async function refineSearch(message, revision, current = {}, signal) {
    // These two explicit ranges belong to the catalog, not the AI contract.
    // Keep them and sorting locally across a successful refinement.
    const {sort,min_monthly_rent,max_monthly_rent,has_elevator,...active} = current;
    const filters = savedFilters(active);
    if (filters.type === 'floor') throw filterFault('شرط الدور التاريخي متاح في البحث اليدوي. يمكنك تغيير النوع قبل استخدام البحث الذكي.');
    const scope = accountScope();
    const response = await window.AqerAuth.request('/ai/search',{
      method:'POST',signal,...(window.AqerAuth.signedIn?.() ? {authorized:true} : {}),body:{message:message.trim(),filters,revision},
    });
    const result = response?.data;
    if (result?.revision !== revision || !result.filters || typeof result.filters !== 'object' || Array.isArray(result.filters)) {
      throw new Error('Invalid search interpretation');
    }
    if (!signal?.aborted && scope === accountScope()) searchReceipt = {value:result.ai_receipt,scope};
    return chooseFilters({sort,min_monthly_rent,max_monthly_rent,...result.filters});
  }

  function filterFault(message) { return Object.assign(new Error(message),{inputMessage:message}); }

  function appliesFilter(key, filters) {
    const rule = window.AqerListingSchema?.definition.fields[definitions[key]?.scope];
    if (!rule) return true;
    if (rule.retired) return false;
    const selected = filters.types?.length ? filters.types : [filters.type || null];
    return selected.every(type => {
      const scope = {type:type === 'floor' ? 'apartment' : type,purpose:filters.purpose || null};
      return (!scope.type || !rule.types || rule.types.includes(scope.type))
        && (!scope.purpose || !rule.purposes || rule.purposes.includes(scope.purpose))
        && !(rule.exclude ?? []).some(test=>Object.entries(test).every(([k,value])=>scope[k]===value));
    });
  }

  function chooseFilters(input) {
    if (!input || typeof input !== 'object' || Array.isArray(input)) throw filterFault('شروط البحث غير صالحة.');
    const unknown = Object.keys(input).filter(key=>!Object.hasOwn(defaults,key));
    if (unknown.length) throw filterFault('يتضمن البحث شروطًا غير متاحة في هذا الإصدار. لم نغيّر شروطك.');
    const result = {...defaults,types:[]};
    for (const [key,definition] of Object.entries(definitions)) {
      const raw = input[key];
      if (raw === null || raw === undefined || raw === '') continue;
      let value = typeof raw === 'string' ? raw.trim() : String(raw);
      let valid = false;
      if (definition.kind === 'boolean') { value = raw === true || raw === 1 || raw === '1' ? '1' : raw === false || raw === 0 || raw === '0' ? '0' : value; valid = ['0','1'].includes(value); }
      else if (definition.kind === 'enum') valid = definition.choices.some(([choice])=>choice===value);
      else if (definition.kind === 'text') valid = typeof raw === 'string' && value.length <= definition.max;
      else if (definition.kind === 'code') valid = /^[A-Z][A-Z_]{1,39}$/.test(value);
      else if (definition.kind === 'polygon') {
        try {
          const points = JSON.parse(value);
          valid = value.length <= 8192 && Array.isArray(points) && points.length >= 4 && points.length <= 81
            && points.every(point=>Array.isArray(point) && point.length===2 && point.every(x=>typeof x==='number' && Number.isFinite(x)) && Math.abs(point[0])<=180 && Math.abs(point[1])<=90)
            && Math.abs(points[0][0]-points.at(-1)[0])<1e-9 && Math.abs(points[0][1]-points.at(-1)[1])<1e-9;
        } catch { valid = false; }
      } else {
        valid = /^-?\d{1,16}(?:\.\d{1,8})?$/.test(value) && Number.isFinite(Number(value))
          && (value.split('.')[1]?.length ?? 0) <= (definition.decimals ?? 8)
          && Number(value)>=(definition.min ?? 0) && Number(value)<=(definition.max ?? Number.MAX_SAFE_INTEGER)
          && (definition.kind !== 'integer' || Number.isInteger(Number(value)));
        if (valid) value=String(Number(value));
      }
      if (!valid) throw filterFault('راجع شرط «' + definition.label + '». لم ننفّذ بحثًا بشروط مختلفة.');
      result[key]=value;
    }
    if (input.types !== undefined && input.types !== null) {
      if (!Array.isArray(input.types) || input.types.length>8 || input.types.some(type=>!typeNames.has(type) || !type || type==='floor')
        || new Set(input.types).size!==input.types.length || (input.types.length && result.type)) throw filterFault('اختر نوعًا واحدًا أو مجموعة أنواع دون تكرار.');
      const selected=[...input.types].sort();
      if (selected.length===1) result.type=selected[0]; else result.types=selected;
    }
    for (const [min,max] of [['min_price','max_price'],['min_area_m2','max_area_m2'],['min_monthly_rent','max_monthly_rent']]) {
      if (result[min]!=='' && result[max]!=='' && Number(result[min])>Number(result[max])) throw filterFault('الحد الأعلى يجب أن يساوي الحد الأدنى أو يزيد عنه.');
    }
    for (const keys of [['latitude','longitude','radius_km'],['south','west','north','east']]) {
      const present=keys.filter(key=>result[key]!=='');
      if (present.length && present.length!==keys.length) throw filterFault('نطاق الخريطة غير مكتمل. أعد تحديده أو امسحه.');
    }
    if (result.south!=='' && Number(result.south)>Number(result.north)) throw filterFault('حدود الخريطة غير صالحة.');
    for (const [key,value] of Object.entries(result)) if (value!=='' && key!=='types' && !appliesFilter(key,result)) {
      throw filterFault('شرط «' + definitions[key].label + '» لا ينطبق على أنواع العقار والغرض المحددين وفق المخطط الحالي.');
    }
    return result;
  }

  function appendFilters(query, filters, includeSort=true) {
    for (const [key,value] of Object.entries(filters)) {
      if (key==='types') { for (const type of value) query.append('types[]',type); }
      else if (value!=='' && value!==null && (key!=='sort' || includeSort)) query.set(key,String(value));
    }
    return query;
  }

  function readRouteFilters(hash) {
    const query = new URLSearchParams(hash.split('?')[1] || '');
    const input={};
    for (const [key,value] of query) {
      if (/^types(?:\[\]|\[\d+\])$/.test(key)) (input.types ??= []).push(value);
      else if (!['page','mode'].includes(key)) input[key]=value;
    }
    return chooseFilters(input);
  }

  function savedFilters(input=parameters) {
    const selected=chooseFilters(input), result={};
    for (const [key,value] of Object.entries(selected)) {
      if (key==='sort' || value==='' || (Array.isArray(value) && !value.length)) continue;
      result[key]=Array.isArray(value) ? [...value] : definitions[key].kind==='boolean' ? value==='1'
        : ['number','integer'].includes(definitions[key].kind) ? Number(value) : value;
    }
    return result;
  }

  function invalidSavedEnums(input) {
    return Object.entries(definitions).filter(([key,definition]) => key !== 'sort' && definition.kind === 'enum'
      && Object.hasOwn(input,key) && input[key] != null && input[key] !== ''
      && !definition.choices.some(([value]) => value === input[key]))
      .map(([key,{label,choices}]) => ({key,label,choices:choices.filter(([value])=>value !== '')}));
  }

  function filterSummary(input=parameters) {
    const filters=chooseFilters(input), values=[];
    if (filters.types.length) values.push('الأنواع: ' + filters.types.map(type=>typeNames.get(type)).join('، '));
    for (const [key,definition] of Object.entries(definitions)) {
      const value=filters[key]; if (value==='' || key==='sort') continue;
      const shown=definition.kind==='boolean' ? value==='1' ? 'نعم' : 'لا'
        : definition.kind==='enum' ? definition.choices.find(([choice])=>choice===value)?.[1]
        : definition.kind==='polygon' ? 'نطاق محفوظ على الخريطة' : value;
      values.push(definition.label + ': ' + shown);
    }
    return values;
  }

  function catalogRoute() {
    const query = new URLSearchParams();
    appendFilters(query,parameters); if (parameters.sort==='latest') query.delete('sort');
    if (page > 1) query.set('page', page);
    if (mode !== 'grid') query.set('mode', mode);
    const serialized = query.toString();
    return 'server-catalog' + (serialized ? '?' + serialized : '');
  }

  function restoreRoute(hash) {
    if (hash !== 'server-catalog' && !hash.startsWith('server-catalog?')) return false;
    const query = new URLSearchParams(hash.slice('server-catalog'.length));
    try { parameters=readRouteFilters(hash); filterError=''; }
    catch(error) { parameters={...defaults,types:[]}; filterError=error.inputMessage || 'رابط البحث غير صالح.'; }
    const requestedPage = query.get('page') || '';
    page = /^\d{1,3}$/.test(requestedPage) ? Math.max(1, Number(requestedPage)) : 1;
    mode = modes.has(query.get('mode')) ? query.get('mode') : 'grid';
    return true;
  }

  function searchTools() {
    return `<div class="app-search catalog-query">
      <input name="search" type="search" maxlength="120" placeholder="ابحث عن عقار أو منطقة…" aria-label="الكلمات الرئيسية" value="${esc(parameters.search)}">
      <button type="submit" aria-label="ابحث">${icon('search', 21)}</button>
    </div>
    <button type="button" class="catalog-smart secondary" data-smart>${icon('sparkles', 17)}حسّن البحث بالوصف</button>`;
  }

  function mapFilters() {
    const mapTypes = [['apartment','شقق'],['house','منازل'],['villa','فلل'],['land','أراضٍ'],['shop','محلات'],
      ['building','عمائر'],['office','مكاتب'],['farm','مزارع']];
    return `<div class="catalog-map-header">
      <div class="catalog-map-primary">
        <button type="button" class="square map-back" data-map-back aria-label="رجوع">${icon('arrow-left', 22)}</button>
        ${[['sale','بيع'],['rent','إيجار']].map(([key, label]) =>
          `<button type="button" class="secondary" data-web-action="live-map-purpose/${key}" aria-pressed="${parameters.purpose === key}">${label}</button>`).join('')}
        <button type="button" class="primary" data-web-action="live-open-search" aria-label="البحث على الخريطة">${icon('search', 23)}</button>
      </div>
      <div class="type-rail" role="group" aria-label="أنواع العقارات">
        ${mapTypes.map(([key, label]) => `<button type="button" class="type-button" data-web-action="live-map-type/${key}"
          aria-pressed="${parameters.type === key || parameters.types.includes(key)}">${label}</button>`).join('')}
      </div>
    </div>`;
  }

  function listPage({ categoryTitle = '' } = {}) {
    if (filterError) return web.page(web.notice(filterError) + '<button type="button" class="secondary" data-web-action="live-reset">ابدأ بحثًا جديدًا</button>');
    const summary=filterSummary();
    const editing=window.AqerDiscovery?.editingName();
    const extras = Object.entries(extraFilters).map(([key,definition])=>{
      const selected=parameters[key], visible=appliesFilter(key,parameters);
      let field;
      if (['boolean','enum'].includes(definition.kind)) field=ui().select(definition.label,key,
        [['','أي اختيار'],...(definition.kind==='boolean' ? [['1','نعم'],['0','لا']] : definition.choices)],selected);
      else field=`<label>${esc(definition.label)}<input name="${key}" value="${esc(selected)}" type="${definition.kind==='text'?'text':'number'}" ${definition.kind==='text' ? 'maxlength="32"' : `min="${definition.min ?? 0}" max="${definition.max ?? Number.MAX_SAFE_INTEGER}" step="${definition.kind==='integer'?1:definition.decimals?10**-definition.decimals:'any'}"`}></label>`;
      if (!visible) field=field.replace(/<(input|select)\b/g,'<$1 disabled');
      return `<div data-search-filter="${key}"${visible?'':' hidden'}>${field}</div>`;
    }).join('');
    const context=Object.keys(contextFilters).filter(key=>parameters[key]!=='');
    const map = mode === 'map';
    const appLayout = map || Boolean(categoryTitle);
    return web.page(`<div class="catalog-layout${appLayout ? ' catalog-app-layout' : ''}">
      <form class="catalog-search" role="search" aria-label="البحث عن عقار" data-web-form="live-search">
        ${map ? mapFilters() : ''}
        ${categoryTitle && !map ? `<h2 class="catalog-category-title">${esc(categoryTitle)}</h2>` : ''}
        ${appLayout ? '' : searchTools()}
        <details class="catalog-filter">
          <summary>${icon('sliders')}${appLayout ? 'تصفية' : 'تصفية الإعلانات'}</summary>
          <div class="explore-filters">
          ${ui().select('المحافظة', 'governorate', ui().cityOptions.some(([code])=>code===parameters.governorate) ? ui().cityOptions : [...ui().cityOptions,[parameters.governorate,parameters.governorate]], parameters.governorate)}
          ${ui().select('نوع العقار', 'type', types, parameters.type)}
          ${ui().select('الغرض', 'purpose', purposes, parameters.purpose)}
          ${ui().select('العملة', 'currency', [['', 'كل العملات'], ...currencies], parameters.currency)}
          ${ui().select('الترتيب', 'sort', sorts, parameters.sort)}
          <label>السعر الأدنى<input name="min_price" type="number" min="0" step="0.01" value="${esc(parameters.min_price)}"></label>
          <label>السعر الأعلى<input name="max_price" type="number" min="0" step="0.01" value="${esc(parameters.max_price)}"></label>
          <div data-search-filter="min_bedrooms"${appliesFilter('min_bedrooms',parameters)?'':' hidden'}><label>الحد الأدنى لغرف النوم<input name="min_bedrooms" type="number" min="0" max="50" step="1" value="${esc(parameters.min_bedrooms)}"${appliesFilter('min_bedrooms',parameters)?'':' disabled'}></label></div>
          <details class="web-surface catalog-extra"><summary>أنواع متعددة وخيارات إضافية</summary>
            <fieldset><legend>اختيار أكثر من نوع</legend><p class="web-meta">اختيار نوع من القائمة الرئيسية يلغي التحديد المتعدد.</p>
              <div class="web-actions">${types.filter(([type])=>type && type!=='floor').map(([type,label])=>`<label class="platform-toggle"><input type="checkbox" name="types" value="${type}"${parameters.types.includes(type)?' checked':''}>${esc(label)}</label>`).join('')}</div>
            </fieldset><div class="platform-listing-fields">${extras}</div>
          </details>
          ${context.map(key=>`<input type="hidden" name="${key}" value="${esc(parameters[key])}">`).join('')}
          ${context.length ? '<p class="web-meta">يحافظ هذا البحث على النطاق المحفوظ الموضح أعلاه.</p><button type="button" class="secondary" data-web-action="live-clear-context">أزل نطاق البحث المحفوظ</button>':''}
          <div class="filter-actions"><button class="primary" type="submit">عرض النتائج</button><button type="button" class="secondary" data-web-action="live-reset">مسح الفلاتر</button></div>
          </div>
        </details>
        ${appLayout ? `<details class="catalog-more">
          <summary>${icon('menu', 16)}المزيد</summary>
          <div class="catalog-more-tools">${searchTools()}${catalogActions()}<div data-live-share-fallback></div></div>
        </details>` : ''}
        <p class="web-status catalog-validation" data-live-validation role="status"></p>
      </form>
      ${searchReceipt?.scope === accountScope() ? window.AqerAiPrivacy?.reportButton(searchReceipt.value) ?? '' : ''}
      ${editing ? `<div class="web-actions"><p class="web-status">تعديل شروط البحث «${esc(editing)}». احفظ التغييرات بعد المراجعة.</p><button type="button" class="secondary" data-web-action="live-cancel-saved-edit">إلغاء تعديل البحث المحفوظ</button></div>` : ''}
      ${summary.length ? `<div class="criteria-tags" aria-label="شروط البحث الحالية">${summary.map(value=>`<span>${esc(value)}</span>`).join('')}</div>` : ''}
      <div class="web-page-section" data-live-content="list" aria-live="polite" aria-busy="true">
        <p>جارٍ تحميل الإعلانات المنشورة…</p>
        <div class="catalog-placeholders" aria-hidden="true"><div></div><div></div><div></div></div>
      </div>
    </div>`, '', 'data-catalog-page');
  }

  function changeFilter(target) {
    const form=target.closest?.('[data-web-form="live-search"]');
    if (!form || !['type','types','purpose','governorate'].includes(target.name)) return false;
    if (target.name==='type') form.querySelectorAll('[name=types]').forEach(input=>{input.checked=false;});
    else if (target.name==='types' && target.checked) form.querySelector('[name=type]').value='';
    else if (target.name==='governorate') form.querySelector('[name=governorate_code]')?.remove();
    const data=new FormData(form), filters={type:data.get('type'),types:data.getAll('types'),purpose:data.get('purpose')};
    form.querySelectorAll('[data-search-filter]').forEach(row=>{
      const visible=appliesFilter(row.dataset.searchFilter,filters); row.hidden=!visible;
      row.querySelectorAll('input,select').forEach(input=>{input.disabled=!visible;});
    });
    return true;
  }

  function detail(id) {
    if (!/^\d{1,14}$/.test(id)) return null;
    return ['تفاصيل العقار', web.page(`<div data-live-content="${id}" aria-live="polite" aria-busy="true">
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
    const cover = photos.length && imageRows.find(image => [image.variants?.card, image.url].some(url => picture(url) === photos[0]));
    const cardThumbnail = cover ? picture(cover.variants?.thumb) : '';
    const galleryImages = imageRows.map(image => ({
      id: /^[1-9]\d{0,11}$/.test(String(image.id)) ? String(image.id) : '',
      full: preferred(image, ['gallery', 'detail', 'preview']),
      thumb: preferred(image, ['thumb', 'card', 'preview']),
    })).filter(image => image.full).slice(0, 12);
    const galleryPhotos = galleryImages.length ? galleryImages.map(image => image.full) : photos;
    const thumbnailPhotos = galleryImages.length ? galleryImages.map(image => image.thumb || image.full) : photos;
    return {
      id: String(item.id), title: item.title, purpose: item.purpose,
      type: typeNames.get(item.type) || 'عقار', address: typeof item.address === 'string' ? item.address : '',
      price: item.display_price ?? item.price, currency: currencies.get(item.currency) || item.currency || 'ريال',
      previousPrice: item.previous_display_price,
      bedrooms: item.bedrooms, bathrooms: item.bathrooms, area: item.area_m2, photos, cardThumbnail, galleryPhotos, thumbnailPhotos,
      galleryImageIds: galleryImages.map(image => image.id), location: approximateCoordinates(item),
      description: typeof item.description === 'string' ? item.description : '',
    };
  }

  function formatPrice(value, currency, monthly = false) {
    return `<bdi>${number.format(Number(value))}</bdi> ${esc(currencies.get(currency) || currency || 'ريال')}${monthly ? ' شهريًا' : ''}`;
  }

  function amount(item) {
    if (item.price === null || item.price === undefined || !Number.isFinite(Number(item.price))) return 'السعر حسب الإعلان';
    const previous = Number(item.previousPrice);
    const format = value => formatPrice(value, item.currency, item.purpose === 'rent');
    return (Number.isFinite(previous) && previous > Number(item.price)
      ? `<del class="previous-listing-price" aria-label="السعر السابق ${esc(number.format(previous))}">${format(previous)}</del>` : '')
      + format(item.price);
  }

  const propertyPrice = item => amount({ price:item?.display_price ?? item?.price, currency:item?.currency,
    purpose:item?.purpose, previousPrice:item?.previous_display_price });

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
    const { id, title, purpose, type, address, price, previousPrice, currency, bedrooms, bathrooms, area, photos } = item;
    return { id, title, purpose, type, address, price, previousPrice, currency, bedrooms, bathrooms, area, photos };
  }

  function rememberDisplayed(items) {
    for (const item of items) displayed.set(item.id, item);
    while (displayed.size > 120) displayed.delete(displayed.keys().next().value);
    return items;
  }

  function media(src, alt = '', lazy = true, thumbnail = '') {
    const safe = picture(src);
    const image = `<img${window.AqerApi.mediaAttributes(safe)} src="${esc(safe || placeholder)}" ${safe ? 'data-live-image' : 'data-missing-image'} alt="${esc(alt)}" width="560" height="400" ${lazy ? 'loading="lazy"' : ''} decoding="async">`;
    const small = picture(thumbnail);
    return safe && small && small !== safe
      ? `<picture><source data-live-thumbnail media="(max-width: 520px) and (max-resolution: 2dppx)" srcset="${esc(small)}">${image}</picture>`
      : image;
  }

  function liveLink(item) {
    return `<a class="web-row" href="#live-property/${esc(item.id)}" data-web-detail="live-property/${esc(item.id)}">
      <span class="web-row-title"><strong>${esc(item.title)}</strong><small>${amount(item)}</small></span></a>`;
  }

  function updateActionLabel(button, text) {
    (button.querySelector?.('[data-live-label]') || button).textContent = text;
  }

  function toggleButton(item, key, label, checkedLabel) {
    const active = key === 'saved' ? favoriteScope === accountScope() && (favoriteStates.get(item.id) ?? favoriteIds?.has(item.id)) === true
      : stored(key).some(record => record.id === item.id);
    return `<button type="button" class="live-action-${key}" data-web-action="live-${key}/${esc(item.id)}" aria-pressed="${active}">
      ${icon(key === 'saved' ? 'heart' : 'compare', 18)}<span data-live-label>${active ? checkedLabel : label}</span></button>`;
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
        <span class="live-card-media">${media(photo, '', true, options.compact ? item.cardThumbnail : '')}</span>
        <span class="live-card-tags"><span class="web-pill">${badge}</span> <small>${esc(item.type)}</small></span>
        <div><h3>${esc(item.title)}</h3>${item.address ? `<small class="live-address">${esc(item.address)}</small>` : ''}</div>
        <div><span class="web-listing-price">${amount(item)}</span>${facts.length ? `<div class="live-facts">${facts.map(esc).join(' · ')}</div>` : ''}</div>
      </a>
      ${options.actions === false ? '' : `<div class="live-card-actions">
        ${toggleButton(item,'saved','احفظ في المفضلة','إزالة من المفضلة')}${toggleButton(item,'compare','قارن','مضاف للمقارنة')}
      </div>`}
    </article>`;
  }

  function cancelSemantic(clear = false) {
    semanticTransfer?.abort();
    semanticTransfer = undefined;
    if (clear) semanticQuery = '';
  }

  function semanticPanel(enabled) {
    const query = semanticQuery || parameters.search;
    if (!enabled || !query) return '';
    return `<div class="web-surface" data-semantic-panel>
      <button type="button" class="secondary" data-web-action="live-semantic">اقترح عقارات حسب المعنى</button>
      <p role="status" data-semantic-status></p><div data-semantic-results></div>
    </div>`;
  }

  async function loadSemantic(button) {
    const panel = button.closest('[data-semantic-panel]');
    if (!panel) return;
    if (semanticTransfer) { semanticTransfer.abort(); return; }
    const transfer = semanticTransfer = new AbortController();
    const status = panel.querySelector('[data-semantic-status]');
    const slot = panel.querySelector('[data-semantic-results]');
    const query = Array.from(semanticQuery || parameters.search).slice(0, 120).join('');
    const scope = window.AqerAuth.scope();
    const filters = savedFilters();
    const exclude = [...panel.parentElement.querySelectorAll('.live-card [data-web-detail]')]
      .map(link => Number(link.dataset.webDetail.split('/').pop())).filter(Number.isSafeInteger).slice(0, 100);
    const current = () => panel.isConnected && scope === window.AqerAuth.scope() && semanticTransfer === transfer;
    button.textContent = 'إلغاء الاقتراحات';
    status.textContent = 'جارٍ البحث حسب المعنى…';
    slot.innerHTML = '';
    try {
      const result = await window.AqerAuth.request('/ai/property-matches', {
        method: 'POST', signal: transfer.signal, scope, ...(window.AqerAuth.signedIn?.() ? {authorized:true} : {}),
        body: { query, filters, exclude, mode:'semantic' },
      });
      if (!current() || transfer.signal.aborted) return;
      const rows = (result.data || []).filter(row => row.match === 'semantic').map(normalize).filter(Boolean);
      if (rows.length) slot.innerHTML = rows.map(liveLink).join('');
      status.textContent = result.meta?.vector_status === 'unavailable' ? 'تعذّرت الاقتراحات. يمكنك متابعة البحث الحالي.'
        : rows.length ? 'عقارات قريبة من معنى طلبك ضمن الفلاتر الحالية.' : 'لم تظهر عقارات إضافية ضمن الفلاتر.';
    } catch (error) {
      if (current() && !transfer.signal.aborted
          && window.AqerAiPrivacy?.showRequired(status, error.consentPurpose, scope)) return;
      if (current()) status.textContent = transfer.signal.aborted ? 'أُلغي طلب الاقتراحات.'
        : window.AqerApi.moderationMessage(error) || (error.status === 429
          ? window.AqerApi.retryMessage(error) + ' يمكنك متابعة البحث الحالي.'
          : 'تعذّرت الاقتراحات. يمكنك متابعة البحث الحالي.');
    } finally {
      if (current()) {
        semanticTransfer = undefined;
        button.textContent = 'اقترح عقارات حسب المعنى';
      }
    }
  }

  function catalogActions() {
    return `<div class="live-view-modes" role="group" aria-label="طريقة عرض العقارات">
        ${[...modes].map(([key,label]) => `<button type="button" data-web-action="live-mode/${key}" aria-pressed="${mode === key}">${icon(key, 16)}${label}</button>`).join('')}
      </div>
      <div class="live-toolbar-actions" role="group" aria-label="أدوات البحث">
        <button type="button" data-web-action="live-share/catalog">${icon('share', 17)}شارك البحث</button>
        <button type="button" data-web-action="live-save-search">${icon('bookmark', 17)}${window.AqerDiscovery?.editingName()?'احفظ تغييرات البحث':'احفظ البحث'}</button>
      </div>`;
  }

  function toolbar(total) {
    return `<div class="live-toolbar"><div class="live-toolbar-main">
      <h2 data-live-total>${total == null ? 'نتائج الخريطة' : number.format(total) + ' إعلان مطابق'}</h2>
      </div>${catalogActions()}<div class="live-share-fallback" data-live-share-fallback></div></div>`;
  }

  function compareTray() {
    const selected = stored('compare');
    return selected.length ? `<div class="live-compare-tray"><span>المقارنة · ${number.format(selected.length)} من ٢</span>
      ${web.anchor('compare', 'افتح المقارنة', 'secondary')}
    </div>` : '';
  }

  function mountCatalogMap(target) {
    const filters = { ...parameters, search: parameters.search.toLowerCase() };
    const query = appendFilters(new URLSearchParams(), filters);
    const catalog = 'uat:' + accountScope() + ':' + query;
    const edges = ['south', 'west', 'north', 'east'];
    let initialBounds = edges.every(edge => filters[edge] !== '') ? edges.map(edge => Number(filters[edge])) : undefined;
    const ring = filters.area_polygon ? JSON.parse(filters.area_polygon) : [];
    if (!initialBounds && ring.length) {
      const latitudes = ring.map(point => point[1]), longitudes = ring.map(point => point[0]);
      initialBounds = [Math.min(...latitudes), Math.min(...longitudes), Math.max(...latitudes), Math.max(...longitudes)];
    }
    const localCamera = ['صنعاء','أمانة العاصمة',''].includes(filters.governorate)
      && ['', 'YE-AM', 'YE-SN'].includes(filters.governorate_code);
    target.innerHTML = `${compareTray()}
      <div class="live-map-panel">
        <div class="map-layout">
          <div class="live-map-body">
            <div class="explore-map" id="property-map" aria-label="خريطة الإعلانات المنشورة"></div>
            <div class="live-map-tools">
              <div class="web-actions">
                <details class="map-layers">
                  <summary aria-label="طبقات الخريطة" title="طبقات الخريطة">${icon('layers', 22)}</summary>
                  <div><label>نوع الخريطة<select data-map-layer disabled><option value="roadmap">الخريطة</option>
                    <option value="satellite">الأقمار الصناعية</option><option value="terrain">التضاريس</option></select></label>
                    <p data-map-layer-info></p></div>
                </details>
                <button type="button" class="secondary map-icon" data-map-location aria-label="حدّد موقعي" title="حدّد موقعي">${icon('locate', 22)}</button>
                <button type="button" class="secondary map-icon" data-map-draw aria-label="ارسم منطقة البحث" title="ارسم منطقة البحث" aria-pressed="false" disabled>${icon('draw', 22)}</button>
                <button type="button" class="secondary map-icon" data-smart aria-label="البحث الذكي" title="البحث الذكي"><img src="assets/android/robot.svg" width="25" height="25" alt=""></button>
                <button type="button" class="secondary" data-map-undo hidden>احذف آخر نقطة</button>
                <button type="button" class="secondary" data-map-apply hidden>ابحث داخل المنطقة</button>
                <button type="button" class="secondary" data-map-clear-area ${ring.length ? '' : 'hidden'}>امسح المنطقة</button>
              </div>
              <p class="privacy-note">المواقع المعروضة تقريبية.</p>
              <p data-map-location-status role="status"></p><p data-map-area-status role="status"></p>
              ${window.AqerGoogleMaps?.placesMarkup() ?? ''}
            </div>
          </div>
          <div class="map-results" id="map-visible-results" aria-label="إعلانات النطاق المرئي">
            <h2>إعلانات النطاق المرئي</h2>
            <p data-map-status role="status">جارٍ تحميل الخريطة…</p><div class="live-map-list"></div>
            <button type="button" class="secondary" data-map-more hidden>عرض المزيد في هذا النطاق</button>
          </div>
        </div>
        <div class="map-result-bar">
          <button type="button" class="secondary" data-map-list-toggle aria-controls="map-visible-results" aria-expanded="false">${icon('list', 19)}قائمة</button>
          <strong data-live-total role="status">جارٍ التحميل…</strong>
          <a class="secondary" href="#add-listing" data-view="add-listing">${icon('plus', 19)}إضافة</a>
          <button type="button" class="secondary" data-map-retry hidden>أعد جلب الإعلانات</button>
        </div>
      </div>`;
    target.removeAttribute('aria-live');
    target.removeAttribute('aria-busy');
    const controls = {
      location: target.querySelector('[data-map-location]'),
      retry: target.querySelector('[data-map-retry]'),
      more: target.querySelector('[data-map-more]'),
    };
    const status = target.querySelector('[data-map-status]');
    const list = target.querySelector('.live-map-list');
    const listToggle = target.querySelector('[data-map-list-toggle]');
    listToggle.onclick = () => {
      const expanded = listToggle.getAttribute('aria-expanded') !== 'true';
      listToggle.setAttribute('aria-expanded', String(expanded));
      target.querySelector('.live-map-panel').classList.toggle('show-map-results', expanded);
    };
    let lastVisibleRows = [];
    window.AqerExplore.mountMap([], {
      catalog, initialBounds, initialCenter: localCamera ? [15.3694, 44.1910] : undefined,
      initialZoom: 13, controls, caption: item => item.type, link: liveLink,
      bindTools: map => {
        const draw = target.querySelector('[data-map-draw]');
        const undo = target.querySelector('[data-map-undo]');
        const apply = target.querySelector('[data-map-apply]');
        const clear = target.querySelector('[data-map-clear-area]');
        const areaStatus = target.querySelector('[data-map-area-status]');
        const layer = target.querySelector('[data-map-layer]');
        layer.disabled = !map.setLayer;
        layer.onchange = () => map.setLayer?.(layer.value);
        target.querySelector('[data-map-layer-info]').textContent = map.setLayer ? '' : 'خريطة الشوارع متاحة في هذا العرض.';
        const previous = ring.slice(0, -1).map(([lng, lat]) => [lat, lng]);
        let corners = [...previous], drawing = false;
        const update = () => {
          draw.setAttribute('aria-pressed', String(drawing));
          draw.title = drawing ? 'ألغِ الرسم' : 'ارسم منطقة البحث';
          draw.setAttribute('aria-label', draw.title);
          undo.hidden = apply.hidden = !drawing;
          undo.disabled = !corners.length;
          apply.disabled = corners.length < 3;
          map.setArea(corners);
          areaStatus.textContent = drawing
            ? 'اضغط على زوايا المنطقة على الخريطة. النقاط المحددة: ' + number.format(corners.length)
            : ring.length ? 'البحث مقيّد بالمنطقة المرسومة.' : '';
        };
        function updateFilter(area_polygon) {
          const next = { ...parameters, area_polygon };
          if (area_polygon) for (const key of [...edges, 'latitude', 'longitude', 'radius_km']) next[key] = '';
          parameters = chooseFilters(next);
          page = 1;
          window.AqerExplore.disposeMap();
          ui().catalogAddress();
          mountCatalogMap(target);
          target.querySelector('[data-map-location]')?.focus();
        }
        draw.disabled = false;
        draw.onclick = () => { drawing = !drawing; corners = drawing ? [] : [...previous]; update(); };
        undo.onclick = () => { corners.pop(); update(); };
        clear.onclick = () => updateFilter('');
        apply.onclick = () => {
          const polygon = window.AqerExplore.closedArea(corners);
          if (polygon) updateFilter(JSON.stringify(polygon));
          else areaStatus.textContent = 'حدّد ثلاث زوايا مختلفة على الأقل لتكوين منطقة.';
        };
        map.onClick(([lat, lng]) => {
          if (!drawing) return;
          if (corners.length >= 80) { areaStatus.textContent = 'الحد الأقصى ٨٠ نقطة.'; return; }
          const normalize = value => Number(value.toFixed(6));
          const point = [normalize(lat), normalize(((lng + 180) % 360 + 360) % 360 - 180)];
          if (corners.some(([a, b]) => a === point[0] && b === point[1])) return;
          corners.push(point);
          update();
        });
        update();
        const unbindPlaces = window.AqerGoogleMaps?.bindPlaces(target, map);
        return () => {
          draw.onclick = undo.onclick = apply.onclick = clear.onclick = null;
          layer.onchange = null;
          draw.disabled = true;
          unbindPlaces?.();
        };
      },
      loadViewport: async (bounds, mapPage, signal) => {
        const params = new URLSearchParams(query);
        params.set('representation', 'markers');
        params.set('page', mapPage);
        params.set('per_page', '50');
        for (const [edge, value] of Object.entries(bounds)) params.set('view_' + edge, value);
        const { data } = await fetchData('/properties?' + params, signal);
        if (signal.aborted || !target.isConnected) return { rows: [], lastPage: 1, total: 0 };
        if (data.meta?.map_contract !== 1 || !Array.isArray(data.data)
            || data.meta.current_page !== mapPage || !Number.isInteger(data.meta.last_page)
            || data.meta.last_page < 1 || !Number.isInteger(data.meta.total) || data.meta.total < 0) {
          throw new Error('Viewport response does not acknowledge the map contract');
        }
        // The server clips raw coordinates. The site's rounded public points
        // may render on either side of the exact edge.
        const rows = normalizeRows(data).filter(item => item.location);
        return { rows, lastPage: data.meta.last_page, total: data.meta.total };
      },
      onRows: ({ rows, total, more, failed, loading }) => {
        list.innerHTML = rows.map(liveLink).join('');
        lastVisibleRows = rows;
        controls.more.hidden = !more;
        controls.retry.hidden = !failed;
        target.querySelector('[data-live-total]').textContent = total == null
          ? (failed ? 'تعذّر التحميل' : 'جارٍ التحميل…') : number.format(total) + ' نتيجة';
        status.textContent = loading ? 'جارٍ جلب إعلانات النطاق…' : failed ? 'تعذّر جلب إعلانات هذا النطاق.'
          : rows.length ? more ? 'المعروض ' + number.format(rows.length) + ' من ' + number.format(total) : ''
          : 'لا توجد مواقع مطابقة في هذا النطاق. حرّك الخريطة أو غيّر التصفية.';
      },
      onUnavailable: () => { status.textContent = 'جرّب إعادة تحميل الخريطة أو عرض القائمة.'; },
      onLocation: message => { target.querySelector('[data-map-location-status]').textContent = message; },
      showList: () => {
        if (!target.isConnected) return;
        window.AqerExplore.disposeMap();
        applyMode('list');
        ui().catalogAddress();
        target.setAttribute('aria-live', 'polite');
        target.setAttribute('aria-busy', 'true');
        target.innerHTML = web.notice('جارٍ تحميل الإعلانات المنشورة…');
        void mount(lastVisibleRows).then(() => target.querySelector('[data-web-action="live-mode/list"]')?.focus());
      },
    });
  }

  function drawList(payload, items, mapFallback = false) {
    if (!mapFallback) lastPage = Math.max(1, Number.isInteger(payload.meta?.last_page) ? payload.meta.last_page : 1);
    const total = Number.isInteger(payload.meta?.total) ? payload.meta.total : items.length;
    const categories = ui().view() === 'categories';
    return `${categories ? '' : toolbar(total)}${compareTray()}
      ${semanticPanel(payload.meta?.semantic_experiment)}
      ${items.length ? `<div class="live-cards ${mode === 'list' ? 'live-list-mode' : ''}">${items.map(item => card(item, { compact: mode === 'list' })).join('')}</div>`
        : categories && !mapFallback ? `<div class="category-empty">
          <img src="assets/android/no_data_found_illustrator.svg" width="244" height="244" alt="" decoding="async">
          <h3>لا توجد عقارات في هذا القسم الآن</h3><p>جرّب تغيير النوع أو شروط التصفية.</p>
        </div>` : web.notice('لا توجد عقارات تطابق هذه التصفية. جرّب محافظة أخرى أو مسح الفلاتر.')}
      ${!mapFallback && (lastPage > 1 || page > 1) ? `<nav class="live-pager" aria-label="صفحات العقارات">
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
    const reportId = item.galleryImageIds?.[index];
    return `<div class="live-photo-stage">${media(photos[index], 'صورة العقار ' + number.format(index + 1), false)}</div>
      ${photos.length > 1 ? `<div class="live-thumbnails" role="group" aria-label="صور العقار">
        ${photos.map((photo,i) => `<button type="button" aria-label="عرض الصورة ${number.format(i+1)}" aria-pressed="${i === index}" data-web-action="live-photo/${item.id}/${i}">${media(thumbnails[i])}</button>`).join('')}
      </div>` : ''}
      ${reportId ? window.AqerPlatform.links(['platform/report-image/' + item.id + '-' + reportId,'أبلغ عن الصورة المعروضة','web-link']) : ''}`;
  }

  function drawDetail(payload) {
    const item = normalize(payload.data);
    if (!item) return web.notice('الإعلان غير متاح للتصفح.');
    document.title = item.title + ' · عقاري';
    const related = rememberDisplayed((Array.isArray(payload.data.similar) ? payload.data.similar : []).map(normalize).filter(Boolean).slice(0, 4));
    rememberDisplayed([item]);
    const recent = stored('recent').filter(entry => entry.id !== item.id);
    remember('recent', [brief(item), ...recent].slice(0, 12));
    const facts = [['المساحة', item.area, ' م²', 'area'], ['غرف النوم', item.bedrooms, '', 'bed'], ['الحمّامات', item.bathrooms, '', 'bath']]
      .filter(([, value]) => Number(value) > 0)
      .map(([label, value, unit, symbol]) => `<div><span class="web-card-icon">${icon(symbol, 23)}</span><div><dt>${label}</dt><dd>${measure(value, unit)}</dd></div></div>`);
    const purpose = purposes.find(([key]) => key && key === item.purpose)?.[1];
    const platform = window.AqerPlatform;
    const video = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(payload.data.video?.id || '')
      ? '<section class="web-surface"><div data-listing-video></div>'
        + platform.links(['platform/report-video/' + item.id + '-' + encodeURIComponent(payload.data.video.id), 'أبلغ عن الفيديو'])
        + '</section>' : '';
    return `<article class="web-listing-body live-detail">
      <div class="live-gallery" data-live-gallery="${item.id}">${galleryBody(item)}</div>
      <section class="web-surface live-detail-summary">
        <div class="live-detail-tags">${purpose ? `<span class="web-pill">${purpose}</span>` : ''}<span>${esc(item.type)}</span></div>
        <h2>${esc(item.title)}</h2>
        <p class="web-listing-price">${amount(item)}</p>
        ${item.address ? `<p class="live-detail-location">${icon('pin', 21)}<span>${esc(item.address)}</span></p>` : ''}
        <div class="live-card-actions live-detail-cta">
          ${platform.links(['platform/contact-property/' + item.id, 'تواصل مع المعلن', 'primary live-detail-contact'])}
          ${toggleButton(item,'compare','أضف للمقارنة','مضاف للمقارنة')}
        </div>
        <div class="live-card-actions">
          ${toggleButton(item,'saved','احفظ في المفضلة','إزالة من المفضلة')}
          <button type="button" data-web-action="live-share/${item.id}">${icon('share', 17)}شارك الإعلان</button>
        </div>
        <div class="live-share-fallback" data-live-share-fallback></div>
        ${compareTray()}
        ${platform.links(
          ['platform/listing-engagement/' + item.id, 'التعليقات ومفضلة الحساب', 'web-link'],
          ['platform/report-property/' + item.id, 'أبلغ عن الإعلان', 'web-link'])}
      </section>
      <div class="live-detail-content">
        <section class="web-surface">
          <h2>حول العقار</h2>
          <p class="live-description">${esc(item.description || 'لم يضف المعلن وصفًا لهذا العقار بعد.')}</p>
        </section>
        ${video}
        ${facts.length ? `<section class="web-surface"><h2>مواصفات العقار</h2><dl class="live-detail-facts">${facts.join('')}</dl></section>` : ''}
        <section class="web-surface">
          <h2>اسأل عن هذا العقار</h2>
          <form class="form-stack" data-ai-property-question="${item.id}">
            <label>سؤالك<input name="question" maxlength="800" required></label>
            <button type="submit" class="secondary">عرض الإجابة</button>
            <p data-ai-status role="status"></p><div data-ai-feedback></div>
          </form>
        </section>
      </div>
    </article>${related.length ? `<section class="web-page-section"><h2>عقارات مشابهة</h2><div class="live-cards">${related.map(item => card(item)).join('')}</div></section>` : ''}`;
  }

  function normalizeRows(payload) {
    return rememberDisplayed((Array.isArray(payload.data) ? payload.data : []).map(normalize).filter(Boolean));
  }

  async function askProperty(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const property = form.dataset.aiPropertyQuestion;
    if (!/^\d{1,14}$/.test(property)) return;
    const question = String(new FormData(form).get('question') || '').trim();
    const submit = form.querySelector('button');
    if (!question || submit.disabled) return;
    const status = form.querySelector('[data-ai-status]');
    const feedback = form.querySelector('[data-ai-feedback]');
    const scope = window.AqerAuth.scope();
    const current = () => form.isConnected && scope === window.AqerAuth.scope();
    submit.disabled = true;
    status.textContent = 'جارٍ قراءة بيانات الإعلان…';
    feedback.replaceChildren();
    try {
      const result = await window.AqerAuth.request('/properties/'+property+'/ask',{
        method:'POST',authorized:window.AqerAuth.signedIn(),scope,body:{question},
      });
      if (!current()) return;
      if (typeof result?.data?.answer !== 'string') throw new Error('Missing answer');
      status.textContent = result.data.answer;
      feedback.innerHTML = window.AqerAiPrivacy?.reportButton(result.data.ai_receipt) ?? '';
    } catch (error) {
      if (current() && window.AqerAiPrivacy?.showRequired(status, error.consentPurpose, scope)) return;
      if (current()) status.textContent = window.AqerApi.moderationMessage(error) || (error.status === 429
        ? window.AqerApi.retryMessage(error) + ' يمكنك التواصل مع المعلن.'
        : 'تعذّر عرض الإجابة. يمكنك مراجعة الإعلان أو التواصل مع المعلن.');
    } finally {
      if (form.isConnected) submit.disabled = false;
    }
  }

  function request(path, signal) {
    if (window.AqerApi.privateAcceptance) return fetchData(path,signal).then(({ data }) => data);
    const saved = cache.get(path);
    if (saved && Date.now() < saved.expires) return Promise.resolve(saved.data);
    const pending = !signal && inFlight.get(path);
    if (pending) return pending;
    const promise = fetchData(path,signal).then(({ data, cacheable }) => {
      if (cacheable) {
        if (cache.size >= 12) cache.delete(cache.keys().next().value);
        cache.set(path, { data, expires: Date.now() + 60000 });
      }
      return data;
    }).finally(() => { if (!signal) inFlight.delete(path); });
    if (!signal) inFlight.set(path, promise);
    return promise;
  }

  async function fetchData(path, signal) {
    const controller = new AbortController();
    const abort = () => controller.abort();
    if (signal?.aborted) abort();
    signal?.addEventListener('abort', abort, { once: true });
    const timeout = setTimeout(abort, 16000);
    try {
      if (window.AqerApi.privateAcceptance) await window.AqerAuth?.ready?.();
      const scope = window.AqerApi.privateAcceptance ? accountScope() : null;
      const response = await window.AqerApi.apiFetch(path, { signal: controller.signal, credentials: 'omit',
        cache: 'no-store', headers: { Accept: 'application/json' } });
      let data;
      try { data = await response.json(); }
      catch (error) { if (response.ok) throw error; data = {}; }
      if (!response.ok) throw window.AqerApi.failure(response, data);
      if (scope !== null && scope !== accountScope()) throw new DOMException('Session changed', 'AbortError');
      return { data, cacheable: !/\b(private|no-store)\b/i.test(response.headers.get('Cache-Control') || '') };
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener('abort', abort);
    }
  }

  async function mountHome() {
    const target = document.getElementById('home-uat-feed');
    const governorate = ui().homeCity?.() ?? '';
    const filters = chooseFilters({governorate, types:ui().homeTypes?.() ?? []});
    const query = appendFilters(new URLSearchParams({page:'1',per_page:'6'}), filters);
    const key = query.toString();
    if (!target || target.closest?.('[hidden]') || (target.dataset.filled === key) || target.dataset.loading === key) return;
    homeLoad?.abort();
    const transfer = homeLoad = new AbortController();
    const revision = ++homeRequest;
    delete target.dataset.filled;
    target.dataset.loading = key;
    target.dataset.homeState = 'loading';
    target.innerHTML = '<div class="web-cards home-feed-placeholders" role="status" aria-label="جارٍ تحميل العقارات"><div></div><div></div><div></div></div>';
    try {
      const result = await request('/properties?' + query,transfer.signal);
      if (transfer.signal.aborted || revision !== homeRequest || !target.isConnected) return;
      if (!Array.isArray(result.data)) throw new Error('Invalid listing result');
      const items = normalizeRows(result).slice(0, 6);
      target.dataset.homeState = items.length ? 'ready' : 'empty';
      target.innerHTML = items.length ? `<div class="web-cards">${items.map(item => card(item)).join('')}</div>`
        : `<div class="home-empty">
            <img src="assets/android/no_data_found_illustrator.svg" alt="" width="186" height="186">
            <h2>لا توجد عقارات في هذه المنطقة الآن</h2>
            <p>استكشف الخريطة أو اختر منطقة أخرى.</p>
            <button type="button" class="primary" data-regions>تغيير المنطقة</button>
          </div>`;
      target.dataset.filled = key;
      updateFavoriteButtons();
    } catch {
      if (transfer.signal.aborted || revision !== homeRequest || !target.isConnected) return;
      target.dataset.homeState = 'error';
      target.innerHTML = web.notice('تعذّر تحميل أحدث الإعلانات الآن.')
        + '<button type="button" class="secondary" data-web-action="live-home-retry">أعد المحاولة</button>';
    } finally {
      if (revision === homeRequest) delete target.dataset.loading;
      if (homeLoad === transfer) homeLoad = undefined;
    }
  }

  function cancelPageLoad(keepHome) {
    pageLoad?.controller.abort();
    if (!keepHome) {
      homeLoad?.abort();
      const feed = document.getElementById('home-uat-feed');
      if (feed) delete feed.dataset.loading;
    }
  }

  function invalidatePrices() {
    cache.clear();
    const feed = document.getElementById('home-uat-feed');
    if (feed) delete feed.dataset.filled;
  }

  async function mount(mapFallback = []) {
    void ensureFavorites().catch(() => {});
    if (ui().view() === 'home') void mountHome();
    const storedView = document.querySelector('[data-live-stored]');
    if (storedView) void mountStored(storedView);
    const target = document.querySelector('[data-live-content]');
    if (!target || target.closest('[hidden]') || filterError) return;
    const id = target.dataset.liveContent;
    if (id === 'list' && mode === 'map') { mountCatalogMap(target); return; }
    const query = new URLSearchParams({ page: String(page), per_page: '12' });
    appendFilters(query,{...parameters,search:parameters.search.toLowerCase()});
    const path = id === 'list' ? '/properties?' + query : '/properties/' + id;
    if (pageLoad?.target === target && pageLoad.path === path && !pageLoad.controller.signal.aborted) return;
    pageLoad?.controller.abort();
    const transfer = new AbortController();
    const load = pageLoad = { target, path, controller:transfer };
    try {
      const payload = await request(path,transfer.signal);
      if (transfer.signal.aborted || !target.isConnected) return;
      if (id !== 'list') {
        target.innerHTML = drawDetail(payload);
        const slot = target.querySelector?.('[data-listing-video]');
        if (slot) void window.AqerApi.loadListingVideo().then(module => {
          if (!slot.isConnected) return;
          if (module) module.mount(slot,payload.data.video);
          else slot.textContent = 'تعذّر عرض أدوات الفيديو. أعد فتح الإعلان.';
        });
        target.querySelector?.('[data-ai-property-question]')?.addEventListener('submit', askProperty);
        return;
      }
      if (!Array.isArray(payload.data)) throw new Error('Invalid listing result');
      const items = normalizeRows(payload);
      if (!items.length && payload.data.length) throw new Error('Listings did not match the public contract');
      target.innerHTML = drawList(payload, items);
    } catch (error) {
      if (transfer.signal.aborted || !target.isConnected) return;
      if (mapFallback.length && (!error.status || error.status >= 500)) {
        target.innerHTML = web.notice('تعذّر تحديث القائمة. هذه آخر إعلانات ظهرت في الخريطة.')
          + `<button type="button" class="secondary" data-web-action="live-retry">أعد تحميل القائمة</button>`
          + drawList({}, mapFallback, true);
        return;
      }
      const message = error.status === 401 ? 'سجّل الدخول من جديد لفتح هذا الإعلان.'
        : error.status === 403 ? 'هذا الإعلان غير متاح لصلاحية حسابك.'
        : error.status === 429 ? window.AqerApi.retryMessage(error)
        : error.status === 422 ? window.AqerApi.validationText(error) || 'راجع قيم البحث وحاول مرة أخرى.'
        : 'تعذّر جلب الإعلانات. تحقق من الاتصال وأعد المحاولة.';
      target.innerHTML = error.status === 404 ? web.notice('الإعلان غير متاح حاليًا.')
        : `${web.notice(message)}<div class="web-actions"><button type="button" class="primary" data-web-action="live-retry">أعد المحاولة</button>${web.anchor('server-catalog','الإعلانات المنشورة','secondary')}</div>`;
    } finally {
      if (pageLoad === load) {
        pageLoad = undefined;
        if (target.isConnected) target.removeAttribute('aria-busy');
      }
    }
  }

  function collection(view) {
    if (view === 'saved') return web.page(web.notice('المفضلة مرتبطة بحسابك.') + web.anchor('favorites-account','افتح مفضلة الحساب','primary'));
    if (view !== 'recent' || stored(view).length === 0) return '';
    return web.page(`<section class="web-page-section"><h2>شوهد مؤخرًا على هذا المتصفح</h2>
      ${storedPlaceholder('recent')}</section>`);
  }

  function comparison() {
    return storedPlaceholder('compare');
  }

  function storedPlaceholder(view) {
    if (stored(view).length === 0) return view === 'compare' ? drawComparison([]) : '';
    return `<div data-live-stored="${view}" aria-live="polite">${web.notice('جارٍ التحقق من الإعلانات المنشورة…')}</div>`;
  }

  async function mountStored(target) {
    const view = target.dataset.liveStored;
    if (!['recent', 'compare'].includes(view)) return;
    const rows = stored(view);
    const query = new URLSearchParams();
    for (const id of new Set(rows.map(item => item.id))) query.append('ids[]', id);
    try {
      const result = await fetchData('/properties/visible?' + query);
      const ids = result.data?.data?.property_ids;
      if (!Array.isArray(ids)) throw new Error('Invalid visibility response');
      if (!target.isConnected) return;
      const checked = new Set(rows.map(item => item.id)), visible = new Set(ids.map(String));
      const latest = stored(view);
      const kept = latest.filter(item => checked.has(item.id) && visible.has(item.id));
      remember(view, latest.filter(item => !checked.has(item.id) || visible.has(item.id)));
      for (const id of checked) if (!visible.has(id)) displayed.delete(id);
      const current = view === 'compare'
        ? await Promise.all(kept.map(async item => {
          try {
            const fresh = await fetchData('/properties/' + item.id);
            const listing = normalize(fresh.data?.data);
            return listing?.id === item.id ? listing : null;
          } catch (error) {
            if ([403, 404, 410].includes(error.status)) return null;
            throw error;
          }
        })) : kept;
      if (!target.isConnected) return;
      const available = rememberDisplayed(current.filter(Boolean));
      target.innerHTML = view === 'compare' ? drawComparison(available)
        : kept.length ? `<div class="live-cards">${kept.map(item => card(item)).join('')}</div>`
          : web.notice('لا توجد إعلانات متاحة في سجل المشاهدة.');
    } catch {
      if (target.isConnected) target.innerHTML = web.notice('تعذّر التحقق من الإعلانات. أعد فتح الصفحة بعد الاتصال.');
    }
  }

  function drawComparison(rows) {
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
    try { applyFilters(values); }
    catch(error) {
      document.querySelector('[data-live-validation]').textContent = error.inputMessage || 'راجع شروط البحث.';
      return 'handled';
    }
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
    updateActionLabel(trigger, view === 'compare' ? (exists ? 'أضف للمقارنة' : 'مضاف للمقارنة')
      : (exists ? 'احفظ في المفضلة' : 'إزالة من المفضلة'));
    const tray = trigger.closest('.web-listing-body')?.querySelector('.live-compare-tray');
    if (view === 'compare' && tray) tray.outerHTML = compareTray();
    else if (view === 'compare') trigger.closest('.web-surface')?.insertAdjacentHTML('beforeend', compareTray());
    return 'handled';
  }

  async function share(target, trigger) {
    const url = new URL(window.location.href);
    url.search = '';
    url.hash = target === 'catalog' ? catalogRoute() : 'live-property/' + target;
    const shareUrl = window.AqerApi.publicListingUrl?.(target) || url.href;
    try {
      if (!navigator.clipboard?.writeText) throw new Error('Clipboard is unavailable');
      await navigator.clipboard.writeText(shareUrl);
      ui().toast('تم نسخ الرابط.');
    } catch {
      const slot = (trigger.closest('[data-live-content]') || trigger.closest('[data-catalog-page]'))?.querySelector('[data-live-share-fallback]');
      if (!slot) return;
      slot.innerHTML = `<label>رابط المشاركة<input dir="ltr" readonly value="${esc(shareUrl)}"></label>`;
      const input = slot.querySelector('input');
      input.focus();
      input.select();
    }
  }

  function action(value, trigger) {
    const [key,id,index] = value.split('/');
    if (key === 'live-reset') { parameters = { ...defaults,types:[] }; page = 1; filterError=''; }
    else if (key === 'live-cancel-saved-edit') { window.AqerDiscovery?.cancelEdit(); }
    else if (key === 'live-clear-context') { for (const key of Object.keys(contextFilters)) parameters[key]=''; page=1; }
    else if (key === 'live-map-purpose' && ['sale','rent'].includes(id)) applySelection({purpose:parameters.purpose === id ? '' : id});
    else if (key === 'live-map-type' && typeNames.has(id)) applySelection({type:parameters.type === id ? '' : id});
    else if (key === 'live-open-search') {
      const more = trigger.closest('form')?.querySelector('.catalog-more');
      if (more) {
        more.open = true;
        more.querySelector('input[type=search]')?.focus();
      }
      return 'handled';
    }
    else if (key === 'live-mode') applyMode(id);
    else if (key === 'live-semantic') { void loadSemantic(trigger); return 'handled'; }
    else if (key === 'live-next') page = Math.min(lastPage, page + 1);
    else if (key === 'live-prev') page = Math.max(1, page - 1);
    else if (key === 'live-save-search') {
      window.AqerSaveWebSearch(catalogRoute());
      return 'handled';
    }
    else if (key === 'live-home-retry') { void mountHome(); return 'handled'; }
    else if (key === 'live-saved' || key === 'live-save') { void toggleFavorite(id,trigger); return 'handled'; }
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

  window.AqerLive = { listPage, detail, mount, collection, comparison, submit, action, applyMode, applyFilters, applySelection,
    get mode() { return mode; }, filters:() => ({...parameters,types:[...parameters.types]}),
    catalogRoute, restoreRoute, refineSearch, cancelSemantic, cancelPageLoad,
    useSemanticQuery: value => { semanticQuery = value; }, clearAccount, changeFilter, savedFilters, filterSummary, readRouteFilters, invalidSavedEnums,
    formatPrice, propertyPrice, invalidatePrices,
    cards:rows=>rememberDisplayed(rows.map(normalize).filter(Boolean)).map(item=>card(item)).join(''),
    routeForFilters:input=>{const query=appendFilters(new URLSearchParams(),chooseFilters(input),false); return 'server-catalog'+(query.size?'?'+query:'');} };
})();
