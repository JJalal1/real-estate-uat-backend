(() => {
  'use strict';

  const p = window.AqerPlatform, web = window.AqerWeb, auth = window.AqerAuth;
  const { esc, text, id, plain, form, field, valueError } = p;
  const screens = new Map();
  const filters = new Map();
  let filterAccount = 0;
  let previewVersion = 0;
  let previewObjects = [];
  const rootPath = '/admin/workspace';
  const executivePath = rootPath + '/general-manager';
  const format = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const permissions = {
    support:['support.handle_reports','support.manage'],
    administration:['dashboard.view','users.view','audit.view','regions.manage','listings.moderate','accounts.verify_profiles',
      'brokers.verify_accounts','content.moderate','settings.view','finance.view','infrastructure.billing.read'],
  };
  const managerTabs = [
    ['admin-home','الرئيسية','home'], ['admin-market','السوق','search'], ['admin-tools','الإدارة','grid'],
    ['admin-cash','المالية','coins'], ['admin-account','حسابي','user-circle'],
  ];
  const supportTabs = [
    ['admin-support','الدعم','grid'], ['admin-inbox','الوارد','inbox'], ['admin-map','الخريطة','map'],
    ['admin-support-messages','الرسائل','assets/android/chat.svg'], ['admin-account','حسابي','user-circle'],
  ];
  const states = {
    pending:'قيد الانتظار', pending_review:'بانتظار المراجعة', under_review:'قيد المراجعة', draft:'مسودة',
    approved:'معتمد', rejected:'مرفوض', returned:'معاد للتصحيح', published:'منشور', active:'نشط',
    new:'جديد', open:'مفتوح', assigned:'مسند', claimed:'مستلم', in_progress:'قيد العمل',
    waiting_user:'بانتظار المستخدم', waiting_internal:'بانتظار الفريق', escalated:'مصعّد',
    completed:'منجز', resolved:'منجز', closed:'مغلق', lifted:'مرفوع', suspended:'موقوف', banned:'محظور',
    overdue:'متأخر', confirmed:'مؤكد', pending_verification:'بانتظار التحقق', needs_more_info:'يحتاج استكمالًا',
    awaiting_review:'قيد المراجعة', awaiting_payment:'بانتظار السداد', paid:'مسدّد', normal:'عادي',
    low:'منخفض', high:'عالٍ', urgent:'عاجل', sale:'بيع', rent:'إيجار',
  };

  function mode() {
    const account = auth.account();
    if (!account || account.suspended) return '';
    if (account.owner || account.roles.includes('super_admin')) return 'manager';
    if (account.roles.includes('support_agent')) return 'support';
    if (account.permissions.some(value => permissions.administration.includes(value))) return 'administrator';
    return account.permissions.some(value => permissions.support.includes(value)) ? 'support' : '';
  }

  function has(...names) {
    const account = auth.account();
    if (!mode() || !account) return false;
    return names.some(name => name === '@manager' ? mode() === 'manager'
      : name === '@support' ? mode() === 'support' || mode() === 'manager' || account.permissions.some(value => permissions.support.includes(value))
      : name === '@access' ? Boolean(mode()) : account.owner || account.permissions.includes(name));
  }

  function initial() {
    return mode() === 'support' ? 'admin-support' : mode() === 'manager' ? 'admin-home' : 'admin-tools';
  }

  const entryLabel = () => mode() === 'support' ? 'لوحة الدعم' : 'لوحة الإدارة';
  const entry = (style = 'primary') => mode() ? web.anchor(initial(),entryLabel(),style) : '';
  const inline = (value, fallback = '—') => {
    if (typeof value === 'boolean') return value ? 'نعم' : 'لا';
    if (typeof value !== 'string' && typeof value !== 'number') return fallback;
    return states[value] ?? String(value);
  };
  const prettyDate = value => {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}/.test(value)) return inline(value);
    return value.replace('T',' ').slice(0,16);
  };
  const caption = value => text(value?.title,value?.subject,value?.name,value?.user_name,value?.label_ar,value?.reference,
    value?.assigned_to_name,value?.source_reference,id(value?.id) && ('سجل ' + id(value.id)), 'سجل');
  const scope = page => screens.get(page?.key)?.group;
  const routeLink = (route,label,style = 'web-link') => route.startsWith('platform/')
    ? p.documentLink(route,label,style) : web.anchor(route,label,style);
  const select = (label,name,choices,selected='') => window.aqUI.select(label,name,choices,selected);
  const rowId = value => id(value?.id ?? value?.task_id ?? value?.user_id ?? value?.receivable_id ?? value?.thread_id);
  const head = (label,description='') => `<div class="admin-section-title"><h2>${esc(label)}</h2>${description ? '<p>' + esc(description) + '</p>' : ''}</div>`;
  const section = (label,content,description='') => `<section class="admin-card">${head(label,description)}${content}</section>`;
  const actions = (...buttons) => `<div class="admin-actions">${buttons.filter(Boolean).join('')}</div>`;
  const checkbox = (label,name='confirm',checked=false,required=true) => `<label class="platform-toggle"><input type="checkbox" name="${esc(name)}"${checked ? ' checked' : ''}${required ? ' required' : ''}> ${esc(label)}</label>`;
  const note = (label='السبب',name='reason',required=true,value='') => `<label>${esc(label)}<textarea name="${esc(name)}" rows="3" maxlength="1200"${required ? ' required' : ''}>${esc(value)}</textarea></label>`;
  const status = item => `<span class="admin-pill" data-state="${esc(item ?? '')}">${esc(inline(item))}</span>`;
  const list = (data,...keys) => p.list(data,keys);
  const button = p.button;

  function register(key,spec) {
    const required = spec.requires ?? ['@access'];
    const allowed = () => has(...required) && (!spec.desktopOnly || window.matchMedia('(min-width: 1000px)').matches);
    screens.set(key,{ ...spec, allowed });
    p.register(key,{ ...spec, admin:true, allowed, clearOnForbidden:true,
      action(ctx,op) { return op === 'refresh' ? {reload:true} : spec.action?.(ctx,op); },
      deniedMessage:()=>has(...required) && spec.desktopOnly
        ? 'هذه اللوحة للكمبيوتر بعرض 1000 بكسل على الأقل. كبّر نافذة المتصفح أو قلّل تكبير الصفحة ثم أعد فتحها.' : '',
      after(ctx,slot) {
      spec.after?.(ctx,slot);
    }});
  }

  function chrome(ctx,body) {
    const account = auth.account();
    const support = mode() === 'support';
    const t = label => support ? window.AqerSupportUI?.t(label) ?? label : label;
    const tabs = mode() === 'support' ? supportTabs : managerTabs;
    const group = scope(ctx) || ctx.key;
    const active = mode() !== 'support' && (group.startsWith('admin-support') || group === 'admin-inbox')
      ? 'admin-tools' : group;
    const visibleTabs = tabs.filter(([key]) => screens.get(key)?.allowed());
    const nav = visibleTabs.map(([key,label,icon]) => `<a href="#${key}" data-view="${key}"${key === active ? ' aria-current="page"' : ''}>
      ${icon.startsWith('assets/') ? `<img src="${icon}" alt="" width="19" height="19">` : window.aqIcon(icon,19)}<span>${esc(t(label))}</span></a>`).join('');
    const shortcuts = [...screens].filter(([,spec])=>!spec.detail && !spec.hidden && spec.allowed())
      .map(([key,spec]) => `<li>${routeLink(key,spec.title)}</li>`).join('');
    const current = screens.get(ctx.key);
    const isRoot = support && supportTabs.some(([key])=>key===ctx.key);
    const parent = !isRoot && current?.parent && screens.get(current.parent)?.allowed() && current.parent !== ctx.key ? current.parent : '';
    const title = support && ctx.key==='admin-support' ? 'مركز الدعم' : current?.title || 'لوحة الإدارة';
    return `<div class="admin-shell${support?' support-shell':''}"${support ? ` lang="${window.AqerSupportUI?.locale() ?? 'ar'}" dir="${window.AqerSupportUI?.locale()==='en'?'ltr':'rtl'}"` : ''}>
      <aside class="admin-sidebar" aria-label="التنقل الإداري">
        <a class="admin-brand" href="#${initial()}" data-view="${initial()}">
          <img alt="" width="40" height="40" src="assets/aqer-mark.svg"><span><strong>عقاري</strong><small>مساحة الإدارة</small></span>
        </a>
        <nav class="admin-nav" aria-label="أقسام الإدارة">${nav}</nav>
        <div class="admin-sidebar-foot">${web.anchor('home','واجهة الموقع','web-link')}</div>
      </aside>
      <div class="admin-main">
        <header class="admin-header"><div class="admin-header-title">
          ${parent ? `<button type="button" class="admin-back" data-admin-back="${esc(parent)}">${esc(t('رجوع'))}</button>` : ''}<h1>${esc(t(title))}</h1></div>
          <div class="admin-header-actions">
            ${support && ctx.key!=='admin-account' ? window.AqerSupportUI?.refresh() ?? '' : ''}
            <details class="admin-search"><summary aria-label="انتقل إلى صفحة" aria-keyshortcuts="Control+K Meta+K">${window.aqIcon('search',18)} <span>انتقل إلى صفحة</span><kbd>Ctrl K</kbd></summary>
              <div class="admin-search-popup"><label>ابحث في أقسام الإدارة<input type="search" data-admin-search autocomplete="off"></label>
              <ul>${shortcuts}</ul><p data-admin-no-results hidden>لا توجد صفحات مطابقة.</p></div>
            </details>
            <a href="#admin-account" data-view="admin-account" class="admin-identity" aria-label="${esc(account?.name ? 'حسابي، ' + account.name : 'حسابي')}"><img src="assets/android/account.svg" alt="" width="18" height="18"><span>${esc(account?.name)}</span></a>
          </div>
        </header>
        <div class="admin-main-content">${body}</div>
      </div>
    </div>`;
  }

  function pages(ctx, config = {}) {
    const account = auth.accountId();
    if (account !== filterAccount) { filters.clear(); filterAccount = account; }
    if (!filters.has(ctx.route)) filters.set(ctx.route,{ page:1, ...config.defaults });
    return filters.get(ctx.route);
  }

  function fillQuery(ctx,fields,config={}) {
    const current = { ...pages(ctx,config) };
    for (const key of config.filterKeys ?? []) {
      const value = plain(fields,key).slice(0,120);
      if (['from','to','date_from','date_to','created_from','created_to'].includes(key) && value && !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        throw valueError('أدخل تاريخًا صحيحًا.');
      }
      current[key] = value;
    }
    const from = current.from || current.date_from || current.created_from;
    const to = current.to || current.date_to || current.created_to;
    if (from && to && to < from) throw valueError('تاريخ النهاية يسبق تاريخ البداية.');
    current.page = 1;
    filters.set(ctx.route,current);
    return {reload:true};
  }

  function movePage(ctx,op,config={}) {
    if (!['prev','next','clear-filters'].includes(op)) return null;
    if (op === 'clear-filters') filters.delete(ctx.route);
    else {
      const current = pages(ctx,config);
      current.page = Math.max(1, Math.min(9999,current.page + (op === 'next' ? 1 : -1)));
    }
    return {reload:true};
  }

  async function fetchList(ctx,path,current,config={}) {
    const params = new URLSearchParams({page:current.page,per_page:config.perPage ?? 25,...(config.query ?? {})});
    for (const key of config.filterKeys ?? []) if (current[key]) params.set(key,current[key]);
    if (params.has('q') && config.searchKey && config.searchKey !== 'q') {
      params.set(config.searchKey,params.get('q'));
      params.delete('q');
    }
    return ctx.raw(path + '?' + params);
  }

  function table(items,columns,{detail='',preview=false,idFrom=rowId}={}) {
    if (!items.length) return web.notice('لا توجد سجلات مطابقة.');
    return `<div class="admin-table-wrap" tabindex="0" role="region" aria-label="جدول السجلات">
      <table class="admin-table"><thead><tr>${columns.map(col=>`<th scope="col">${esc(col[0])}</th>`).join('')}
      ${detail ? '<th scope="col">خيارات</th>' : ''}</tr></thead><tbody>${items.map(item=>{
        const ref = id(idFrom(item));
        return `<tr>${columns.map(([title,get,kind])=>{
          const value = typeof get === 'function' ? get(item) : item?.[get];
          return `<td data-label="${esc(title)}">${kind === 'status' ? status(value) : esc(kind === 'date' ? prettyDate(value) : inline(value))}</td>`;
        }).join('')}${detail ? `<td data-label="خيارات">${ref ? actions(
          routeLink('platform/' + detail + '/' + ref,'فتح'),
          preview ? button('preview/' + ref,'معاينة') : '') : '—'}</td>` : ''}</tr>`;
      }).join('')}</tbody></table></div>`;
  }

  function pager(meta,current) {
    if (!meta) return '';
    const page = Number(meta.current_page) || current.page;
    const last = Number(meta.last_page) || 1;
    if (last <= 1 && page <= 1) return '';
    return `<nav class="admin-pager" aria-label="صفحات النتائج">${page > 1 ? button('prev','السابق') : ''}
      <span>صفحة ${format.format(page)} من ${format.format(last)}</span>${page < last ? button('next','التالي') : ''}</nav>`;
  }

  function cards(items) {
    return '<div class="admin-cards">' + items.filter(([key])=>screens.get(key)?.allowed()).map(([key,label,hint])=>
      `<a href="#${key}" data-view="${key}" class="admin-shortcut"><strong>${esc(label)}</strong>${hint ? `<small>${esc(hint)}</small>` : ''}</a>`).join('') + '</div>';
  }

  function facts(item,fields) {
    return p.details(fields.map(([label,key])=>[label,inline(typeof key === 'function' ? key(item) : item?.[key])]));
  }

  function stats(items) {
    const numbers = items.filter(([,value])=>value !== null && value !== '' && typeof value !== 'undefined');
    return numbers.length ? '<div class="admin-metrics">' + numbers.map(([label,value,target])=>
      `<div class="admin-metric"><small>${esc(label)}</small><strong>${esc(typeof value === 'number' ? format.format(value) : value)}</strong>
      ${target && screens.get(target)?.allowed() ? routeLink(target,'عرض السجل') : ''}</div>`).join('') + '</div>'
      : web.notice('لا توجد مؤشرات متاحة للفترة المحددة.');
  }

  const listColumns = [['السجل',caption],['الحالة', item=>text(item.status,item.review_status,item.stage),'status'],
    ['آخر تحديث', item=>text(item.updated_at,item.last_activity_at,item.created_at),'date']];
  const profileFields = [['الاسم',caption],['الحالة','status'],['المحافظة',x=>text(x?.governorate_name,x?.governorate)],
    ['تاريخ الإنشاء',x=>prettyDate(x?.created_at)]];

  function actionForm(key,label,fields='',hint='') {
    return `<details class="admin-operation"><summary>${esc(label)}</summary>
      ${form(key,fields + checkbox('أؤكد تنفيذ هذا الإجراء'),label,hint)}</details>`;
  }

  function assertConfirm(input) {
    if (!input.has('confirm')) throw valueError('أكّد الإجراء قبل تنفيذه.');
  }

  function required(input,name,label,min=3) {
    const result = plain(input,name);
    if (result.length < min) throw valueError(label);
    return result;
  }

  function member(input,name,values) {
    const value = plain(input,name);
    if (!values.includes(value)) throw valueError('اختر قيمة من القائمة.');
    return value;
  }

  async function change(ctx,input,path,method,body,message='تم تنفيذ الإجراء.') {
    assertConfirm(input);
    await ctx.api(path,{method,body});
    return {reload:true,message};
  }

  async function collectionPreview(ctx,op,config) {
    const ref = /^preview\/([1-9]\d{0,11})$/.exec(op)?.[1];
    if (!ref || !config.preview) return;
    const record = await ctx.api(config.preview.replace('{id}',ref));
    if (!ctx.active()) return;
    const item = record?.property ?? record?.task ?? record?.details ?? record;
    webPreview(caption(item),facts(item,config.previewFields ?? profileFields) + actions(routeLink('platform/' + config.detail + '/' + ref,'افتح التفاصيل','primary')));
  }

  function webPreview(title,content) {
    window.aqUI.open(title,`<div class="admin-preview">${content}</div>`,{wide:true});
  }

  function clearPreview() {
    previewVersion += 1;
    const hadPrivateContent = previewObjects.length > 0;
    for (const url of previewObjects) URL.revokeObjectURL(url);
    previewObjects = [];
    if (hadPrivateContent) {
      document.querySelector('#panel .admin-preview')?.replaceChildren();
      window.aqUI.dismissPanel?.(false);
    }
  }
  document.querySelector('#panel')?.addEventListener('close',clearPreview);
  auth.onChange?.(clearPreview);
  async function filePreview(ctx,path,title='المستند') {
    const version = ++previewVersion;
    const media = await auth.file(path, { scope: ctx.scope });
    if (!ctx.active() || version !== previewVersion) return;
    for (const url of previewObjects) URL.revokeObjectURL(url);
    const url = URL.createObjectURL(media);
    previewObjects = [url];
    webPreview(title,media.type === 'application/pdf'
      ? `<a class="primary" href="${esc(url)}" download="aqer-document.pdf">نزّل المستند</a>`
      : `<img class="admin-secure-media" src="${esc(url)}" alt="${esc(title)}">`);
  }

  function collection(key,config) {
    register(key,{
      ...config,
      detail:false,
      async show(ctx) {
        const current = pages(ctx,config);
        const raw = await fetchList(ctx,config.path,current,config);
        const data = raw?.data;
        const items = config.items ? config.items(data) : list(data,...(config.slots ?? ['items']));
        const opts = {detail:config.detail,preview:Boolean(config.preview),idFrom:config.idFrom};
        return (config.before?.(ctx,data) || '') + section(config.heading || config.title,
          (config.filters ? form('filter',config.filters(current),'عرض النتائج') : '')
          + table(items,config.columns ?? listColumns,opts) + pager(raw?.meta ?? data?.meta,current),config.description);
      },
      async action(ctx,op) {
        return movePage(ctx,op,config) || collectionPreview(ctx,op,config);
      },
      submit(ctx,op,input) { if (op === 'filter') return fillQuery(ctx,input,config); },
    });
  }

  function filterInput(event) {
    if (!event.target.matches('[data-admin-search]')) return;
    const phrase = event.target.value.toLocaleLowerCase('ar').trim();
    const popup = event.target.closest('.admin-search-popup');
    let visible = 0;
    popup.querySelectorAll('li').forEach(row => {
      row.hidden = !row.textContent.toLocaleLowerCase('ar').includes(phrase);
      if (!row.hidden) visible += 1;
    });
    popup.querySelector('[data-admin-no-results]').hidden = visible > 0;
  }

  document.addEventListener('input',filterInput);
  document.addEventListener('toggle',event=>{
    if (event.target.matches('.admin-search[open]')) event.target.querySelector('input')?.focus();
  },true);
  document.addEventListener('keydown',event=>{
    const search = document.querySelector('.admin-search');
    if (!search || document.querySelector('#panel')?.open) return;
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      search.open = true;
      search.querySelector('input')?.focus();
    } else if (event.key === 'Escape' && search.open) {
      search.open = false;
      search.querySelector('summary')?.focus();
    }
  });
  document.addEventListener('click',event=>{
    if (event.target.closest('[data-admin-refresh]')) { window.aqUI.refresh(); return; }
    const back = event.target.closest('[data-admin-back]');
    if (back) { window.aqUI.goBack(back.dataset.adminBack); return; }
    const search = document.querySelector('.admin-search[open]');
    if (search && !search.contains(event.target)) search.open = false;
  });

  window.AqerAdmin = { register, collection, chrome, entry, entryLabel, mode, has, initial, screens, rootPath, executivePath,
    section, actions, routeLink, select, field, checkbox, note, caption, rowId, status, inline, prettyDate,
    list, button, table, cards, facts, stats, listColumns, pager, pages, fillQuery, movePage, fetchList,
    actionForm, assertConfirm, required, member, change, webPreview, filePreview };
})();
