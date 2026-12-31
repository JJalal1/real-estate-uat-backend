(() => {
  'use strict';
  // Presentation only. AqerAdmin and Laravel continue to authorize every route.
  const a = window.AqerAdmin, p = window.AqerPlatform, auth = window.AqerAuth;
  const key = 'aqer.web.support.locale';
  const en = {
    'مركز الدعم':'Support center','لوحة الدعم':'Support','الدعم':'Support','الوارد':'Inbox','الخريطة':'Map','الرسائل':'Messages','حسابي':'My account',
    'تحديث':'Refresh','واجهة الموقع':'Website','مساحة الإدارة':'Workspace','انتقل إلى صفحة':'Go to page','رجوع':'Back',
    'مستحقات المستخدمين':'User receivables','المهام المسندة إليك':'Assigned to you','المهام المستلمة':'Received tasks',
    'محادثات الدعم المفتوحة':'Open support conversations','بانتظار المستخدم':'Waiting for user','المنجزة':'Completed','المتأخر':'Overdue',
    'أدوات الدعم الأخرى':'Other support tools','الحساب والتفضيلات':'Account and preferences','الملف الشخصي':'Profile',
    'الأمان والخصوصية':'Security and privacy','المظهر':'Appearance','اللغة':'Language','إشعارات العمل':'Work notifications',
    'تسجيل الخروج':'Sign out','المعلومات القانونية':'Legal information','إجراءات أخرى':'Other actions',
    'مدفوعاتي':'My payments','إدارة الجلسة':'Manage session','حسب إعداد الجهاز':'System','فاتح':'Light','داكن':'Dark',
    'العربية':'Arabic','الإنجليزية':'English','احفظ اللغة':'Save language','لغة مساحة الدعم':'Support workspace language',
    'حُفظت اللغة.':'Language saved.','محادثات الدعم':'Support conversations','مراسلات الدعم':'Team correspondence',
    'لا توجد محادثات دعم مستلمة.':'No received support conversations.','لا توجد مراسلات داخلية.':'No team correspondence.',
    'لا توجد مهام مطابقة لهذه الفلاتر.':'No tasks match these filters.','الفلاتر المتقدمة':'Advanced filters',
    'تطبيق الفلاتر':'Apply filters','مسح الفلاتر':'Reset filters','فلاتر نشطة':'Active filters',
    'الكل':'All','بلاغ':'Report','محادثة دعم':'Support conversation','مراجعة إعلان':'Listing review','متابعة':'Follow-up',
    'لا توجد محافظات متاحة الآن.':'No governorates are available.','المحافظة':'Governorate','اعرض الخريطة':'Show map',
    'الرسالة':'Message','أرسل للفريق':'Send to team','المحادثة مؤرشفة.':'This conversation is archived.',
    'لا توجد رسائل بعد.':'No messages yet.','أنت':'You','موظف الدعم':'Support agent',
    'مستحقات المستخدمين غير متاحة لهذا الحساب وفق تفويض الخادم.':'The server has not authorized user receivables for this account.',
  };
  function locale() { try { return localStorage.getItem(key) === 'en' ? 'en' : 'ar'; } catch { return 'ar'; } }
  const t = label => locale() === 'en' ? en[label] ?? label : label;
  const empty = (message, icon = 'inbox') => `<div class="support-empty" role="status">${window.aqIcon(icon,42)}<p>${p.esc(t(message))}</p></div>`;
  const refresh = () => `<button type="button" class="support-refresh" data-admin-refresh aria-label="${p.esc(t('تحديث'))}" title="${p.esc(t('تحديث'))}">${window.aqIcon('restart',20)}</button>`;
  const regionCode = value => {
    const code = String(value ?? '').trim().toUpperCase().replaceAll('-','_');
    return code === 'AMANAT_AL_ASIMAH' ? 'SANAA' : code;
  };
  const regionName = value => String(value ?? '').replace(/[أإاآ]مان[ةه]\s+العاصم[ةه]/g,'صنعاء');
  function account(user) {
    const appearance = document.documentElement.dataset.theme;
    const theme = appearance === 'dark' ? 'داكن' : appearance === 'light' ? 'فاتح' : 'حسب إعداد الجهاز';
    const row = (route,label,icon,value='') => `<a class="support-account-row" href="#${route}" data-view="${route}">${window.aqIcon(icon,22)}<span>${p.esc(t(label))}</span>${value ? '<small>'+p.esc(t(value))+'</small>' : ''}${window.aqIcon('chevron-left',18)}</a>`;
    const email = [user.email,user.contact].find(value=>typeof value==='string' && value.includes('@')) ?? '';
    return `<div class="support-account"><div class="support-account-hero"><h2>${p.esc(t('حسابي'))}</h2></div>
      <section class="support-profile"><span class="support-avatar">${window.aqIcon('user-circle',40)}</span><h3>${p.esc(user.name)}</h3>
      ${email ? `<p>${window.aqIcon('mail',17)}<bdi>${p.esc(email)}</bdi></p>` : ''}</section>
      <section class="support-preferences"><h2>${p.esc(t('الحساب والتفضيلات'))}</h2>
      ${row('account-profile','الملف الشخصي','user-circle')}${row('account-privacy','الأمان والخصوصية','shield')}
      ${row('appearance','المظهر','contrast',theme)}${row('admin-language','اللغة','globe',locale()==='en'?'الإنجليزية':'العربية')}
      ${row('account-alerts','إشعارات العمل','bell')}</section>
      <button type="button" class="support-logout" data-web-action="auth-logout">${window.aqIcon('arrow-left',20)}${p.esc(t('تسجيل الخروج'))}</button>
      <details class="support-secondary"><summary>${p.esc(t('إجراءات أخرى'))}</summary>${row('payments-live','مدفوعاتي','coins')}${row('login','إدارة الجلسة','user-circle')}${row('home','واجهة الموقع','home')}</details>
      <footer><a class="web-link" href="${p.esc(window.AqerApi?.publicPolicyUrl?.('/legal') ?? '/legal')}">${p.esc(t('المعلومات القانونية'))}</a></footer></div>`;
  }
  function messages(items) {
    if (!items.length) return empty('لا توجد رسائل بعد.','mail');
    return `<ol class="support-thread" aria-label="${p.esc(t('الرسائل'))}">${items.map(item=>{
      const mine = item.is_mine === true || String(item.sender_user_id ?? item.sender_id ?? '') === String(auth.accountId());
      return `<li class="support-message${mine?' is-mine':''}"><strong>${p.esc(mine?t('أنت'):p.text(item.sender_name,item.sender?.name,t('موظف الدعم')))}</strong>
        <p>${p.esc(p.text(item.body,item.message))}</p><time datetime="${p.esc(item.created_at ?? '')}">${p.esc(a.prettyDate(item.created_at))}</time></li>`;
    }).join('')}</ol>`;
  }
  a.register('admin-language',{
    title:'اللغة',group:'admin-account',parent:'admin-account',requires:['@support'],
    show:()=>a.section(t('لغة مساحة الدعم'),p.form('support-language',a.select(t('اللغة'),'locale',[['ar','العربية'],['en','English']],locale()),t('احفظ اللغة'))),
    submit(ctx,op,input) {
      if (op!=='support-language') return;
      const value=a.member(input,'locale',['ar','en']);
      try { localStorage.setItem(key,value); } catch { throw p.valueError('تعذّر حفظ اختيار اللغة على هذا الجهاز.'); }
      return {route:'admin-account',message:t('حُفظت اللغة.')};
    },
  });
  window.AqerSupportUI={locale,t,empty,refresh,account,messages,regionCode,regionName};
})();
