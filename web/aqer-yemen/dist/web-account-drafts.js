(() => {
  'use strict';
  const p = window.AqerPlatform, auth = window.AqerAuth;
  const UUID = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i;
  const clone = value => JSON.parse(JSON.stringify(value === undefined ? {} : value));
  const newKey = () => crypto.randomUUID();
  const endpoint = key => '/listing-editor-drafts/' + key;
  const failure = (message, status, code) => Object.assign(new Error(message), { inputMessage: message, status, code });
  const conflict = () => failure('تغيّرت المسودة على جهاز آخر. بقي إدخالك وصورك هنا؛ راجع أحدث مراجعة قبل المتابعة.', 409, 'draft_revision_conflict');
  const expired = () => failure('انتهت مدة المسودة أو أُلغيت. بقي إدخالك هنا؛ يمكنك بدء مسودة جديدة وإعادة اختيار الصور التي لم تعد متاحة.', 410, 'draft_expired');
  function checked(row, key) {
    if (!row || row.key !== key || !UUID.test(row.key) || !Number.isInteger(row.revision) || row.revision < 1
      || !row.payload || typeof row.payload !== 'object' || !Array.isArray(row.images)) {
      throw failure('تعذّر تأكيد حفظ المسودة. بقي الإدخال في النموذج؛ أعد المحاولة للتحقق من الحساب.', 0, 'draft_uncertain');
    }
    return clone(row);
  }

  // A session belongs to one authenticated actor and one server revision. A
  // failed response never advances the revision or creates a second draft key.
  class DraftSession {
    constructor({ api, scope, currentScope, row = null, key = newKey() }) {
      this.api = api; this.scope = scope; this.currentScope = currentScope;
      this.key = row?.key || key; this.row = row ? checked(row, row.key) : null;
      this.revision = this.row?.revision || 0;
      this.aliases = new Map(); this.rememberAliases(this.row);
      this.pending = null; this.problem = null; this.promotionPending = false;
    }
    assertActor() {
      if (this.scope !== this.currentScope()) throw failure('تغيّر الحساب. أعد فتح مسودات الحساب الحالي.', 401, 'SESSION_CHANGED');
    }
    async call(path, options) {
      this.assertActor();
      const result = await this.api(path, options);
      this.assertActor();
      return result;
    }
    rememberAliases(row) {
      for (const [from,to] of Object.entries(row?.payload?.promoted_image_keys || {})) {
        if (UUID.test(from) && /^property-[1-9]\d*$/.test(to)) this.aliases.set(from,to);
      }
    }
    mediaKey(key) { return this.aliases.get(key) || key; }
    accept(row) { this.row = checked(row, this.key); this.revision = row.revision; this.rememberAliases(row); return this.row; }
    async inspect() { return checked(await this.call(endpoint(this.key)), this.key); }
    async reconcile() {
      if (!this.pending && !this.promotionPending) return;
      let latest;
      try { latest = await this.inspect(); }
      catch (error) {
        if (error.status === 404 && this.revision === 0 && !this.promotionPending) { this.pending = null; return; }
        throw error;
      }
      const ownCheckpoint = latest.payload.checkpoint_key === (this.pending?.checkpoint || this.row?.payload.checkpoint_key);
      const uploaded = this.pending?.image && latest.images.some(image => image.key === this.pending.image);
      const removed = this.pending?.removed && !latest.images.some(image => image.key === this.pending.removed);
      const promoted = this.promotionPending && latest.property_id && ownCheckpoint;
      if (latest.revision !== this.revision && !(ownCheckpoint && (this.pending?.kind === 'checkpoint' || uploaded || removed || promoted))) throw conflict();
      this.accept(latest); this.pending = null;
      if (promoted) this.promotionPending = false;
    }
    async save(payload, files = new Map(), propertyId = null) {
      this.assertActor();
      if (this.problem === 409) throw conflict();
      if (this.problem === 410) throw expired();
      try {
        await this.reconcile();
        // Promotion replaces temporary keys with property image keys. Preserve
        // that identity after an interrupted create response; do not re-upload.
        const next = clone(payload);
        next.image_order = [...new Set((next.image_order || []).map(key => this.mediaKey(key)))];
        if (next.image_order.length > 12) throw failure('يمكن اختيار 12 صورة على الأكثر.', 422);
        const linkedId = this.row?.property_id || propertyId;
        const previous = this.row?.images || [];
        const removed = previous.filter(image => !next.image_order.includes(image.key));
        const required = next.image_order.filter(key => !key.startsWith('property-') && !previous.some(image => image.key === key));
        // Validate every replacement before touching the saved draft. Keep the
        // old remote photos in its order until all replacement bytes exist.
        for (const key of required) {
          const file = files.get(key);
          if (!file) throw failure('صورة محفوظة في المسودة لم يكتمل رفعها. أعد اختيارها أو أزلها قبل المتابعة.', 422, 'draft_missing_image');
          if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 8 * 1024 * 1024) {
            throw failure('اختر صورة JPEG أو PNG أو WebP بحجم لا يتجاوز 8 MiB.', 422, 'draft_invalid_image');
          }
        }
        const stagingOrder = [...next.image_order, ...removed.map(image => image.key)];
        if (required.length && (stagingOrder.length > 12 || previous.length + required.length > 12)) {
          throw failure('لا تتسع المسودة للصور السابقة والبديلة معًا. احفظ الاستبدال في نسخة مستقلة أولًا؛ ستبقى الصور السابقة محفوظة حتى يكتمل الرفع.', 422, 'draft_replacement_capacity');
        }
        let checkpoint;
        const commit = async imageOrder => {
          checkpoint = newKey();
          const body = { payload: { ...next, image_order: imageOrder, checkpoint_key: checkpoint }, expected_revision: this.revision };
          if (linkedId) body.property_id = Number(linkedId);
          this.pending = { kind: 'checkpoint', checkpoint };
          this.accept(await this.call(endpoint(this.key), { method: 'PUT', body }));
          this.pending = null;
        };
        await commit(required.length ? stagingOrder : next.image_order);
        for (const key of next.image_order) {
          if (key.startsWith('property-') || this.row.images.some(image => image.key === key)) continue;
          const file = files.get(key);
          const body = new FormData(); body.append('image', file); body.append('expected_revision', String(this.revision));
          this.pending = { kind: 'upload', image: key, checkpoint };
          this.accept(await this.call(endpoint(this.key) + '/images/' + key, { method: 'POST', body }));
          this.pending = null;
        }
        if (required.length && removed.length) await commit(next.image_order);
        for (const image of removed) {
          this.pending = { kind: 'remove', removed: image.key, checkpoint };
          this.accept(await this.call(endpoint(this.key) + '/images/' + image.key,
            { method: 'DELETE', body: { expected_revision: this.revision } }));
          this.pending = null;
        }
        return this.row;
      } catch (error) {
        if ([409,410].includes(error.status)) this.problem = error.status;
        // 4xx responses are determinate; transport/invalid-JSON failures need
        // a GET reconciliation before any subsequent mutation.
        if (error.status >= 400 && error.status < 500) this.pending = null;
        throw error.status === 410 ? expired() : error.status === 409 ? conflict() : error;
      }
    }
  }

  function toProperty(row, property = {}) {
    const payload = row.payload || {}, fields = payload.fields || {};
    const value = { ...property, ...fields };
    for (const key of ['type','purpose','currency','area_unit','tenure_type','latitude','longitude','rental_conditions',
      'unit_occupies_entire_floor','units_per_floor','price_display_mode','ownership_document_type','relationship_type','sai_amount_type','sai_policy_version']) {
      if (Object.hasOwn(payload, key)) value[key] = clone(payload[key]);
    }
    for (const [from,to] of [['parking','has_parking'],['elevator','has_elevator']]) {
      if (Object.hasOwn(payload, from)) value[to] = payload[from] === 'yes' ? true : payload[from] === 'no' ? false : null;
    }
    if (Object.hasOwn(payload, 'facade')) value.building_facade = payload.facade;
    if (Object.hasOwn(payload, 'land_boundary')) value.land_boundary_geojson = payload.land_boundary;
    if (Object.hasOwn(fields, 'area')) value.area_value = fields.area;
    if (Object.hasOwn(fields, 'phone')) value.contact_phone = fields.phone;
    if (Object.hasOwn(fields, 'whatsapp')) value.contact_whatsapp = fields.whatsapp;
    if (Object.hasOwn(fields, 'relationship_note')) value.owner_relationship_note = fields.relationship_note;
    if (Object.hasOwn(payload, 'relationship_type')) value.owner_relationship_type = payload.relationship_type;
    if (property.type === 'floor' && payload.type === 'apartment' && payload.unit_occupies_entire_floor === true) value.type = 'floor';
    value.address = payload.location_context?.formatted_address || property.address
      || [fields.governorate, fields.city, fields.neighborhood, fields.street].filter(Boolean).join('، ');
    const address = window.AqerListingSchema?.addressDraft?.(row, property);
    if (address) Object.assign(value, address);
    if (row.property_id) value.id = row.property_id;
    value.status ||= 'draft';
    return value;
  }
  function toPayload(values, base = {}) {
    const payload = clone(base), fields = { ...(payload.fields || {}) };
    // Server clean() is the authority for applicable category fields. Include
    // only scalar editor values; Files and session information never enter it.
    for (const [key, value] of Object.entries(values)) if (typeof value === 'string' || typeof value === 'number') fields[key] = String(value);
    for (const [from,to] of [['area_value','area'],['contact_phone','phone'],['contact_whatsapp','whatsapp'],['owner_relationship_note','relationship_note']]) if (Object.hasOwn(values, from)) fields[to] = String(values[from]);
    if (Object.hasOwn(values, 'owner_relationship_type')) payload.relationship_type = values.owner_relationship_type || null;
    for (const key of ['type','purpose','currency','area_unit','tenure_type','price_display_mode','ownership_document_type','relationship_type','sai_amount_type']) {
      if (values[key] !== undefined && values[key] !== '') payload[key] = values[key];
      else if (values[key] === '') delete payload[key];
    }
    for (const key of ['latitude','longitude']) {
      if (values[key] !== undefined) payload[key] = values[key] === '' ? null : Number(values[key]);
    }
    for (const [from,to] of [['has_parking','parking'],['has_elevator','elevator']]) {
      if (values[from] !== undefined) payload[to] = values[from] === '' ? null : ['1','true','yes',true].includes(values[from]) ? 'yes' : 'no';
    }
    if (values.building_facade !== undefined) payload.facade = values.building_facade || null;
    for (const key of ['unit_occupies_entire_floor','replace_images']) if (values[key] !== undefined) payload[key] = ['1','true','on',true].includes(values[key]);
    if (values.units_per_floor !== undefined) payload.units_per_floor = Array.isArray(values.units_per_floor) ? values.units_per_floor : String(values.units_per_floor).split(/[,،\s]+/).filter(Boolean);
    if (values.land_boundary_geojson !== undefined) {
      try { payload.land_boundary = values.land_boundary_geojson ? JSON.parse(values.land_boundary_geojson) : null; }
      catch { throw failure('راجع حدود الأرض قبل حفظ المسودة.', 422); }
    }
    if (values.rental_conditions !== undefined) {
      try { payload.rental_conditions = Array.isArray(values.rental_conditions) ? clone(values.rental_conditions) : JSON.parse(values.rental_conditions || '[]'); }
      catch { throw failure('راجع شروط الإيجار قبل الحفظ.', 422); }
    }
    payload.location_context = { ...(payload.location_context || {}) };
    if (values.address !== undefined) payload.location_context.formatted_address = values.address;
    for (const key of ['governorate','city','district','neighborhood','street']) if (values[key] !== undefined) {
      payload.location_context[key] = values[key];
      payload.location_context.field_sources = { ...(payload.location_context.field_sources || {}), [key]: 'manual' };
    }
    payload.fields = fields;
    payload.editor_version = 11; payload.draft_kind = 'saved'; payload.media_version = 1;
    payload.entry_method ||= 'manual'; payload.sai_policy_version = 2;
    payload.type_confirmed = Boolean(payload.type); payload.purpose_confirmed = Boolean(payload.purpose);
    payload.step = Math.max(0, Math.min(3, payload.step || 0));
    delete payload.checkpoint_key; delete payload.promoted_image_keys;
    return payload;
  }

  const states = new WeakMap(), mounted = new Set();
  function checkpointIssue(property, values = property) {
    const schema = window.AqerListingSchema;
    const value = schema.floor(values?.floor_number);
    if (values?.type === 'floor' && !(schema.ownedEditable(property) && property.type === 'floor')) {
      return 'نوع «دور» متاح فقط لمسودة مرتبطة بدور قائم يملكه حسابك ويمكن تعديله.';
    }
    if (values?.type === 'apartment' && value && !schema.currentApartmentFloor(value) && !schema.retainsLegacyFloor(property,values)) {
      return 'اختر من الأرضي إلى السابع. يُحفظ الدور التاريخي عند استكمال مسودته المرتبطة بالإعلان نفسه وبقيمته المسجلة.';
    }
    return '';
  }
  function makeState(ctx, row = null, property = {}) {
    const session = new DraftSession({ api: ctx.api, scope: ctx.scope ?? auth.scope(), currentScope: auth.scope, row });
    const state = { ctx, session, property, files: new Map(), selected: new Map(), removed: new Set(), busy: false, dirty: false, changes: 0, latest: null };
    states.set(ctx.root, state); mounted.add(state);
    return state;
  }
  const editorForm = ctx => ctx.root.querySelector('[data-web-form="platform:listing-save"]');
  function canonicalizeRemoved(state) {
    state.removed = new Set([...state.removed].map(key => state.session.mediaKey(key)));
  }
  function readState(state, form) {
    canonicalizeRemoved(state);
    const values = window.AqerListingEditor.read(form);
    const schema = window.AqerListingSchema;
    const issue = checkpointIssue(state.property,values);
    if (issue) throw failure(issue,422,'draft_legacy_floor_invalid');
    if (schema.retainsLegacyFloor(state.property,values)) values.floor_number = String(state.property.floor_number);
    const payload = toPayload(values, state.session.row?.payload || {});
    const propertyImages = Array.isArray(state.property.images) ? state.property.images : [];
    const original = state.session.row?.payload.image_order || propertyImages.map(image => 'property-' + image.id);
    const replace = form.querySelector('[name="replace_images"]')?.checked === true;
    const inputFiles = [...(form.querySelector('[name="images"]')?.files || [])];
    if (replace && !inputFiles.length) throw failure('اختر الصور البديلة قبل طلب الاستبدال. لم تتغير الصور الحالية أو المسودة.', 422, 'draft_empty_replacement');
    const order = replace ? [] : original.map(key => state.session.mediaKey(key)).filter(key => !state.removed.has(key));
    for (const file of inputFiles) {
      if (!state.selected.has(file)) { const key = newKey(); state.selected.set(file,key); state.files.set(key,file); }
      const key = state.session.mediaKey(state.selected.get(file));
      state.selected.set(file,key);
      if (!state.removed.has(key) && !order.includes(key)) order.push(key);
    }
    payload.image_order = [...new Set(order)];
    payload.proof_needs_reselection = Boolean(form.querySelector('[name="proof_documents"]')?.files.length) || Boolean(payload.proof_needs_reselection);
    return payload;
  }
  function feedback(state, message, kind) {
    if (!state.ctx.active()) return;
    const slot = state.ctx.root.querySelector('[data-draft-feedback]');
    if (slot) {
      slot.dataset.state = kind;
      if (slot.textContent !== message) slot.textContent = message;
    }
    const conflictSlot = state.ctx.root.querySelector('[data-draft-resolution]');
    if (conflictSlot) conflictSlot.hidden = !state.session.problem && !state.forkRequired;
  }
  function photos(state) {
    canonicalizeRemoved(state);
    const slot = state.ctx.root.querySelector('[data-draft-photos]');
    if (!slot) return;
    const row = state.session.row;
    const order = row?.payload.image_order || [];
    slot.innerHTML = order.filter(key => !state.removed.has(key)).map(key => {
      const media = row.images.find(image => image.key === key)
        || state.property.images?.find(image => key === 'property-' + image.id)
        || (/^property-[1-9]\d*$/.test(key) ? { url: window.AqerApi.baseUrl + '/property-media/' + key.slice(9) + '?variant=card' } : null);
      return `<div class="draft-photo">${window.AqerPrivateMedia?.markup(media, 'صورة المسودة') || ''}<button type="button" class="secondary" data-draft-remove="${p.esc(key)}">أزل الصورة</button></div>`;
    }).join('');
    void window.AqerPrivateMedia?.mount(slot, state.session.scope);
  }
  async function checkpoint(state, form) {
    if (state.busy) throw p.valueError('الحفظ جارٍ. انتظر اكتماله ثم تابع.');
    state.busy = true;
    const saveButton = state.ctx.root.querySelector('[data-draft-op="save"]');
    saveButton?.setAttribute('aria-disabled', 'true');
    const version = state.changes;
    feedback(state, 'جارٍ حفظ المسودة والصور في حسابك…', 'saving');
    try {
      const payload = readState(state, form);
      const row = await state.session.save(payload, state.files, state.property.id);
      state.forkRequired = false;
      state.dirty = state.changes !== version;
      feedback(state, `حُفظت مسودة الحساب — المراجعة ${row.revision}. ${state.dirty ? 'لديك تعديلات أحدث في النموذج تحتاج حفظًا.' : 'يمكن استعادتها من التطبيق أو الموقع.'}`, state.dirty ? 'dirty' : 'saved');
      photos(state);
      return row;
    } catch (error) {
      if (error.code === 'draft_replacement_capacity') state.forkRequired = true;
      feedback(state, error.inputMessage || p.errorMessage?.(error) || 'تعذّر الحفظ. بقيت البيانات والصور هنا؛ تحقق من الاتصال وأعد المحاولة.', 'error');
      throw error;
    } finally {
      state.busy = false;
      saveButton?.removeAttribute('aria-disabled');
    }
  }
  function decorate(ctx, property, editing) {
    let state = states.get(ctx.root);
    const issue = checkpointIssue(state?.property || property);
    if (issue) return '<p class="web-meta">' + p.esc(issue) + '</p>' + p.links(['account-drafts','مسودات الحساب']);
    if (!state && (!editing || property.status === 'draft')) state = makeState(ctx, null, property);
    if (!state) return p.links(['account-drafts','مسودات الحساب']);
    return `<section class="web-surface account-draft-tools"><h3>مسودة الحساب المشتركة</h3>
      <p class="web-meta">احفظ الإدخال غير المكتمل في حسابك لتكمله لاحقًا دون إرسال الإعلان للمراجعة. مدة المسودة سبعة أيام من أول حفظ. المستندات الخاصة تحتاج إعادة اختيار عند الاستعادة.</p>
      <div class="web-actions"><button type="button" class="secondary" data-draft-op="save" aria-describedby="account-draft-feedback">احفظ التقدم في حسابي</button>${p.documentLink('account-drafts','افتح مسودات الحساب')}</div>
      <p id="account-draft-feedback" data-draft-feedback role="status" aria-atomic="true"></p>
      <div data-draft-resolution hidden><button type="button" class="secondary" data-draft-op="inspect">راجع أحدث نسخة</button>
      <button type="button" class="secondary" data-draft-op="restore">استخدم النسخة التي راجعتها</button>
      <button type="button" class="secondary" data-draft-op="restart">ابدأ مسودة مستقلة بهذه الحقول</button><p data-draft-latest></p></div>
      <div class="draft-photos" data-draft-photos></div></section>`;
  }
  function after(ctx, form) {
    const state = states.get(ctx.root);
    if (!state || state.boundForm === form) return;
    state.boundForm = form;
    const changed = () => {
      if (!state.dirty && !state.busy && !state.session.problem && !state.forkRequired) {
        feedback(state, 'لديك تعديلات لم تُحفظ في مسودة الحساب بعد.', 'dirty');
      }
      state.dirty = true;
      state.changes += 1;
    };
    form.addEventListener('input', changed); form.addEventListener('change', changed);
    ctx.root.querySelector('.account-draft-tools')?.addEventListener('click', async event => {
      const action = event.target.closest('[data-draft-op]'), remove = event.target.closest('[data-draft-remove]');
      if ((!action && !remove) || state.busy || !ctx.active()) return;
      event.preventDefault();
      if (remove) { state.removed.add(remove.dataset.draftRemove); changed(); photos(state); return; }
      try {
        if (action.dataset.draftOp === 'save') {
          await checkpoint(state, form);
          if (state.forkNeedsReopen) reopenFork(state);
        }
        if (action.dataset.draftOp === 'inspect') {
          state.latest = await state.session.inspect();
          ctx.root.querySelector('[data-draft-latest]').textContent = `المراجعة ${state.latest.revision}: ${state.latest.title || 'مسودة'} — ${state.latest.payload.fields?.description || ''}`;
        }
        if (action.dataset.draftOp === 'restore') {
          if (!state.latest) throw p.valueError('راجع أحدث نسخة أولًا.');
          if (!window.confirm('استخدام النسخة التي راجعتها يستبدل الإدخال والصور غير المحفوظة في هذه الصفحة. هل تريد المتابعة؟')) return;
          window.aqUI.openWebRoute('platform/account-draft/' + state.session.key);
        }
        if (action.dataset.draftOp === 'restart') {
          const capacityCopy = state.forkRequired === true;
          const payload = readState(state, form);
          if (capacityCopy && payload.image_order.some(key => !key.startsWith('property-') && !state.files.has(key))) {
            throw p.valueError('تحتاج الصور المحفوظة التي تريد إبقاءها إلى إعادة اختيار قبل نسخها لمسودة مستقلة. لم تتغير النسخة أو الصور السابقة. اختر جميع الصور المطلوبة أو أزل الصور غير المطلوبة صراحةً ثم احفظها قبل إضافة البديل.');
          }
          if (!window.confirm(capacityCopy ? 'ستُحفظ الصور البديلة في مسودة مستقلة لنفس الإعلان إن كان مرتبطًا. تبقى النسخة والصور السابقة في الحساب. هل تريد المتابعة؟'
            : 'ستُنشأ مسودة مستقلة بهذه الحقول. الصور الموجودة على الخادم تحتاج إعادة اختيار؛ تبقى الصور المختارة في هذه الصفحة. هل تريد المتابعة؟')) return;
          if (!capacityCopy) payload.image_order = [];
          const preserved = { key: newKey(), revision: 1, payload, images: [], property_id: capacityCopy ? state.session.row?.property_id || state.property.id || null : null };
          state.forkNeedsReopen = true;
          state.session = new DraftSession({ api: ctx.api, scope: ctx.scope ?? auth.scope(), currentScope: auth.scope, key: preserved.key });
          // Keep the safe field snapshot without claiming a saved revision.
          state.session.row = { ...preserved, revision: 0 };
          if (!capacityCopy) { state.property = {}; state.selected.clear(); state.files.clear(); }
          state.removed.clear(); changed();
          await checkpoint(state, form);
          reopenFork(state);
        }
      } catch (error) {
        feedback(state, error.inputMessage || p.errorMessage?.(error) || 'تعذّر الوصول إلى المسودة. تحقق من الاتصال وحاول مجددًا.', 'error');
      }
    });
    if (state.session.row?.payload.proof_needs_reselection) {
      feedback(state, 'استُعيدت مسودة الحساب. أعد اختيار المستندات الخاصة قبل إرسال الإعلان للمراجعة.', 'dirty');
    } else if (state.session.row?.revision > 0) {
      feedback(state, `استُعيدت مسودة الحساب — المراجعة ${state.session.row.revision}.`, 'saved');
    }
    photos(state);
  }
  function reopenFork(state) {
    if (state.dirty) throw p.valueError('تغيّر الإدخال أثناء الرفع. بقيت تعديلاتك هنا؛ احفظ التقدم مرة أخرى قبل فتح النسخة المستقلة.');
    if (state.ctx.active()) window.aqUI.openWebRoute('platform/account-draft/' + state.session.key);
  }
  async function beforeSave(ctx, form, upload) {
    let state = states.get(ctx.root);
    if (!state) return upload; // Existing published listing: preserve its normal partial update.
    const signature = JSON.stringify(window.AqerListingEditor.read(form)), version = state.changes;
    await checkpoint(state, form);
    if (signature !== JSON.stringify(window.AqerListingEditor.read(form)) || version !== state.changes) throw p.valueError('تغيّر الإدخال أثناء الرفع. راجع بياناتك ثم اضغط الحفظ مرة أخرى.');
    if (state.forkNeedsReopen) {
      reopenFork(state);
      return false; // Never send a new independent draft through the old property's editor snapshot.
    }
    upload.delete('images[]'); upload.delete('images'); upload.delete('replace_images');
    upload.set('editor_draft_key', state.session.key);
    upload.set('editor_draft_revision', String(state.session.revision));
    state.session.promotionPending = true;
    return upload;
  }
  async function saved(ctx) {
    const state = states.get(ctx.root);
    if (state) { state.dirty = false; state.files.clear(); state.selected.clear(); state.session.promotionPending = false; }
  }
  const pages = new WeakMap();
  p.register('account-drafts', {
    title: 'مسودات الحساب', parent: 'account-listings',
    async show(ctx) {
      const page = pages.get(ctx.root) || 1;
      const response = await ctx.raw('/listing-editor-drafts?page=' + page);
      const rows = p.list(response?.data).filter(row => UUID.test(row.key));
      const content = rows.map(row => `<a class="web-row" href="#platform/account-draft/${p.esc(row.key)}" data-web-detail="platform/account-draft/${p.esc(row.key)}">${window.AqerPrivateMedia?.markup(row.images?.[0], row.title) || ''}<span><strong>${p.esc(row.title || 'إعلان غير مكتمل')}</strong><small>${p.esc('المراجعة ' + row.revision + ' · اكتمال ' + row.progress + '%')}</small></span></a>`);
      return p.surface('مسودات حسابك المشتركة', p.links(['listing-create','إعلان جديد']) + p.rows(content)
        + '<div class="web-actions">' + (page > 1 ? p.button('draft-prev','السابق') : '')
        + (Number(response?.meta?.last_page) > page ? p.button('draft-next','التالي') : '') + '</div>');
    },
    after: (ctx, root) => window.AqerPrivateMedia?.mount(root, ctx.scope),
    action(ctx, op) {
      if (!['draft-next','draft-prev'].includes(op)) return;
      pages.set(ctx.root, Math.max(1, (pages.get(ctx.root) || 1) + (op.endsWith('next') ? 1 : -1)));
      return { reload: true };
    },
  });
  p.register('account-draft', {
    title: 'استكمال مسودة الحساب', parent: 'account-drafts', detail: true, keyPattern: UUID,
    async show(ctx) {
      const row = checked(await ctx.api(endpoint(ctx.id)), ctx.id);
      const property = row.property_id ? await window.AqerListingEditor.loadProperty(ctx,row.property_id,true) : {};
      if (row.property_id && (String(property?.id) !== String(row.property_id) || property.is_owner === false)) {
        throw failure('الإعلان المرتبط بهذه المسودة غير متاح في حسابك.',404,'draft_property_unavailable');
      }
      const value = toProperty(row, property);
      makeState(ctx, row, property);
      return window.AqerListingEditor.render(ctx, value, Boolean(row.property_id), { original: property, linkedDraft: Boolean(row.property_id) });
    },
    after: ctx => window.AqerListingEditor.after(ctx, editorForm(ctx)),
    submit: (ctx, op, input) => op === 'listing-save' ? window.AqerListingEditor.save(ctx, input) : undefined,
  });
  function clear() {
    for (const state of mounted) { state.files.clear(); state.selected.clear(); state.latest = null; state.session.row = null; state.dirty = false; }
    mounted.clear();
  }
  auth.onChange(clear);
  window.addEventListener?.('beforeunload', event => {
    if ([...mounted].some(state => state.dirty && state.ctx.active())) { event.preventDefault(); event.returnValue = ''; }
  });
  if (typeof MutationObserver !== 'undefined') new MutationObserver(() => {
    for (const state of mounted) if (!state.ctx.root.isConnected) { state.files.clear(); state.selected.clear(); mounted.delete(state); }
  }).observe(document.documentElement, { childList: true, subtree: true });
  window.AqerListingDrafts = { decorate, after, beforeSave, saved, DraftSession, toPayload, toProperty, checkpointIssue };
})();
