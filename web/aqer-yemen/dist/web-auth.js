(() => {
  'use strict';

  const api = 'https://aqer-api-982331876719.me-central1.run.app/api';
  const views = { login: 'تسجيل الدخول', register: 'إنشاء حساب', 'recover-account': 'استعادة الحساب' };
  const channels = {
    whatsapp: { label: 'واتساب', field: 'phone', start: '/whatsapp/start', verify: '/whatsapp/verify' },
    email: { label: 'البريد الإلكتروني', field: 'email', start: '/email/start', verify: '/email/login' },
  };
  const web = window.AqerWeb;
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  let method = 'whatsapp';
  let pending = null, session = null;
  let contact = '', message = '';
  let recovery = '', recoveryMessage = '', registrationName = '';
  let busy = false;

  function signedIn() {
    if (session?.expires && Date.now() >= session.expires) session = null;
    return Boolean(session);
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
    return {
      id: Number(user.id) || 0,
      name: typeof user.name === 'string' && user.name.trim() ? user.name.trim() : 'حساب عقار اليمن',
      suspended: ['suspended','banned'].includes(user.account_status) || Boolean(user.temporary_account_suspension_id),
      owner: user.is_platform_owner === true,
      roles: claims(user.roles),
      permissions: claims(user.permissions),
    };
  }

  function accountCard() {
    if (!signedIn()) return `<div class="web-actions">${web.anchor('login', 'تسجيل الدخول إلى عقار اليمن', 'primary account-entry')}
      ${web.anchor('register', 'إنشاء حساب', 'secondary')}</div>`;
    return `<div class="auth-account-status"><span>حساب المشروع: <strong>${esc(session.user.name)}</strong></span>
      ${web.anchor('login','إدارة جلسة الدخول','secondary')}</div>`;
  }

  function render() {
    if (signedIn()) {
      return web.page(`<section class="web-surface auth-card">
        <h2>مرحبًا، ${esc(session.user.name)}</h2>
        <p>أنت مسجّل الدخول إلى حساب عقار اليمن في بيئة الاختبار.</p>
        ${session.user.suspended ? web.notice('على الحساب قيد مؤقت صادر من الخادم.') : ''}
        <p class="web-meta">جلسة الدخول تستمر أثناء فتح الصفحة. صلاحيات صفحات الحساب والعمل يحددها خادم الاختبار.</p>
        <div class="web-actions">${window.AqerAdmin?.entry() ?? ''}${web.anchor('account','افتح حسابي','secondary')}
          <button type="button" class="secondary" data-web-action="auth-logout" ${busy ? 'disabled' : ''}>${busy ? 'جارٍ تسجيل الخروج…' : 'تسجيل الخروج'}</button></div>
        ${message ? web.notice(message) : ''}
      </section>`);
    }

    const channel = channels[method];
    const registering = ui().view() === 'register';
    const disabled = busy ? ' disabled' : '';
    const feedback = `<p class="auth-feedback web-status" role="status" aria-live="polite">${esc(message)}</p>`;
    const heading = registering ? '<h2>أنشئ حسابك في عقار اليمن</h2><p class="web-meta">يُتحقّق من البريد أو رقم واتساب برمز لمرة واحدة.</p>'
      : '<h2>الدخول بحساب المشروع</h2><p class="web-meta">استخدم رقم واتساب أو البريد المرتبط بحسابك في بيئة الاختبار.</p>';
    const other = '<div class="web-actions">' + (registering ? web.anchor('login','عندي حساب','web-link')
      : web.anchor('register','إنشاء حساب','web-link') + web.anchor('recover-account','استعادة الحساب','web-link')) + '</div>';
    if (pending?.registering === registering) {
      const receiver = pending.method === 'email' ? 'البريد الإلكتروني' : 'واتساب';
      const mask = pending.method === 'email'
        ? pending.address.replace(/^(.).*?(@.*)$/, '$1…$2')
        : '…' + pending.address.slice(-4);
      return web.page(`<section class="web-surface auth-card">${heading}
        <p>أدخل الرمز المرسل عبر ${receiver} إلى <bdi>${esc(mask)}</bdi>.</p>
        ${feedback}
        <form class="form-stack" method="post" data-web-form="auth-verify" aria-busy="${busy}">
          <label>رمز التحقق<input name="code" class="auth-input" dir="ltr" inputmode="numeric" autocomplete="one-time-code"
            type="text" minlength="6" maxlength="6" required placeholder="٦ أرقام"${disabled}></label>
          <button type="submit" class="primary"${disabled}>${busy ? 'جارٍ التحقق…' : registering ? 'تأكيد الحساب' : 'تأكيد الدخول'}</button>
        </form>
        <div class="web-actions">
          <button type="button" class="secondary" data-web-action="auth-resend"${disabled}>إعادة إرسال الرمز</button>
          <button type="button" class="secondary" data-web-action="auth-change"${disabled}>غيّر وسيلة الدخول</button>
        </div>${other}
      </section>`);
    }

    const field = method === 'email'
      ? `<label>البريد الإلكتروني<input name="contact" class="auth-input" type="email" dir="ltr" autocomplete="email" maxlength="190" required value="${esc(contact)}"${disabled}></label>
         ${registering ? '' : '<p class="web-meta">استخدم البريد الموثّق على حسابك.</p>'}`
      : `<label>رقم واتساب<input name="contact" class="auth-input" type="tel" dir="ltr" autocomplete="tel" maxlength="32" required value="${esc(contact)}" placeholder="+967"${disabled}></label>`;
    return web.page(`<section class="web-surface auth-card">${heading}
      <div class="auth-methods" role="group" aria-label="وسيلة تسجيل الدخول">
        ${Object.entries(channels).map(([name, option]) => `<button type="button" class="secondary"
          aria-pressed="${method === name}" data-web-action="auth-method/${name}"${disabled}>${option.label}</button>`).join('')}
      </div>
      ${feedback}
      <form class="form-stack" method="post" data-web-form="auth-start" aria-busy="${busy}">
        ${registering ? `<label>الاسم الكامل<input name="name" autocomplete="name" maxlength="120" required value="${esc(registrationName)}"${disabled}></label>` : ''}
        ${field}<button type="submit" class="primary"${disabled}>${busy ? 'جارٍ طلب الرمز…' : 'أرسل الرمز عبر ' + channel.label}</button>
      </form>${other}
    </section>`);
  }

  async function apiRequest(path, body, credential, method = 'POST') {
    if (!/^\/(?!\/)[\w/-]+(?:\?[^#]*)?$/.test(path)) throw new Error('Invalid API path');
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 20000);
    try {
      const multipart = body instanceof FormData;
      const headers = { Accept: 'application/json' };
      if (body && !multipart) headers['Content-Type'] = 'application/json';
      if (credential) headers.Authorization = 'Bearer ' + credential;
      const response = await fetch(api + path, {
        method, headers, credentials: 'omit', cache: 'no-store', redirect: 'error',
        body: multipart ? body : body ? JSON.stringify(body) : undefined, signal: controller.signal,
      });
      let payload;
      try { payload = await response.json(); } catch { payload = {}; }
      if (!response.ok) {
        const failure = new Error('Authentication request failed');
        failure.status = response.status;
        failure.code = ['ACCOUNT_SUSPENDED','ACCOUNT_BANNED'].includes(payload?.code) ? payload.code : '';
        if (response.status === 422 && payload?.errors) {
          failure.invalidFields = [...new Set(Object.keys(payload.errors).map(key => key.split('.')[0]))]
            .filter(key => /^[a-z][a-z0-9_]{0,49}$/.test(key));
        }
        throw failure;
      }
      return payload;
    } finally {
      clearTimeout(timeout);
    }
  }

  async function authRequest(path, body, credential) {
    const result = await apiRequest('/auth' + path, body, credential);
    return result?.data;
  }

  async function request(path, { method = 'GET', body, authorized = false } = {}) {
    const snapshot = authorized && signedIn() ? session : null;
    if (authorized && !snapshot) throw Object.assign(new Error('Authentication required'), { status: 401 });
    try {
      const result = await apiRequest(path, body, snapshot?.token, method);
      if (authorized && (!signedIn() || session !== snapshot)) throw Object.assign(new Error('Session changed'), { status: 401 });
      return result;
    } catch (error) {
      if (snapshot && snapshot === session && error.status === 401) {
        session = null;
        ui().authNavigation();
      }
      throw error;
    }
  }

  async function file(path) {
    if (!/^\/(?!\/)[\w/-]+$/.test(path)) throw new Error('Invalid private file path');
    const snapshot = signedIn() && session;
    if (!snapshot) throw Object.assign(new Error('Authentication required'), { status:401 });
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(),20000);
    try {
      const response = await fetch(api + path, {
        headers:{Authorization:'Bearer ' + snapshot.token,Accept:'image/jpeg,image/png,image/webp,application/pdf'},
        credentials:'omit', cache:'no-store', redirect:'error', signal:controller.signal,
      });
      if (!response.ok) throw Object.assign(new Error('Private file unavailable'),{status:response.status});
      const mime = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
      if (!['image/jpeg','image/png','image/webp','application/pdf'].includes(mime)) throw new Error('Unsupported document type');
      const body = await response.blob();
      if (!signedIn() || session !== snapshot) throw Object.assign(new Error('Session changed'),{status:401});
      if (body.size > 20 * 1024 * 1024) throw new Error('Document is too large');
      return new Blob([body],{type:mime});
    } finally {
      clearTimeout(timeout);
    }
  }

  function errorMessage(error, phase) {
    if (error.code === 'ACCOUNT_SUSPENDED' || error.code === 'ACCOUNT_BANNED') return 'الحساب موقوف لدى خادم عقار اليمن.';
    if (error.status === 429) return 'طلبات كثيرة خلال وقت قصير. انتظر قليلًا ثم حاول مرة أخرى.';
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

  async function start(value, resend = false, name = '') {
    if (busy || signedIn()) return;
    const channel = channels[method];
    const registering = resend ? pending.registering : ui().view() === 'register';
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
      await authRequest(channel.start, {
        [channel.field]: contact, intent: registering ? 'continue' : 'login',
        ...(registering ? { name: registrationName } : {}),
      });
      pending = { method, address: contact, registering, name: registrationName };
      message = resend ? 'طُلِب رمز جديد.' : '';
    } catch (error) {
      message = errorMessage(error, 'start');
    } finally {
      busy = false;
      update(pending ? 'code' : 'contact');
    }
  }

  async function verify(value) {
    if (busy || !pending || pending.registering !== (ui().view() === 'register')) return;
    const code = plainDigits(value).trim();
    if (!/^[0-9]{6}$/.test(code)) {
      message = 'أدخل ستة أرقام.';
      update('code');
      return;
    }

    const channel = channels[pending.method];
    busy = true;
    message = '';
    update();
    try {
      const response = await authRequest(channel.verify, {
        [channel.field]: pending.address, code, ...(pending.registering ? { name: pending.name } : {}),
      });
      if (typeof response?.token !== 'string' || !response.token.trim() || !response.user || typeof response.user !== 'object') {
        throw new Error('Invalid authentication response');
      }
      session = { token: response.token, expires: Date.parse(response.token_expires_at) || null, user: safeAccount(response.user) };
      pending = null;
      contact = '';
      registrationName = '';
    } catch (error) {
      message = errorMessage(error, 'verify');
    } finally {
      busy = false;
      update(pending ? 'code' : '');
    }
  }

  async function logout() {
    if (busy || !signedIn()) return;
    const token = session.token;
    busy = true;
    message = '';
    update();
    try {
      await authRequest('/logout', null, token);
      message = 'تم تسجيل الخروج.';
    } catch (error) {
      message = error.status === 401 ? 'تم تسجيل الخروج.' : 'أُغلقت الجلسة في هذا المتصفح. تعذّر تأكيد إغلاقها على الخادم.';
    } finally {
      pending = null;
      session = null;
      busy = false;
      update('contact');
    }
  }

  function recoverView() {
    const disabled = busy ? ' disabled' : '';
    return web.page(`<section class="web-surface auth-card">
      <h2>استعادة حساب عقار اليمن</h2>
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
      if (finish) session = null;
      recoveryMessage = finish ? 'تم تحديث كلمة المرور. يمكنك تسجيل الدخول.' : 'أدخل الرمز إذا وصلك عبر وسيلة الاستعادة.';
    } catch (error) {
      recoveryMessage = errorMessage(error, finish ? 'verify' : 'start');
    } finally {
      busy = false;
      update(recovery ? 'code' : 'login');
    }
  }

  function submit(action, values) {
    if (action === 'auth-start') { void start(values.contact, false, values.name); return 'handled'; }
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
    accountCard, render: () => ui().view() === 'recover-account' ? recoverView() : render(), submit, action, request, file };
})();
