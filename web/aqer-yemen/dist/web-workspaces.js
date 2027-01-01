(() => {
  'use strict';

  const views = {
    profile: 'تفضيلات العرض', safety: 'التفضيلات والبيانات', messages: 'الرسائل',
    notifications: 'الإشعارات', support: 'مركز المساعدة', 'support-cases': 'طلباتي لدى الدعم',
    'add-listing': 'أضف مسودة عقار', 'my-listings': 'إعلاناتي ومسوداتي',
    'broker-workspace': 'مساحة عمل الدلال', 'broker-customers': 'إدارة العملاء',
    'broker-availability': 'توفر العقارات', 'broker-finance': 'المستحقات',
    'broker-deals': 'الصفقات', 'broker-activity': 'نشاط الدلال',
    receivables: 'المستحقات والإيصالات', agreements: 'الاتفاقات', rentals: 'عقود الإيجار',
    'support-workspace': 'مساحة عمل الدعم', 'support-team': 'التواصل الداخلي',
    'support-users': 'حسابات الدعم', 'support-log': 'سجل عمل الدعم',
    'support-reports': 'بلاغات العقارات والمجتمع', 'support-decisions': 'قرارات الدعم',
    admin: 'لوحة الإدارة', 'admin-access': 'الأدوار والصلاحيات',
    'admin-settings': 'إعدادات المنصة', 'admin-audit': 'سجل التدقيق',
    'admin-listings': 'مراجعة الإعلانات', 'admin-verifications': 'طلبات التحقق',
    'admin-regions': 'إدارة المناطق', 'admin-decisions': 'قرارات الإدارة',
  };

  // Legacy fixtures remain available for explicit local design review only.
  // A public deployment never presents them as account or operational records.
  const previewEnabled = () => window.AQER_PREVIEW === true
    && ['localhost','127.0.0.1','[::1]'].includes(window.location.hostname);
  const connectedRoutes = Object.freeze({
    messages:'account-inbox', notifications:'account-alerts', support:'help-assistant',
    'support-cases':'help-cases', 'add-listing':'listing-create', 'my-listings':'account-listings',
    'broker-workspace':'broker-live', 'broker-customers':'broker-clients',
    'broker-availability':'broker-stock', 'broker-finance':'broker-dues',
    'broker-deals':'broker-history', 'broker-activity':'broker-history',
    receivables:'account-dues', agreements:'agreements-live', rentals:'rentals-live',
    'support-workspace':'admin-support', 'support-team':'admin-support-messages',
    'support-users':'admin-team', 'support-log':'admin-support-log',
    'support-reports':'admin-reported', 'support-decisions':'admin-decisions',
    'admin-access':'admin-people', 'admin-settings':'admin-platform-settings',
    'admin-verifications':'admin-verification',
    saved:'favorites-account', projects:'live-projects', brokers:'live-brokers',
  });
  const connectedRoute = view => previewEnabled() ? view : connectedRoutes[view] ?? view;
  function unavailablePreview(view) {
    const target = connectedRoutes[view] ?? (view.startsWith('admin') ? 'admin' : 'account');
    return web.page('<section class="web-surface"><h2>سجل معاينة محلي</h2>'
      + web.notice('هذا الرابط يخص بيانات معاينة قديمة، ولا يمثل سجلًا في حسابك. افتح السجلات المرتبطة بالخادم.')
      + web.anchor(target,'افتح سجلات الحساب','primary') + '</section>');
  }

  const workspaces = {
    broker: {
      name: 'مساحة عمل الدلال',
      items: ['broker-workspace', 'broker-customers', 'broker-availability', 'my-listings',
        'broker-deals', 'broker-finance', 'broker-activity', 'agreements', 'rentals'],
    },
    support: {
      name: 'مساحة عمل الدعم',
      items: ['support-workspace', 'support-reports', 'support-decisions', 'support-team', 'support-users', 'support-log'],
    },
    admin: {
      name: 'لوحة الإدارة',
      items: ['admin', 'admin-listings', 'admin-verifications', 'admin-regions',
        'admin-access', 'admin-settings', 'admin-decisions', 'admin-audit'],
    },
  };
  // Titles and numbers in the workspaces are fixtures for this owner's web preview.
  const registers = {
    'broker-customers': [
      ['buy', 'استفسار عن شقة في حدة', 'طلب مفتوح', 'شراء', 'العميل طلب الاطّلاع على مساحة العقار وتفاصيل سعر البيع.'],
      ['rent', 'متابعة فيلا في بيت بوس', 'قيد المتابعة', 'إيجار', 'العميل يرغب في تنسيق الزيارة داخل المحادثة.'],
      ['office', 'مكتب في منطقة السبعين', 'مغلق', 'إيجار', 'أُغلقت المتابعة بعد انتهاء اهتمام العميل.'],
    ],
    'broker-availability': [
      ['villa', 'فيلا بحديقة في بيت بوس', 'تأكيد مطلوب', 'صنعاء', 'راجع توفر العقار قبل مشاركة الإعلان.'],
      ['apartment', 'شقة واسعة في حدة', 'متاح', 'صنعاء', 'تم تأكيد توفر الإعلان في سجل المعاينة.'],
      ['shop', 'محل على شارع تجاري', 'غير متاح', 'صنعاء', 'هذا الإعلان غير متاح حاليًا في سجل المعاينة.'],
    ],
    'broker-deals': [
      ['sale', 'صفقة بيع شقة', 'مؤكدة', 'صنعاء', 'أُكّدت الصفقة بين طرفيها في مثال المعاينة.'],
      ['rent', 'صفقة تأجير مكتب', 'بانتظار التأكيد', 'صنعاء', 'تحتاج الصفقة مراجعة تفاصيل الطرف الآخر.'],
    ],
    'broker-finance': [
      ['due', 'مستحقات صفقة البيع', 'مسجلة', '120,000 ريال يمني', 'مثال على مستحقات مرتبطة بصفقة مؤكدة.'],
      ['receipt', 'إيصال استلام', 'قيد المراجعة', '60,000 ريال يمني', 'مثال لعرض حالة المراجعة المالية.'],
    ],
    'broker-activity': [
      ['view', 'استفسار جديد عن عقار', 'تم', 'الرسائل', 'استفسار من سجل المعاينة لملف الدلال.'],
      ['updated', 'تحديث حالة توفر إعلان', 'تم', 'إعلاناتي', 'تحديث معروض في سجل نشاط الدلال.'],
    ],
    receivables: [
      ['balance', 'رصيد صفقة بيع', 'قيد التسوية', '120,000 ريال يمني', 'المبلغ المعروض مثال لمستحقات صفقة.'],
      ['receipt', 'إيصال دفعة أولى', 'قيد المراجعة', '60,000 ريال يمني', 'التسوية والإيداع الفعليان مرتبطان بحساب المشروع.'],
    ],
    agreements: [
      ['sale', 'اتفاق بيع وحدة سكنية', 'مؤكد', 'بيع', 'تعرض الصفحة حالة الاتفاق والعقار المرتبط به.'],
      ['rent', 'اتفاق إيجار مكتب', 'قيد المراجعة', 'إيجار', 'مثال لاتفاق مرتبط بمحادثة عقارية.'],
    ],
    rentals: [
      ['home', 'عقد إيجار وحدة سكنية', 'نشط', 'إيجار شهري', 'يعرض سجل المعاينة حالة العقد ونوع الإيجار.'],
      ['office', 'عقد إيجار مكتب', 'مسودة', 'إيجار شهري', 'مسودة افتراضية لتوضيح دورة عرض العقود.'],
    ],
    'support-workspace': [
      ['help', 'استفسار حول تعديل مسودة', 'بانتظار المعالجة', 'مساعدة', 'يحتاج الطلب توضيح طريقة تعديل مسودة موجودة.'],
      ['report', 'مراجعة بلاغ عن إعلان', 'قيد المتابعة', 'بلاغ', 'راجع معلومات الإعلان والسبب قبل تسجيل القرار.'],
      ['release', 'مراجعة قرار إيقاف مؤقت', 'مغلق', 'إجراءات', 'يعرض سجل المعاينة حالة الإغلاق وسبب القرار.'],
    ],
    'support-users': [
      ['buyer', 'حساب باحث تجريبي', 'نشط', 'باحث عن عقار', 'يمكن للباحث استخدام ميزات التصفح والتواصل في التطبيق.'],
      ['advertiser', 'حساب معلن تجريبي', 'قيد المراجعة', 'معلن', 'يعرض السجل حالة الحساب المهنية في المثال.'],
    ],
    'support-log': [
      ['captured', 'أُضيف طلب إلى صندوق الدعم', 'تم', 'صندوق الطلبات', 'سجل محلي لحدث في دورة الدعم.'],
      ['closed', 'أُغلق طلب بعد الرد', 'تم', 'طلبات الدعم', 'يرتبط الإغلاق بالطلب وسجل المحادثة.'],
    ],
    'support-reports': [
      ['photo', 'صور إعلان تحتاج مراجعة', 'قيد المراجعة', 'بلاغ عقار', 'يستعرض موظف الدعم معلومات البلاغ ويتحقق من الإعلان.'],
      ['message', 'بلاغ عن محادثة', 'بانتظار المعالجة', 'بلاغ مجتمع', 'عرض الحالة دون إظهار أي محادثة خاصة فعلية.'],
    ],
    'support-decisions': [
      ['listing', 'نتيجة مراجعة إعلان', 'مكتمل', 'مراجعة إعلان', 'يعرض المثال سبب القرار وحالة الإعلان بعد المراجعة.'],
      ['account', 'مراجعة إيقاف مؤقت', 'قيد المتابعة', 'إجراء على الحساب', 'تظهر معلومات القرار داخل سجل العرض التجريبي.'],
      ['hold', 'إيقاف نشر مؤقت', 'قيد المراجعة', 'قيد النشر', 'مثال لشرح سبب التعليق والحالة الحالية.'],
    ],
    'admin-listings': [
      ['draft', 'إعلان شقة للبيع', 'قيد المراجعة', 'صنعاء', 'مثال لإعلان مسجّل في قائمة المراجعة.'],
      ['published', 'إعلان مكتب للإيجار', 'منشور', 'صنعاء', 'مثال لإعلان اجتاز المراجعة.'],
    ],
    'admin-verifications': [
      ['broker', 'طلب تحقق دلال', 'قيد المراجعة', 'حساب مهني', 'التحقق الفعلي يراجع بيانات الحساب من خلال التطبيق والخادم.'],
      ['office', 'طلب تحقق مكتب عقاري', 'مكتمل', 'حساب مهني', 'مثال مكتمل دون مستندات شخصية.'],
    ],
    'admin-regions': [
      ['capital', 'أمانة العاصمة', 'نشطة', 'محافظة', 'تظهر الأمانة منفصلة عن محافظة صنعاء في سجل المناطق.'],
      ['sanaa', 'صنعاء', 'نشطة', 'محافظة', 'معرّف المحافظة محفوظ في بنية المشروع.'],
      ['ibb', 'إب', 'نشطة', 'محافظة', 'تظهر المحافظة ضمن البحث والخريطة.'],
    ],
    'admin-access': [
      ['owner', 'مالك المنصة', 'مفعّل', 'إشراف', 'مراجعة الإعدادات ومتابعة دورة العمل في المثال.'],
      ['manager', 'مدير الدعم', 'مفعّل', 'إدارة الدعم', 'مراجعة مسارات فريق العمل والبلاغات في المثال.'],
      ['agent', 'موظف الدعم', 'مفعّل', 'معالجة الطلبات', 'تتاح الطلبات وفق الصلاحيات الحقيقية من خلال الخادم.'],
    ],
    'admin-settings': [
      ['catalog', 'كتالوج التصفح', 'مفعّل', 'الواجهة', 'تعرض المعاينة بيانات تجريبية للعقارات والمشاريع والدلالين.'],
      ['region', 'اختيار المحافظة', 'مفعّل', 'البحث', 'تتذكر الواجهة المحافظة في نفس المتصفح.'],
    ],
    'admin-decisions': [
      ['temporary', 'قرار إيقاف مؤقت', 'قيد المتابعة', 'سلوك الحساب', 'مثال لقرار يعرض الحالة الحالية دون تغيير أي حساب.'],
      ['publication', 'قرار نشر إعلان', 'مكتمل', 'مراجعة الإعلانات', 'تسجيل نتيجة المراجعة في سجل المعاينة.'],
    ],
    'admin-audit': [
      ['permission', 'مراجعة صلاحية حساب', 'تم', 'الأدوار', 'سجل تدقيق تجريبي لعملية مراجعة.'],
      ['listing', 'مراجعة إعلان منشور', 'تم', 'الإعلانات', 'سجل تدقيق تجريبي لتغيير حالة إعلان.'],
    ],
  };
  const initialThreads = [
    { id: 'listing-1', kind: 'messages', title: 'استفسار عن عقار', messages: [{ body: 'مرحبًا، أقدر أوضح لك تفاصيل الإعلان.', mine: false }] },
    { id: 'support-1', kind: 'support-cases', title: 'تعديل مسودة إعلان', messages: [{ body: 'يمكنك تعديل المسودة من حسابي ثم إعلاناتي ومسوداتي.', mine: false }] },
    { id: 'staff-1', kind: 'support-team', title: 'تنسيق مراجعة البلاغات', messages: [{ body: 'نراجع البلاغات الواردة حسب الحالة والأولوية.', mine: false }] },
  ];
  const initialAlerts = [
    { id: 'welcome', title: 'أهلًا بك في معاينة عقاري', meta: 'الحساب', route: 'directory' },
    { id: 'saved', title: 'تقدر ترجع للعقارات المحفوظة في المفضلة', meta: 'التصفح', route: 'saved' },
    { id: 'support', title: 'مركز المساعدة متاح من المتصفح', meta: 'الدعم', route: 'support' },
  ];
  const tabs = {};
  const number = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const web = window.AqerWeb;
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  let threads, profile, seen;

  function get(key, fallback) {
    try { return JSON.parse(localStorage.getItem(key)) ?? fallback; }
    catch { return fallback; }
  }

  function save(key, value) {
    try { localStorage.setItem(key, JSON.stringify(value)); }
    catch { ui().toast('التخزين غير متاح في هذا المتصفح.'); }
  }

  function init() {
    if (threads) return;
    const storedThreads = previewEnabled() ? get('aqer.web.threads.1', initialThreads) : [];
    threads = Array.isArray(storedThreads) ? storedThreads.filter(item =>
      item && typeof item.id === 'string' && typeof item.title === 'string' && Array.isArray(item.messages)) : initialThreads;
    const storedProfile = get('aqer.web.profile.1', {});
    profile = storedProfile && typeof storedProfile === 'object' ? storedProfile : {};
    const storedSeen = get('aqer.web.seen.1', []);
    seen = new Set(Array.isArray(storedSeen) ? storedSeen : []);
    document.body.classList.toggle('web-large-text', profile.textSize === 'large');
  }

  function row(label, meta, status, route, isDetail = false) {
    const data = isDetail ? 'data-web-detail' : 'data-view';
    return `<a class="web-row" href="#${esc(route)}" ${data}="${esc(route)}">
      <span class="web-row-title"><strong>${esc(label)}</strong><small>${esc(meta)}</small></span>
      ${status ? `<span class="web-pill">${esc(status)}</span>` : ''}
    </a>`;
  }

  function profileBody() {
    return web.page(`<div class="web-surface web-article">
      <form class="form-stack" data-web-form="profile">
        ${previewEnabled() ? `<label>اسم المعاينة<input name="name" maxlength="65" autocomplete="off" value="${esc(profile.name)}"></label>` : ''}
        ${ui().select('المحافظة المفضلة', 'city', ui().cityOptions, profile.city || '')}
        ${ui().select('حجم الخط', 'textSize', [['normal', 'عادي'], ['large', 'كبير']], profile.textSize || 'normal')}
        <div class="web-actions"><button type="submit" class="primary">احفظ التفضيلات</button>${web.anchor('account','حسابي','secondary')}</div>
      </form>
    </div>`, 'تُحفظ تفضيلات العرض في هذا المتصفح. لتعديل بيانات حسابك افتح الملف الشخصي.');
  }

  function safetyBody() {
    return web.page(`<div class="web-surface web-article">
      <div><h2>البيانات على هذا المتصفح</h2><p>تفضيلات العرض وسجل المشاهدة والمقارنة وروابط البحوث القديمة محلية في هذا المتصفح. البحوث المحفوظة والمفضلة والرسائل والإشعارات المعروضة مرتبطة بحسابك على الخادم.</p></div>
      <div><h2>حسابك</h2><p>تخضع بيانات الحساب والمستندات لصلاحيات الخادم. لا تُرسل الرسائل أو طلبات الدعم إلا من صفحات الحساب المتصلة.</p>${web.anchor('account-privacy','أمان الحساب','web-link')}</div>
      <div class="web-actions">${web.anchor('profile', 'تفضيلات العرض', 'primary')}${web.anchor('privacy', 'الخصوصية والبيانات', 'secondary')}</div>
    </div>`);
  }

  function alerts() {
    const rows = initialAlerts.map(item => `<div class="web-row">
      <span class="web-row-title"><strong>${esc(item.title)}</strong><small>${esc(item.meta)}</small></span>
      <span class="web-actions">${web.anchor(item.route, 'عرض')}${seen.has(item.id) ? '<span class="web-pill">مقروء</span>'
        : `<button type="button" class="filter-toggle" data-web-action="read/${item.id}">علّم كمقروء</button>`}</span>
    </div>`).join('');
    return web.page(`<div class="web-page-section"><div class="web-intro-group"><p>${number.format(initialAlerts.filter(item => !seen.has(item.id)).length)} غير مقروء</p>
      <button type="button" class="secondary" data-web-action="read-all">علّم الكل كمقروء</button></div><div class="web-rows">${rows}</div></div>`);
  }

  function threadList(kind) {
    const rows = threads.filter(thread => thread.kind === kind).map(thread =>
      row(thread.title, thread.messages.at(-1)?.body?.slice(0, 90) || 'محادثة تجريبية', '', 'thread/' + thread.id, true)).join('');
    const add = kind === 'support-cases' ? web.anchor('support', 'افتح طلبًا تجريبيًا', 'primary') : '';
    return web.page(`${kind === 'support-team' ? workspaceNav('support', kind) : ''}<div class="web-page-section"><div class="web-actions">${add}</div>
      <div class="web-rows">${rows || web.notice('لا توجد محادثات تجريبية في هذه القائمة.')}</div>
    </div>`, 'تُحفظ الرسائل التجريبية في هذا المتصفح.');
  }

  function threadDetail(id) {
    init();
    const found = threads.find(thread => thread.id === id);
    if (!found) return null;
    return [found.title, web.page(`<div class="web-chat" aria-label="محادثة المعاينة">${web.notice('محادثة محلية للمعاينة.')}
      <div class="web-surface web-chat-body" aria-live="polite">
        ${found.messages.map(message => `<p class="web-message ${message.mine ? 'mine' : ''}"><strong>${message.mine ? 'أنت' : 'مثال للرد'}</strong>${esc(message.body)}</p>`).join('')}
      </div>
      <form class="form-stack web-surface" data-web-form="thread/${esc(found.id)}">
        <label>رسالة تجريبية<textarea name="body" rows="2" required maxlength="750"></textarea></label>
        <div class="web-actions"><button type="submit" class="primary">احفظ الرسالة في المعاينة</button>${web.anchor(found.kind, 'رجوع للقائمة', 'secondary')}
          <a class="web-link" href="#thread-info/${esc(found.id)}" data-web-detail="thread-info/${esc(found.id)}">بيانات المحادثة</a></div>
      </form>
    </div>`)];
  }

  function support() {
    return web.page(`<div class="web-split">
      <form class="form-stack web-surface" data-web-form="support">
        <h2>طلب دعم تجريبي</h2>
        ${ui().select('الموضوع', 'topic', [['إعلانات', 'الإعلانات'], ['بحث', 'البحث والتصفح'], ['حساب', 'الحساب'], ['آخر', 'موضوع آخر']], 'إعلانات')}
        <label>عنوان الطلب<input name="title" required maxlength="80" placeholder="مثلاً: تعديل مسودة عقار"></label>
        <label>التفاصيل<textarea name="body" rows="4" maxlength="950" required></textarea></label>
        <button type="submit" class="primary">افتح الطلب في المعاينة</button>
      </form>
      <section class="web-surface"><h2>متابعة الطلب</h2><p>تُحفظ تجربة الدعم ومحادثاتها في المتصفح الحالي.</p>
        ${web.anchor('support-cases','عرض طلبات المعاينة','secondary')}${web.anchor('faq','الأسئلة الشائعة')}</section>
    </div>`);
  }

  function drafts(view) {
    if (view === 'add-listing') return web.page(`<div class="web-surface web-article"><h2>جهّز مسودة إعلان</h2>
      <p>أضف عنوان العقار ونوعه والمحافظة والسعر. تقدر ترجع للمسودة وتعدّلها من نفس الجهاز.</p>
      <div class="web-actions"><button type="button" class="primary" data-new-draft>ابدأ مسودة جديدة</button>${web.anchor('my-listings','إعلاناتي ومسوداتي','secondary')}</div>
    </div>`);
    const saved = window.AqerPanels.allDrafts();
    return web.page(`<div class="web-page-section"><div class="web-actions">
      <button type="button" class="primary" data-new-draft>أضف مسودة</button><button type="button" class="secondary" data-drafts>إدارة المسودات</button>
      </div><div class="web-rows">${saved.length ? saved.map(item => `<button type="button" class="web-row" data-edit-draft="${esc(item.id)}">
      <span class="web-row-title"><strong>${esc(item.title)}</strong><small>${esc(item.city)}، ${esc(item.purpose)}</small></span><span class="web-pill">مسودة</span>
      </button>`).join('') : web.notice('تظهر المسودات بعد حفظ أول إعلان.')}</div></div>`, 'المسودات تُحفظ في المتصفح الحالي.');
  }

  function workspaceNav(group, view) {
    return `<nav class="workspace-nav" aria-label="${workspaces[group].name}">
      ${workspaces[group].items.map(item => `<a href="#${item}" data-view="${item}" ${item === view ? 'aria-current="page"' : ''}>${views[item]}</a>`).join('')}
    </nav>`;
  }

  function workspaceHome(view, group) {
    const selected = workspaces[group];
    const links = selected.items.filter(route => route !== view).map(route => web.card(route, views[route],
      registers[route] ? `${number.format(registers[route].length)} سجلات تجريبية` : 'فتح الصفحة', group === 'broker' ? 'house' : 'inbox')).join('');
    const leader = group === 'broker' ? 'broker-customers' : group === 'support' ? 'support-workspace' : 'admin-listings';
    const total = registers[leader].length;
    return web.page(`${workspaceNav(group,view)}
      <div class="web-page-section"><div class="web-stat-grid">${web.stat('السجلات الأساسية', number.format(total))}
        ${web.stat('الصفحات المرتبطة', number.format(selected.items.length - 1))}</div></div>
      <div class="web-cards">${links}</div>`, 'مساحة معاينة بسجلات افتراضية.', 'data-workspace');
  }

  function registry(view, group) {
    const data = registers[view];
    const states = [['', 'كل الحالات'], ...[...new Set(data.map(row => row[2]))].map(state => [state, state])];
    const active = tabs[view] || '';
    const rows = data.filter(row => !active || row[2] === active);
    const filter = `<form class="explore-filters" data-web-form="register/${view}">
      ${ui().select('الحالة', 'status', states, active)}<button type="submit" class="primary">عرض</button>
    </form>`;
    const table = `<div class="web-table-wrap"><table class="web-table">
      <thead><tr><th scope="col">السجل</th><th scope="col">البيانات</th><th scope="col">الحالة</th></tr></thead>
      <tbody>${rows.map(([id, title, state, meta]) => `<tr><td><a class="web-link" href="#record/${view}/${id}" data-web-detail="record/${view}/${id}">${esc(title)}</a></td>
        <td>${esc(meta)}</td><td><span class="web-pill">${esc(state)}</span></td></tr>`).join('')}</tbody>
    </table></div>`;
    return web.page(`${group ? workspaceNav(group,view) : ''}<div class="web-surface">
      ${filter}${rows.length ? table : web.notice('لا توجد سجلات مطابقة.')}
    </div>`, 'السجلات المعروضة للتجربة.', group ? 'data-workspace' : '');
  }

  function recordDetail(view, id) {
    const record = registers[view]?.find(row => row[0] === id);
    if (!record) return null;
    const [, title, state, meta, body] = record;
    return [title, web.page(`<article class="web-surface web-article">
      <div class="web-actions"><span class="web-pill">${esc(state)}</span><span class="web-meta">${esc(meta)}</span></div>
      <p>${esc(body)}</p><div class="web-actions">${web.anchor(view, views[view], 'secondary')}</div>
    </article>`, 'سجل تجريبي من معاينة الموقع.')];
  }

  function threadInfo(id) {
    init();
    const found = threads.find(thread => thread.id === id);
    if (!found) return null;
    return ['بيانات المحادثة', web.page(`<section class="web-surface web-article">
      <h2>${esc(found.title)}</h2><p>${esc(views[found.kind])} · ${number.format(found.messages.length)} رسالة محفوظة</p>
      <a class="web-link" href="#thread/${esc(id)}" data-web-detail="thread/${esc(id)}">ارجع إلى المحادثة</a></section>` )];
  }

  function render(view) {
    init();
    if (view === 'profile') return profileBody();
    if (view === 'safety') return safetyBody();
    if (!previewEnabled() && Object.hasOwn(views,view)) {
      const target = connectedRoute(view);
      return target !== view ? window.AqerPlatform.render(target) : unavailablePreview(view);
    }
    if (view === 'notifications') return alerts();
    if (view === 'support') return support();
    if (view === 'messages' || view === 'support-cases' || view === 'support-team') return threadList(view);
    if (view === 'add-listing' || view === 'my-listings') return drafts(view);
    if (view === 'broker-workspace') return workspaceHome(view, 'broker');
    if (view === 'admin') return workspaceHome(view, 'admin');
    if (!Object.hasOwn(registers, view)) return null;
    const group = Object.keys(workspaces).find(key => workspaces[key].items.includes(view));
    return registry(view, group);
  }

  function detail(route) {
    const [kind, view, id] = route.split('/');
    if (!previewEnabled() && ['thread','thread-info','record'].includes(kind)) {
      return ['سجل معاينة سابق',unavailablePreview(kind === 'record' ? view : 'messages')];
    }
    if (kind === 'thread') return threadDetail(view);
    if (kind === 'thread-info') return threadInfo(view);
    if (kind === 'record') return recordDetail(view, id);
    return null;
  }

  function submit(action, values) {
    init();
    const [kind, target] = action.split('/');
    if (kind === 'profile') {
      profile = { ...(previewEnabled() ? {name:String(values.name ?? '').trim()} : {}), city: values.city, textSize: values.textSize };
      save('aqer.web.profile.1', profile);
      document.body.classList.toggle('web-large-text', profile.textSize === 'large');
      ui().toast('حُفظت تفضيلات المتصفح.');
      return true;
    }
    if (!previewEnabled()) return false;
    if (kind === 'register') { tabs[target] = values.status; return true; }
    if (kind === 'support') {
      const title = values.title.trim(), body = values.body.trim();
      if (!title || !body) return true;
      const id = window.crypto.randomUUID();
      threads.unshift({ id, title, kind: 'support-cases', messages: [{ body: values.topic + ': ' + body, mine: true }] });
      save('aqer.web.threads.1', threads);
      return 'thread/' + id;
    }
    if (kind === 'thread') {
      const thread = threads.find(item => item.id === target);
      if (!thread || !values.body.trim()) return true;
      thread.messages.push({ body: values.body.trim(), mine: true });
      save('aqer.web.threads.1', threads);
      return true;
    }
    return false;
  }

  function action(value) {
    if (!previewEnabled()) return false;
    init();
    if (value === 'read-all') initialAlerts.forEach(item => seen.add(item.id));
    else if (value.startsWith('read/')) seen.add(value.slice(5));
    else return false;
    save('aqer.web.seen.1', [...seen]);
    return true;
  }

  window.AqerWorkspace = { views, init, render, detail, submit, action, previewEnabled, connectedRoute, connectedRoutes };
})();
