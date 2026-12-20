(() => {
  'use strict';

  const { aqIcon: icon } = window;
  const esc = value => window.aqUI.esc(value);

  function row(label, symbol, { route, action, url, hint } = {}) {
    const content = `<span class="account-row-icon">${icon(symbol, 22)}</span>
      <span class="account-row-copy"><strong>${esc(label)}</strong>${hint ? `<small>${esc(hint)}</small>` : ''}</span>
      <span class="account-row-arrow">${icon('chevron-left', 17)}</span>`;
    if (action) {
      return `<button type="button" class="account-link" ${action}>${content}</button>`;
    }
    const target = window.AqerWorkspace?.connectedRoute(route) ?? route;
    const destination = url ? '' : target.startsWith('platform/') ? ` data-web-detail="${esc(target)}"` : ` data-view="${esc(target)}"`;
    return `<a class="account-link" href="${esc(url ?? '#' + target)}"${destination}>${content}</a>`;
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

  function render({ user, canRegister = true, theme = 'system', adminEntry = '' }) {
    const staff = user && (user.owner || user.roles.includes('super_admin') || user.roles.includes('support_agent'));
    const appearance = row('المظهر', 'contrast', {
      route: 'appearance', hint: ({ light: 'فاتح', dark: 'داكن' })[theme] ?? 'مثل إعداد الجهاز',
    });
    const groups = [];

    if (!staff) {
      groups.push(section('account-browse', 'تصفّح العقارات', [
        row('البحث الذكي', 'sparkles', { action: 'data-smart', hint: 'ابحث بالنص أو الصوت' }),
        row('المفضلة', 'heart', { route: 'saved' }),
        row('شوهد مؤخرًا', 'clock', { route: 'recent', hint: 'سجل المشاهدة في هذا المتصفح' }),
        ...(!user ? [appearance] : []),
      ]));
    }

    if (user) {
      groups.push(section('account-settings', 'الحساب والتفضيلات', [
        row('الملف الشخصي', 'user-circle', { route: 'account-profile' }),
        row('الأمان والخصوصية', 'shield', { route: 'account-privacy' }),
        ...(!staff ? [row('تفضيلات الإشعارات', 'sliders', { route: 'notification-preferences' })] : []),
        appearance,
        ...(staff ? [row('إشعارات العمل', 'bell', { route: 'notifications' })] : []),
      ]));
    }

    if (user && !staff) {
      groups.push(section('account-services', 'الخدمات والدعم', [
        row('مدفوعاتي', 'wallet', { route: user.automaticSuspensionId ? 'account-dues' : 'payments-live' }),
        row('المساعدة والدعم', 'help', { route: 'support' }),
      ]));
      const propertyRows = user.professionalProfile ? [
        row('لوحة العمل', 'briefcase', { route: 'broker-workspace' }),
        row('إدارة العملاء', 'users', { route: 'broker-customers' }),
        row('ملفي العام', 'user-circle', { route: 'platform/advertiser/' + user.id }),
        row('عقاراتي', 'home', { route: 'my-listings' }),
      ] : [row('إعلاناتي', 'home', { route: 'my-listings' })];
      groups.push(section('account-properties', user.professionalProfile ? 'إدارة عقاراتي' : 'عقاراتي', [
        ...propertyRows, row('مستحقات المنصة', 'coins', { route: 'broker-finance' }),
      ]));
      groups.push(section('account-activity', 'نشاطي', [row('نتائج الصفقات', 'check-circle', { route: 'broker-activity' })]));
    }

    const policies = window.AqerApi?.publicPolicyUrl?.('/legal');
    return `<div class="account-dashboard" data-account-state="${user ? 'signed-in' : 'guest'}">
      <header class="account-hero">
        <h1>حسابي</h1>
        <div class="account-profile-card">
          <span class="account-profile-icon">${icon('user-circle', 38)}</span>
          <div class="account-profile-copy">
            <p class="account-profile-name">${user ? esc(user.name) : 'أهلًا بك في عقاري'}</p>
            ${!user ? '<p class="account-profile-caption">سجّل الدخول للوصول إلى حسابك ومفضلتك وإعلاناتك.</p>' : ''}
          </div>
          ${adminEntry ? '<div class="account-admin-entry">' + adminEntry + '</div>' : ''}
        </div>
      </header>
      ${accountNotice(user)}
      <div class="account-panels">${groups.join('')}</div>
      ${user ? '' : `<div class="account-guest-entry">${window.AqerWeb.anchor('login', canRegister ? 'تسجيل الدخول أو إنشاء حساب' : 'تسجيل الدخول', 'primary')}</div>`}
      <div class="account-utilities">
        ${row('السياسات والمعلومات القانونية', 'file', policies ? { url: policies } : { route: 'privacy' })}
        ${user ? `<button type="button" class="account-logout" data-web-action="auth-logout">${icon('log-out', 18)}تسجيل الخروج</button>` : ''}
      </div>
    </div>`;
  }

  window.AqerAccountView = { render };
})();
