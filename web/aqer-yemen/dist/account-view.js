(() => {
  'use strict';

  const { aqIcon: icon } = window;
  const esc = value => window.aqUI.esc(value);
  let avatarRequest;

  function row(label, symbol, { route, action, hint }) {
    const content = `<span class="account-row-icon">${icon(symbol, 24)}</span>
      <span class="account-row-copy"><strong>${esc(label)}</strong>${hint ? `<small>${esc(hint)}</small>` : ''}</span>`;
    if (action) {
      return `<button type="button" class="account-link" ${action}>${content}</button>`;
    }
    const target = window.AqerWorkspace?.connectedRoute(route) ?? route;
    const destination = target.startsWith('platform/') ? 'data-web-detail' : 'data-view';
    return `<a class="account-link" href="#${esc(target)}" ${destination}="${esc(target)}">${content}</a>`;
  }

  function section(id, title, rows) {
    return `<section class="account-panel" aria-labelledby="${id}">
      <h2 id="${id}">${title}</h2><div class="account-panel-rows">${rows.join('')}</div>
    </section>`;
  }

  function accountNotice(user) {
    if (user?.suspended) {
      const decision = user.automaticSuspensionId;
      const route = decision ? 'platform/moderation-notice/' + decision : 'notifications';
      return `<div class="account-notice">${row('عرض قيد الحساب', 'shield', { route, hint: 'اطّلع على حالة حسابك والإشعارات المرتبطة بها.' })}</div>`;
    }
    if (user?.phoneVerificationRequired) {
      return `<div class="account-notice">${row('تأكيد رقم الجوال', 'phone', { route: 'verify-phone', hint: 'أكمل توثيق رقم الجوال من حسابك.' })}</div>`;
    }
    return '';
  }

  function profileCard(user, adminEntry) {
    const name = user?.name && user.name !== 'مستخدم جديد' ? user.name : 'مرحبًا بك';
    const contact = user?.contact ? `<p class="account-profile-caption"><bdi>${esc(user.contact)}</bdi></p>` : '';
    const caption = user ? contact : '<p class="account-profile-caption">تصفح العقارات بحرية وسجّل الدخول عند الحاجة.</p>';
    return `<div class="account-profile-card">
      <span class="account-profile-icon"${user?.marketplaceRole ? ' data-account-avatar' : ''}>${icon('user-circle', 38)}</span>
      <div class="account-profile-copy">
        <p class="account-profile-name">${esc(name)}</p>
        ${caption}
        ${user?.marketplaceRole ? `<span class="account-profile-role">${esc(user.marketplaceRole)}</span>` : ''}
      </div>
      ${adminEntry ? '<div class="account-admin-entry">' + adminEntry + '</div>' : ''}
    </div>`;
  }

  async function mount() {
    const slot = document.querySelector('[data-account-avatar]');
    if (!slot) return;
    const auth = window.AqerAuth;
    const account = auth.account();
    if (!account?.marketplaceRole || !Number.isSafeInteger(account.id) || account.id <= 0) return;
    const scope = auth.scope();
    const api = window.AqerApi;
    if (avatarRequest?.scope !== scope) {
      const url = auth.request('/advertisers/' + account.id + '/profile', { authorized: true, scope })
        .then(result => api.mediaUrl(result.data?.photo_url))
        .catch(() => '');
      avatarRequest = { scope, url };
    }
    const url = await avatarRequest.url;
    if (!url || !slot.isConnected || scope !== auth.scope()) return;
    const photo = document.createElement('img');
    photo.alt = '';
    photo.width = photo.height = 56;
    photo.referrerPolicy = 'same-origin';
    if (api.privateAcceptance && new URL(url).origin === location.origin) photo.crossOrigin = 'anonymous';
    photo.addEventListener('load', () => slot.replaceChildren(photo), { once: true });
    photo.src = url;
  }

  function render({ user, canRegister = true, theme = 'system', adminEntry = '' }) {
    const staff = user && (user.owner || user.roles.includes('super_admin') || user.roles.includes('support_agent'));
    const appearance = row('المظهر', 'contrast', {
      route: 'appearance', hint: ({ light: 'فاتح', dark: 'داكن' })[theme] ?? 'حسب إعداد الجهاز',
    });
    const groups = [];

    if (!staff) {
      groups.push(section('account-browse', 'تصفّح العقارات', [
        row('البحث الذكي', 'sparkles', { action: 'data-smart', hint: 'ابحث بالنص أو الصوت وعدّل شروطك بسهولة' }),
        row('المفضلة', 'heart', { route: 'saved' }),
        row('شوهد مؤخرًا', 'clock', { route: 'recent', hint: 'سجل محلي على هذا الجهاز فقط' }),
        ...(!user ? [appearance] : []),
      ]));
    }

    if (user) {
      groups.push(section('account-settings', 'الحساب والتفضيلات', [
        row('الملف الشخصي', 'user-check', { route: 'account-profile' }),
        row('الأمان والخصوصية', 'shield', { route: 'account-privacy' }),
        ...(!staff ? [row('تفضيلات الإشعارات', 'filter', { route: 'notification-preferences' })] : []),
        appearance,
        ...(staff ? [row('إشعارات العمل', 'bell', { route: 'notifications' })] : []),
      ]));
    }

    if (user && !staff) {
      groups.push(section('account-services', 'الخدمات والدعم', [
        row('مدفوعاتي', 'bank', { route: user.automaticSuspensionId ? 'account-dues' : 'payments-live' }),
        row('المساعدة والدعم', 'support', { route: 'support' }),
      ]));
    }

    return `<div class="account-dashboard" data-account-state="${user ? 'signed-in' : 'guest'}">
      <header class="account-hero">
        <h1>حسابي</h1>
        ${profileCard(user, adminEntry)}
      </header>
      ${accountNotice(user)}
      <div class="account-panels">${groups.join('')}</div>
      ${user ? '<button type="button" class="account-logout" data-web-action="auth-logout">تسجيل الخروج</button>'
        : `<div class="account-guest-entry">${window.AqerWeb.anchor('login', canRegister ? 'تسجيل الدخول أو إنشاء حساب' : 'تسجيل الدخول', 'primary')}</div>`}
    </div>`;
  }

  window.AqerAccountView = { render, mount };
})();
