(() => {
  'use strict';

  const {webSession:cookieEnabled} = window.AqerApi;
  const betaCandidate = cookieEnabled && window.AqerApi.privateAcceptance &&
    window.location.origin === 'https://aqariye.com';
  const views = { login: 'تسجيل الدخول', register: 'إنشاء حساب', 'recover-account': 'استعادة الحساب' };
  const channels = {
    whatsapp: { label: 'واتساب', action: 'إرسال رمز واتساب', field: 'phone', start: '/whatsapp/start', verify: '/whatsapp/verify' },
    email: { label: 'البريد الإلكتروني', action: 'إرسال رمز البريد', field: 'email', start: '/email/start', verify: '/email/login' },
  };
  const web = window.AqerWeb;
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  let method = 'whatsapp';
  let pending = null, session = null;
  let contact = '', message = '';
  let recovery = '', recoveryMessage = '', registrationName = '';
  let registrationTerms, termsLoad, termsUnavailable = false;
  let busy = false;
  let betaPassword, betaCapability;
  let epoch = 0, refreshing = null, boot = null, logoutPending = false;
  const listeners = new Set(), expiryListeners = new Set(), requests = new Set();
  const logoutKey = 'aqer.web.logout-pending';
  const revisionKey = 'aqer.web.session-revision';
  const cookieLock = (run, mode = 'exclusive') => window.navigator.locks.request('aqer-web-session',{mode},run);

  function cookieRevision() {
    const value = Number(localStorage.getItem(revisionKey) ?? 0);
    if (!Number.isSafeInteger(value) || value < 0) throw sessionChanged();
    return value;
  }

  function advanceCookieRevision() {
    // Counter for same-origin tab coordination only. It carries no session
    // credential, claims or account ID.
    const next = cookieRevision()+1;
    localStorage.setItem(revisionKey,String(next));
    return next;
  }

  function pendingLogout() {
    try { return logoutPending || localStorage.getItem(logoutKey) === '1'; }
    catch { return logoutPending; }
  }

  function setLogoutPending(value) {
    logoutPending = value;
    try {
      if (value) localStorage.setItem(logoutKey,'1');
      else localStorage.removeItem(logoutKey);
    } catch { /* The in-memory flag still blocks restoration in this document. */ }
  }

  function changeSession(next, reason) {
    const previous = session;
    session = next;
    epoch += 1;
    for (const controller of requests) controller.abort();
    requests.clear();
    if (reason === 'cookie-expired' && previous?.csrf) {
      for (const listener of expiryListeners) {
        try { listener(previous.user.id); } catch { /* A form cannot block expiration. */ }
      }
    }
    for (const listener of listeners) {
      try { listener({ scope: epoch, accountId: next?.user.id || 0, reason }); } catch { /* A view cannot prevent logout. */ }
    }
  }

  function sessionChanged() {
    return Object.assign(new Error('Session changed'), { status: 401, code: 'SESSION_CHANGED' });
  }

  function signedIn() {
    if (session?.expires && Date.now() >= session.expires) changeSession(null, session.csrf ? 'cookie-expired' : 'expired');
    return Boolean(session);
  }

  if (cookieEnabled) window.addEventListener?.('storage',event => {
    if (session?.csrf && (event.key === revisionKey || event.key === logoutKey) &&
      (pendingLogout() || session.revision !== cookieRevision())) {
      message = 'تغيّرت جلسة المتصفح في نافذة أخرى. تحقّق من الجلسة قبل المتابعة.';
      changeSession(null,'cookie-tab-change');
    }
  });

  function withAccountScope(snapshot,captured,run) {
    if (!snapshot?.csrf) return run();
    return cookieLock(()=>{
      if (session !== snapshot || captured !== epoch || !signedIn()) throw sessionChanged();
      if (pendingLogout() || snapshot.revision !== cookieRevision()) {
        changeSession(null,'cookie-tab-change');
        throw sessionChanged();
      }
      return run();
    },'shared');
  }

  function plainDigits(value) {
    return String(value ?? '').replace(/[٠-٩۰-۹]/g, number =>
      String(number.charCodeAt(0) - (number.charCodeAt(0) < 1776 ? 1632 : 1776)));
  }

  function identity(value) {
    if (method === 'email') return String(value ?? '').trim().toLowerCase();
    return plainDigits(value).trim().replace(/[()\s-]/g, '').replace(/^00/, '+');
  }

  function safeAccount(user) {
    const claims = list => Array.isArray(list) ? [...new Set(list.filter(value => typeof value === 'string'))] : [];
    const decision = user.temporary_account_suspension_id;
    const automaticSuspensionId = user.account_status === 'active' && user.automatic_account_suspension === true &&
      Number.isSafeInteger(decision) && decision > 0 && decision < 1e12 ? decision : null;
    const verification = user.verification_profile;
    const broker = user.broker_enrolled === true || verification?.type === 'broker' ||
      (verification?.type == null && user.account_type === 'broker');
    const office = verification?.type === 'office';
    const officeBadge = user.marketplace_is_office ?? (office && (user.broker_enrolled !== true || verification.status === 'approved'));
    const email = typeof user.email === 'string' ? user.email.trim() : '';
    const contact = email && !email.toLowerCase().endsWith('@phone.local.invalid') ? email :
      (typeof user.phone === 'string' ? user.phone.trim() : '');
    return {
      id: Number(user.id) || 0,
      name: typeof user.name === 'string' && user.name.trim() ? user.name.trim() : 'حساب عقاري',
      suspended: ['suspended','banned'].includes(user.account_status) || Boolean(user.temporary_account_suspension_id),
      automaticSuspensionId,
      contact,
      marketplaceRole: broker || office ? (officeBadge ? 'مكتب عقاري' : 'دلال') : '',
      // Ordinary account readiness follows Laravel's verified-contact rule.
      // A verified email must not produce an extra phone-verification prompt.
      phoneVerificationRequired: user.account_status === 'pending_verification'
        || (!user.email_verified_at && user.phone_verified_at === null),
      owner: user.is_platform_owner === true,
      roles: claims(user.roles),
      permissions: claims(user.permissions),
    };
  }

  function authScreen(content) {
    return web.page(`<div class="auth-experience">
      <section class="web-surface auth-card">
        <div class="auth-brand">
          <img src="assets/aqer-wordmark.svg" alt="عقاري" width="124" height="46">
        </div>
        ${content}
      </section>
    </div>`, '', 'data-auth-page');
  }

  function authHeading(title, description) {
    return `<header class="auth-lead"><h2>${title}</h2><p>${description}</p></header>`;
  }

  function render() {
    if (signedIn()) {
      const decision = session.user.automaticSuspensionId;
      const restrictionLinks = decision ? `<div class="web-actions">
        ${window.AqerPlatform?.documentLink('platform/moderation-notice/'+decision,'عرض القرار والاعتراض') ?? ''}
        ${web.anchor('help-cases','طلباتي لدى الدعم','secondary')}
        ${web.anchor('account-dues','المستحقات والسداد','secondary')}
        ${web.anchor('account-privacy','الأمان والخصوصية','secondary')}
      </div>` : '';
      return web.page(`<section class="web-surface auth-card">
        <h2>مرحبًا، ${esc(session.user.name)}</h2>
        <p>أنت مسجّل الدخول إلى حساب عقاري.</p>
        ${session.user.suspended ? web.notice('على الحساب قيد مؤقت صادر من الخادم.') : ''}
        ${restrictionLinks}
        <p class="web-meta">${session.csrf ? 'يمكن استعادة جلسة هذا المتصفح حتى انتهاء صلاحيتها.' : 'جلسة الدخول تستمر أثناء فتح الصفحة. بعد إغلاقها أو إعادة تحميلها، سجّل الدخول مجددًا للوصول إلى مسوداتك المحفوظة في الحساب.'}</p>
        <div class="web-actions">${window.AqerAdmin?.entry() ?? ''}${web.anchor('account','افتح حسابي','secondary')}
          <button type="button" class="secondary" data-web-action="auth-logout" ${busy ? 'disabled' : ''}>${busy ? 'جارٍ تسجيل الخروج…' : 'تسجيل الخروج'}</button></div>
        ${message ? web.notice(message) : ''}
      </section>`);
    }

    const registering = ui().view() === 'register';
    const disabled = busy ? ' disabled' : '';
    const feedback = `<p class="auth-feedback web-status" role="status" aria-live="polite">${esc(message)}</p>`;
    if (cookieEnabled && pendingLogout()) return web.page(`<section class="web-surface auth-card"><h2>تأكيد تسجيل الخروج</h2>
      <p>أُخفيت بيانات الحساب. أكّد إنهاء جلسة هذا المتصفح على الخادم عند عودة الاتصال.</p>${feedback}
      <button type="button" class="secondary" data-web-action="auth-finish-logout"${disabled}>أكمل تسجيل الخروج</button></section>`);
    if (betaCandidate && betaPassword !== false) {
      if (!betaCapability) void checkBetaPassword();
      if (betaPassword !== true) return authScreen(`
        ${authHeading('مرحبًا بك في عقاري', 'تحقّق من إتاحة تسجيل الدخول.')}${feedback}
        <button type="button" class="secondary" data-web-action="auth-beta-retry">تحقّق من إتاحة الدخول</button>
      `);
      if (registering) return authScreen(`
        ${authHeading('نسخة المختبرين', 'الدخول متاح للحسابات المخصصة مسبقًا.')}
        ${web.anchor('login', 'تسجيل الدخول', 'primary')}`);
      return authScreen(`
        ${authHeading('الدخول بحساب الاختبار', 'أدخل بيانات حساب عقاري المخصص لك.')}${feedback}
        <form class="form-stack" method="post" data-web-form="auth-beta-password" aria-busy="${busy}">
          <label>اسم الدخول<input name="login" dir="ltr" autocomplete="username" maxlength="190" required${disabled}></label>
          <label>كلمة المرور<input name="password" type="password" autocomplete="current-password" maxlength="128" required${disabled}></label>
          <button type="submit" class="primary"${disabled}>${busy ? 'جارٍ تسجيل الدخول…' : 'تسجيل الدخول'}</button>
        </form>`);
    }

    const channel = channels[method];
    if (registering && registrationTerms === undefined && !termsLoad && !termsUnavailable) void loadRegistrationTerms();
    const heading = registering
      ? authHeading('أنشئ حسابك', 'أكّد بريدك الإلكتروني أو رقم واتساب برمز لمرة واحدة.')
      : authHeading('مرحبًا بعودتك', 'سجّل دخولك لحفظ العقارات والتواصل مع المعلنين.');
    const accountSwitch = registering
      ? `لديك حساب؟ ${web.anchor('login', 'تسجيل الدخول')}`
      : `ليس لديك حساب؟ ${web.anchor('register', 'إنشاء حساب جديد')}`;
    const accountRecovery = web.anchor('recover-account', 'استعادة الحساب');
    if (pending?.registering === registering) {
      const receiver = pending.method === 'email' ? 'البريد الإلكتروني' : 'واتساب';
      const mask = pending.method === 'email'
        ? pending.address.replace(/^(.).*?(@.*)$/, '$1…$2')
        : '…' + pending.address.slice(-4);
      return authScreen(`
        ${authHeading(registering ? 'أكّد إنشاء حسابك' : 'أكّد تسجيل الدخول',
          `أدخل الرمز المرسل عبر ${receiver} إلى <bdi>${esc(mask)}</bdi>.`)}
        ${feedback}
        <form class="form-stack" method="post" data-web-form="auth-verify" aria-busy="${busy}">
          <label>رمز التحقق<input name="code" class="auth-input" dir="ltr" inputmode="numeric" autocomplete="one-time-code"
            type="text" minlength="6" maxlength="6" required placeholder="6 أرقام"${disabled}></label>
          <button type="submit" class="primary"${disabled}>${busy ? 'جارٍ التحقق…' : registering ? 'تأكيد الحساب' : 'تأكيد الدخول'}</button>
        </form>
        <div class="web-actions">
          <button type="button" class="secondary" data-web-action="auth-resend"${disabled}>إعادة إرسال الرمز</button>
          <button type="button" class="secondary" data-web-action="auth-change"${disabled}>غيّر وسيلة الدخول</button>
        </div>
        <p class="auth-account-switch">${accountSwitch}</p>
        ${registering ? '' : `<div class="auth-account-help">${accountRecovery}</div>`}
      `);
    }

    const field = method === 'email'
      ? `<label>البريد الإلكتروني<input name="contact" class="auth-input" type="email" dir="ltr" autocomplete="email" maxlength="190"
          aria-describedby="auth-contact-hint" required value="${esc(contact)}" placeholder="name@example.com"${disabled}></label>
         <p class="web-meta" id="auth-contact-hint">سنرسل رمز تحقق من 6 أرقام إلى ${registering ? 'بريدك الإلكتروني' : 'البريد الموثّق على حسابك'}.</p>`
      : `<label>رقم واتساب<span class="auth-phone-box" dir="ltr">
          <input name="contact" class="auth-input" type="tel" dir="ltr" autocomplete="tel" maxlength="32"
            aria-describedby="auth-contact-hint" required value="${esc(contact)}" placeholder="+967"${disabled}>
          ${window.aqIcon?.('phone') ?? ''}
        </span></label>
        <p class="web-meta" id="auth-contact-hint">سنرسل لك رمز تحقق من 6 أرقام عبر واتساب.</p>`;
    return authScreen(`${heading}
      <div class="auth-methods" role="group" aria-label="وسيلة تسجيل الدخول">
        ${Object.entries(channels).map(([name, option]) => `<button type="button" class="secondary"
          aria-pressed="${method === name}" data-web-action="auth-method/${name}"${disabled}>
          ${name === 'whatsapp' ? '<span class="auth-whatsapp-mark" aria-hidden="true"></span>' : window.aqIcon?.('mail') ?? ''}
          ${option.label}</button>`).join('')}
      </div>
      ${feedback}
      <form class="form-stack" method="post" data-web-form="auth-start" aria-busy="${busy}">
        ${registering ? `<label>الاسم الكامل<input name="name" autocomplete="name" maxlength="120" required value="${esc(registrationName)}"${disabled}></label>` : ''}
        ${field}${registering ? registrationConsent() : ''}
        <button type="submit" class="primary"${busy || registering && registrationTerms === undefined ? ' disabled' : ''}>${busy ? 'جارٍ طلب الرمز…' : channel.action}</button>
      </form>
      <p class="auth-account-switch">${accountSwitch}</p>
      ${registering ? '' : `<div class="auth-divider" aria-hidden="true">أو</div>
        ${web.anchor('home', 'متابعة التصفح', 'secondary auth-guest')}
        <p class="auth-policies">تعرّف على ${web.anchor('site-use','شروط الاستخدام')} و${web.anchor('privacy','سياسة الخصوصية')}.</p>
        <div class="auth-account-help">${accountRecovery}
          ${cookieEnabled ? `<button type="button" class="web-link" data-web-action="auth-restore"${disabled}>تحقّق من جلسة المتصفح</button>` : ''}
        </div>`}
    `);
  }

  function registrationConsent() {
    if (registrationTerms === undefined) return termsUnavailable
      ? '<p role="status">تعذّر تحميل اتفاقية المستخدم.</p><button type="button" class="secondary" data-web-action="auth-terms-retry">أعد المحاولة</button>'
      : '<p role="status">جارٍ تحميل اتفاقية المستخدم…</p>';
    if (registrationTerms === null) {
      const policies = window.AqerApi.publicPolicyUrl('/legal#privacy');
      return policies ? `<p><a href="${esc(policies)}" target="_blank" rel="noopener">الخصوصية والسياسات</a></p>` : '';
    }
    return `<p><a href="${esc(registrationTerms.terms)}" target="_blank" rel="noopener">اتفاقية المستخدم</a> ·
      <a href="${esc(registrationTerms.privacy)}" target="_blank" rel="noopener">سياسة الخصوصية</a></p>
      <label class="auth-terms-option"><input type="checkbox" name="terms_accepted" value="1" required> قرأت اتفاقية المستخدم وأوافق عليها.</label>
      <label class="auth-terms-option"><input type="checkbox" name="age_confirmed" value="1" required> أؤكد أنني أتممت 18 عامًا.</label>`;
  }

  async function loadRegistrationTerms() {
    if (termsLoad) return termsLoad;
    termsUnavailable = false;
    termsLoad = apiRequest('/auth/registration-terms?locale=ar', null, {}, 'GET');
    try {
      const {data} = await termsLoad;
      if (data === null) {
        registrationTerms = null;
      } else {
        const legalUrl = value => {
          const url = new URL(value);
          if (url.protocol !== 'https:' || url.username || url.password) return '';
          return window.AqerApi.publicPolicyUrl(url.pathname + url.search);
        };
        const terms = legalUrl(data?.url), privacy = legalUrl(data?.privacy_url);
        if (!/^[a-f0-9]{64}$/.test(data?.id ?? '') || !terms || !privacy) throw new Error('Invalid registration terms');
        registrationTerms = {id:data.id, terms, privacy};
      }
    } catch (error) {
      // Earlier servers expose no registration gate; newer servers fail closed with 503.
      if (error.status === 404) registrationTerms = null;
      else termsUnavailable = true;
    } finally {
      termsLoad = null;
      if (ui().view() === 'register' && !signedIn()) {
        registrationName = document.querySelector('.auth-card [name="name"]')?.value ?? registrationName;
        contact = document.querySelector('.auth-card [name="contact"]')?.value ?? contact;
        update();
      }
    }
  }

  function accessOptions(credential = {}) {
    const headers = {};
    if (credential.token) headers.Authorization = 'Bearer ' + credential.token;
    if (credential.csrf) headers['X-Aqer-CSRF-Token'] = credential.csrf;
    if (credential.cookie && !cookieEnabled) throw sessionChanged();
    return credential.cookie
      ? {headers,credentials:'include',referrerPolicy:'strict-origin-when-cross-origin'}
      : {headers,credentials:'omit'};
  }

  function sessionAccess(snapshot,method) {
    if (!snapshot?.csrf) return {token:snapshot?.token};
    return {cookie:true,csrf:['GET','HEAD','OPTIONS'].includes(method) ? undefined : snapshot.csrf};
  }

  async function streamFrames(response, onFrame, signal) {
    const reader = response.body?.getReader();
    if (!reader || !response.headers.get('Content-Type')?.includes('application/x-ndjson')) {
      throw new Error('Invalid assistant stream');
    }
    const decoder = new TextDecoder();
    let buffer = '', expected = 'ready';
    try {
      for (;;) {
        const { value, done } = await reader.read();
        if (signal.aborted) throw new DOMException('Aborted', 'AbortError');
        buffer += decoder.decode(value, { stream: !done });
        if (buffer.length > 65536) throw new Error('Assistant stream exceeded limits');
        const lines = buffer.split('\n');
        buffer = lines.pop();
        for (const line of lines) {
          if (!line.trim()) continue;
          const frame = JSON.parse(line);
          if (!frame?.data || typeof frame.data !== 'object' || Array.isArray(frame.data)
              || (frame.event !== expected && !(frame.event === 'error' && expected !== 'ready'))) {
            throw new Error('Invalid assistant frame');
          }
          onFrame(frame);
          if (frame.event === 'complete' || frame.event === 'error') return { data: {} };
          expected = frame.event === 'ready' ? 'facts' : 'complete';
        }
        if (done) throw new Error('Assistant stream ended early');
      }
    } finally {
      try { await reader.cancel(); } catch { /* The request may already be closed. */ }
    }
  }

  const aiOperationIds = new WeakMap();
  function aiOperationId(path, body, method) {
    if (method !== 'POST' || !body || typeof body !== 'object'
        || !/^\/(?:ai\/(?:search|property-matches|transcribe|listing-draft|listing-fields|listing-description)|properties\/[1-9]\d{0,13}\/ask)$/.test(path)
        || path === '/ai/listing-draft' && body.mode !== 'prepare'
        || path === '/ai/property-matches' && body.mode === 'lexical') return null;
    let id = aiOperationIds.get(body);
    if (!id) {
      const bytes = crypto.getRandomValues(new Uint8Array(16));
      id = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
      aiOperationIds.set(body, id);
    }
    return id;
  }

  async function apiRequest(path, body, credential, method = 'POST', scoped = false, signal, onFrame) {
    if (!/^\/(?!\/)[\w/-]+(?:\?[^#]*)?$/.test(path)) throw new Error('Invalid API path');
    const controller = new AbortController();
    const abort = () => controller.abort();
    if (signal?.aborted) abort();
    signal?.addEventListener('abort', abort, { once: true });
    if (scoped) requests.add(controller);
    const ai = method === 'POST' && /^\/(?:ai\/(?:search|property-matches|listing-draft|listing-fields|listing-description|transcribe)|properties\/[1-9]\d{0,13}\/ask|support\/cases\/[1-9]\d{0,11}\/assistant-reply)$/.test(path);
    const timeout = setTimeout(() => controller.abort(), ai ? 45000 : 20000);
    try {
      const multipart = body instanceof FormData;
      const options = accessOptions(credential);
      const headers = {Accept: onFrame ? 'application/x-ndjson' : 'application/json',...options.headers};
      if (['POST','PUT','PATCH'].includes(method)) headers['X-Aqari-UGC'] = '1';
      if (body && !multipart) headers['Content-Type'] = 'application/json';
      const operation = aiOperationId(path, body, method);
      if (operation) headers['X-Aqari-AI-Operation'] = operation;
      if (scoped && method === 'POST' && window.AqerWebPush?.proof) {
        const attestation = await Promise.race([window.AqerWebPush.proof(path),new Promise(resolve => setTimeout(() => resolve(null),2400))]);
        if (attestation && !controller.signal.aborted) headers['X-Firebase-AppCheck'] = attestation;
      }
      const metricEpoch = epoch;
      const started = window.AqerWebPush && scoped ? performance.now() : null;
      const response = await window.AqerApi.apiFetch(path, {
        ...options, method, headers, cache: 'no-store', redirect: 'error',
        body: multipart ? body : body ? JSON.stringify(body) : undefined, signal: controller.signal,
      });
      if (started !== null && !controller.signal.aborted) {
        window.AqerWebPush.metric(method,path,performance.now()-started,response.ok,metricEpoch);
      }
      if (onFrame && response.ok) return await streamFrames(response, onFrame, controller.signal);
      let payload;
      try { payload = await response.json(); }
      catch {
        if (response.ok && response.status !== 204) throw Object.assign(new Error('Invalid API response'), { uncertainResponse:true });
        payload = {};
      }
      if (!response.ok || response.status === 202 && payload?.code === 'content_moderation_review_required') {
        throw window.AqerApi.failure(response, payload);
      }
      return payload;
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener('abort', abort);
      requests.delete(controller);
    }
  }

  async function authRequest(path, body, credential) {
    const result = await apiRequest('/auth' + path, body, {token:credential});
    return result?.data;
  }

  async function request(path, { method = 'GET', body, authorized = false, scope, signal, onFrame, policyPrompt = true } = {}) {
    const snapshot = authorized && signedIn() ? session : null;
    const captured = epoch;
    if (authorized && scope !== undefined && scope !== captured) throw sessionChanged();
    if (authorized && !snapshot) throw Object.assign(new Error('Authentication required'), { status: 401 });
    const credential = sessionAccess(snapshot,method);
    if (snapshot?.recheck && credential.csrf) throw Object.assign(new Error('Revalidate cookie session'),{status:419,code:'WEB_SESSION_CSRF_INVALID'});
    try {
      const frame = onFrame && (event => {
        if (captured !== epoch || signal?.aborted || authorized && session !== snapshot) throw sessionChanged();
        onFrame(event);
      });
      const result = await withAccountScope(snapshot,captured,async () => {
        if (snapshot) await window.AqerUgc?.beforeWrite(path,method,captured,
          () => apiRequest('/account/ugc-policy', null, sessionAccess(snapshot,'GET'), 'GET', true, signal));
        if (authorized && (session !== snapshot || captured !== epoch || signal?.aborted)) throw sessionChanged();
        return apiRequest(path,body,credential,method,authorized,signal,frame);
      });
      if (authorized && (!signedIn() || session !== snapshot || captured !== epoch)) throw sessionChanged();
      return result;
    } catch (error) {
      if (authorized && captured !== epoch) throw sessionChanged();
      if (snapshot && snapshot === session && error.status === 401) {
        changeSession(null, snapshot.csrf ? 'cookie-expired' : 'unauthorized');
        ui().authNavigation();
      }
      if (snapshot?.csrf && snapshot === session && error.status === 419) snapshot.recheck = true;
      if (snapshot && snapshot === session && error.code === 'ugc_policy_acceptance_required') {
        window.AqerUgc?.invalidate(captured);
        if (policyPrompt) window.AqerUgc?.prompt(error.policy,captured);
      }
      throw error;
    }
  }

  async function file(path, { scope, signal, video = false } = {}) {
    const protectedVideo = /^\/(?:listing-videos\/[a-f0-9-]{36}|admin\/workspace\/tasks\/\d+\/reports\/\d+\/listing\/video)\/(?:economy|standard)$/i;
    const protectedFile = /^\/(?!\/)[\w/-]+(?:\?(?:variant=(?:thumb|card|preview|detail|gallery|zoom)(?:&v=[a-zA-Z0-9_-]{1,64})?|v=[a-zA-Z0-9_-]{1,64}))?$/;
    if (!(video ? protectedVideo : protectedFile).test(path)) throw new Error('Invalid private file path');
    const snapshot = signedIn() && session;
    const captured = epoch;
    if (scope !== undefined && scope !== captured) throw sessionChanged();
    if (!snapshot) throw Object.assign(new Error('Authentication required'), { status:401 });
    const controller = new AbortController();
    requests.add(controller);
    const abort = () => controller.abort();
    signal?.addEventListener('abort',abort,{once:true});
    if (signal?.aborted) abort();
    const timeout = setTimeout(abort,video ? 120000 : 20000);
    const maximum = (video ? 32 : 20) * 1024 * 1024;
    const types = video ? ['video/mp4'] : ['image/jpeg','image/png','image/webp','application/pdf'];
    try {
      const options = accessOptions(sessionAccess(snapshot,'GET'));
      const {body,mime} = await withAccountScope(snapshot,captured,async ()=>{
        const response = await window.AqerApi.apiFetch(path, {
          ...options, headers:{...options.headers,Accept:types.join(',')},
          cache:'no-store', redirect:'error', signal:controller.signal,
        });
        if (!response.ok) throw window.AqerApi.failure(response);
        const mime = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
        if (!types.includes(mime) || Number(response.headers.get('Content-Length')) > maximum) throw new Error('Invalid media response.');
        return {body:await response.blob(),mime};
      });
      if (!signedIn() || session !== snapshot || captured !== epoch) throw sessionChanged();
      if (body.size > maximum) throw new Error('Document is too large');
      return new Blob([body],{type:mime});
    } catch (error) {
      if (captured !== epoch) throw sessionChanged();
      if (snapshot === session && error.status === 401) {
        changeSession(null, snapshot.csrf ? 'cookie-expired' : 'unauthorized');
        ui().authNavigation();
      }
      throw error;
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener('abort',abort);
      requests.delete(controller);
    }
  }

  function checkedCookie(response, expectedAccount) {
    const {user,web_session:receipt} = response?.data ?? {};
    const accountId = Number(user?.id), expires = Date.parse(receipt?.expires_at);
    if (!Number.isSafeInteger(accountId) || accountId <= 0 || (expectedAccount != null && accountId !== expectedAccount)
      || receipt?.transport !== 'http_only_cookie' || !Number.isFinite(expires) || expires <= Date.now()
      || typeof receipt.csrf_token !== 'string' || !/^[a-f0-9]{64}$/.test(receipt.csrf_token)) throw sessionChanged();
    return {user:safeAccount(user),expires,csrf:receipt.csrf_token};
  }

  async function restoreCookie() {
    if (!cookieEnabled || pendingLogout()) return {restored:false,requiresLogin:true};
    const captured = epoch;
    return cookieLock(async () => {
      if (captured !== epoch || pendingLogout()) return {restored:false,requiresLogin:true};
      if (session && signedIn()) return {restored:true,accountId:session.user.id};
      try {
        const revision=cookieRevision();
        const result = await apiRequest('/auth/me',null,{cookie:true},'GET');
        if (captured !== epoch || pendingLogout()) throw sessionChanged();
        const next = checkedCookie(result);
        message = '';
        changeSession({...next,revision},'cookie-restored');
        return {restored:true,accountId:next.user.id};
      } catch (error) {
        if (error.status !== 401 || error.code === 'SESSION_CHANGED') throw error;
        return {restored:false,requiresLogin:true};
      }
    });
  }

  function checkBetaPassword(force = false) {
    if (!betaCandidate) return Promise.resolve(false);
    if (force) betaCapability = null;
    betaCapability ??= apiRequest('/auth/beta-password', null, {cookie:true}, 'GET')
      .then(result => { betaPassword = result?.data?.enabled === true; })
      .catch(error => {
        if (error.status === 404) betaPassword = false;
        else message = errorMessage(error,'restore');
      })
      .then(() => { if (!signedIn()) update(); return betaPassword === true; });
    return betaCapability;
  }

  async function betaLogin(values) {
    if (!betaCandidate || betaPassword !== true || busy || ui().view() !== 'login') return;
    busy = true;
    message = '';
    update();
    try {
      await ready();
      if (signedIn() || pendingLogout()) return;
      const captured = epoch;
      const response = await apiRequest('/auth/beta-password', {
        login: plainDigits(values.login).trim(), password: values.password,
      }, {});
      await finishSignIn(response, captured);
      message = '';
    } catch (error) {
      message = error.status === 422 ? 'بيانات الدخول غير صحيحة.' : errorMessage(error, 'restore');
    } finally {
      busy = false;
      update();
    }
  }

  function ready() {
    if (!cookieEnabled) return Promise.resolve();
    boot ??= restoreCookie().catch(error => {
      message = errorMessage(error,'restore');
      update();
      return {restored:false,requiresLogin:true};
    });
    return boot;
  }

  async function refresh() {
    if (!signedIn()) return { restored: false, requiresLogin: true, reason: 'persistent-session-not-configured' };
    const snapshot = session, captured = epoch;
    if (refreshing?.snapshot === snapshot) return refreshing.promise;
    const promise = (async () => {
      const result = await request('/auth/me', { authorized: true, scope: captured });
      // request() and this continuation are separate microtasks. Logout may
      // happen between them; a claims update must never resurrect its token.
      if (captured !== epoch || session !== snapshot || !signedIn()) throw sessionChanged();
      const user = result?.data?.user;
      if (!user || Number(user.id) !== snapshot.user.id) {
        if (captured === epoch) changeSession(null, 'invalid-account');
        throw sessionChanged();
      }
      const claims = ({roles, permissions, owner, suspended, automaticSuspensionId}) =>
        JSON.stringify([roles, permissions, owner, suspended, automaticSuspensionId]);
      const previousClaims = claims(snapshot.user);
      try {
        if (snapshot.csrf) Object.assign(snapshot,checkedCookie(result,snapshot.user.id),{recheck:false});
        else snapshot.user = safeAccount(user);
      } catch (error) {
        if (captured === epoch) changeSession(null,'cookie-expired');
        throw error;
      }
      const nextClaims = claims(snapshot.user);
      if (previousClaims !== nextClaims) changeSession(snapshot, 'claims-changed');
      return { restored: true, accountId: snapshot.user.id };
    })();
    refreshing = {snapshot,promise};
    try { return await promise; } finally { if (refreshing?.promise === promise) refreshing = null; }
  }

  function errorMessage(error, phase) {
    if (error.code === 'registration_terms_required' || error.code === 'registration_terms_changed') {
      return 'اقرأ اتفاقية المستخدم السارية ووافق عليها وأكّد عمرك قبل إعادة المتابعة.';
    }
    const restriction = window.AqerApi.restrictionMessage(error);
    if (restriction) return restriction;
    const moderation = window.AqerApi.moderationMessage(error);
    if (moderation) return moderation;
    if (error.code === 'ACCOUNT_SUSPENDED' || error.code === 'ACCOUNT_BANNED') return 'الحساب موقوف لدى خادم عقاري.';
    if (error.status === 429) return window.AqerApi.retryMessage(error);
    if (phase === 'restore') return 'تعذّر التحقق من جلسة هذا المتصفح. أعد المحاولة عند عودة الاتصال.';
    if (phase === 'verify' && (error.status === 422 || error.status === 400)) return 'الرمز غير صحيح أو انتهت صلاحيته. جرّب مرة أخرى أو اطلب رمزًا جديدًا.';
    if (phase === 'start' && (error.status === 422 || error.status === 400)) return 'تعذّر طلب الرمز. تأكد من أن بيانات الدخول مرتبطة بحسابك.';
    return 'تعذّر الاتصال بخادم تسجيل الدخول. جرّب مرة أخرى.';
  }

  function update(focus = '') {
    const view = ui().view();
    if (Object.hasOwn(views, view) || view === 'account') {
      ui().refresh();
      if (focus) document.querySelector('.auth-card [name="' + focus + '"]')?.focus({ preventScroll: true });
    } else {
      ui().authNavigation();
    }
  }

  async function start(value, resend = false, name = '', values = {}) {
    if (busy || signedIn() || cookieEnabled && pendingLogout()) return;
    const channel = channels[method];
    const registering = resend ? pending.registering : ui().view() === 'register';
    if (registering && !resend && registrationTerms === undefined) return;
    const decision = resend ? pending.decision : registering && registrationTerms ? {
      terms_id:registrationTerms.id, terms_locale:'ar',
      terms_accepted:values.terms_accepted === '1', age_confirmed:values.age_confirmed === '1',
    } : {};
    registrationName = registering ? (resend ? pending.name : String(name).trim()) : '';
    contact = identity(value);
    if (!contact || (method === 'whatsapp' && !/^\+?[0-9]{7,20}$/.test(contact))) {
      message = 'أدخل رقم واتساب صحيحًا مع رمز البلد.';
      update('contact');
      return;
    }
    if (registering && registrationName.length < 2) {
      message = 'أدخل اسمك الكامل.';
      update('name');
      return;
    }
    busy = true;
    message = '';
    update();
    try {
      await ready();
      if (signedIn() || cookieEnabled && pendingLogout()) return;
      await authRequest(channel.start, {
        [channel.field]: contact, intent: registering ? 'continue' : 'login',
        ...(registering ? { name: registrationName, ...decision } : {}),
      });
      pending = { method, address: contact, registering, name: registrationName, decision };
      message = resend ? 'طُلِب رمز جديد.' : '';
    } catch (error) {
      message = errorMessage(error, 'start');
      refreshTermsOnConflict(error);
    } finally {
      busy = false;
      update(pending ? 'code' : 'contact');
    }
  }

  async function finishSignIn(result, captured) {
    const response = result?.data;
    if (typeof response?.token !== 'string' || !response.token.trim() || !response.user || typeof response.user !== 'object') {
      throw new Error('Invalid authentication response');
    }
    if (!(Number(response.user.id) > 0) || captured !== epoch) throw sessionChanged();
    pending = null;
    const bearer = {token:response.token,expires:Date.parse(response.token_expires_at) || null,user:safeAccount(response.user)};
    if (cookieEnabled) {
      await cookieLock(async () => {
        if (captured !== epoch || pendingLogout()) throw sessionChanged();
        const revision=advanceCookieRevision();
        const linked = await apiRequest('/auth/web-session',null,{token:bearer.token,cookie:true});
        checkedCookie(linked,bearer.user.id);
        const verified = checkedCookie(await apiRequest('/auth/me',null,{cookie:true},'GET'),bearer.user.id);
        if (captured !== epoch || pendingLogout()) throw sessionChanged();
        changeSession({...verified,revision},'signed-in');
      });
    } else changeSession(bearer,'signed-in');
  }

  async function verify(value) {
    if (busy || !pending || pending.registering !== (ui().view() === 'register')) return;
    const code = plainDigits(value).trim();
    if (!/^[0-9]{6}$/.test(code)) {
      message = 'أدخل ستة أرقام.';
      update('code');
      return;
    }

    const attempt = pending, channel = channels[attempt.method], captured = epoch;
    busy = true;
    message = '';
    update();
    try {
      const result = await apiRequest('/auth' + channel.verify, {
        [channel.field]: attempt.address, code, ...(attempt.registering ? { name: attempt.name, ...attempt.decision } : {}),
      }, {});
      await finishSignIn(result,captured);
      message = window.AqerApi.maskedNotice(result);
      contact = '';
      registrationName = '';
    } catch (error) {
      message = errorMessage(error, 'verify');
      refreshTermsOnConflict(error);
    } finally {
      busy = false;
      update(pending ? 'code' : '');
    }
  }

  function refreshTermsOnConflict(error) {
    if (!['registration_terms_required','registration_terms_changed'].includes(error.code)) return;
    pending = null;
    registrationTerms = undefined;
    void loadRegistrationTerms();
  }

  async function logout() {
    if (busy || !signedIn()) return;
    const snapshot = session;
    busy = true;
    message = '';
    pending = null;
    if (snapshot.csrf) {
      setLogoutPending(true);
    }
    changeSession(null, 'signed-out');
    update();
    try {
      if (snapshot.csrf) await finishCookieLogout(snapshot);
      else await authRequest('/logout', null, snapshot.token);
      message = 'تم تسجيل الخروج.';
    } catch (error) {
      message = error.status === 401 ? 'تم تسجيل الخروج.' : 'أُغلقت الجلسة في هذا المتصفح. تعذّر تأكيد إغلاقها على الخادم.';
    } finally {
      pending = null;
      busy = false;
      update('contact');
      if (ui().view() === 'account') ui().toast(message);
    }
  }

  async function finishCookieLogout(snapshot) {
    try {
      await cookieLock(async () => {
        if (snapshot && snapshot.revision !== cookieRevision()) throw sessionChanged();
        advanceCookieRevision();
        const current = snapshot ?? checkedCookie(await apiRequest('/auth/me',null,{cookie:true},'GET'));
        await apiRequest('/auth/logout',null,{cookie:true,csrf:current.csrf});
      });
    } catch (error) {
      if (error.status !== 401 || error.code === 'SESSION_CHANGED') throw error;
    }
    setLogoutPending(false);
  }

  function endErasedAccount(scope) {
    if (scope !== epoch || !session) return false;
    if (session.csrf) {
      try { if (session.revision === cookieRevision()) advanceCookieRevision(); }
      catch { /* The server has revoked the account even if storage is unavailable. */ }
    }
    pending = null;
    contact = message = registrationName = '';
    const erasedActor = session.user.id;
    if (!window.AqariVideo) void window.AqerApi.loadListingVideo?.().then(module => module?.eraseActor(erasedActor));
    changeSession(null,'account-deleted');
    return true;
  }

  async function cookieAction(action) {
    if (!cookieEnabled || busy) return;
    busy = true;
    try {
      if (action === 'auth-finish-logout' && pendingLogout()) {
        await finishCookieLogout();
        message = 'تم تسجيل الخروج.';
      } else if (action === 'auth-revalidate' && signedIn()) {
        await refresh();
        ui().toast?.('تم التحقق من الجلسة. راجع مدخلاتك ثم أعد الإجراء.');
      } else {
        const result = await restoreCookie();
        if (!result.restored) message = 'سجّل الدخول لاستعادة الوصول إلى حسابك.';
      }
    } catch (error) {
      message = action === 'auth-finish-logout' ? 'تعذّر تأكيد إنهاء الجلسة على الخادم. حاول مجددًا عند عودة الاتصال.' : errorMessage(error,'restore');
      ui().toast?.(message);
    } finally {
      busy = false;
      update();
    }
  }

  function recoverView() {
    if (betaCandidate && betaPassword !== false) {
      if (!betaCapability) void checkBetaPassword();
      return web.page(`<section class="web-surface auth-card"><h2>استعادة الحساب</h2>
        <p>اطلب بيانات حساب الاختبار من المسؤول.</p>${web.anchor('login', 'العودة لتسجيل الدخول', 'primary')}</section>`);
    }
    const disabled = busy ? ' disabled' : '';
    return web.page(`<section class="web-surface auth-card">
      <h2>استعادة حساب عقاري</h2>
      <p role="status" class="web-status">${esc(recoveryMessage)}</p>
      ${recovery ? `<form class="form-stack" data-web-form="auth-recover-finish">
        <label>رمز الاستعادة<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required${disabled}></label>
        <label>كلمة المرور الجديدة<input name="password" type="password" autocomplete="new-password" minlength="8" maxlength="128" required${disabled}></label>
        <label>تأكيد كلمة المرور<input name="confirmation" type="password" autocomplete="new-password" minlength="8" maxlength="128" required${disabled}></label>
        <button class="primary" type="submit"${disabled}>احفظ كلمة المرور الجديدة</button>
      </form><button type="button" class="secondary" data-web-action="auth-recover-change"${disabled}>غيّر بيانات الاستعادة</button>`
        : `<form class="form-stack" data-web-form="auth-recover-start">
          <label>البريد أو رقم الهاتف<input name="login" dir="ltr" autocomplete="username" maxlength="190" required${disabled}></label>
          <button type="submit" class="primary"${disabled}>أرسل رمز الاستعادة</button>
        </form>`}
      ${web.anchor('login', 'العودة لتسجيل الدخول', 'web-link')}
    </section>`);
  }

  async function recover(values, finish) {
    if (busy || (finish && !recovery)) return;
    const login = finish ? recovery : plainDigits(values.login).trim();
    const code = finish ? plainDigits(values.code).trim() : '';
    if (finish && (!/^\d{6}$/.test(code) || values.password !== values.confirmation)) {
      recoveryMessage = 'تحقق من الرمز ومن تطابق كلمتي المرور.';
      update('code');
      return;
    }
    busy = true;
    recoveryMessage = '';
    update();
    try {
      await authRequest(finish ? '/password/reset' : '/password/forgot', finish
        ? { login, code, password: values.password, password_confirmation: values.confirmation } : { login });
      recovery = finish ? '' : login;
      if (finish) changeSession(null, 'password-reset');
      recoveryMessage = finish ? 'تم تحديث كلمة المرور. يمكنك تسجيل الدخول.' : 'أدخل الرمز إذا وصلك عبر وسيلة الاستعادة.';
    } catch (error) {
      recoveryMessage = errorMessage(error, finish ? 'verify' : 'start');
    } finally {
      busy = false;
      update(recovery ? 'code' : 'login');
    }
  }

  function submit(action, values) {
    if (action === 'auth-beta-password') { void betaLogin(values); return 'handled'; }
    if (betaCandidate && betaPassword !== false && ['auth-start','auth-verify','auth-recover-start','auth-recover-finish'].includes(action)) return 'handled';
    if (action === 'auth-start') { void start(values.contact, false, values.name, values); return 'handled'; }
    if (action === 'auth-verify') { void verify(values.code); return 'handled'; }
    if (action === 'auth-recover-start' || action === 'auth-recover-finish') {
      void recover(values, action.endsWith('finish')); return 'handled';
    }
    return false;
  }

  function action(name) {
    if (!name.startsWith('auth-')) return false;
    if (busy) return 'handled';

    if (name === 'auth-logout') void logout();
    else if (name === 'auth-beta-retry') void checkBetaPassword(true);
    else if (betaCandidate && betaPassword !== false && ['auth-resend','auth-change'].includes(name)) return 'handled';
    else if (name === 'auth-terms-retry') void loadRegistrationTerms();
    else if (['auth-finish-logout','auth-restore','auth-revalidate'].includes(name)) void cookieAction(name);
    else if (name === 'auth-resend' && pending?.registering === (ui().view() === 'register')) void start(pending.address, true);
    else if (name === 'auth-recover-change') {
      recovery = recoveryMessage = '';
      update('login');
    }
    else if (name === 'auth-change') {
      pending = null;
      message = '';
      update('contact');
    } else if (name.startsWith('auth-method/')) {
      const newMethod = name.slice(12);
      if (Object.hasOwn(channels, newMethod) && newMethod !== method) {
        method = newMethod;
        contact = '';
        pending = null;
        message = '';
        update('contact');
      }
    }
    return 'handled';
  }

  window.AqerAuth = { views, signedIn, accountId: () => signedIn() ? session.user.id : 0,
    account: () => signedIn() ? { ...session.user, roles:[...session.user.roles], permissions:[...session.user.permissions] } : null,
    canRegister: () => betaPassword !== true,
    render: () => ui().view() === 'recover-account' ? recoverView() : render(), submit, action, request, file,
    scope: () => { signedIn(); return epoch; },
    cookieSession: () => Boolean(signedIn() && session?.csrf),
    onChange: listener => { listeners.add(listener); return () => listeners.delete(listener); },
    onCookieExpiry: listener => { expiryListeners.add(listener); return () => expiryListeners.delete(listener); },
    ready, refresh, endErasedAccount, restore: cookieEnabled ? restoreCookie : refresh };
  window.addEventListener?.('pageshow', event => {
    if (event.persisted && signedIn()) void refresh().then(() => ui().authNavigation()).catch(error => {
      if (error.status === 401) ui().authNavigation();
    });
  });
})();
