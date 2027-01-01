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
  const number = new Intl.NumberFormat('ar-YE-u-nu-latn', { maximumFractionDigits: 2 });
  const cache = new Map();
  const inFlight = new Map();
  let pageLoad, homeLoad, mapListFallback;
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
  let comparisonLoad, replaceComparisonId = '';
  const accountScope = () => `${window.AqerAuth?.accountId?.() ?? 0}:${window.AqerAuth?.scope?.() ?? 0}`;

  function clearAccount() {
    cancelSuggestions();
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
    if (Object.hasOwn(selection,'type') && !Object.hasOwn(selection,'types')) next.types=[];
    if (Object.hasOwn(selection,'types') && !Object.hasOwn(selection,'type')) next.type='';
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

  function searchTools(current = parameters, allowSmart = true) {
    return `<div class="app-search catalog-query">
      <input name="search" type="search" maxlength="120" placeholder="ابحث عن عقار أو منطقة…" aria-label="الكلمات الرئيسية" value="${esc(current.search)}">
      <button type="submit" aria-label="ابحث">${icon('search', 21)}</button>
    </div>
    ${allowSmart ? `<button type="button" class="catalog-smart secondary" data-smart>${icon('sparkles', 17)}حسّن البحث بالوصف</button>` : ''}`;
  }

  function mapFilters(current = parameters, embedded = false) {
    const mapTypes = [['apartment','شقق'],['house','منازل'],['villa','فلل'],['land','أراضٍ'],['shop','محلات'],
      ['building','عمائر'],['floor','أدوار'],['office','مكاتب'],['farm','مزارع']];
    return `<div class="catalog-map-header">
      <div class="catalog-map-primary">
        ${embedded ? '' : `<button type="button" class="square map-back" data-map-back aria-label="رجوع">${icon('arrow-left', 22)}</button>`}
        ${[['sale','بيع'],['rent','إيجار']].map(([key, label]) =>
          `<button type="button" class="secondary" data-web-action="live-map-purpose/${key}" aria-pressed="${current.purpose === key}">${label}</button>`).join('')}
        <button type="button" class="primary" data-web-action="live-open-search" aria-label="البحث على الخريطة" aria-haspopup="dialog" aria-controls="catalog-map-options">${icon('search', 23)}</button>
      </div>
      <div class="type-rail" role="group" aria-label="أنواع العقارات">
        ${mapTypes.map(([key, label]) => `<button type="button" class="type-button" data-web-action="live-map-type/${key}"
          aria-pressed="${current.type === key || current.types.includes(key)}">${label}</button>`).join('')}
      </div>
    </div>`;
  }

  function listPage({ categoryTitle = '', embeddedFilters = null, embeddedMap = false, governorates = null } = {}) {
    const current = embeddedFilters ? chooseFilters(embeddedFilters) : parameters;
    if (!embeddedMap && filterError) return web.page(web.notice(filterError) + '<button type="button" class="secondary" data-web-action="live-reset">ابدأ بحثًا جديدًا</button>');
    const summary=filterSummary(current);
    const editing=embeddedMap ? '' : window.AqerDiscovery?.editingName();
    const extras = Object.entries(extraFilters).map(([key,definition])=>{
      const selected=current[key], visible=appliesFilter(key,current);
      let field;
      if (['boolean','enum'].includes(definition.kind)) field=ui().select(definition.label,key,
        [['','أي اختيار'],...(definition.kind==='boolean' ? [['1','نعم'],['0','لا']] : definition.choices)],selected);
      else field=`<label>${esc(definition.label)}<input name="${key}" value="${esc(selected)}" type="${definition.kind==='text'?'text':'number'}" ${definition.kind==='text' ? 'maxlength="32"' : `min="${definition.min ?? 0}" max="${definition.max ?? Number.MAX_SAFE_INTEGER}" step="${definition.kind==='integer'?1:definition.decimals?10**-definition.decimals:'any'}"`}></label>`;
      if (!visible) field=field.replace(/<(input|select)\b/g,'<$1 disabled');
      return `<div data-search-filter="${key}"${visible?'':' hidden'}>${field}</div>`;
    }).join('');
    const context=Object.keys(contextFilters).filter(key=>current[key]!=='');
    const map = embeddedMap || mode === 'map';
    const categoryList = Boolean(categoryTitle) && !map;
    const appLayout = map || Boolean(categoryTitle);
    const criteria = summary.length ? `<div class="criteria-tags" aria-label="شروط البحث الحالية">${summary.map(value=>`<span>${esc(value)}</span>`).join('')}</div>` : '';
    const activeEdit = editing ? `<div class="web-actions"><p class="web-status">تعديل شروط البحث «${esc(editing)}». احفظ التغييرات بعد المراجعة.</p><button type="button" class="secondary" data-web-action="live-cancel-saved-edit">إلغاء تعديل البحث المحفوظ</button></div>` : '';
    const aiReport = !embeddedMap && searchReceipt?.scope === accountScope() ? window.AqerAiPrivacy?.reportButton(searchReceipt.value) ?? '' : '';
    const fields = `<div class="explore-filters">
          ${ui().select('المحافظة', 'governorate', governorates ?? (ui().cityOptions.some(([code])=>code===current.governorate) ? ui().cityOptions : [...ui().cityOptions,[current.governorate,current.governorate]]), current.governorate)}
          ${ui().select('نوع العقار', 'type', types, current.type)}
          ${ui().select('الغرض', 'purpose', purposes, current.purpose)}
          ${ui().select('العملة', 'currency', [['', 'كل العملات'], ...currencies], current.currency)}
          ${ui().select('الترتيب', 'sort', sorts, current.sort)}
          <label>السعر الأدنى<input name="min_price" type="number" min="0" step="0.01" value="${esc(current.min_price)}"></label>
          <label>السعر الأعلى<input name="max_price" type="number" min="0" step="0.01" value="${esc(current.max_price)}"></label>
          <div data-search-filter="min_bedrooms"${appliesFilter('min_bedrooms',current)?'':' hidden'}><label>الحد الأدنى لغرف النوم<input name="min_bedrooms" type="number" min="0" max="50" step="1" value="${esc(current.min_bedrooms)}"${appliesFilter('min_bedrooms',current)?'':' disabled'}></label></div>
          <details class="web-surface catalog-extra"><summary>أنواع متعددة وخيارات إضافية</summary>
            <fieldset><legend>اختيار أكثر من نوع</legend><p class="web-meta">اختيار نوع من القائمة الرئيسية يلغي التحديد المتعدد.</p>
              <div class="web-actions">${types.filter(([type])=>type && type!=='floor').map(([type,label])=>`<label class="platform-toggle"><input type="checkbox" name="types" value="${type}"${current.types.includes(type)?' checked':''}>${esc(label)}</label>`).join('')}</div>
            </fieldset><div class="platform-listing-fields">${extras}</div>
          </details>
          ${context.map(key=>`<input type="hidden" name="${key}" value="${esc(current[key])}">`).join('')}
          ${context.length && !embeddedMap ? '<p class="web-meta">يحافظ هذا البحث على النطاق المحفوظ الموضح أعلاه.</p><button type="button" class="secondary" data-web-action="live-clear-context">أزل نطاق البحث المحفوظ</button>':''}
          <div class="filter-actions"><button class="primary" type="submit">عرض النتائج</button><button type="button" class="secondary" data-web-action="live-reset">مسح الفلاتر</button></div>
          </div>`;
    return web.page(`<div class="catalog-layout${appLayout ? ' catalog-app-layout' : ''}${map ? ' catalog-map-layout' : ''}">
      <form class="catalog-search" role="search" aria-label="البحث عن عقار" data-web-form="live-search">
        ${map ? mapFilters(current,embeddedMap) : ''}
        ${categoryList ? `<h2 class="catalog-category-title">${esc(categoryTitle)}</h2>` : ''}
        ${appLayout ? '' : searchTools(current)}
        ${map ? `<dialog class="catalog-map-options" id="catalog-map-options" aria-labelledby="catalog-map-options-title">
          <div class="catalog-map-options-head">
            <h2 id="catalog-map-options-title">البحث على الخريطة</h2>
            <button type="button" class="square" data-map-options-close aria-label="إغلاق">${icon('close', 20)}</button>
          </div>
          <div class="catalog-map-options-search">${searchTools(current,!embeddedMap)}</div>
          ${embeddedMap ? window.AqerGoogleMaps?.placesMarkup() ?? '' : ''}
          ${criteria}${activeEdit}${aiReport}` : ''}
        ${categoryList ? `<div class="catalog-filter catalog-category-filter" id="catalog-category-filter" hidden>
          <div class="catalog-more-tools">${searchTools(current)}<button type="button" class="secondary" data-open-map>الموقع</button>${catalogActions()}<div data-live-share-fallback></div></div>
          ${fields}
        </div>` : `<details class="catalog-filter">
          <summary>${icon('sliders')}${map ? 'تصفية' : 'تصفية الإعلانات'}</summary>
          ${fields}
        </details>`}
        ${map ? `<details class="catalog-more">
          <summary aria-label="المزيد">${icon('menu', 16)}المزيد</summary>
          <div class="catalog-more-tools"><button type="button" class="secondary" data-map-fullscreen>ملء الشاشة</button>${embeddedMap ? '' : catalogActions()}<div data-live-share-fallback></div>${embeddedMap ? '' : `<div data-compare-slot>${compareTray()}</div>`}</div>
        </details>` : ''}
        <p class="web-status catalog-validation" data-live-validation role="status"></p>
        ${map ? '</dialog>' : ''}
      </form>
      ${map ? '' : aiReport + activeEdit + criteria}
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

  const suggestionStates = new Set();
  function cancelSuggestions() { for (const state of suggestionStates) state.dispose(); }
  function suggest(input, inherited) {
    const form = input.closest?.('form');
    if (!form || (!inherited && (!input.matches('[name=search]') || form.dataset.webForm !== 'live-search'))) return;
    for (const old of suggestionStates) if (old.input === input) old.dispose();
    let box = form.querySelector('[data-published-suggestions]');
    if (!box) {
      box = document.createElement('div'); box.dataset.publishedSuggestions = '';
      box.className = 'published-listing-suggestions'; box.setAttribute('aria-label','اقتراحات عقارات منشورة');
      box.setAttribute('aria-live','polite'); form.append(box);
    }
    box.replaceChildren(); box.hidden = true;
    const text = input.value.trim();
    if (!text || text.length > 120) return;
    const transfer = new AbortController(), scope = accountScope();
    const current = () => input.isConnected && !input.closest('[hidden]') && scope === accountScope() && !transfer.signal.aborted;
    const observer = new MutationObserver(() => { if (!current()) state.dispose(); });
    const escape = event => { if (event.key === 'Escape') { state.dispose(); box.hidden = true; } };
    const state = {input,dispose() {
      clearTimeout(state.timer); transfer.abort(); observer.disconnect(); input.removeEventListener('keydown',escape);
      box.hidden = true;
      suggestionStates.delete(state);
    }};
    suggestionStates.add(state); input.addEventListener('keydown',escape);
    observer.observe(document.body,{subtree:true,childList:true,attributes:true,attributeFilter:['hidden']});
    state.timer = setTimeout(async () => {
      try {
        let filters;
        if (inherited) filters = chooseFilters({...inherited,search:text});
        else {
          const data = new FormData(form), values = Object.fromEntries(data);
          values.types = data.getAll('types'); values.search = text;
          filters = chooseFilters(values);
        }
        const query = appendFilters(new URLSearchParams({page:'1',per_page:'6'}),filters);
        const payload = await request('/properties?' + query,transfer.signal);
        if (!current()) return;
        if (!Array.isArray(payload.data)) throw new Error('Invalid published suggestions');
        const selected = filters.types.length ? filters.types : filters.type ? [filters.type] : [];
        const seen = new Set();
        const rows = payload.data.filter(item => item?.status === 'published' && (!filters.purpose || item.purpose === filters.purpose)
          && (!selected.length || selected.includes(item.type) || item.type === 'floor' && selected.includes('apartment')))
          .map(normalize).filter(item => item && !seen.has(item.id) && seen.add(item.id)).slice(0,6);
        box.innerHTML = rows.length ? rows.map(item => `<a href="#live-property/${item.id}" data-web-detail="live-property/${item.id}">
          <strong>${esc(item.title)}</strong><small>${esc(item.address)}</small></a>`).join('')
          : '<p>لا توجد عقارات منشورة مطابقة لهذه الكلمات والفلاتر.</p>';
        box.hidden = false;
      } catch (error) {
        if (current()) { box.textContent = 'تعذّر جلب اقتراحات العقارات. يمكنك متابعة البحث يدويًا.'; box.hidden = false; }
      }
    },250);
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
      type: typeNames.get(item.type) || 'عقار', propertyType: item.type,
      address: typeof item.address === 'string' ? item.address : '',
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
      if (Array.isArray(value)) {
        const entries = value.filter(entry => entry && typeof entry.id === 'string'
          && /^\d{1,14}$/.test(entry.id) && typeof entry.title === 'string');
        return view === 'compare' ? [...new Map(entries.map(entry => [entry.id, entry])).values()].slice(0, 2) : entries;
      }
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
    const scope = {type:item.propertyType,purpose:item.purpose};
    const facts = [
      ['bedrooms',item.bedrooms,' غرف','bed'],
      ['bathrooms',item.bathrooms,' حمام','bath'],
      ['area_value',item.area,' م²','area'],
    ].filter(([key,value]) => Number.isFinite(Number(value)) && Number(value) > 0
      && window.AqerListingSchema?.applies(key,scope) !== false);
    const actions = options.actions !== false;
    return `<article class="web-card live-card">
      <div class="live-card-cover">
        <span class="live-card-media">${media(photo, '', true, options.compact ? item.cardThumbnail : '')}</span>
        <span class="web-pill live-card-purpose" data-purpose="${item.purpose === 'rent' ? 'rent' : 'sale'}">${badge}</span>
        ${actions ? toggleButton(item,'saved','احفظ في المفضلة','إزالة من المفضلة') : ''}
      </div>
      <div class="live-card-body">
        <a class="live-card-main" href="#live-property/${esc(item.id)}" data-web-detail="live-property/${esc(item.id)}">
          <h3 dir="auto">${esc(item.title)}</h3>
          ${item.address ? `<small class="live-address" dir="auto">${esc(item.address)}</small>` : ''}
        </a>
        <div class="live-card-price-row">
          <span class="web-listing-price">${amount(item)}</span>
          ${actions ? toggleButton(item,'compare','أضف للمقارنة','مضاف للمقارنة') : ''}
        </div>
        ${facts.length ? `<div class="live-facts">${facts.map(([,value,unit,glyph]) =>
          `<span>${icon(glyph, 14)}${esc(measure(value,unit))}</span>`).join('')}</div>` : ''}
      </div>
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

  function compareTray(placement = '') {
    const selected = stored('compare');
    if (!selected.length) return '';
    const count = `<bdi dir="rtl">(${number.format(selected.length)} من 2)</bdi>`;
    const replacing = selected.some(item => item.id === replaceComparisonId);
    const label = selected.length === 1 ? 'اختر العقار الثاني' : 'قارن العقارين';
    return `<div class="live-compare-tray aq-compare-strip ${placement}" data-comparison-strip>
      ${replacing ? `<span>${icon('copy', 19)}اختر العقار البديل</span>
        <button type="button" data-web-action="live-compare-cancel" aria-label="إلغاء الاستبدال">${icon('close', 20)}</button>`
        : `<a href="#compare" data-view="compare">${icon('copy', 19)}<span>${label} ${count}</span></a>
        <button type="button" data-web-action="live-compare-clear" aria-label="مسح المقارنة">${icon('close', 20)}</button>`}
    </div>`;
  }

  function updateComparisonStrips() {
    const onCategories = ui().view() === 'categories' && mode !== 'map';
    const nav = document.getElementById('bottom-nav');
    const dock = nav?.querySelector('.category-compare-dock');
    const nextDock = onCategories && !nav?.hidden ? compareTray('category-compare-dock') : '';
    if (dock) dock.outerHTML = nextDock;
    else if (nextDock) nav.insertAdjacentHTML('afterbegin', nextDock);
    document.querySelectorAll?.('[data-compare-slot]').forEach(slot => {
      slot.innerHTML = compareTray(onCategories ? 'category-compare-inline' : '');
    });
  }

  function updateComparisonButtons() {
    const selected = new Set(stored('compare').map(item => item.id));
    document.querySelectorAll('[data-web-action^="live-compare/"]').forEach(button => {
      const id = button.dataset.webAction.split('/')[1];
      const active = selected.has(id);
      button.setAttribute('aria-pressed', String(active));
      updateActionLabel(button, active ? 'مضاف للمقارنة' : replaceComparisonId ? 'اختر بدلًا منه' : 'أضف للمقارنة');
    });
  }

  function savedComparison(next) {
    if (remember('compare', next)) return true;
    ui().toast('تعذّر حفظ التغيير في هذا المتصفح.');
    return false;
  }

  function mapMarkerPrice(item) {
    const price = Number(item.price);
    const units = [[1e9, 'مليار'], [1e6, 'مليون'], [1e3, 'ألف']];
    const unit = units.find(([value]) => price >= value);
    const amount = !Number.isFinite(price) || price <= 0 ? 'السعر'
      : unit ? number.format(price / unit[0]) + ' ' + unit[1] : number.format(Math.round(price));
    const rent = item.purpose === 'rent';
    return { text: (rent ? 'إيجار ' : 'بيع ') + amount, rent };
  }

  async function toggleMapFullscreen(layout, dialog) {
    dialog.close();
    if (document.fullscreenElement === layout) {
      await document.exitFullscreen();
      return;
    }
    if (layout.classList.contains('map-is-expanded')) {
      layout.classList.remove('map-is-expanded');
      return;
    }
    if (document.fullscreenEnabled && layout.requestFullscreen) {
      try {
        await layout.requestFullscreen();
        return;
      } catch { /* Embedded and mobile browsers can still use the expanded map. */ }
    }
    if (layout.isConnected) layout.classList.add('map-is-expanded');
  }

  function mountCatalogMap(target, embedded = null) {
    const source = embedded ? chooseFilters(embedded.filters) : parameters;
    const filters = { ...source, search: source.search.toLowerCase() };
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
      && ['', 'YE-AM', 'YE-SN', 'SANAA', 'AMANAT_AL_ASIMAH'].includes(filters.governorate_code);
    const frame = target.closest('.catalog-map-layout');
    const optionsDialog = frame.querySelector('#catalog-map-options');
    const fullscreenButton = optionsDialog.querySelector('[data-map-fullscreen]');
    optionsDialog.onclick = event => {
      if (event.target.closest('[data-map-options-close],[data-smart],[data-web-action="live-save-search"]')) optionsDialog.close();
    };
    fullscreenButton.onclick = () => void toggleMapFullscreen(frame, optionsDialog);
    target.innerHTML = `<div class="live-map-panel">
        <div class="map-layout">
          <div class="live-map-body">
            <div class="explore-map" id="property-map" aria-label="خريطة الإعلانات المنشورة"></div>
            <button type="button" class="secondary map-icon map-filter-button" ${embedded ? 'data-support-map-open="filter"' : 'data-web-action="live-open-search/filter"'}
              aria-label="تصفية الخريطة" title="تصفية الخريطة" aria-haspopup="dialog" aria-controls="catalog-map-options">${icon('filter', 22)}</button>
            <div class="live-map-tools" role="group" aria-label="أدوات الخريطة">
                <details class="map-layers">
                  <summary aria-label="طبقات الخريطة" title="طبقات الخريطة">${icon('layers', 22)}</summary>
                  <div><label>نوع الخريطة<select data-map-layer disabled><option value="roadmap">خريطة الشوارع</option>
                    <option value="satellite">الأقمار الصناعية</option><option value="hybrid">الأقمار الصناعية مع أسماء الشوارع</option>
                    <option value="terrain">التضاريس</option><option value="leaflet">خريطة الشوارع البديلة</option></select></label>
                    <p data-map-layer-info></p></div>
                </details>
                <button type="button" class="secondary map-icon" data-map-location aria-label="حدّد موقعي" title="حدّد موقعي">${icon('locate', 22)}</button>
                <button type="button" class="secondary map-icon" data-map-draw aria-label="ارسم منطقة البحث" title="ارسم منطقة البحث" aria-pressed="false" disabled>${icon('draw', 22)}</button>
                ${embedded ? '' : '<button type="button" class="secondary map-icon" data-smart aria-label="البحث الذكي" title="البحث الذكي"><img src="assets/android/robot.svg" width="25" height="25" alt=""></button>'}
            </div>
            <div class="map-overlay-status">
              <p data-map-location-status role="status"></p><p data-map-area-status role="status"></p>
              <div class="map-overlay-actions">
                <button type="button" class="secondary" data-map-undo hidden>احذف آخر نقطة</button>
                <button type="button" class="secondary" data-map-apply hidden>ابحث داخل المنطقة</button>
                <button type="button" class="secondary" data-map-clear-area ${ring.length ? '' : 'hidden'}>امسح المنطقة</button>
                <button type="button" class="secondary" data-map-retry hidden>أعد جلب الإعلانات</button>
              </div>
            </div>
            <p class="privacy-note">المواقع المعروضة تقريبية</p>
          </div>
          <section class="map-results" id="map-visible-results" aria-label="إعلانات النطاق المرئي" tabindex="-1" hidden>
            <h2>إعلانات النطاق المرئي</h2>
            <p data-map-status role="status">جارٍ تحميل الخريطة…</p><div class="live-map-list"></div>
            <button type="button" class="secondary" data-map-more hidden>عرض المزيد في هذا النطاق</button>
          </section>
        </div>
        <div class="map-result-bar">
          <button type="button" class="secondary" data-map-list-toggle aria-controls="map-visible-results" aria-expanded="false">${icon('list', 19)}قائمة</button>
          <strong data-live-total role="status">جارٍ التحميل…</strong>
          ${embedded ? '' : `<a class="secondary" href="#add-listing" data-view="add-listing">${icon('plus', 19)}إضافة</a>`}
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
    const listPanel = target.querySelector('#map-visible-results');
    const listToggle = target.querySelector('[data-map-list-toggle]');
    const desktop = window.matchMedia('(min-width:900px)');
    const showResults = expanded => {
      listToggle.setAttribute('aria-expanded', String(expanded));
      listPanel.hidden = !expanded;
      target.querySelector('.map-layout').classList.toggle('show-map-results', expanded);
    };
    showResults(desktop.matches);
    listToggle.onclick = () => {
      showResults(listPanel.hidden);
      if (!listPanel.hidden) listPanel.focus({ preventScroll: true });
    };
    listPanel.onkeydown = event => {
      if (event.key === 'Escape' && !listPanel.hidden) {
        showResults(false);
        listToggle.focus();
      }
    };
    const rail = frame.querySelector('.catalog-map-header .type-rail');
    rail.querySelector('[aria-pressed=true]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    const selectedLocation = filters.latitude !== '' && filters.longitude !== ''
      ? [Number(filters.latitude), Number(filters.longitude)] : undefined;
    let lastVisibleRows = [];
    window.AqerExplore.mountMap([], {
      catalog, initialBounds, initialCenter: selectedLocation ?? embedded?.initialCenter ?? (localCamera ? [15.3694, 44.1910] : undefined),
      initialZoom: 13.5, controls, caption: item => item.type, link: liveLink, markerPrice: mapMarkerPrice,
      bindTools: map => {
        const draw = target.querySelector('[data-map-draw]');
        const undo = target.querySelector('[data-map-undo]');
        const apply = target.querySelector('[data-map-apply]');
        const clear = target.querySelector('[data-map-clear-area]');
        const areaStatus = target.querySelector('[data-map-area-status]');
        const layer = target.querySelector('[data-map-layer]');
        layer.disabled = !map.setLayer;
        const fallbackOption=layer.querySelector('option[value="leaflet"]');
        fallbackOption.disabled=!map.useFallback;
        layer.onchange = () => layer.value==='leaflet' ? map.useFallback?.() : map.setLayer?.(layer.value);
        target.querySelector('[data-map-layer-info]').textContent = map.setLayer ? '' : 'خريطة الشوارع متاحة في هذا العرض.';
        const previous = ring.slice(0, -1).map(([lng, lat]) => [lat, lng]);
        let corners = [...previous], drawing = false;
        const update = () => {
          fallbackOption.disabled=!map.useFallback || drawing;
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
          const next = { ...(embedded ? filters : parameters), area_polygon };
          if (area_polygon) for (const key of [...edges, 'latitude', 'longitude', 'radius_km']) next[key] = '';
          if (embedded) { embedded.updateFilters(chooseFilters(next)); return; }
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
          if (corners.length >= 80) { areaStatus.textContent = 'الحد الأقصى 80 نقطة.'; return; }
          const normalize = value => Number(value.toFixed(6));
          const point = [normalize(lat), normalize(((lng + 180) % 360 + 360) % 360 - 180)];
          if (corners.some(([a, b]) => a === point[0] && b === point[1])) return;
          corners.push(point);
          update();
        });
        update();
        const unbindPlaces = embedded && window.AqerGoogleMaps?.bindPlaces(optionsDialog, map, () => optionsDialog.close());
        const observer = new ResizeObserver(() => map.invalidateSize());
        observer.observe(target.querySelector('#property-map'));
        const onBreakpoint = event => showResults(event.matches);
        desktop.addEventListener('change', onBreakpoint);
        return () => {
          draw.onclick = undo.onclick = apply.onclick = clear.onclick = null;
          layer.onchange = null;
          draw.disabled = true;
          desktop.removeEventListener('change', onBreakpoint);
          observer.disconnect();
          if (unbindPlaces) unbindPlaces();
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
        if (embedded) { showResults(true); return; }
        window.AqerExplore.disposeMap();
        applyMode('list');
        ui().catalogAddress();
        mapListFallback = lastVisibleRows;
        ui().refresh();
      },
    });
  }

  // The support map reuses the public map renderer, filter parser and viewport
  // contract. The caller supplies an already-authorized governorate intersection;
  // no staff records or scoped task coordinates enter the public marker feed.
  function scopedMapPage(filters, governorates) {
    return listPage({embeddedFilters:filters, embeddedMap:true, governorates})
      .replaceAll('data-web-form="live-search"','data-web-form="platform:map-filter"')
      .replaceAll('data-web-action="live-map-','data-web-action="platform:map-')
      .replaceAll('data-web-action="live-reset"','data-web-action="platform:map-reset"')
      .replaceAll('data-web-action="live-open-search/filter"','data-support-map-open="filter"')
      .replaceAll('data-web-action="live-open-search"','data-support-map-open="search"');
  }

  function mountScopedMap(target, options) {
    mountCatalogMap(target,options);
    const frame=target.closest('.catalog-map-layout');
    const dialog=frame.querySelector('#catalog-map-options');
    frame.querySelectorAll('[data-support-map-open]').forEach(button=>{
      button.onclick=()=>{
        const filter=dialog.querySelector('.catalog-filter');
        filter.open=button.dataset.supportMapOpen==='filter';
        const full=document.fullscreenElement===frame || frame.classList.contains('map-is-expanded');
        dialog.querySelector('[data-map-fullscreen]').textContent=full?'إنهاء ملء الشاشة':'ملء الشاشة';
        dialog.showModal();
        (filter.open ? filter.querySelector('[name=governorate]') : dialog.querySelector('[name=search]'))?.focus();
      };
    });
  }

  function drawList(payload, items, mapFallback = false) {
    if (!mapFallback) lastPage = Math.max(1, Number.isInteger(payload.meta?.last_page) ? payload.meta.last_page : 1);
    const total = Number.isInteger(payload.meta?.total) ? payload.meta.total : items.length;
    const categories = ui().view() === 'categories';
    return `${categories ? '' : toolbar(total)}
      ${categories ? '' : `<div data-compare-slot>${compareTray()}</div>`}
      ${semanticPanel(payload.meta?.semantic_experiment)}
      ${items.length ? `<div class="live-cards ${mode === 'list' ? 'live-list-mode' : ''}">${items.map(item => card(item, { compact: mode === 'list' })).join('')}</div>`
        : categories && !mapFallback && total === 0 ? `<div class="category-empty">
          <img src="/assets/android/no_data_found_illustrator.svg" width="186" height="186" alt="" decoding="async">
          <h3>لا توجد عقارات في هذا القسم الآن</h3><p>جرّب تغيير النوع أو شروط التصفية.</p>
        </div>` : web.notice('لا توجد عقارات تطابق هذه التصفية. جرّب محافظة أخرى أو مسح الفلاتر.')}
      ${!mapFallback && (lastPage > 1 || page > 1) ? `<nav class="live-pager" aria-label="صفحات العقارات">
        <button class="secondary" data-web-action="live-prev" ${page <= 1 ? 'disabled' : ''}>السابقة</button>
        <span>صفحة ${number.format(page)} من ${number.format(lastPage)}</span>
        <button class="secondary" data-web-action="live-next" ${page >= lastPage ? 'disabled' : ''}>التالية</button>
      </nav>` : ''}
      ${categories ? `<div data-compare-slot>${compareTray('category-compare-inline')}</div>` : ''}`;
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
        <div data-compare-slot>${compareTray()}</div>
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
    comparisonLoad?.abort();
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

  async function mount() {
    if (!['categories', 'server-catalog'].includes(ui().view())) replaceComparisonId = '';
    updateComparisonStrips();
    void ensureFavorites().catch(() => {});
    if (ui().view() === 'home') void mountHome();
    const storedView = document.querySelector('[data-live-stored]');
    if (storedView) void mountStored(storedView);
    const target = document.querySelector('[data-live-content]');
    if (!target || target.closest('[hidden]') || filterError) return;
    const id = target.dataset.liveContent;
    if (id === 'list' && mode === 'map') { mountCatalogMap(target); return; }
    const mapFallback = id === 'list' ? mapListFallback ?? [] : [];
    mapListFallback = undefined;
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
      if (replaceComparisonId) updateComparisonButtons();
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
    return `<div data-live-stored="compare" aria-live="polite">${stored('compare').length
      ? web.notice('جارٍ التحقق من الإعلانات المنشورة…') : drawComparison([])}</div>`;
  }

  function storedPlaceholder(view) {
    if (!stored(view).length) return '';
    return `<div data-live-stored="${view}" aria-live="polite">${web.notice('جارٍ التحقق من الإعلانات المنشورة…')}</div>`;
  }

  async function visibleStoredRows(view, rows, signal) {
    const query = new URLSearchParams();
    for (const id of new Set(rows.map(item => item.id))) query.append('ids[]', id);
    const result = await fetchData('/properties/visible?' + query, signal);
    const ids = result.data?.data?.property_ids;
    if (!Array.isArray(ids) || ids.some(id => !/^\d{1,14}$/.test(String(id)))) {
      throw new Error('Invalid visibility response');
    }
    const visible = new Set(ids.map(String));
    return rows.filter(item => visible.has(item.id));
  }

  function discardUnavailable(view, checkedRows, availableRows) {
    const checked = new Set(checkedRows.map(item => item.id));
    const available = new Set(availableRows.map(item => item.id));
    const unavailable = id => checked.has(id) && !available.has(id);
    if (!checkedRows.some(item => unavailable(item.id))) return;
    remember(view, stored(view).filter(item => !unavailable(item.id)));
    for (const id of checked) if (unavailable(id)) displayed.delete(id);
  }

  async function mountStored(target) {
    if (target.dataset.liveStored === 'compare') {
      await mountComparison(target);
      return;
    }
    if (target.dataset.liveStored !== 'recent') return;
    const rows = stored('recent');
    try {
      const kept = await visibleStoredRows('recent', rows);
      if (!target.isConnected) return;
      discardUnavailable('recent', rows, kept);
      rememberDisplayed(kept);
      target.innerHTML = kept.length ? `<div class="live-cards">${kept.map(item => card(item)).join('')}</div>`
        : web.notice('لا توجد إعلانات متاحة في سجل المشاهدة.');
    } catch {
      if (target.isConnected) target.innerHTML = web.notice('تعذّر التحقق من الإعلانات. أعد فتح الصفحة بعد الاتصال.');
    }
  }

  async function mountComparison(target) {
    comparisonLoad?.abort();
    const transfer = comparisonLoad = new AbortController();
    const signal = transfer.signal;
    const selected = stored('compare');
    const current = () => !signal.aborted && target.isConnected;
    target.removeAttribute('data-comparison-only-differences');
    if (!selected.length) {
      target.removeAttribute('aria-busy');
      target.innerHTML = drawComparison([]);
      comparisonLoad = undefined;
      return;
    }
    target.setAttribute('aria-busy', 'true');
    target.innerHTML = web.notice('جارٍ التحقق من الإعلانات المنشورة…');
    try {
      const visible = await visibleStoredRows('compare', selected, signal);
      if (!current()) return;
      discardUnavailable('compare', selected, visible);
      const results = await Promise.allSettled(visible.map(item => loadComparisonProperty(item.id, signal)));
      if (!current()) return;
      const verified = results.flatMap(result => result.status === 'fulfilled' && result.value ? [result.value] : []);
      const unresolved = results.flatMap((result, index) => result.status === 'rejected' ? [visible[index]] : []);
      discardUnavailable('compare', visible, [...verified, ...unresolved]);
      if (unresolved.length) throw new Error('Comparison details were not verified');
      const stillSelected = new Set(stored('compare').map(item => item.id));
      const rows = rememberDisplayed(verified.filter(item => stillSelected.has(item.id)));
      target.innerHTML = drawComparison(rows, selected.length !== verified.length);
    } catch {
      if (current()) target.innerHTML = web.notice('تعذّر التحقق من الإعلانات. أعد المحاولة بعد الاتصال.');
    } finally {
      if (current()) target.removeAttribute('aria-busy');
      if (comparisonLoad === transfer) comparisonLoad = undefined;
    }
  }

  async function loadComparisonProperty(id, signal) {
    const path = '/properties/' + id;
    let raw;
    try {
      const fresh = await fetchData(path, signal);
      raw = fresh.data?.data;
    } catch (error) {
      if ([403, 404, 410].includes(error.status)) return null;
      throw error;
    }
    if (!raw || String(raw.id) !== id || typeof raw.status !== 'string') {
      throw new Error('Invalid comparison listing response');
    }
    if (raw.status !== 'published') return null;
    const item = normalize(raw);
    if (!item) throw new Error('Invalid published listing data');
    const saiSignal = AbortSignal.any([signal, AbortSignal.timeout(3500)]);
    const sai = await fetchData(path + '/sai', saiSignal).then(result => result.data?.data?.sai).catch(() => null);
    return {...item, comparison: comparisonFields(raw, item, sai)};
  }

  function comparisonNumber(value) {
    return (typeof value === 'number' || typeof value === 'string' && /^\d+(\.\d+)?$/.test(value))
      && Number.isFinite(Number(value)) && Number(value) >= 0 ? Number(value) : null;
  }

  function comparisonFields(raw, item, sai) {
    const schema = window.AqerListingSchema;
    const text = value => typeof value === 'string' ? value.trim() : '';
    const allowedValue = key => schema.applies(key, raw) ? raw[key] : null;
    const shownNumber = (value, unit = '') => comparisonNumber(value) === null ? '' : number.format(Number(value)) + unit;
    const shown = key => shownNumber(allowedValue(key));
    const option = key => schema.options[key]?.find(([value]) => value === allowedValue(key))?.[1] || '';
    const parking = allowedValue('has_parking');
    const nativeArea = comparisonNumber(allowedValue('area_value'));
    const squareMetres = comparisonNumber(allowedValue('area_m2'));
    const areaUnit = raw.area_unit === 'sqm' ? 'م²' : option('area_unit');
    const area = nativeArea !== null && areaUnit ? shownNumber(nativeArea, ' ' + areaUnit) : shownNumber(squareMetres, ' م²');
    const roomCount = comparisonNumber(allowedValue('bedrooms'));
    const units = allowedValue('units_per_floor');
    const conditions = allowedValue('rental_conditions');
    const rental = Array.isArray(conditions) ? conditions.map(entry => {
      if (entry?.kind === 'duration' && comparisonNumber(entry.months) !== null) return 'مدة الإيجار: ' + shownNumber(entry.months, ' شهرًا');
      if (entry?.kind === 'advance' && comparisonNumber(entry.months) !== null) return 'الإيجار المقدّم: ' + shownNumber(entry.months, ' شهرًا');
      if (entry?.kind === 'guarantor') return 'كفيل';
      if (entry?.kind === 'deposit') return 'تأمين';
      return entry?.kind === 'special' ? text(entry.text) : '';
    }).filter(Boolean).join(' · ') : '';
    const price = comparisonNumber(item.price);
    const currency = text(raw.currency);
    const saiLabel = schema.digits(text(sai?.display_text));
    const facts = {
      type: typeNames.get(raw.type), purpose: purposes.find(([key]) => key && key === raw.purpose)?.[1], area,
      sai: saiLabel, tenure: option('tenure_type'), bedrooms: shown('bedrooms'), bathrooms: shown('bathrooms'),
      floor: text(allowedValue('floor_number')) || shown('floor_number'), unit: text(allowedValue('unit_number')),
      parking: typeof parking === 'boolean' ? parking ? 'نعم' : 'لا' : '',
      floors: shown('floors_count'), openings: shown('shop_openings'), facade: option('building_facade'),
      units: Array.isArray(units) ? units.map((value, index) => shownNumber(value) === ''
        ? '' : `الدور ${number.format(index + 1)}: ${shownNumber(value)}`).filter(Boolean).join(' · ') : '',
      rental, address: item.address,
    };
    return {facts, currency, price, area: squareMetres, bedrooms: roomCount, parking, type: text(raw.type),
      hasMonthlyRent: comparisonNumber(raw.monthly_rent) !== null};
  }

  function comparisonPrice(item) {
    return item.comparison.price !== null && item.comparison.currency ? amount(item) : '';
  }

  function comparisonHighlights(rows) {
    if (rows.length !== 2) return [];
    const [a, b] = rows;
    const first = a.comparison, second = b.comparison;
    const highlights = [];
    const pricesComparable = first.currency && first.currency === second.currency && a.purpose === b.purpose
      && (a.purpose === 'sale' || a.purpose === 'rent' && first.hasMonthlyRent && second.hasMonthlyRent);
    if (pricesComparable && first.price !== null && second.price !== null && first.price !== second.price) {
      const cheaper = first.price < second.price ? a : b;
      highlights.push(`${esc(cheaper.title)} أقل ${a.purpose === 'rent' ? 'إيجارًا شهريًا' : 'سعرًا'} بفارق
        ${formatPrice(Math.abs(first.price - second.price), first.currency)}.`);
    }
    if (first.area !== null && second.area !== null && first.area !== second.area) {
      highlights.push(`${esc(first.area > second.area ? a.title : b.title)} أكبر مساحة بفارق
        ${number.format(Math.abs(first.area - second.area))} م².`);
    }
    if (first.bedrooms !== null && second.bedrooms !== null && first.bedrooms !== second.bedrooms) {
      const larger = first.bedrooms > second.bedrooms ? a : b;
      highlights.push(`${esc(larger.title)} يضم ${number.format(larger.comparison.bedrooms)} غرف نوم مقابل
        ${number.format(Math.min(first.bedrooms, second.bedrooms))}.`);
    }
    if (typeof first.parking === 'boolean' && typeof second.parking === 'boolean' && first.parking !== second.parking) {
      highlights.push(`يتوفر موقف في ${esc(first.parking ? a.title : b.title)}.`);
    }
    if (a.address && b.address && a.address.trim() !== b.address.trim()) {
      highlights.push(`تختلف المواقع: ${esc(a.address)} · ${esc(b.address)}.`);
    }
    return highlights;
  }

  function comparisonCard(item) {
    return `<article class="aq-comparison-card">
      <div class="aq-comparison-card-top"><strong>${icon(typeNames.has(item.comparison.type) && item.comparison.type !== 'floor'
        ? item.comparison.type : 'building', 19)}${esc(item.comparison.facts.type || 'غير مذكور')}</strong>
      <button type="button" data-web-action="live-compare-remove/${item.id}" aria-label="إزالة ${esc(item.title)} من المقارنة">${icon('close', 20)}</button></div>
      <div class="aq-comparison-photo">${media(item.photos[0] || item.galleryPhotos[0], '', false, item.cardThumbnail)}</div>
      <h2>${esc(item.title)}</h2>
      <p class="aq-comparison-address">${icon('pin', 17)}${esc(item.address || 'غير مذكور')}</p>
      <p class="aq-comparison-price">${comparisonPrice(item) || 'غير مذكور'}</p>
      <div class="aq-comparison-card-actions">
        <a href="#live-property/${item.id}" data-web-detail="live-property/${item.id}">${icon('arrow-up-right', 17)}عرض العقار</a>
        <button type="button" data-web-action="live-compare-replace/${item.id}">${icon('restart', 17)}استبدال</button>
      </div>
    </article>`;
  }

  function drawComparison(rows, unavailable = false) {
    const message = unavailable ? web.notice('بعض العقارات المختارة لم تعد متاحة للعرض.') : '';
    if (!rows.length) return `${message}<section class="aq-comparison-panel aq-comparison-empty">
      <h2>اختر عقارين للمقارنة</h2>
      <p>يمكن مقارنة عقارين منشورين في الوقت نفسه.</p>
      ${web.anchor('categories', 'اختر العقار الأول', 'primary')}
    </section>`;
    const groups = [
      ['معلومات أساسية', 'tag', [['النوع', 'type'], ['الغرض', 'purpose'], ['المساحة', 'area'], ['غرف النوم', 'bedrooms'], ['الحمّامات', 'bathrooms']]],
      ['السعر والتكاليف', 'coins', [['السعر الحالي', 'price'], ['السعي', 'sai']]],
      ['العقار والمبنى', 'building', [['نوع الملكية', 'tenure'], ['الدور', 'floor'], ['موضع الوحدة', 'unit'],
        ['الموقف', 'parking'], ['عدد الأدوار', 'floors'], ['الوحدات في كل دور', 'units'], ['عدد الفتحات', 'openings'], ['الواجهة', 'facade']]],
      ['شروط الإيجار', 'key', [['الشروط المحددة', 'rental']]],
      ['الموقع', 'pin', [['العنوان', 'address']]],
    ];
    const highlights = comparisonHighlights(rows);
    const paired = rows.length === 2;
    const factGroups = groups.map(([title, symbol, fields]) => {
      const facts = fields.map(([label, key]) => ({label, values: rows.map(item => key === 'price'
        ? comparisonPrice(item) : esc(item.comparison.facts[key]))}))
        .filter(({values}, index) => values.some(Boolean) || ['type', 'price', 'address'].includes(fields[index][1]));
      if (!facts.length) return '';
      const varied = facts.some(({values}) => values[0] !== values[1]);
      return `<section class="aq-comparison-panel aq-comparison-facts"${varied ? ' data-comparison-varied' : ''}>
        <h2>${icon(symbol, 20)}${title}</h2>
        <table><caption class="aq-visually-hidden">${title}</caption>
        <thead${paired ? '' : ' class="aq-visually-hidden"'}><tr><th scope="col">المواصفات</th>
          ${rows.map(item => `<th scope="col">${esc(item.title)}</th>`).join('')}</tr></thead>
        <tbody>${facts.map(({label, values}) => `<tr${values[0] !== values[1] ? ' data-comparison-difference' : ''}>
          <th scope="row">${label}</th>${values.map(value => `<td>${value || 'غير مذكور'}</td>`).join('')}</tr>`).join('')}</tbody>
        </table></section>`;
    }).join('');
    return `${message}<div class="aq-comparison-cards">${rows.map(comparisonCard).join('')}
      ${paired ? '' : `<a class="aq-comparison-add" href="#categories" data-view="categories">
        ${icon('plus', 27)}<strong>اختر العقار الثاني</strong></a>`}
    </div>
    <section class="aq-comparison-panel aq-comparison-summary">
      <h2>الفرق باختصار</h2>
      ${highlights.length ? `<ul>${highlights.map(text => `<li>${text}</li>`).join('')}</ul>`
        : `<p>${paired ? 'لا توجد فروق قابلة للحساب في البيانات المتاحة.' : 'اختر عقارًا ثانيًا لإكمال المقارنة.'}</p>`}
      <div class="aq-comparison-filters" role="group" aria-label="عرض المواصفات">
        <button type="button" data-web-action="live-compare-mode/all" aria-pressed="true">كل المواصفات</button>
        <button type="button" data-web-action="live-compare-mode/different" aria-pressed="false"${paired ? '' : ' disabled'}>الاختلافات فقط</button>
      </div>
    </section>
    ${factGroups}
    ${paired && !factGroups.includes('data-comparison-varied') ? '<p class="aq-comparison-no-difference">لا توجد اختلافات في المواصفات المعروضة.</p>' : ''}`;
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

  function toggleComparison(id) {
    const item = displayed.get(id);
    if (!item) return 'handled';
    const entries = stored('compare');
    const exists = entries.some(entry => entry.id === id);
    const replacement = entries.findIndex(entry => entry.id === replaceComparisonId);
    if (replacement !== -1) {
      if (exists) {
        ui().toast('اختر عقارًا غير موجود في المقارنة.');
      } else if (savedComparison(entries.map((entry, index) => index === replacement ? brief(item) : entry))) {
        replaceComparisonId = '';
        ui().openWebRoute('compare');
      }
      return 'handled';
    }
    if (!exists && entries.length === 2) {
      ui().toast('أزل عقارًا من المقارنة قبل إضافة آخر.');
      return 'handled';
    }
    if (!savedComparison(exists ? entries.filter(entry => entry.id !== id) : [brief(item), ...entries])) return 'handled';
    ui().toast(exists ? 'أُزيل من المقارنة.' : 'أُضيف للمقارنة.');
    updateComparisonButtons();
    updateComparisonStrips();
    return 'handled';
  }

  function comparisonAction(key, id, trigger) {
    const target = document.querySelector('[data-live-stored="compare"]');
    if (key === 'live-compare') return toggleComparison(id);
    if (key === 'live-compare-clear') {
      if (savedComparison([])) {
        replaceComparisonId = '';
        updateComparisonButtons();
        updateComparisonStrips();
        ui().toast('مُسحت اختيارات المقارنة.');
        document.querySelector('[data-view="categories"][aria-current="page"],.live-card [data-web-action^="live-compare/"]')
          ?.focus({preventScroll:true});
      }
    } else if (key === 'live-compare-mode' && trigger.closest('[data-live-stored="compare"]') === target) {
      target.toggleAttribute('data-comparison-only-differences', id === 'different');
      target.querySelectorAll('[data-web-action^="live-compare-mode/"]').forEach(button => {
        button.setAttribute('aria-pressed', String(button === trigger));
      });
    } else if (key === 'live-compare-refresh' && target) {
      void mountComparison(target);
    } else if (key === 'live-compare-remove' && target) {
      if (savedComparison(stored('compare').filter(item => item.id !== id))) {
        void mountComparison(target).then(() => target.querySelector('.aq-comparison-add,.aq-comparison-empty .primary')?.focus());
      }
    } else if (key === 'live-compare-replace' && target && stored('compare').some(item => item.id === id)) {
      replaceComparisonId = id;
      ui().openWebRoute('categories');
      // Going back from the picker keeps the original selection.
    } else if (key === 'live-compare-cancel') {
      replaceComparisonId = '';
      ui().openWebRoute('compare');
    }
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
    else if (key === 'live-category-filter') {
      const filter = document.getElementById('catalog-category-filter');
      if (filter) {
        filter.hidden = !filter.hidden;
        trigger.setAttribute('aria-expanded', String(!filter.hidden));
      }
      return 'handled';
    }
    else if (key === 'live-cancel-saved-edit') { window.AqerDiscovery?.cancelEdit(); }
    else if (key === 'live-clear-context') { for (const key of Object.keys(contextFilters)) parameters[key]=''; page=1; }
    else if (key === 'live-map-purpose' && ['sale','rent'].includes(id)) applySelection({purpose:parameters.purpose === id ? '' : id});
    else if (key === 'live-map-type' && typeNames.has(id)) applySelection({type:parameters.type === id ? '' : id});
    else if (key === 'live-open-search') {
      const layout = trigger.closest('.catalog-map-layout');
      const dialog = layout?.querySelector('#catalog-map-options');
      if (!dialog) return 'handled';
      const filter = dialog.querySelector('.catalog-filter');
      filter.open = id === 'filter';
      const full = document.fullscreenElement === layout || layout.classList.contains('map-is-expanded');
      dialog.querySelector('[data-map-fullscreen]').textContent = full ? 'إنهاء ملء الشاشة' : 'ملء الشاشة';
      if (!dialog.open) dialog.showModal();
      (id === 'filter' ? filter.querySelector('[name=governorate]') : dialog.querySelector('[name=search]'))?.focus();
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
    else if (key === 'live-compare' || key.startsWith('live-compare-')) return comparisonAction(key, id, trigger);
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

  window.AqerLive = { suggest, listPage, scopedMapPage, mountScopedMap, chooseFilters, detail, mount, collection, comparison, submit, action, applyMode, applyFilters, applySelection,
    get mode() { return mode; }, filters:() => ({...parameters,types:[...parameters.types]}),
    catalogRoute, restoreRoute, refineSearch, cancelSemantic, cancelPageLoad,
    useSemanticQuery: value => { semanticQuery = value; }, clearAccount, changeFilter, savedFilters, filterSummary, readRouteFilters, invalidSavedEnums,
    formatPrice, propertyPrice, invalidatePrices,
    cards:rows=>rememberDisplayed(rows.map(normalize).filter(Boolean)).map(item=>card(item)).join(''),
    routeForFilters:input=>{const query=appendFilters(new URLSearchParams(),chooseFilters(input),false); return 'server-catalog'+(query.size?'?'+query:'');} };
})();
