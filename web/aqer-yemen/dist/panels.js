(() => {
  'use strict';

  const ui = () => window.aqUI;
  const esc = value => ui().esc(String(value ?? ''));
  const icon = (name, size = 18) => ui().icon(name, size);
  const numbers = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const draftKey = 'aqer-web-property-drafts-v1';
  const emptyValue = 'غير محدد';
  const typeOptions = ['شقق', 'منازل', 'فلل', 'عمائر', 'أراضٍ', 'محلات', 'مكاتب', 'مزارع'];
  const governorates = ['أمانة العاصمة', 'صنعاء', 'عدن', 'تعز', 'حضرموت', 'إب', 'الحديدة', 'مأرب', 'لحج', 'ذمار', 'عمران', 'البيضاء', 'أبين', 'شبوة', 'صعدة', 'حجة', 'الجوف', 'المهرة', 'الضالع', 'المحويت', 'ريمة', 'أرخبيل سقطرى'];

  function photoURL(item) {
    if (!item.photo) return '';
    try {
      const url = new URL(item.photo, location.href);
      if (url.origin === location.origin || url.protocol === 'https:') return esc(url.href);
    } catch { /* A missing photo uses the property placeholder. */ }
    return '';
  }

  function photo(item, className) {
    const src = photoURL(item);
    return src ? `<img class="${className}" src="${src}" alt="${esc(item.title)}">`
      : `<div class="${className} aq-photo-placeholder" aria-label="صورة العقار غير متاحة">${icon('home', 32)}</div>`;
  }

  function amount(value) { return typeof value === 'number' ? esc(numbers.format(value)) : esc(value); }
  function measure(value, suffix = '') {
    return value !== null && value !== undefined && value !== '' && Number(value) > 0 ? `${amount(value)}${suffix}` : '—';
  }
  function currency(item) { return esc(item.currency || 'ر.ي'); }
  function priceText(item) {
    return `<bdi>${esc(ui().price(item))}</bdi> <span>${currency(item)}</span>${item.purpose === 'إيجار' ? ' <small>/ شهريًا</small>' : ''}`;
  }
  function badge(item) {
    return `<span class="aq-purpose ${item.purpose === 'إيجار' ? 'aq-purpose-rent' : ''}">${item.purpose === 'إيجار' ? 'للإيجار' : 'للبيع'}</span>`;
  }
  function button(action, name, text, options = {}) {
    return `<button type="button" class="aq-btn ${options.primary ? 'aq-btn-primary' : ''}" data-aq-action="${action}"${options.pressed !== undefined ? ` aria-pressed="${options.pressed}"` : ''}>${icon(name)}${esc(text)}</button>`;
  }

  const categoryLabels = {
    'شقق': 'شقة', 'منازل': 'منزل', 'فلل': 'فيلا', 'عمائر': 'عمارة',
    'أراضٍ': 'أرض', 'محلات': 'محل', 'مكاتب': 'مكتب', 'مزارع': 'مزرعة'
  };

  const phoneIcon = `<svg width="22" height="22" aria-hidden="true" viewBox="0 0 18 18" fill="none" xmlns="http://www.w3.org/2000/svg">
<path d="M16.3487 13.6652C16.3487 13.9305 16.2898 14.2032 16.1645 14.4685C16.0392 14.7338 15.8771 14.9844 15.6633 15.2203C15.3022 15.6182 14.9042 15.9057 14.4546 16.0899C14.0124 16.2742 13.5334 16.37 13.0175 16.37C12.2658 16.37 11.4624 16.1931 10.6149 15.832C9.76733 15.4708 8.91978 14.9844 8.0796 14.3727C7.23205 13.7536 6.42872 13.0682 5.66224 12.3091C4.90314 11.5426 4.21773 10.7393 3.60602 9.89914C3.00168 9.05896 2.51526 8.21878 2.1615 7.38597C1.80774 6.54579 1.63086 5.74246 1.63086 4.97598C1.63086 4.47482 1.7193 3.99577 1.89618 3.55357C2.07306 3.104 2.35312 2.69128 2.74373 2.32278C3.21541 1.85847 3.73131 1.63 4.27669 1.63C4.48305 1.63 4.68941 1.67422 4.87366 1.76266C5.06528 1.8511 5.23479 1.98376 5.36745 2.17538L7.07728 4.58537C7.20994 4.76962 7.30575 4.93913 7.37208 5.10127C7.43841 5.25604 7.47526 5.41081 7.47526 5.55084C7.47526 5.72772 7.42367 5.9046 7.32049 6.07411C7.22468 6.24362 7.08465 6.4205 6.90777 6.59738L6.34765 7.17961C6.26658 7.26068 6.22973 7.35649 6.22973 7.47441C6.22973 7.53337 6.2371 7.58496 6.25184 7.64392C6.27395 7.70288 6.29606 7.7471 6.3108 7.79132C6.44346 8.03453 6.67193 8.35144 6.99621 8.73468C7.32786 9.11792 7.68162 9.50853 8.06486 9.89914C8.46284 10.2897 8.84608 10.6509 9.23669 10.9825C9.61993 11.3068 9.93684 11.5279 10.1874 11.6606C10.2243 11.6753 10.2685 11.6974 10.3201 11.7195C10.379 11.7416 10.438 11.749 10.5043 11.749C10.6296 11.749 10.7254 11.7048 10.8065 11.6237L11.3666 11.071C11.5509 10.8867 11.7277 10.7467 11.8973 10.6582C12.0668 10.5551 12.2363 10.5035 12.4205 10.5035C12.5606 10.5035 12.708 10.533 12.8701 10.5993C13.0322 10.6656 13.2017 10.7614 13.386 10.8867L15.8255 12.6187C16.0171 12.7513 16.1497 12.9061 16.2308 13.0903C16.3045 13.2746 16.3487 13.4588 16.3487 13.6652Z" stroke="currentColor" stroke-width="1.02046" stroke-miterlimit="10"/>
</svg>`;

  function detailActions(saved) {
    const favoriteLabel = saved ? 'إزالة العقار من المفضلة' : 'حفظ العقار في المفضلة';
    return `<button type="button" class="aq-detail-icon aq-detail-favorite" data-aq-action="save" aria-pressed="${saved}" aria-label="${favoriteLabel}" title="${favoriteLabel}">${icon('heart', 24)}</button>
      <button type="button" class="aq-detail-icon" data-aq-action="share" aria-label="مشاركة العقار" title="مشاركة العقار">${icon('share', 24)}</button>`;
  }

  function comparisonToggle(selected) {
    return `<button type="button" class="aq-detail-compare" data-aq-action="compare" aria-pressed="${selected}"><span>${icon(selected ? 'check' : 'plus', 13)}${selected ? 'مضاف للمقارنة' : 'أضف للمقارنة'}</span></button>`;
  }

  function showPhoto(item) {
    function returnToDetails() {
      details(item);
      document.querySelector('.aq-detail-photo-trigger')?.focus({ preventScroll: true });
    }
    ui().open('صور العقار', `<section class="aq-panel aq-photo-viewer" data-aq-panel="photo">
      <button type="button" class="aq-full-photo" data-photo-zoom aria-label="تكبير الصورة" aria-pressed="false">${photo(item, 'aq-photo-frame')}</button>
      <div class="aq-photo-foot"><span>${numbers.format(1)} من ${numbers.format(1)}</span><button type="button" class="aq-btn" data-photo-back>العودة لتفاصيل العقار</button></div>
    </section>`, {wide: true, screen: true, onBack: returnToDetails, backLabel: 'العودة لتفاصيل العقار'});
    const root = document.querySelector('[data-aq-panel="photo"]');
    if (!root) return;
    root.querySelector('[data-photo-back]').onclick = returnToDetails;
    const zoom = root.querySelector('[data-photo-zoom]');
    zoom.onclick = () => {
      const enlarged = zoom.getAttribute('aria-pressed') !== 'true';
      zoom.setAttribute('aria-pressed', String(enlarged));
      zoom.setAttribute('aria-label', enlarged ? 'تصغير الصورة' : 'تكبير الصورة');
    };
  }

  function details(item) {
    if (!window.AqerWorkspace?.previewEnabled()) { ui().openWebRoute('server-catalog'); return; }
    if (!item) return;
    const rentable = item.purpose === 'إيجار';
    const hasPhoto = Boolean(photoURL(item));
    const similar = ui().all().filter(candidate => candidate.id !== item.id && candidate.type === item.type);
    const inArea = ui().all().filter(candidate => candidate.id !== item.id && candidate.type !== item.type && candidate.city === item.city);
    const suggestions = [...similar, ...inArea].slice(0, 3);
    const features = (item.highlights ?? []).flatMap(value => {
      if (value.startsWith('الدور')) return [['layers', 'الدور', esc(value.replace(/^الدور\s+/, ''))]];
      if (value.startsWith('واجهة')) return [['compass', 'واجهة المبنى', esc(value)]];
      if (value === 'موقف سيارة') return [['map', 'الموقف', esc(value)]];
      if (value === 'مصعد') return [['layers', 'المصعد', esc(value)]];
      if (value === 'حديقة') return [['farm', 'المواصفات', esc(value)]];
      return [];
    });
    const stats = [
      ['area', 'المساحة', measure(item.area, ' م²')],
      ['bed', 'غرف النوم', measure(item.beds, ' غرف')],
      ['bath', 'الحمامات', measure(item.baths, ' حمام')],
      ...features
    ].filter(([, , value]) => value !== '—');
    const isCompared = () => ui().compared().some(row => String(row.id) === String(item.id));
    ui().open('تفاصيل العقار', `<article class="aq-panel aq-detail" data-aq-panel="details">
      <div class="aq-detail-media">
        ${hasPhoto ? `<button type="button" class="aq-detail-photo-trigger" data-aq-action="gallery" aria-label="فتح صورة العقار 1 من 1">${photo(item, 'aq-detail-photo')}</button>
          <button type="button" class="aq-photo-count" data-aq-action="gallery" aria-label="تكبير الصور">${icon('image', 14)}${numbers.format(1)}</button>` : photo(item, 'aq-detail-photo')}
      </div>
      <div class="aq-detail-content">
        <div class="aq-detail-category"><span>${icon('building', 24)}${esc(categoryLabels[item.type] ?? item.type)}</span>${badge(item)}</div>
        <h3 class="aq-detail-title">${esc(item.title)}</h3>
        <p class="aq-detail-price"><bdi>${esc(ui().price(item))}</bdi> <span>${esc(item.currency || 'ريال')}${rentable ? ' شهريًا' : ''}</span></p>
        <p class="aq-location">${icon('pin', 20)}${esc([item.city, item.district].filter(Boolean).join('، '))}
          <button type="button" class="see-map" data-map-listing="${esc(item.id)}">عرض على الخريطة</button>
        </p>
        <div class="aq-actions" data-detail-compare>${comparisonToggle(isCompared())}</div>
        <div class="aq-actions" data-detail-fallback-actions hidden>${detailActions(ui().isSaved(item.id))}</div>
        <p class="aq-status" role="status" data-detail-status></p>
        <div data-share-fallback></div>
        <section class="aq-detail-section"><h4>حول العقار</h4><p>${esc(item.description || 'لم يضف المعلن وصفاً تفصيلياً لهذا العقار بعد.')}</p></section>
        ${stats.length ? `<section class="aq-detail-section"><h4>مواصفات العقار</h4><dl class="aq-facts">
          ${stats.map(([symbol, label, value]) => `<div><span class="aq-fact-icon">${icon(symbol, 24)}</span><dt>${label}</dt><dd>${value}</dd></div>`).join('')}
        </dl></section>` : ''}
        ${suggestions.length ? `<section class="aq-detail-section"><h4>عقارات مشابهة</h4><div class="related-list">${suggestions.map(window.AqerExplore.listingLink).join('')}</div></section>` : ''}
      </div>
      <footer class="aq-detail-contact">
        <p class="aq-status" data-contact-status role="status"></p>
        <div>
          <button type="button" class="aq-btn aq-btn-primary" data-aq-action="call">${phoneIcon}اتصال</button>
          <button type="button" class="aq-btn aq-btn-primary" data-aq-action="chat"><span class="aq-chat-icon" aria-hidden="true"></span>محادثة</button>
        </div>
      </footer>
    </article>`, {wide: true, screen: true, actions: detailActions(ui().isSaved(item.id))});
    const root = document.querySelector('[data-aq-panel="details"]');
    if (!root) return;
    const toolbar = document.querySelector('[data-detail-toolbar]');
    const inlineActions = root.querySelector('[data-detail-fallback-actions]');
    const actions = toolbar?.querySelector('[data-aq-action]') ? toolbar : inlineActions;
    if (actions === inlineActions) inlineActions.hidden = false;

    async function handleAction(event) {
      const trigger = event.target.closest('[data-aq-action]');
      if (!trigger) return;
      const action = trigger.dataset.aqAction;
      if (action === 'save') {
        ui().toggleSaved(item.id);
        actions.innerHTML = detailActions(ui().isSaved(item.id));
        actions.querySelector('[data-aq-action="save"]')?.focus({preventScroll: true});
        return;
      }
      if (action === 'compare') {
        ui().toggleCompare(item.id);
        root.querySelector('[data-detail-compare]').innerHTML = comparisonToggle(isCompared());
        root.querySelector(`[data-aq-action="${action}"]`)?.focus({preventScroll: true});
        return;
      }
      if (action === 'gallery') {
        showPhoto(item);
        return;
      }
      if (action === 'call' || action === 'chat') {
        root.querySelector('[data-contact-status]').textContent = action === 'call'
          ? 'الاتصال بالمعلن متاح مع الإعلانات الفعلية. هذا الإعلان للمعاينة.'
          : 'المحادثة متاحة مع الإعلانات الفعلية. هذا الإعلان للمعاينة.';
        return;
      }
      if (action !== 'share') return;
      const url = location.href;
      const status = root.querySelector('[data-detail-status]');
      const fallback = root.querySelector('[data-share-fallback]');
      try {
        if (!navigator.clipboard?.writeText) throw new Error('Clipboard unavailable');
        await navigator.clipboard.writeText(url);
        fallback.replaceChildren(); status.textContent = 'تم نسخ رابط العقار.';
      } catch {
        status.textContent = 'يمكنك نسخ رابط العقار من الحقل التالي.';
        fallback.innerHTML = `<input class="aq-share-input" dir="ltr" readonly aria-label="رابط العقار" value="${esc(url)}">`;
        const field = fallback.querySelector('input'); field.focus(); field.select();
      }
    }
    root.addEventListener('click', handleAction);
    if (actions !== inlineActions) actions.onclick = handleAction;
  }

  function compare() {
    if (!window.AqerWorkspace?.previewEnabled()) { ui().openWebRoute('compare'); return; }
    const rows = ui().compared();
    const attributes = [
      ['السعر', item => priceText(item)], ['الغرض', item => badge(item)], ['نوع العقار', item => esc(item.type)],
      ['المحافظة', item => esc(item.city || emptyValue)], ['الحي', item => esc(item.district || emptyValue)],
      ['المساحة', item => measure(item.area, ' م²')], ['غرف النوم', item => measure(item.beds)], ['الحمّامات', item => measure(item.baths)]
    ];
    const empty = `<div class="aq-empty"><span class="aq-empty-icon">${icon('compare', 30)}</span><h3>ما أضفت عقارات للمقارنة بعد</h3><p>افتح تفاصيل أي عقار واختر «أضف للمقارنة» لتشاهد الأسعار والمواصفات جنبًا إلى جنب.</p>${button('browse', 'home', 'تصفح العقارات', {primary:true})}</div>`;
    const table = `<div class="aq-compare-scroll" tabindex="0" role="region" aria-label="جدول مقارنة العقارات"><table class="aq-compare-table"><caption class="aq-visually-hidden">مقارنة مواصفات العقارات المختارة</caption><thead><tr><th scope="col">العقار</th>${rows.map(item => `<th scope="col">${photo(item,'aq-compare-photo')}<button type="button" data-view-id="${esc(item.id)}" class="aq-compare-title">${esc(item.title)}</button><button type="button" data-remove-id="${esc(item.id)}" class="aq-remove" aria-label="إزالة ${esc(item.title)} من المقارنة">إزالة</button></th>`).join('')}</tr></thead><tbody>${attributes.map(([label, get]) => `<tr><th scope="row">${label}</th>${rows.map(item => `<td>${get(item)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
    ui().open('مقارنة العقارات', `<section class="aq-panel" data-aq-panel="compare">${rows.length ? table : empty}</section>`, { wide: true });
    const root = document.querySelector('[data-aq-panel="compare"]');
    root?.addEventListener('click', event => {
      const element = event.target.closest('button'); if (!element) return;
      if (element.hasAttribute('data-remove-id')) {
        const item = rows.find(row => String(row.id) === element.dataset.removeId);
        if (item) { ui().toggleCompare(item.id); compare(); }
      } else if (element.hasAttribute('data-view-id')) {
        const item = rows.find(row => String(row.id) === element.dataset.viewId);
        if (item) ui().detail(item.id);
      } else if (element.dataset.aqAction === 'browse') ui().close();
    });
  }

  function draftsOnDevice() {
    if (!window.AqerWorkspace?.previewEnabled()) return [];
    try {
      const raw = localStorage.getItem(draftKey); if (!raw) return [];
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed.filter(v => v && typeof v.id === 'string' && typeof v.title === 'string') : [];
    } catch { return []; }
  }
  function storeDrafts(rows, status) {
    try { localStorage.setItem(draftKey, JSON.stringify(rows)); return true; }
    catch { status.textContent = 'تعذّر حفظ التغيير على هذا الجهاز. تأكد من السماح بالتخزين وحاول مجددًا.'; return false; }
  }
  function numericInput(raw) {
    return String(raw).trim().replace(/[٠-٩]/g, c => String(c.charCodeAt(0)-1632)).replace(/[۰-۹]/g, c => String(c.charCodeAt(0)-1776)).replace(/[٬,\s]/g, '').replace('٫','.');
  }
  function selectOptions(list, value) { return list.map(n => `<option${n === value ? ' selected' : ''}>${esc(n)}</option>`).join(''); }

  function drafts() { if (!window.AqerWorkspace?.previewEnabled()) { ui().openWebRoute('account-drafts'); return; } showDrafts(); }
  function newDraft() { if (!window.AqerWorkspace?.previewEnabled()) { ui().openWebRoute('listing-create'); return; } showDrafts('', null, true); }
  function editDraft(id) {
    if (!window.AqerWorkspace?.previewEnabled()) { ui().openWebRoute('account-drafts'); return; }
    const draft = draftsOnDevice().find(item => item.id === id);
    if (draft) showDrafts('', draft);
  }
  function showDrafts(notice = '', reference = null, newDraft = false) {
    const rows = draftsOnDevice();
    const editor = reference || (!rows.length || newDraft ? {} : null);
    const form = editor ? `<form class="aq-draft-form"><h3>${editor.id ? 'تعديل المسودة' : 'مسودة عقار جديدة'}</h3>
      <label class="aq-full">عنوان العقار<input name="title" required maxlength="110" placeholder="مثلاً: شقة للإيجار في حدة" value="${esc(editor.title)}"></label>
      <label>الغرض<select name="purpose">${selectOptions(['بيع','إيجار'], editor.purpose)}</select></label>
      <label>نوع العقار<select name="type">${selectOptions(typeOptions,editor.type)}</select></label>
      <label>المحافظة<select name="city" required><option value="">اختر المحافظة</option>${selectOptions(governorates,editor.city)}</select></label>
      <label>الحي <span>(اختياري)</span><input name="district" maxlength="80" value="${esc(editor.district)}"></label>
      <label><span data-price-label>${editor.purpose === 'إيجار' ? 'الإيجار الشهري' : 'سعر البيع'}</span><input name="price" required maxlength="16" inputmode="decimal" value="${esc(editor.price)}"></label>
      <label>العملة<select name="currency">${selectOptions(['ريال يمني','ريال سعودي','دولار أمريكي'],editor.currency)}</select></label>
      <label class="aq-full">وصف العقار <span>(اختياري)</span><textarea name="description" maxlength="1600" rows="3" placeholder="أضف المساحة والمميزات التي تهم الباحث عن عقار">${esc(editor.description)}</textarea></label>
      <div class="aq-actions aq-full"><button class="aq-btn aq-btn-primary" type="submit">${icon('check')}حفظ المسودة</button>${rows.length ? '<button class="aq-btn" type="button" data-draft-cancel>رجوع إلى مسوداتي</button>' : ''}</div></form>` : '';
    const list = !editor ? `<div class="aq-draft-heading"><h3>مسوداتي <small>(${amount(rows.length)})</small></h3>${button('new','plus','مسودة جديدة',{primary:true})}</div><ul class="aq-draft-list">${rows.map(d => `<li><div class="aq-draft-text"><strong>${esc(d.title)}</strong><small>${[d.purpose,d.city].filter(Boolean).map(esc).join(' · ')}</small></div><div class="aq-draft-row-actions"><button type="button" class="aq-icon-btn" data-edit="${esc(d.id)}" aria-label="تعديل ${esc(d.title)}">${icon('edit')}</button><button type="button" class="aq-icon-btn" data-delete="${esc(d.id)}" aria-label="حذف ${esc(d.title)}">${icon('trash')}</button></div></li>`).join('')}</ul><div data-delete-confirm></div>` : '';
    ui().open('أضف عقارًا', `<section class="aq-panel aq-drafts" data-aq-panel="drafts"><p class="aq-local-note">تُحفظ المسودات في هذا المتصفح فقط. لا تُنشر في السوق.</p><p class="aq-status" role="status" data-draft-status>${esc(notice)}</p>${form}${list}</section>`);
    const root = document.querySelector('[data-aq-panel="drafts"]'); if (!root) return;
    const status = root.querySelector('[data-draft-status]');
    const formElement = root.querySelector('form');
    if (formElement) {
      formElement.elements.purpose.addEventListener('change', () => { root.querySelector('[data-price-label]').textContent = formElement.elements.purpose.value === 'إيجار' ? 'الإيجار الشهري' : 'سعر البيع'; });
      formElement.addEventListener('input', event => { if (typeof event.target.setCustomValidity === 'function') event.target.setCustomValidity(''); });
      formElement.addEventListener('submit', event => {
        event.preventDefault(); const data = Object.fromEntries(new FormData(formElement));
        data.title = data.title.trim();
        if (!data.title) { formElement.elements.title.setCustomValidity('اكتب عنوان العقار.'); formElement.elements.title.reportValidity(); return; }
        data.price = numericInput(data.price);
        if (!/^\d+(?:\.\d{1,2})?$/.test(data.price) || Number(data.price) <= 0 || Number(data.price) > Number.MAX_SAFE_INTEGER) { formElement.elements.price.setCustomValidity('أدخل سعرًا أكبر من صفر، دون رموز العملة.'); formElement.elements.price.reportValidity(); return; }
        const now = Date.now();
        const draft = {...data, id:editor.id || (globalThis.crypto?.randomUUID?.() ?? `d${now}-${Math.random().toString(36).slice(2)}`), updated:now};
        const next = [draft, ...draftsOnDevice().filter(d => d.id !== draft.id)];
        if (storeDrafts(next, status)) {
          ui().refresh();
          showDrafts('حُفظت المسودة على هذا الجهاز.');
        }
      });
    }
    root.addEventListener('click', e => {
      const el = e.target.closest('button'); if (!el) return;
      if (el.dataset.aqAction === 'new') { showDrafts('', null, true); return; }
      if (el.hasAttribute('data-draft-cancel')) { showDrafts(); return; }
      if (el.hasAttribute('data-edit')) { editDraft(el.dataset.edit); return; }
      if (el.hasAttribute('data-delete')) {
        const row = draftsOnDevice().find(d => d.id === el.dataset.delete); if (!row) return;
        const confirmation = root.querySelector('[data-delete-confirm]');
        confirmation.innerHTML = `<div class="aq-delete-confirm"><p>حذف مسودة «${esc(row.title)}» من هذا الجهاز؟</p><div class="aq-actions"><button type="button" class="aq-btn" data-keep>إبقاء المسودة</button><button type="button" class="aq-btn aq-btn-danger" data-confirm-delete="${esc(row.id)}">حذف المسودة</button></div></div>`;
        confirmation.querySelector('[data-keep]').focus();
      }
      if (el.hasAttribute('data-keep')) { const box = root.querySelector('[data-delete-confirm]'); const id = box.querySelector('[data-confirm-delete]')?.dataset.confirmDelete; box.replaceChildren(); [...root.querySelectorAll('[data-delete]')].find(b => b.dataset.delete === id)?.focus(); }
      if (el.hasAttribute('data-confirm-delete')) {
        const next = draftsOnDevice().filter(d => d.id !== el.dataset.confirmDelete);
        if (storeDrafts(next, status)) {
          ui().refresh();
          showDrafts('حُذفت المسودة من هذا الجهاز.');
        }
      }
    });
  }

  window.AqerPanels = {details, compare, drafts, newDraft, editDraft, allDrafts: draftsOnDevice};
})();
