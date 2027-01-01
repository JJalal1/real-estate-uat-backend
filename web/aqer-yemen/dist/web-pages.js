(() => {
  'use strict';

  const views = {
    directory: 'كل صفحات الموقع', cities: 'عقارات حسب المحافظة', guides: 'الدليل العقاري',
    about: 'عن عقاري', faq: 'الأسئلة الشائعة', privacy: 'الخصوصية والبيانات',
    'site-use': 'استخدام الموقع', contact: 'تواصل معنا', services: 'الخدمات العقارية',
    market: 'مؤشرات الأسعار', compare: 'مقارنة العقارات', 'become-broker': 'التعريف بالدلال والمكتب العقاري',
    'server-catalog': 'الإعلانات المنشورة',
  };
  const groups = [
    ['تصفّح العقارات', ['search', 'server-catalog', 'categories', 'cities', 'map', 'nearby', 'latest', 'spotlight', 'projects', 'live-projects', 'brokers', 'live-brokers']],
    ['القوائم الشخصية', ['login', 'register', 'recover-account', 'account-profile', 'verify-phone', 'verify-email', 'account-verification',
      'account-privacy', 'saved', 'favorites-account', 'saved-searches', 'browser-searches', 'recent', 'compare', 'account', 'profile', 'safety', 'appearance',
      'messages', 'account-inbox', 'notifications', 'account-alerts', 'notification-preferences', 'property-journey']],
    ['الخدمات والدعم', ['services', 'add-listing', 'listing-create', 'my-listings', 'account-listings', 'account-drafts', 'market', 'support', 'support-cases',
      'help-assistant', 'help-cases', 'become-broker', 'broker-verification']],
    ['مساحات العمل', ['work-center', 'payments-live', 'broker-workspace', 'support-workspace', 'admin', 'agreements', 'rentals', 'receivables']],
    ['الموقع والدليل', ['guides', 'faq', 'about', 'contact', 'privacy', 'site-use']],
  ];
  const articles = [
    {
      id: 'compare-homes', title: 'كيف تقارن بين عقارين؟', category: 'الشراء والإيجار',
      photo: 'assets/photos/apartment.jpg',
      summary: 'قارن تكلفة العقار ومساحته وموقعه، ثم حدّد أي المواصفات أهم لك.',
      sections: [
        ['ابدأ بالعقارات المتشابهة', 'اختر عقارين من النوع نفسه وفي منطقة متقاربة. فرق السعر وحده ما يكفي إذا كانت المساحة أو حالة العقار مختلفة.'],
        ['راجع السعر والمساحة', 'في عروض الإيجار قارن الأسعار لنفس المدة. في عروض البيع احسب السعر للمتر وقارنه بالمواصفات والمرافق.'],
        ['راجع الموقع والمواصفات', 'تصفّح صور العقار واقرأ الوصف قبل التواصل مع المعلن. استخدم جدول المقارنة للاطلاع على السعر والمساحة والغرف جنبًا إلى جنب.'],
      ],
      action: ['compare', 'افتح المقارنة'],
    },
    {
      id: 'search-neighborhoods', title: 'ابحث في المحافظة والحي', category: 'الخريطة والبحث',
      photo: 'assets/photos/sanaa-house.webp',
      summary: 'ابدأ بالمحافظة ثم استخدم الخريطة للانتقال بين الأحياء.',
      sections: [
        ['اختر محافظة أو اكتب حيًا', 'يمكنك الجمع بين المحافظة ونوع العقار والغرض والسعر. إذا كانت النتائج قليلة، جرّب إزالة فلتر واحد.'],
        ['انتقل إلى الخريطة', 'تعرض الخريطة الإعلانات المنشورة ذات الموقع المتاح. افتح علامة ثم اختر العقار من القائمة؛ الموقع العام تقريبي.'],
        ['احفظ ما تريد مراجعته', 'تُحفظ المفضلة في حسابك. سجل المشاهدة محلي في هذا المتصفح؛ افتح الإعلان للتحقق من أحدث حالته.'],
      ],
      action: ['map', 'افتح خريطة العقارات'],
    },
    {
      id: 'prepare-listing', title: 'جهّز إعلان عقارك', category: 'للملاك والدلالين',
      photo: 'assets/photos/villa.jpg',
      summary: 'رتّب السعر والمساحة والحي ووصف العقار قبل تجهيز الإعلان.',
      sections: [
        ['اكتب عنوانًا واضحًا', 'اذكر نوع العقار والحي والغرض. أضف في الوصف ما يحتاجه الباحث مثل المساحة وحالة البناء والمرافق.'],
        ['حدّد السعر والعملة', 'ميّز بين سعر البيع والإيجار الشهري. اذكر العملة ووحدة المساحة عند استخدام المقارنة.'],
        ['راجع المسودة', 'سجّل الدخول لإضافة إعلان أو استكمال مسودات حسابك. راجع الحقول والصور قبل إرسال الإعلان للمراجعة وفق قواعد المشروع.'],
      ],
      action: ['add-listing', 'جهّز مسودة عقار'],
    },
  ];
  const faqs = [
    ['كيف أبحث عن العقارات؟', 'افتح جميع العقارات، واختر المحافظة ونوع العقار والبيع أو الإيجار. تتيح التصفية المتقدمة إدخال نطاق السعر وعدد الغرف.'],
    ['كيف تظهر العقارات على الخريطة؟', 'تعرض الخريطة مواقع عامة تقريبية للإعلانات المنشورة ذات الإحداثيات المتاحة. اضغط على العلامة لعرض التفاصيل.'],
    ['كيف أقارن عقارين؟', 'اضغط «أضف للمقارنة» على عقارين، ثم افتح المقارنة من الشريط الذي يظهر أو من صفحة المقارنة.'],
    ['أين تذهب المفضلة ومسودات الإعلانات؟', 'المفضلة والمسودات مرتبطة بحسابك. افتح حسابي بعد تسجيل الدخول للوصول إليها. سجل المشاهدة والمقارنة وتفضيلات العرض محفوظة في هذا المتصفح.'],
    ['كيف أستخدم صفحات الحساب والدعم؟', 'سجّل الدخول ثم افتح الرسائل أو الإشعارات أو مركز المساعدة. تعرض الصفحات بيانات حسابك وفق الصلاحيات التي يسمح بها الخادم.'],
  ];
  const marketFilters = { city: '', type: '', purpose: 'بيع' };
  const number = new Intl.NumberFormat('ar-YE-u-nu-latn');
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  const icon = (name, size = 20) => window.aqIcon(name, size);
  const previewEnabled = () => window.AqerWorkspace?.previewEnabled() === true;

  function anchor(view, label, className = 'web-link') {
    view = window.AqerWorkspace?.connectedRoute(view) ?? view;
    return `<a class="${className}" href="#${esc(view)}" data-view="${esc(view)}">${esc(label)}</a>`;
  }

  function card(view, title, description, symbol) {
    return `<a class="web-card" href="#${esc(view)}" data-view="${esc(view)}">
      <span class="web-card-icon">${icon(symbol)}</span>
      <strong>${esc(title)}</strong><small>${esc(description)}</small>
    </a>`;
  }

  function page(content, intro = '', attributes = '') {
    return `<section class="web-page" ${attributes}>${intro ? `<p class="web-page-intro">${esc(intro)}</p>` : ''}${content}</section>`;
  }

  function stat(label, value) {
    return `<div class="web-stat"><strong>${esc(value)}</strong><small>${esc(label)}</small></div>`;
  }

  function notice(value) {
    return `<p class="web-status">${esc(value)}</p>`;
  }

  function directory() {
    const layout = groups.map(([heading, entries]) => `<details class="web-surface directory-group"><summary>${heading}</summary>
      <div>${[...new Set(entries.filter(view=>!['admin','support-workspace'].includes(view) && (previewEnabled() || view !== 'market'))
        .map(view=>window.AqerWorkspace?.connectedRoute(view) ?? view))].map(view => anchor(view, ui().title(view))).join('')}
      ${heading === 'مساحات العمل' ? window.AqerAdmin?.entry('web-link') ?? '' : ''}</div>
    </details>`).join('');
    return page(`<div class="web-directory">${layout}</div>`);
  }

  function cities() {
    const listings = ui().all();
    return page(`<div class="web-cards">${ui().cities.map(city => {
      const count = previewEnabled() ? listings.filter(item => item.city === city).length : null;
      return `<a href="#search" class="web-card" data-search-city="${esc(city)}">
        <span class="web-card-icon">${icon('pin')}</span><strong>${esc(city)}</strong><small>${count === null ? 'تصفّح الإعلانات المنشورة' : number.format(count) + ' في كتالوج المعاينة'}</small>
      </a>`;
    }).join('')}</div>`, 'اختر المحافظة لفتح البحث بالعقارات فيها.');
  }

  function guides() {
    return page(`<div class="web-cards">${articles.map(entry => `<a class="web-card" href="#guide/${entry.id}" data-web-detail="guide/${entry.id}">
      <img class="web-card-picture" src="${entry.photo}" alt="" width="310" height="142" loading="lazy">
      <small>${entry.category}</small><strong>${entry.title}</strong><span>${entry.summary}</span>
    </a>`).join('')}</div>`);
  }

  function guide(id) {
    const entry = articles.find(article => article.id === id);
    if (!entry) return null;
    return [entry.title, page(`<article class="web-surface web-article">
      <img class="web-article-cover" src="${entry.photo}" alt="" width="690" height="280">
      <p class="web-page-intro">${entry.summary}</p>
      ${entry.sections.map(([heading, body]) => `<section><h2>${heading}</h2><p>${body}</p></section>`).join('')}
      <div class="web-actions">${anchor(...entry.action, 'primary')}${anchor('guides', 'الدليل العقاري', 'secondary')}</div>
    </article>`)];
  }

  function services() {
    return page(`<div class="web-cards">
      ${card('add-listing', 'أضف عقارًا', 'جهّز مسودة بعنوان وسعر ومواصفات.', 'plus')}
      ${card('account-listings', 'إعلاناتي', 'راجع إعلانات الحساب وحالتها.', 'house')}
      ${card('account-drafts', 'مسوداتي', 'استكمل المسودات المحفوظة في حسابك.', 'edit')}
      ${card('help-assistant', 'مركز المساعدة', 'اطلع على المساعدة وتابع طلب الدعم في حسابك.', 'inbox')}
      ${previewEnabled() ? card('market', 'مؤشرات المعاينة', 'أمثلة محلية لا تمثل السوق.', 'coins') : ''}
      ${card('guides', 'الدليل العقاري', 'كيف تبحث وتقارن وتجهّز الإعلان.', 'bookmark')}
      ${card('become-broker', 'الدلالون والمكاتب', 'تعرف على الحساب المهني ودليل الدلالين.', 'building')}
    </div>`);
  }

  function market() {
    if (!previewEnabled()) return page('<section class="web-surface"><h2>مؤشرات الأسعار</h2>'
      + notice('هذه الوظيفة غير متاحة في الموقع. يمكنك تصفّح أسعار الإعلانات كما أدخلها أصحابها.')
      + anchor('server-catalog','تصفّح الإعلانات','primary') + '</section>');
    const selected = marketFilters;
    const rows = ui().all().filter(item => (!selected.city || selected.city === item.city) &&
      (!selected.type || selected.type === item.type) && selected.purpose === item.purpose);
    const sorted = rows.map(item => item.price).sort((a, b) => a - b);
    const pivot = Math.floor(sorted.length / 2);
    const median = sorted.length % 2 ? sorted[pivot] : (sorted[pivot - 1] + sorted[pivot]) / 2;
    const money = value => `${number.format(value)} ريال`;
    const selection = `<form class="explore-filters" data-web-form="market">
      ${ui().select('المحافظة', 'city', ui().cityOptions, selected.city)}
      ${ui().select('نوع العقار', 'type', ui().typeOptions, selected.type)}
      ${ui().select('الغرض', 'purpose', [['بيع', 'للبيع'], ['إيجار', 'للإيجار']], selected.purpose)}
      <button type="submit" class="primary">عرض المؤشرات</button>
    </form>`;
    return page(`<div class="web-surface">${selection}
      ${rows.length >= 3 ? `<div class="web-stat-grid">${stat('عدد الإعلانات', number.format(rows.length))}
        ${stat('السعر الوسيط', money(median))}${stat('أقل سعر', money(sorted[0]))}${stat('أعلى سعر', money(sorted.at(-1)))}</div>`
        : notice(`عدد الإعلانات المطابقة ${number.format(rows.length)}. اختر نطاقًا أوسع لعرض المؤشرات.`)}
      ${rows.length ? `<div class="web-rows">${rows.map(window.AqerExplore.listingLink).join('')}</div>` : ''}
    </div>`, 'المؤشرات محسوبة من كتالوج المعاينة وتعرض الإيجار شهريًا عند اختياره.');
  }

  function compareView() {
    const rows = ui().compared();
    return page(`<div class="web-page-section">
      <div class="aq-comparison-toolbar">
        <button class="secondary" type="button" data-web-action="live-compare-refresh">${icon('restart', 18)}تحديث البيانات</button>
      </div>
      ${window.AqerLive.comparison()}
      <p class="web-meta aq-comparison-note">اختيارات المقارنة محفوظة في هذا المتصفح.</p>
      ${previewEnabled() ? `<section class="web-surface"><h2>كتالوج المعاينة</h2>
        ${rows.length ? `<div class="web-rows">${rows.map(window.AqerExplore.listingLink).join('')}</div>` : '<p>اختر عقارين من بطاقاتهما، ثم افتح جدول المقارنة.</p>'}
        <div class="web-actions"><button type="button" class="primary" data-open-compare ${rows.length < 2 ? 'disabled' : ''}>افتح جدول المقارنة</button>
        ${anchor('search', 'تصفّح كتالوج المعاينة', 'secondary')}</div>
      </section>` : ''}</div>`, '', 'data-aq-comparison-page');
  }

  const information = {
    about: ['عقاري', 'موقع عربي لتصفّح العقارات والمشاريع والدلالين في اليمن، مبني على اتجاه وتصميم تجربة عقاري.', 'يمكنك البحث، وتصفح الخريطة، ومراجعة التفاصيل والمفضلة على الهاتف أو الكمبيوتر.'],
    faq: ['الأسئلة الشائعة'],
    privacy: ['الخصوصية والبيانات', 'يمكنك إدارة بيانات المتصفح من إعدادات الخصوصية. تشرح الوثائق المعتمدة استخدام البيانات وطرق طلب الوصول إليها أو حذفها.'],
    'site-use': ['استخدام الموقع', 'تعرض صفحات السوق إعلانات الخادم المنشورة، وتعرض صفحات الحساب السجلات المسموحة لحسابك. لا تحل بيانات المعاينة محل نتائج الخادم عند تعذر الاتصال.', 'المعاينة القديمة مخصصة لاختبار التصميم محليًا وتحتاج تفعيلًا صريحًا. مؤشرات الأسعار وتقدير القيمة غير متاحين في الموقع.'],
    contact: ['تواصل معنا', 'افتح مركز المساعدة للاطّلاع على الأسئلة أو إرسال طلب عبر حسابك.'],
    'become-broker': ['الدلال أو المكتب العقاري', 'يوضح الدليل كيف يظهر الملف العام للدلال ومناطق العمل والعقارات المختارة. التحقق من الهوية المهنية يتم عبر التطبيق.', 'تستطيع هنا تصفّح ملفات الدلالين وتجهيز مسودات الإعلان.'],
  };

  function info(view) {
    if (view === 'faq') return page(`<div class="web-rows">${faqs.map(([question, answer]) => `<details class="web-faq"><summary>${question}</summary><p>${answer}</p></details>`).join('')}</div>`);
    const [title, ...paragraphs] = information[view];
    const action = {
      contact: ['support', 'افتح مركز المساعدة'],
      'become-broker': ['brokers', 'افتح دليل الدلالين'],
      about: ['search', 'تصفّح العقارات'],
      privacy: ['safety', 'خيارات بيانات المتصفح'],
      'site-use': ['directory', 'كل صفحات الموقع'],
    }[view];
    return page(`<article class="web-surface web-article"><h2>${title}</h2>${paragraphs.map(text => `<p>${text}</p>`).join('')}
      <div class="web-actions">${anchor(...action, 'primary')}${publicPolicyLinks(view)}</div></article>`);
  }

  function publicPolicyLinks(view) {
    const api = window.AqerApi;
    if (!api?.publicPolicyUrl) return '';
    const section = {privacy:'privacy','site-use':'terms',contact:'support',about:'about'}[view];
    const catalog = section ? '/legal#' + section : '/legal';
    const policies = api.publicPolicyUrl(catalog), deletion = api.publicPolicyUrl('/account-deletion');
    return policies && deletion ? `<a class="secondary" href="${policies}" target="_blank" rel="noopener">السياسات المعتمدة</a>
      <a class="secondary" href="${deletion}" target="_blank" rel="noopener">حذف الحساب والبيانات</a>` : '';
  }

  function financialDisclosureLink() {
    const url = window.AqerApi?.publicPolicyUrl?.('/legal#financial');
    return url ? `<a class="secondary" href="${url}" target="_blank" rel="noopener">الإفصاحات المالية</a>` : '';
  }

  function render(view) {
    if (view === 'directory') return directory();
    if (view === 'cities') return cities();
    if (view === 'guides') return guides();
    if (view === 'services') return services();
    if (view === 'market') return market();
    if (view === 'compare') return compareView();
    if (Object.hasOwn(information, view)) return info(view);
    return null;
  }

  function submit(action, values) {
    if (action !== 'market') return false;
    Object.assign(marketFilters, values);
    return true;
  }

  window.AqerWeb = { views, render, guide, submit, anchor, card, page, stat, notice, publicPolicyLinks, financialDisclosureLink };
})();
