(() => {
  'use strict';

  const specifications = [
    'bedrooms', 'bathrooms', 'has_parking', 'parking_spaces', 'floor_number',
    'floors_count', 'shop_openings', 'section_elevator', 'has_separate_majlis',
    'has_majlis_bathroom', 'has_yard', 'land_use', 'street_width_m', 'office_rooms',
    'farm_water_source', 'farm_crop_type', 'building_facade',
  ];
  const factKeys = ['type', 'purpose', 'area_value', 'area_unit', ...specifications];

  function markup(open = false) {
    return `<details class="platform-disclosure" data-listing-assistant${open ? ' open' : ''}>
      <summary>مساعد تجهيز الإعلان</summary>
      <p class="web-meta">حدّد نوع العقار وغرضه أولًا. اذكر المواصفات وتجنّب الأسماء وأرقام التواصل والوثائق.</p>
      <label>مواصفات العقار<textarea data-assistant-notes rows="3" maxlength="5000"></textarea></label>
      ${window.AqerWebVoice?.markup() ?? ''}
      <div class="web-actions">
        <button type="button" class="secondary" data-assistant-request="prepare">استخرج المواصفات</button>
        <button type="button" class="secondary" data-assistant-request="copy">اقترح عنوانًا ووصفًا</button>
        <button type="button" class="secondary" data-assistant-request="description">حسّن الوصف</button>
        <button type="button" class="secondary" data-assistant-cancel hidden>ألغِ الطلب</button>
      </div>
      <p class="web-status" role="status" data-assistant-status></p>
      <div data-assistant-proposals></div>
    </details>`;
  }

  function scalar(value, meta) {
    if (typeof value === 'boolean') return meta.boolean ? (value ? '1' : '0') : '';
    if (typeof value !== 'string' && typeof value !== 'number') return '';
    const text = String(value).trim();
    if (!text || text.length > (meta.max ?? 120)) return '';
    if (meta.number && !/^\d+(?:\.\d+)?$/.test(text)) return '';
    if (meta.min != null && Number(text) < meta.min || meta.maxValue != null && Number(text) > meta.maxValue) return '';
    if (meta.number === 'integer' && !/^\d+$/.test(text)) return '';
    return text;
  }

  function proposalValue(control, meta, value) {
    // Wizard steps hide otherwise applicable controls. This presentation state
    // must not discard their facts or reviewable proposals. Category-inapplicable,
    // disabled and financial read-only controls still stay excluded.
    const hidden = control?.closest('[hidden]');
    if (!control || !meta || control.disabled || control.readOnly
        || hidden && !hidden.matches('[data-listing-step]')) return '';
    const text = scalar(value, meta);
    if (control.options && ![...control.options].some(option => option.value === text && !option.disabled)) return '';
    return text;
  }

  function bind(ctx, editor, snapshot) {
    const host = editor.querySelector('[data-listing-assistant]');
    if (!host || host.dataset.bound) return;
    host.dataset.bound = '1';
    const notes = host.querySelector('[data-assistant-notes]');
    const status = host.querySelector('[data-assistant-status]');
    const proposals = host.querySelector('[data-assistant-proposals]');
    const cancel = host.querySelector('[data-assistant-cancel]');
    const buttons = [...host.querySelectorAll('[data-assistant-request]')];
    const schema = window.AqerListingSchema;
    let transfer, disposed = false, applying = false;
    const current = () => !disposed && editor.isConnected && ctx.active() && host.open;
    const control = key => editor.elements.namedItem(key);
    const busy = value => {
      for (const button of buttons) button.disabled = value;
      cancel.hidden = !value;
    };
    function invalidate(clearStatus = true) {
      transfer?.abort();
      transfer = undefined;
      proposals.replaceChildren();
      if (clearStatus) status.textContent = '';
      busy(false);
    }
    function edited(event) {
      if (!applying && (event.target === notes || event.target.name)) invalidate();
    }
    const unsubscribe = window.AqerAuth.onChange(() => {
      if (window.AqerAuth.scope() !== ctx.scope) { notes.value = ''; invalidate(); }
    });
    const observer = new MutationObserver(() => {
      if (editor.isConnected) return;
      disposed = true;
      invalidate();
      observer.disconnect();
      unsubscribe();
    });
    observer.observe(document.body, { childList: true, subtree: true });
    editor.addEventListener('input', edited);
    editor.addEventListener('change', edited);
    host.addEventListener('toggle', () => {
      if (host.open) window.AqerWebVoice?.bind(host, notes, current);
      else invalidate();
    });
    if (host.open) window.AqerWebVoice?.bind(host, notes, current);
    cancel.onclick = () => { invalidate(); status.textContent = 'أُلغي الطلب.'; };

    function render(data, mode) {
      if (data?.requires_review !== true) throw new Error('Invalid proposal');
      const incoming = mode === 'prepare' ? data.fields : mode === 'copy' ? data.copy : data;
      const keys = mode === 'prepare'
        ? [...specifications, ...(incoming?.area_unit && incoming.area_unit === control('area_unit')?.value ? ['area_value'] : [])]
        : mode === 'copy' ? ['title', 'description'] : ['description'];
      const fields = [];
      for (const key of keys) {
        const target = control(key), meta = schema.metadata[key];
        const value = proposalValue(target, meta, incoming?.[key]);
        if (!value || target.value === value) continue;
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        const row = document.createElement('label');
        row.className = 'platform-toggle';
        const label = target.selectedOptions
          ? [...target.options].find(option => option.value === value).textContent : value;
        row.append(checkbox, document.createTextNode(meta.label + ' — ' + label));
        proposals.append(row);
        fields.push({ target, value, checkbox });
      }
      status.textContent = fields.length
        ? (mode === 'prepare' && data.source === 'text'
          ? 'رُتبت المواصفات الصريحة من النص. اختر القيم التي تريد إضافتها.'
          : 'راجع المقترحات واختر القيم التي تريد إضافتها.')
        : 'لا توجد إضافات مناسبة للحقول الحالية. يمكنك متابعة التعبئة يدويًا.';
      if (fields.length) {
        const apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'secondary';
        apply.textContent = 'طبّق الحقول المحددة';
        apply.onclick = () => {
          if (!current()) return;
          const selected = fields.filter(({ checkbox, target }) => checkbox.checked && !target.disabled && !target.readOnly);
          if (!selected.length) return;
          applying = true;
          try {
            for (const { target, value } of selected) {
              target.value = value;
              target.dispatchEvent(new Event('input', { bubbles: true }));
              target.dispatchEvent(new Event('change', { bubbles: true }));
            }
          } finally { applying = false; }
          invalidate();
          status.textContent = 'أُضيفت القيم إلى النموذج. راجعها ثم احفظ الإعلان عند الانتهاء.';
        };
        proposals.append(apply);
      }
      const report = window.AqerAiPrivacy?.reportButton(data.ai_receipt);
      if (report) proposals.insertAdjacentHTML('beforeend', report);
    }

    for (const button of buttons) button.onclick = async () => {
      const mode = button.dataset.assistantRequest;
      if (!current() || transfer) return;
      const message = notes.value.trim();
      if (mode === 'prepare' && !message) { status.textContent = 'اكتب مواصفات العقار أو أضف نصًا مفرّغًا.'; return; }
      const facts = {};
      for (const key of factKeys) {
        const target = control(key);
        const value = proposalValue(target, schema.metadata[key], target?.value);
        if (value) facts[key] = value;
      }
      if (!facts.type) { status.textContent = 'اختر نوع العقار أولًا.'; return; }
      const reference = snapshot.propertyId ? { property_id: Number(snapshot.propertyId) }
        : ctx.key === 'account-draft' ? { editor_draft_key: ctx.id } : {};
      const description = control('description')?.value.trim();
      const body = mode === 'description' ? { facts, description, ...reference }
        : { mode, facts, sai_policy_version: 2, supports_sale_currencies: true, ...reference,
          ...(mode === 'prepare' ? { message } : {}) };
      invalidate();
      const controller = transfer = new AbortController();
      busy(true);
      status.textContent = 'جارٍ إعداد المقترح…';
      try {
        const path = mode === 'description' ? '/ai/listing-description' : '/ai/listing-draft';
        const data = await ctx.api(path, { method: 'POST', body, signal: controller.signal });
        if (current() && transfer === controller) render(data, mode);
      } catch (error) {
        if (current() && transfer === controller
            && window.AqerAiPrivacy?.showRequired(status, error.consentPurpose, ctx.scope)) return;
        if (current() && transfer === controller) status.textContent = window.AqerApi.moderationMessage(error)
          || (error.status === 429 ? window.AqerApi.retryMessage(error) : 'تعذّر إعداد المقترح. يمكنك متابعة التحرير يدويًا.');
      } finally {
        if (transfer === controller) { transfer = undefined; busy(false); }
      }
    };
  }

  window.AqerWebListingAssistant = Object.freeze({ markup, bind });
})();
