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

  const chunkSize = 1024 * 1024;
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  const terminalUpload = status => ['failed', 'expired', 'cancelled'].includes(status);
  const uploadError = (message, code = 'draft_upload_incomplete') => failure(message, 0, code);
  async function fingerprint(file) {
    const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
    return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
  }
  function storagePut(url, range, bytes, type, signal, onProgress, timeout = 18000) {
    return new Promise((resolve, reject) => {
      const aborted = () => uploadError('أُلغي رفع الصورة.', 'draft_upload_cancelled');
      if (signal.aborted) { reject(aborted()); return; }
      const xhr = new XMLHttpRequest();
      const abort = () => xhr.abort();
      signal.addEventListener('abort', abort, { once: true });
      xhr.onloadend = () => signal.removeEventListener('abort', abort);
      xhr.open('PUT', url);
      xhr.timeout = timeout;
      xhr.setRequestHeader('Content-Range', range);
      xhr.setRequestHeader('Content-Type', type);
      xhr.upload.onprogress = event => onProgress?.(event.loaded);
      xhr.onload = () => resolve({ status: xhr.status, range: xhr.getResponseHeader('Range') });
      xhr.onabort = () => reject(aborted());
      xhr.onerror = xhr.ontimeout = () => reject(uploadError('انقطع رفع الصورة. يمكنك استئنافها.', 'draft_upload_transport'));
      xhr.send(bytes);
    });
  }
  async function sendResumable(session, file, signal, progress, getOffset, put = storagePut, timeout) {
    let url;
    try { url = new URL(session); }
    catch { throw uploadError('تعذّر التحقق من جلسة رفع الصورة.'); }
    if (url.origin !== 'https://storage.googleapis.com' || url.username || url.password || url.hash ||
        !/^\/upload\/storage\/v1\/b\/[a-z0-9._-]+\/o$/.test(url.pathname) ||
        !/^[a-zA-Z0-9_-]+$/.test(url.searchParams.get('upload_id') || '')) {
      throw uploadError('تعذّر التحقق من جلسة رفع الصورة.');
    }
    async function offsetFor(result) {
      // A completed object can remain when the provider's final reply was lost.
      if ([200,201,404,410].includes(result.status)) return file.size;
      if (result.status === 308) {
        const match = /^bytes=0-(\d{1,12})$/.exec(result.range || '');
        const offset = match ? Number(match[1]) + 1 : await getOffset();
        if (Number.isSafeInteger(offset) && offset >= 0 && offset <= file.size) return offset;
        throw uploadError('تعذّر تأكيد تقدم الرفع.');
      }
      if (result.status === 408 || result.status === 429 || result.status >= 500) {
        throw uploadError('انقطع رفع الصورة. يمكنك استئنافها.', 'draft_upload_transport');
      }
      throw uploadError('تعذّر استئناف هذه الصورة. أعد المحاولة أو اخترها مجددًا.');
    }
    for (let attempt = 0; ; attempt++) {
      try {
        if (signal.aborted) throw uploadError('أُلغي رفع الصورة.', 'draft_upload_cancelled');
        let offset = await offsetFor(await put(url.href, 'bytes */' + file.size, null, file.type, signal, undefined, timeout));
        progress(offset);
        while (offset < file.size) {
          if (signal.aborted) throw uploadError('أُلغي رفع الصورة.', 'draft_upload_cancelled');
          const start = offset, end = Math.min(start + chunkSize, file.size);
          const part = await put(url.href, `bytes ${start}-${end - 1}/${file.size}`, file.slice(start, end), file.type, signal,
            sent => progress(start + sent), timeout);
          offset = await offsetFor(part);
          if (offset <= start || (offset > end && offset !== file.size)) {
            throw uploadError('تعذّر تأكيد تقدم الرفع.', 'draft_upload_transport');
          }
          progress(offset);
        }
        return;
      } catch (error) {
        if (attempt >= 2 || signal.aborted || error.code !== 'draft_upload_transport') throw error;
        await wait(450 * (attempt + 1));
      }
    }
  }

  // A session belongs to one authenticated actor and one server revision. A
  // failed response never advances the revision or creates a second draft key.
  class DraftSession {
    constructor({ api, scope, currentScope, active = () => true, onPhoto = () => {}, row = null, key = newKey() }) {
      this.api = api; this.scope = scope; this.currentScope = currentScope; this.active = active; this.onPhoto = onPhoto;
      this.transfers = new Map(); this.skipped = new Set();
      this.key = row?.key || key; this.row = row ? checked(row, row.key) : null;
      this.revision = this.row?.revision || 0;
      this.aliases = new Map(); this.rememberAliases(this.row);
      this.pending = null; this.problem = null; this.promotionPending = false;
    }
    assertActor() {
      if (this.disposed || !this.active() || this.scope !== this.currentScope()) throw failure('تغيّر الحساب. أعد فتح مسودات الحساب الحالي.', 401, 'SESSION_CHANGED');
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
    uploadState(key) { return (this.row?.uploads || []).find(upload => upload.key === key); }
    abortImage(key) { this.skipped.add(key); this.transfers.get(key)?.abort(); }
    dispose() {
      this.disposed = true;
      for (const controller of this.transfers.values()) controller.abort();
      this.row = null;
    }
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
      if (latest.revision !== this.revision && !(ownCheckpoint && (['checkpoint', 'cloud'].includes(this.pending?.kind) || uploaded || removed || promoted))) throw conflict();
      this.accept(latest); this.pending = null;
      if (promoted) this.promotionPending = false;
    }
    async uploadDirect(key, file, checkpoint) {
      if (this.skipped.has(key)) return;
      const controller = new AbortController();
      this.transfers.set(key, controller);
      this.pending = { kind: 'cloud', image: key, checkpoint };
      const path = endpoint(this.key) + '/uploads/' + key;
      const current = () => {
        this.assertActor();
        if (controller.signal.aborted) throw uploadError('أُلغي رفع الصورة.', 'draft_upload_cancelled');
      };
      try {
        let upload = this.uploadState(key);
        if (!upload || upload.status === 'issued') {
          if (!file) throw uploadError('اختر ملف الصورة المحفوظة من جديد لاستئناف رفعها.');
          const sha256 = await fingerprint(file);
          current();
          upload = await this.call(path, { method: 'POST', body: { size: file.size, mime: file.type, sha256 } });
          current();
          if (upload?.status === 'issued') {
            this.onPhoto(key, 'uploading', 0);
            await sendResumable(upload.upload_url, file, controller.signal,
                            sent => { if (!controller.signal.aborted && !this.disposed && this.active()) this.onPhoto(key, 'uploading', sent / file.size); },
              async () => {
                current();
                return (await this.call(path + '/offset', { method: 'POST' })).offset;
              });
          }
        }
        current();
        if (terminalUpload(upload?.status)) throw uploadError('تعذّر اعتماد الصورة. استبدلها أو أزلها من المسودة.');
        this.onPhoto(key, 'processing');
        const result = await this.call(path + '/complete', { method: 'POST' });
        if (terminalUpload(result?.status)) throw uploadError('تعذّر اعتماد الصورة. استبدلها أو أزلها من المسودة.');
        for (let attempt = 0; attempt < 9; attempt++) {
          current();
          const latest = await this.inspect();
          current();
          if (latest.payload.checkpoint_key !== checkpoint) throw conflict();
          this.accept(latest);
          if (latest.images.some(image => image.key === key)) { this.pending = null; this.onPhoto(key, 'ready', 1); return; }
          if (terminalUpload(this.uploadState(key)?.status)) throw uploadError('تعذّر اعتماد الصورة. استبدلها أو أزلها من المسودة.');
          await wait(400 + attempt * 300);
        }
        throw uploadError('استلم الخادم الصورة وما زالت قيد المعالجة. تحقق من هذه الصورة مجددًا.');
      } catch (error) {
        if (controller.signal.aborted) return;
        this.onPhoto(key, 'failed');
        if (error.code === 'draft_revision_conflict' || [401,419,428,429].includes(error.status)) throw error;
        throw uploadError(error.inputMessage || p.errorMessage?.(error) || 'تعذّر رفع الصورة. بقي الملف هنا لإعادة المحاولة.');
      } finally {
        this.transfers.delete(key);
      }
    }
    async save(payload, files = new Map(), propertyId = null, onlyKey = null) {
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
          if (!file && this.row?.direct_uploads === true) continue;
          if (!file) throw failure('صورة محفوظة في المسودة لم يكتمل رفعها. أعد اختيارها أو أزلها قبل المتابعة.', 422, 'draft_missing_image');
          if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size < 1 || file.size > 8 * 1024 * 1024) {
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
        if (this.row.direct_uploads) this.onPhoto(null, 'checkpoint');
        let uploadFailure;
        for (const key of next.image_order) {
          if (key.startsWith('property-') || this.row.images.some(image => image.key === key)) continue;
          const file = files.get(key);
          if (this.row.direct_uploads) {
            if (onlyKey && key !== onlyKey) continue;
            try { await this.uploadDirect(key, file, checkpoint); }
            catch (error) {
              if ([401,419,428,429].includes(error.status) || error.code === 'draft_revision_conflict') throw error;
              uploadFailure ||= error;
            }
            continue;
          }
          const body = new FormData(); body.append('image', file); body.append('expected_revision', String(this.revision));
          this.pending = { kind: 'upload', image: key, checkpoint };
          this.accept(await this.call(endpoint(this.key) + '/images/' + key, { method: 'POST', body }));
          this.pending = null;
        }
        if (uploadFailure) throw uploadFailure;
        if (this.row.direct_uploads && required.some(key => !this.row.images.some(image => image.key === key))) return this.row;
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
    const state = { ctx, property, files: new Map(), selected: new Map(), removed: new Set(), replacement: new Map(),
      progress: new Map(), busy: false, dirty: false, changes: 0, latest: null };
    state.api = (path, options = {}) => ctx.api(path, { ...options, policyPrompt:false });
    state.session = new DraftSession({ api: state.api, scope: ctx.scope ?? auth.scope(), currentScope: auth.scope,
      active: ctx.active, onPhoto: (key, status, fraction) => updatePhoto(state, key, status, fraction), row });
    const actor = auth.accountId?.();
    if (actor) state.storageKey = actor + ':' + ctx.route;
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
    const original = state.recoveredOrder ?? state.session.row?.payload.image_order ?? propertyImages.map(image => 'property-' + image.id);
    const replace = form.querySelector('[name="replace_images"]')?.checked === true;
    const inputFiles = [...(form.querySelector('[name="images"]')?.files || [])];
    if (replace && !inputFiles.length) throw failure('اختر الصور البديلة قبل طلب الاستبدال. لم تتغير الصور الحالية أو المسودة.', 422, 'draft_empty_replacement');
    const order = replace ? [] : original.map(key => state.session.mediaKey(key))
      .map(key => state.replacement.get(key) || key).filter(key => !state.removed.has(key));
    for (const file of inputFiles) {
      if (!state.selected.has(file)) { const key = newKey(); state.selected.set(file,key); state.files.set(key,file); }
      const key = state.session.mediaKey(state.selected.get(file));
      state.selected.set(file,key);
      if (!state.removed.has(key) && !order.includes(key)) order.push(key);
    }
    payload.image_order = [...new Set(order)];
    payload.proof_needs_reselection = Boolean(form.querySelector('[name="proof_documents"]')?.files.length)
      || Boolean(payload.proof_needs_reselection || state.deviceProofNeedsReselection);
    return payload;
  }
  function readStateForRecovery(state,form) {
    try { return readState(state,form); }
    catch {
      // An incomplete or invalid field must not prevent local recovery.
      for (const file of form.elements.namedItem('images')?.files ?? []) {
        if (!state.selected.has(file)) state.selected.set(file,newKey());
      }
      return null;
    }
  }
  const onDevice = state => state.deviceVersion === state.changes;
  const deviceNotice = state => onDevice(state)
    ? 'مدخلاتك محفوظة على هذا الجهاز.' + (state.imagesNeedReselection ? ' أعد اختيار الصور التي تعذّر حفظها.' : '')
    : 'بقي إدخالك في النموذج. تعذّر تأكيد حفظ آخر التعديلات على الجهاز.';

  function feedback(state, message, kind) {
    if (!state.ctx.active()) return;
    const slot = state.ctx.root.querySelector('[data-draft-feedback]');
    if (slot) {
      slot.dataset.state = kind;
      if (slot.textContent !== message) slot.textContent = message;
    }
    const conflictSlot = state.ctx.root.querySelector('[data-draft-resolution]');
    if (conflictSlot) conflictSlot.hidden = !state.session.problem && !state.forkRequired;
    const review = state.ctx.root.querySelector('[data-draft-op="review-policy"]');
    if (review) review.hidden = !state.pendingPolicy;
    const session = state.ctx.root.querySelector('[data-draft-revalidate]');
    if (session) session.hidden = !state.revalidate;
  }

  function recoveryRequest(operation, key, value) {
    return new Promise((resolve, reject) => {
      if (!key || !window.indexedDB) { reject(new Error('Device storage unavailable')); return; }
      const opening = window.indexedDB.open('aqari-listing-recovery', 1);
      opening.onupgradeneeded = () => opening.result.createObjectStore('drafts');
      opening.onerror = () => reject(opening.error);
      opening.onsuccess = () => {
        const db = opening.result;
        const transaction = db.transaction('drafts', operation === 'get' ? 'readonly' : 'readwrite');
        const store = transaction.objectStore('drafts');
        const request = operation === 'put' ? store.put(value, key) : store.get(key);
        if (operation === 'delete') {
          request.onsuccess = () => {
            if (request.result?.id === value) store.delete(key);
          };
        }
        transaction.oncomplete = () => { db.close(); resolve(request.result); };
        transaction.onabort = () => { db.close(); reject(transaction.error); };
      };
    });
  }

  async function clearDevice(state) {
    if (!state.deviceSnapshot) return;
    try { await recoveryRequest('delete', state.storageKey, state.deviceSnapshot); }
    catch { /* The account receipt is still valid if device storage is unavailable. */ }
  }

  async function saveDevice(state, form, payload) {
    if (!state.storageKey || !state.ctx.active() || !form.isConnected) return false;
    const version = state.changes;
    const values = [...form.elements].filter(control => control.name && control.type !== 'file')
      .map(control => [control.name, control.type === 'checkbox' ? control.checked : control.value]);
    const selected = [...(form.elements.namedItem('images')?.files ?? [])].map(file => [state.selected.get(file), file]);
    const order = payload?.image_order ?? state.recoveredOrder ?? state.session.row?.payload.image_order;
    const imageKeys = new Set(order);
    const files = new Map([...state.files].filter(([key]) => imageKeys.has(key)));
    for (const [key,file] of selected.slice(0,12)) files.set(key,file);
    const images = [...files].filter(([key,file]) => UUID.test(key)
      && ['image/jpeg','image/png','image/webp'].includes(file.type) && file.size > 0 && file.size <= 8 * 1024 * 1024);
    const retained = new Set(images.map(([key]) => key));
    const selectedKeys = new Set(selected.map(([key]) => key));
    const imagesNeedReselection = selected.length > 12 || images.length !== files.size;
    const recoverable = {
      id:newKey(), savedAt:Date.now(), values, images, selected:selected.map(([key]) => key),
      order:order?.filter(key => !selectedKeys.has(key) || retained.has(key)), imagesNeedReselection,
      removed:[...state.removed], key:state.session.key, revision:state.session.revision,
      pending:state.session.pending, proofNeedsReselection:state.deviceProofNeedsReselection
        || Boolean(form.elements.namedItem('proof_documents')?.files?.length),
    };
    try {
      const write = (state.deviceWrite ?? Promise.resolve()).then(() => recoveryRequest('put',state.storageKey,recoverable));
      state.deviceWrite = write.catch(() => {});
      await write;
      state.deviceSnapshot = recoverable.id;
      state.deviceVersion = version;
      state.imagesNeedReselection = imagesNeedReselection;
      return true;
    }
    catch { return false; }
  }

  async function restoreDevice(state, form) {
    let stored;
    try { stored = await recoveryRequest('get',state.storageKey); } catch { return; }
    if (!stored || state.changes || !state.ctx.active() || !form.isConnected) return;
    if (Date.now() - stored.savedAt >= 7 * 86400000) {
      await recoveryRequest('delete',state.storageKey,stored.id).catch(() => {});
      return;
    }
    if (!UUID.test(stored.key) || state.session.row && state.session.key !== stored.key) return;
    if (state.session.row && state.session.revision !== stored.revision) {
      feedback(state, 'تغيّرت نسخة الحساب منذ آخر حفظ على الجهاز. افتح أحدث نسخة قبل استعادة الإدخال.', 'error');
      return;
    }
    for (const [name,value] of stored.values) {
      const control = form.elements.namedItem(name);
      if (!control || control.type === 'file') continue;
      if (control.type === 'checkbox') control.checked = value === true;
      else control.value = value;
    }
    state.session.key = stored.key;
    state.session.revision = stored.revision;
    state.session.pending = stored.pending ?? {kind:'checkpoint'};
    state.recoveredOrder = stored.order;
    state.removed = new Set(stored.removed);
    state.deviceProofNeedsReselection = stored.proofNeedsReselection;
    state.deviceSnapshot = stored.id;
    const images = stored.images.filter(([key,file]) => UUID.test(key) && file instanceof File);
    for (const [key,file] of images) state.files.set(key,file);
    const input = form.elements.namedItem('images');
    if (input && images.length && typeof DataTransfer !== 'undefined') {
      const transfer = new DataTransfer();
      const selected = images.filter(([key]) => stored.selected.includes(key));
      for (const [,file] of selected) transfer.items.add(file);
      input.files = transfer.files;
      [...input.files].forEach((file,index) => state.selected.set(file,selected[index][0]));
    }
    state.restoring = true;
    form.elements.namedItem('images')?.dispatchEvent(new Event('change',{bubbles:true}));
    state.restoring = false;
    state.dirty = true;
    state.deviceVersion = state.changes;
    state.imagesNeedReselection = stored.imagesNeedReselection === true;
    feedback(state, 'استُعيد الإدخال من هذا الجهاز. احفظه في حسابك عند توفر الاتصال.'
      + (state.imagesNeedReselection ? ' أعد اختيار الصور التي تعذّر حفظها.' : '')
      + (stored.proofNeedsReselection ? ' أعد اختيار المستندات الخاصة.' : ''), 'device');
  }

  function reportSaveError(state, error) {
    const needsPolicy = error.code === 'ugc_policy_acceptance_required';
    if (needsPolicy && window.AqerUgc?.canPrompt(error.policy)) state.pendingPolicy = error.policy;
    state.revalidate = error.status === 419;
    const description = state.pendingPolicy ? 'راجع شروط النشر لاستكمال الحفظ في الحساب.'
      : needsPolicy ? 'تعذّر تحميل نسخة شروط النشر. أعد محاولة الحفظ.'
      : 'تعذّر تأكيد حفظ التقدم في حسابك. ' + (error.inputMessage || p.errorMessage?.(error) || 'تحقق من الاتصال وأعد المحاولة.');
    const interruptedPhoto = ['upload','cloud'].includes(state.session.pending?.kind);
    state.saveFailure = description + (interruptedPhoto && !state.pendingPolicy ? ' راجع الصور وأعد محاولة الحفظ.' : '');
    feedback(state, state.saveFailure + ' ' + deviceNotice(state), state.pendingPolicy ? 'policy' : 'error');
  }
  const photoLabel = {
    issued: 'بانتظار استئناف الصورة', uploading: 'جارٍ رفع الصورة', received: 'استُلمت الصورة',
    processing: 'جارٍ معالجة الصورة', failed: 'تعذّر اعتماد الصورة', expired: 'انتهت جلسة الرفع',
    cancelled: 'أُلغي الرفع', ready: 'مكتمل',
  };
  function updatePhoto(state, key, status, fraction) {
    if (!state.ctx.active()) return;
    if (!key) { photos(state); return; }
    state.progress.set(key, { status, fraction });
    const row = state.ctx.root.querySelector('[data-draft-upload="' + key + '"]');
    if (!row) return;
    const label = row.querySelector('[data-photo-status]');
    const progress = row.querySelector('progress');
    if (label && label.textContent !== photoLabel[status]) label.textContent = photoLabel[status];
    if (progress) {
      progress.hidden = !['uploading','processing'].includes(status);
      if (status === 'uploading') progress.value = fraction || 0;
      else progress.removeAttribute('value');
    }
  }
  function photos(state) {
    canonicalizeRemoved(state);
    const slot = state.ctx.root.querySelector('[data-draft-photos]');
    if (!slot) return;
    const row = state.session.row;
    const order = (row?.payload.image_order || []).map(key => state.replacement.get(key) || key);
    slot.innerHTML = [...new Set(order)].filter(key => !state.removed.has(key)).map(key => {
      const media = row.images.find(image => image.key === key)
        || state.property.images?.find(image => key === 'property-' + image.id)
        || (/^property-[1-9]\d*$/.test(key) ? { url: window.AqerApi.baseUrl + '/property-media/' + key.slice(9) + '?variant=card' } : null);
      const pending = !media && row.direct_uploads === true;
      const upload = state.session.uploadState(key), local = state.progress.get(key);
      const status = local?.status || upload?.status || 'issued';
      const canResume = state.files.has(key) || ['received', 'processing'].includes(upload?.status);
      return `<div class="draft-photo"${pending ? ' data-draft-upload="' + p.esc(key) + '"' : ''}>
        ${window.AqerPrivateMedia?.markup(media, 'صورة المسودة') || ''}
        ${pending ? `<span data-photo-status role="status">${photoLabel[status] || photoLabel.issued}</span>
          <progress max="1" aria-label="تقدم رفع الصورة" hidden></progress>
          <button type="button" class="secondary" data-draft-photo-action="${p.esc(key)}" data-photo-action="${canResume && !terminalUpload(upload?.status) ? 'retry' : 'select'}">${canResume && !terminalUpload(upload?.status) ? 'تحقق من الصورة أو أعد المحاولة' : 'اختر ملف الصورة'}</button>` : ''}
        <button type="button" class="secondary" data-draft-remove="${p.esc(key)}">أزل الصورة</button></div>`;
    }).join('');
    for (const [key, local] of state.progress) updatePhoto(state, key, local.status, local.fraction);
    void window.AqerPrivateMedia?.mount(slot, state.session.scope);
  }
  async function checkpoint(state, form, onlyKey = null) {
    if (state.busy) throw p.valueError('الحفظ جارٍ. انتظر اكتماله ثم تابع.');
    if (state.pendingPolicy) {
      if (!onDevice(state)) await saveDevice(state,form,readStateForRecovery(state,form));
      reportSaveError(state, {});
      return null;
    }
    state.busy = true;
    state.saveFailure = '';
    state.revalidate = false;
    clearTimeout(state.deviceTimer);
    const saveButton = state.ctx.root.querySelector('[data-draft-op="save"]');
    saveButton?.setAttribute('aria-disabled', 'true');
    const version = state.changes;
    feedback(state, 'جارٍ حفظ المسودة والصور في حسابك…', 'saving');
    try {
      const payload = readState(state, form);
      await saveDevice(state,form,payload);
      const row = await state.session.save(payload, state.files, state.property.id, onlyKey);
      state.recoveredOrder = undefined;
      state.forkRequired = false;
      state.dirty = state.changes !== version;
      const ready = payload.image_order.every(key => key.startsWith('property-') || row.images.some(image => image.key === key));
      const message = ready ? 'يمكن استعادتها من التطبيق أو الموقع.' : 'حُفظت الحقول. بعض الصور لم تجهز بعد.';
      feedback(state, `${ready ? 'حُفظت مسودة الحساب — ' : ''}المراجعة ${row.revision}. ${state.dirty ? 'لديك تعديلات أحدث في النموذج تحتاج حفظًا.' : message}`, state.dirty || !ready ? 'dirty' : 'saved');
      photos(state);
      mountVideo(state);
      if (ready && !state.dirty) await clearDevice(state);
      else await saveDevice(state,form,readStateForRecovery(state,form));
      return row;
    } catch (error) {
      if (error.code === 'draft_replacement_capacity') state.forkRequired = true;
      if (state.ctx.active()) {
        const payload = readStateForRecovery(state,form);
        await saveDevice(state,form,payload);
      }
      reportSaveError(state,error);
      photos(state);
      if (state.pendingPolicy) return null;
      throw error;
    } finally {
      state.busy = false;
      saveButton?.removeAttribute('aria-disabled');
      if (state.saveRemoval && state.ctx.active() && !state.pendingPolicy) {
        state.saveRemoval = false;
        await checkpoint(state, form);
      }
    }
  }

  function selectAgain(state, form, key) {
    const input = document.createElement('input');
    input.type = 'file'; input.accept = 'image/jpeg,image/png,image/webp';
    input.addEventListener('change', async () => {
      const file = input.files?.[0];
      if (!file || !state.ctx.active()) return;
      try {
        const upload = state.session.uploadState(key);
        const resume = !upload || upload.status === 'issued' && upload.sha256 === await fingerprint(file);
        if (!state.ctx.active()) return;
        state.session.assertActor();
        const target = resume ? key : newKey();
        if (!resume) {
          state.replacement.set(key, target);
          state.removed.add(key);
          state.session.abortImage(key);
        }
        state.files.set(target, file);
        state.dirty = true; state.changes++;
        await checkpoint(state, form, target);
      } catch (error) {
        feedback(state, error.inputMessage || 'تعذّر استعادة ملف الصورة.', 'error');
      }
    }, { once: true });
    input.click();
  }
  function decorate(ctx, property, editing) {
    let state = states.get(ctx.root);
    const issue = checkpointIssue(state?.property || property);
    if (issue) return '<p class="web-meta">' + p.esc(issue) + '</p>' + p.links(['account-drafts','مسودات الحساب']);
    if (!state && (!editing || property.status === 'draft')) state = makeState(ctx, null, property);
    if (!state) return p.links(['account-drafts','مسودات الحساب']);
    return `<section class="web-surface account-draft-tools"><details class="draft-help"><summary>مسودة الحساب المشتركة</summary>
      <p class="web-meta">احفظ الإدخال غير المكتمل في حسابك لتكمله لاحقًا دون إرسال الإعلان للمراجعة. مدة المسودة سبعة أيام من أول حفظ. المستندات الخاصة تحتاج إعادة اختيار عند الاستعادة.</p></details>
      <div class="web-actions"><button type="button" class="secondary" data-draft-op="save" aria-describedby="account-draft-feedback">احفظ التقدم في حسابي</button>${p.documentLink('account-drafts','افتح مسودات الحساب')}</div>
      <p id="account-draft-feedback" data-draft-feedback role="status" aria-atomic="true"></p>
      <div class="web-actions"><button type="button" class="primary" data-draft-op="review-policy" hidden>مراجعة الشروط</button>
      <button type="button" class="secondary" data-web-action="auth-revalidate" data-draft-revalidate hidden>أعد التحقق من الجلسة</button></div>
      <div data-draft-resolution hidden><button type="button" class="secondary" data-draft-op="inspect">راجع أحدث نسخة</button>
      <button type="button" class="secondary" data-draft-op="restore">استخدم النسخة التي راجعتها</button>
      <button type="button" class="secondary" data-draft-op="restart">ابدأ مسودة مستقلة بهذه الحقول</button><p data-draft-latest></p></div>
      <div class="draft-photos" data-draft-photos></div><div data-draft-video></div></section>`;
  }
  function mountVideo(state) {
    const row = state.session.row, slot = state.ctx.root.querySelector('[data-draft-video]');
    if (!slot) return;
    if (!row) {
      slot.innerHTML = '<p class="web-meta">احفظ مسودة الحساب لتفعيل اختيار الفيديو ومعالجته.</p><button type="button" class="secondary" data-draft-op="save-for-video">احفظ المسودة لاختيار فيديو</button>';
      return;
    }
    if (!row.video_limits || state.videoKey === row.key) return;
    state.videoKey = row.key;
    state.videoBlocks = true;
    void window.AqerApi.loadListingVideo().then(module => {
      if (!slot.isConnected || !state.ctx.active() || state.session.row?.key !== row.key) return;
      if (module) module.editor(slot,row,state.ctx,blocked => { state.videoBlocks = blocked; });
      else {
        state.videoKey = null;
        slot.textContent = 'تعذّر فتح محرر الفيديو. أعد فتح المسودة للمحاولة.';
      }
    });
  }
  function after(ctx, form) {
    const state = states.get(ctx.root);
    if (!state || state.boundForm === form) return;
    state.boundForm = form;
    const remotePhotos = ctx.root.querySelector('[data-draft-photos]');
    const video = ctx.root.querySelector('[data-draft-video]');
    if (remotePhotos) form.querySelector('[data-listing-remote-photos]')?.append(remotePhotos);
    if (video) form.querySelector('[data-listing-video-editor]')?.append(video);
    state.controls?.abort();
    state.controls = new AbortController();
    const changed = () => {
      if (state.restoring) return;
      if (!state.dirty && !state.busy && !state.session.problem && !state.forkRequired) {
        feedback(state, 'لديك تعديلات لم تُحفظ في مسودة الحساب بعد.', 'dirty');
      }
      state.dirty = true;
      state.changes += 1;
      clearTimeout(state.deviceTimer);
      state.deviceTimer = setTimeout(async () => {
        if (!state.dirty) return;
        const version = state.changes;
        const payload = readStateForRecovery(state,form);
        await saveDevice(state,form,payload);
        if (version === state.changes && !state.busy) {
          if (state.saveFailure) feedback(state,state.saveFailure + ' ' + deviceNotice(state),state.pendingPolicy ? 'policy' : 'error');
          else if (onDevice(state)) feedback(state,deviceNotice(state) + ' احفظه في حسابك لاستعادته من جهاز آخر.','device');
        }
      }, 350);
    };
    form.addEventListener('input', changed); form.addEventListener('change', changed);
    const handleAction = async event => {
      const action = event.target.closest('[data-draft-op]'), remove = event.target.closest('[data-draft-remove]');
      const photo = event.target.closest('[data-draft-photo-action]');
      const direct = state.session.row?.direct_uploads === true;
      if ((!action && !remove && !photo) || (state.busy && !(direct && remove)) || !ctx.active()) return;
      event.preventDefault();
      try {
        if (action?.dataset.draftOp === 'review-policy' && state.pendingPolicy) {
          window.AqerUgc?.prompt(state.pendingPolicy,state.session.scope,async () => {
            if (!ctx.active() || !form.isConnected) return;
            state.pendingPolicy = null;
            try { await checkpoint(state,form); }
            catch { /* The failed checkpoint already reports the account and device states. */ }
          });
          return;
        }
        if (remove) {
          const key = remove.dataset.draftRemove;
          if (direct) state.session.abortImage(key);
          state.removed.add(key); changed(); photos(state);
          if (direct && state.busy) {
            state.saveRemoval = true;
          } else if (direct && state.session.uploadState(key) && !state.session.row.images.some(image => image.key === key)) {
            await state.session.reconcile();
            state.session.accept(await state.session.call(endpoint(state.session.key) + '/uploads/' + key, { method: 'DELETE' }));
            photos(state);
          }
          return;
        }
        if (photo) {
          if (photo.dataset.photoAction === 'select') selectAgain(state, form, photo.dataset.draftPhotoAction);
          else await checkpoint(state, form, photo.dataset.draftPhotoAction);
          return;
        }
        if (['save','save-for-video'].includes(action.dataset.draftOp)) {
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
          state.session.dispose();
          state.session = new DraftSession({ api: state.api, scope: ctx.scope ?? auth.scope(), currentScope: auth.scope,
            active: ctx.active, onPhoto: (key, status, fraction) => updatePhoto(state, key, status, fraction), key: preserved.key });
          // Keep the safe field snapshot without claiming a saved revision.
          state.session.row = { ...preserved, revision: 0 };
          if (!capacityCopy) { state.property = {}; state.selected.clear(); state.files.clear(); }
          state.removed.clear(); state.replacement.clear(); state.progress.clear(); changed();
          await checkpoint(state, form);
          reopenFork(state);
        }
      } catch (error) {
        reportSaveError(state,error);
      }
    };
    for (const container of [ctx.root.querySelector('.account-draft-tools'),remotePhotos,video]) {
      container?.addEventListener('click',handleAction,{signal:state.controls.signal});
    }
    if (state.session.row?.payload.proof_needs_reselection) {
      feedback(state, 'استُعيدت مسودة الحساب. أعد اختيار المستندات الخاصة قبل إرسال الإعلان للمراجعة.', 'dirty');
    } else if (state.session.row?.revision > 0) {
      feedback(state, `استُعيدت مسودة الحساب — المراجعة ${state.session.row.revision}.`, 'saved');
    }
    photos(state);
    mountVideo(state);
    void restoreDevice(state,form);
  }
  function reopenFork(state) {
    if (state.dirty) throw p.valueError('تغيّر الإدخال أثناء الرفع. بقيت تعديلاتك هنا؛ احفظ التقدم مرة أخرى قبل فتح النسخة المستقلة.');
    if (state.ctx.active()) window.aqUI.openWebRoute('platform/account-draft/' + state.session.key);
  }
  async function beforeSave(ctx, form, upload) {
    let state = states.get(ctx.root);
    if (!state) return upload; // Existing published listing: preserve its normal partial update.
    const signature = JSON.stringify(window.AqerListingEditor.read(form)), version = state.changes;
    const row = await checkpoint(state, form);
    if (!row) return false;
    if (state.videoBlocks) throw p.valueError('أكمل معالجة الفيديو أو أزله قبل إرسال الإعلان.');
    if (row.direct_uploads && row.payload.image_order.some(key => !key.startsWith('property-') && !row.images.some(image => image.key === key))) {
      throw p.valueError('أكمل رفع الصور ومعالجتها أو أزل الصور المتعثرة قبل إرسال الإعلان.');
    }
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
    if (!state) return;
    clearTimeout(state.deviceTimer);
    state.dirty = false;
    state.files.clear();
    state.selected.clear();
    state.session.promotionPending = false;
    await clearDevice(state);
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
    for (const state of mounted) { clearTimeout(state.deviceTimer); state.controls?.abort(); state.files.clear(); state.selected.clear(); state.latest = null; state.session.dispose(); state.progress.clear(); state.dirty = false; }
    mounted.clear();
  }
  auth.onChange(clear);
  window.addEventListener?.('beforeunload', event => {
    if ([...mounted].some(state => state.dirty && !onDevice(state) && state.ctx.active())) { event.preventDefault(); event.returnValue = ''; }
  });
  if (typeof MutationObserver !== 'undefined') new MutationObserver(() => {
    for (const state of mounted) if (!state.ctx.root.isConnected) { state.session.dispose(); state.files.clear(); state.selected.clear(); mounted.delete(state); }
  }).observe(document.documentElement, { childList: true, subtree: true });
  window.AqerListingDrafts = { decorate, after, beforeSave, saved, DraftSession, toPayload, toProperty, checkpointIssue, sendResumable };
})();
