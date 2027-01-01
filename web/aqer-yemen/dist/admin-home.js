(() => {
  'use strict';
  const a = window.AqerAdmin, p = window.AqerPlatform, auth = window.AqerAuth, web = window.AqerWeb;
  const { register, collection, section, cards, stats, table, list, caption, prettyDate, routeLink, select, actions } = a;
  const { esc, form, button, text, id, plain, valueError } = p;
  const exec = a.executivePath, support = a.rootPath;
  const periods = [['day','اليوم'],['7d','آخر 7 أيام'],['30d','آخر 30 يومًا']];
  const groups = [
    ['مراجعات المنصة',[
      ['admin-listings','الإعلانات والمراجعة','قائمة الطلبات والصور والمستندات والقرار'],
      ['admin-verification','توثيق أنواع الحسابات','طلبات المالك والدلال والمكتب'],
      ['admin-broker-verification','توثيق الدلالين','التحقق المهني والمستندات'],
      ['admin-publication-blocks','قيود نشر الإعلانات'],
      ['admin-content-moderation','الرقابة على المحتوى'],
    ]],
    ['الحسابات والإدارة',[
      ['admin-people','الحسابات والأدوار','الحالة والصلاحيات المباشرة'],
      ['admin-restrictions','الحسابات المقيّدة','القيود والسجل ورفع القيد'],
      ['admin-decisions','حالات محالة من الدعم'],
      ['admin-audit','سجل النشاط الإداري'],
    ]],
    ['المنصة والتقارير',[
      ['admin-infrastructure','الخدمات والتكاليف','البنية المشغلة للمنصة والمزودون والفواتير'],
      ['admin-regions','الخريطة والمناطق'],['admin-platform-settings','إعدادات المنصة'],
      ['admin-reports','التقارير'],['admin-journey','رحلة العقار'],
      ['admin-service-offers','الخدمات'],['admin-service-orders','طلبات الخدمات والمدفوعات'],
    ]],
    ['الدعم والبلاغات',[
      ['admin-support','مركز الدعم'],['admin-inbox','وارد الدعم'],['admin-reported','البلاغات'],
      ['admin-support-messages','الرسائل'],['admin-team','فريق الدعم'],['admin-support-log','سجل عمل الدعم'],
    ]],
  ];

  const periodsForm = (current,governorates = []) => form('period',select('الفترة','period',periods,current.period)
    + (governorates.length ? select('المحافظة','governorate_id',[['','كل المحافظات'],...governorates.filter(item=>id(item.id)).map(item=>[id(item.id),caption(item)])],current.governorate_id) : ''),
    'عرض النتائج');
  const periodConfig = { defaults:{period:'day'},filterKeys:['period','governorate_id'] };
  const getPeriod = ctx => a.pages(ctx,periodConfig);
  const periodQuery = current => new URLSearchParams({period:current.period,
    ...(id(current.governorate_id) ? {governorate_id:id(current.governorate_id)} : {})});
  const periodSubmit = (ctx,op,input) => {
    if (op !== 'period') return;
    a.member(input,'period',periods.map(([key])=>key));
    return a.fillQuery(ctx,input,periodConfig);
  };

  const activityLabels = [
    ['created','حسابات جديدة'],['registered','حسابات مسجّلة'],['active_users','المستخدمون النشطون'],
    ['received','مهام مستلمة'],['completed','المهام المنجزة'],['overdue','الحالات المتأخرة'],
    ['escalated','الحالات المصعدة'],['published','الإعلانات المنشورة'],['views','مشاهدات'],
    ['messages','محادثات'],['contact_calls','اتصالات'],['searches','عمليات بحث'],['deals','الصفقات'],
    ['signed_up','إنشاء حساب'],['initiated','بداية الرحلة'],['search','البحث'],['open_listing','فتح إعلان'],
    ['detail_views','مشاهدة العقار'],['viewed','مشاهدة العقار'],['favorited','الحفظ في المفضلة'],
    ['contacted','التواصل'],['phone_reveal','عرض رقم الهاتف'],['direct_thread','فتح محادثة'],
    ['agreed','اتفاقات'],['agreements','الاتفاقات'],['accepted','الاتفاقات المقبولة'],['completed_deals','الصفقات المكتملة'],
    ['conversations','المحادثات'],['viewings','المعاينات المسجلة'],['rental_contracts','عقود الإيجار'],
  ];
  function labeledMetrics(source,labels=activityLabels) {
    if (!source || typeof source !== 'object' || Array.isArray(source)) return [];
    return labels.map(([key,label])=>[label,typeof source[key] === 'number' || typeof source[key] === 'string' ? source[key] : undefined]);
  }
  const marketRecords = [['المحافظة',item=>text(item.governorate_name,item.name_ar,item.name)],['البيع',item=>text(item.sale,item.sales,item.sale_count)],
    ['الإيجار',item=>text(item.rent,item.rentals,item.rent_count)],['الإجمالي',item=>text(item.total,item.count)]];
  const issuer = item => text(item.reference,item.subject,item.title,item.property_title,'سجل');
  function financeTotals(value) {
    if (typeof value === 'number' || typeof value === 'string') return value;
    if (!value || Array.isArray(value)) return undefined;
    return Object.entries(value).filter(([key,amount])=>/^(YER|YER_NEW|USD|SAR)$/.test(key)&&Number.isFinite(Number(amount)))
      .map(([currency,amount])=>new Intl.NumberFormat('ar-YE-u-nu-latn').format(Number(amount)) + ' ' + currency).join(' · ') || undefined;
  }

  function managerAssistant() {
    return section('مساعد المدير العام', `
      <form class="form-stack" data-manager-assistant>
        <label>اسأل عن التقارير<textarea required maxlength="480" rows="2" placeholder="كم الصفقات المؤكدة آخر أسبوع؟"></textarea></label>
        <label>الفترة<select><option value="">حسب السؤال</option><option value="day">اليوم</option>
          <option value="7d">آخر 7 أيام</option><option value="30d">آخر 30 يومًا</option></select></label>
        <label><input type="checkbox"> قارن بالفترة السابقة</label>
        <div class="web-actions"><button type="submit" class="primary">اعرض الإجابة</button>
          <button type="button" class="secondary" data-cancel-manager hidden>إلغاء الطلب</button></div>
      </form>
      <p role="status" data-manager-assistant-status></p>
      <div data-manager-assistant-facts></div><div data-manager-assistant-notes></div>`);
  }

  function connectManagerAssistant(ctx, slot) {
    const form = slot.querySelector('[data-manager-assistant]');
    if (!form) return;
    const status = slot.querySelector('[data-manager-assistant-status]');
    const facts = slot.querySelector('[data-manager-assistant-facts]');
    const notes = slot.querySelector('[data-manager-assistant-notes]');
    const submit = form.querySelector('[type=submit]');
    const cancel = form.querySelector('[data-cancel-manager]');
    let transfer;
    const range = period => period ? esc(`من ${period.from} إلى ${period.to} · ${period.timezone}`) : '';
    const number = (value, unit) => esc(Number.isFinite(value) ? value.toLocaleString('ar-YE-u-nu-latn') + (unit ? ' ' + unit : '') : '—');
    cancel.onclick = () => transfer?.abort();
    form.onsubmit = async event => {
      event.preventDefault();
      if (transfer) return;
      const question = form.querySelector('textarea').value.trim();
      if (!question) return;
      const period = form.querySelector('select').value;
      const request = new AbortController();
      transfer = request;
      const watcher = new MutationObserver(() => {
        if (!ctx.active() || !form.isConnected) request.abort();
      });
      watcher.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
      submit.disabled = true;
      cancel.hidden = false;
      status.textContent = 'جارٍ قراءة التقارير…';
      facts.innerHTML = notes.innerHTML = '';
      try {
        await ctx.raw(exec + '/assistant', {
          method: 'POST', signal: request.signal,
          body: { question, ...(period ? { period } : {}), compare: form.querySelector('[type=checkbox]').checked },
          onFrame: frame => {
            if (!ctx.active() || request.signal.aborted) return;
            const data = frame.data;
            if (frame.event === 'facts') {
              const rows = (data.facts || []).map(fact => `<li><strong>${esc(fact.label)} · ${number(fact.value, fact.unit)}</strong>
                <small>${esc(fact.source)}${fact.scope === 'snapshot' ? ' · الآن' : ''}</small></li>`).join('');
              const comparison = (data.comparison || []).map(row => `<li>${esc(row.label)} · سابقًا
                ${number(row.previous,row.unit)} · حاليًا ${number(row.current,row.unit)} · التغيّر ${number(row.difference,row.unit)}</li>`).join('');
              facts.innerHTML = `<h3>الحقائق</h3><p>${range(data.period)}</p><ul>${rows}</ul>`
                + (comparison ? `<h3>الفترة السابقة</h3><p>${range(data.previous_period)}</p><ul>${comparison}</ul>` : '');
            } else if (frame.event === 'complete') {
              status.textContent = '';
              notes.innerHTML = ['observations','proposals'].map((key, index) => data[key]?.length
                ? '<h3>' + (index ? 'مقترحات' : 'ملاحظات') + '</h3>' + data[key].map(value => `<p>${esc(value)}</p>`).join('') : '').join('');
            } else if (frame.event === 'error') status.textContent = data.message || 'تعذّر إعداد الإجابة.';
          },
        });
      } catch (error) {
        if (ctx.active() && form.isConnected) status.textContent = request.signal.aborted ? 'أُلغي الطلب.'
          : 'تعذّر إعداد الإجابة. يمكنك الرجوع إلى التقارير.';
      } finally {
        watcher.disconnect();
        transfer = undefined;
        submit.disabled = false;
        cancel.hidden = true;
      }
    };
  }

  register('admin-home',{
    title:'الرئيسية',group:'admin-home',requires:['@manager'],after:connectManagerAssistant,
    async show(ctx) {
      const current = getPeriod(ctx);
      const data = await ctx.api(exec + '/operations?' + periodQuery(current));
      const follow = data?.finance_follow_up ?? {};
      const market = data?.market_report ?? {};
      return (data?.assistant_available === true ? managerAssistant() : '')
        + section('نظرة عامة',periodsForm(current,list(data,'governorates'))
        + stats([['حالات تحتاج قرارك',data?.decisions,'admin-decisions'],['رسائل الفريق غير المقروءة',data?.unread_messages,'admin-support-messages'],
          ['الصفقات المكتملة',text(market.completed_deals,market.deals_count,follow.completed_deals),'admin-cash'],
          ['المقبوض المؤكد',financeTotals(follow.confirmed_amounts ?? follow.confirmed_received),'admin-cash'],
          ['المستحق القائم',financeTotals(follow.outstanding_amounts ?? follow.outstanding_totals),'admin-receivables'],
          ['مستحقات تنتظر الإسناد',follow.unassigned_receivables_count,'admin-unassigned']]))
        + section('يحتاج قرارك',cards([['admin-decisions','حالات محالة من الدعم'],['admin-unassigned','مستحقات تنتظر الإسناد']]))
        + section('حركة السوق',stats(labeledMetrics(market)) + table(list(market,'governorates','province_activity','provinces'),marketRecords)
          + cards([['admin-market','عرض السوق'],['admin-journey','رحلة العقار']]))
        + section('نشاط المنصة',stats(labeledMetrics(data?.summary ?? data?.totals ?? data))
          + cards([['admin-reports','التقارير التفصيلية'],['admin-audit','آخر النشاط الإداري']]));
    },
    submit:periodSubmit,
  });

  register('admin-market',{
    title:'السوق',group:'admin-market',requires:['@manager'],
    async show(ctx) {
      const current = getPeriod(ctx);
      const data = await ctx.api(exec + '/market?' + periodQuery(current));
      const inventory = data?.inventory ?? data?.listings ?? {};
      return section('السوق العقاري',periodsForm(current,list(data,'governorates'))
        + stats([['منشورة الآن',text(data?.published_properties,inventory.published),'admin-market-records'],
          ['بانتظار المراجعة',text(data?.pending_listing_reviews,inventory.pending_review),'admin-listings'],
          ['الدلالون المعتمدون',data?.approved_brokers],['المكاتب المعتمدة',data?.approved_offices],
          ['التحقق المهني المعلق',data?.pending_professional_verifications,'admin-verification']])
        + actions(routeLink('server-catalog','الإعلانات المنشورة'),routeLink('live-brokers','دليل الدلالين والمكاتب'),
          '<a class="web-link" href="#server-catalog?mode=map">خريطة العقارات</a>',
          a.has('accounts.verify_profiles') ? routeLink('admin-verification','التحقق المهني') : ''))
        + section('الصفقات حسب المحافظة',table(list(data?.deals ?? data,'by_governorate','deals_by_governorate','province_deals'),marketRecords))
        + section('الإعلانات حسب النوع',table(list(data,'by_type'),[['نوع العقار','type'],['الإجمالي','total']]))
        + section('التسجيلات حسب المحافظة',table(list(data?.registrations ?? data,'by_governorate','registrations_by_governorate'),[
          ['المحافظة',item=>text(item.governorate_name,item.name_ar,item.name)],['التسجيلات',item=>text(item.total,item.count,item.registrations)]]))
        + section('سجلات السوق',cards([['admin-market-records','العقارات المعروضة'],['admin-verification','طلبات التحقق'],['admin-regions','المناطق والخريطة']]));
    },
    submit:periodSubmit,
  });

  register('admin-tools',{
    title:'الإدارة',group:'admin-tools',
    async show(ctx) {
      let daily = '';
      if (a.has('dashboard.view')) {
        try {
          const data = await ctx.api('/admin/dashboard');
          daily = section('أعمال تحتاج متابعة',stats([
            ['المستخدمون',data?.users?.total,'admin-people'],['إعلانات للمراجعة',data?.listings?.pending_review,'admin-listings'],
            ['محادثات دعم مفتوحة',data?.support?.tickets_open,'admin-support-messages'],['بلاغات مفتوحة',data?.support?.reports_open,'admin-reported'],
            ['طلبات توثيق الحسابات',data?.account_verifications_pending,'admin-verification'],
            ['مدفوعات معلقة',data?.payments_pending,'admin-cash'],
          ]) + table(list(data,'alerts'),[['التنبيه',item=>item.label],['العدد','count']]));
        } catch (error) {
          if (error.status === 401) throw error;
          daily = section('مؤشرات الإدارة',web.notice('تعذّر تحميل المؤشرات. يمكنك فتح الأقسام المتاحة لحسابك.'));
        }
      }
      const available=groups.filter(([,items])=>items.some(([key])=>a.screens.get(key)?.allowed()));
      if (!available.length && a.has('infrastructure.billing.read')) return section('الخدمات والتكاليف',
        web.notice('لوحة التكاليف مخصصة لمتصفح الكمبيوتر بعرض 1000 بكسل على الأقل. كبّر نافذة المتصفح أو قلّل تكبير الصفحة ثم افتح الخدمات والتكاليف.')
          + actions(routeLink('admin-infrastructure','الخدمات والتكاليف')));
      return daily + available
        .map(([label,items])=>section(label,cards(items))).join('');
    },
  });

  register('admin-account',{
    title:'حسابي',group:'admin-account',
    show() {
      const account = auth.account();
      if (account.roles.includes('infrastructure_reader')) return section('جلسة قراءة الإدارة',
        web.notice('هذه جلسة مؤقتة لقراءة الخدمات والتكاليف فقط. لإدارة بريد حساب عقاري الشخصي، سجّل الخروج من هذه الجلسة ثم ادخل ببريدك.')
          + actions(routeLink('admin-infrastructure','الخدمات والتكاليف'),routeLink('login','إدارة الجلسة')));
      const label = a.mode() === 'manager' ? 'المدير العام' : a.mode() === 'support' ? 'الدعم' : 'إدارة المنصة';
      if (a.mode() === 'support') return window.AqerSupportUI.account(account);
      return section('حساب الإدارة',p.details([['الاسم',account.name],['مساحة العمل',label]]) + actions(
        routeLink('account-profile','الملف الشخصي'),routeLink('account-privacy','الأمان والخصوصية'),
        routeLink('account-alerts',a.mode() === 'support' ? 'إشعارات العمل' : 'الإشعارات'),
        routeLink('appearance','المظهر'),routeLink('payments-live','مدفوعاتي'),routeLink('login','إدارة الجلسة'),
        routeLink('home','واجهة الموقع')));
    },
  });

  const reports = [['received','مستلمة'],['completed','منجزة'],['overdue','متأخرة'],['escalated','مصعّدة'],
    ['published','منشورة'],['all_properties','كل العقارات'],['market_properties','المعروضة في السوق'],['offices','المكاتب'],['verifications','التحقق المهني']];
  const records = {path:exec + '/records',requires:['@manager'],group:'admin-tools',parent:'admin-tools',
    filterKeys:['metric','period','search'],filters:current=>select('السجل','metric',reports,current.metric)
      + select('الفترة','period',periods,current.period) + a.field('بحث','search',{value:current.search,max:120}),
    columns:[['السجل',issuer],['الحالة',item=>text(item.state,item.status),'status'],
      ['التاريخ',item=>text(item.happened_at,item.created_at),'date']],
  };
  collection('admin-reports',{...records,title:'التقارير',defaults:{metric:'received',period:'day'}});
  collection('admin-market-records',{...records,title:'سجلات السوق',group:'admin-market',parent:'admin-market',
    defaults:{metric:'market_properties',period:'7d'}});
  register('admin-journey',{
    title:'رحلة العقار',group:'admin-tools',parent:'admin-tools',requires:['@manager'],
    async show(ctx) {
      const current = getPeriod(ctx);
      const data = await ctx.api(exec + '/operations?' + periodQuery(current));
      return section('رحلة العقار',periodsForm(current,list(data,'governorates')) + stats(labeledMetrics(data?.journey)))
        + section('النشاط الإداري',cards([['admin-reports','التقارير التفصيلية'],['admin-market','حركة السوق']]));
    },
    submit:periodSubmit,
  });

  collection('admin-decisions',{
    title:'حالات محالة من الدعم',group:'admin-home',parent:'admin-home',requires:['@manager'],path:exec + '/decisions',
    detail:'admin-decision',preview:exec + '/decisions/{id}',slots:['tasks','decisions','items'],
  });
  register('admin-decision',{
    title:'قرار المدير العام',group:'admin-home',parent:'admin-decisions',detail:true,requires:['@manager'],
    async show(ctx) {
      const result = await ctx.api(exec + '/decisions/' + ctx.id);
      const task = result?.task ?? result;
      return section(caption(task),a.facts(task,[['المرجع','source_reference'],['الحالة','status'],['صاحب الطلب','requester_name'],
        ['المحافظة','governorate_name'],['سبب التصعيد','escalation_reason'],['تاريخ التصعيد',item=>prettyDate(item.escalated_at)]])
        + actions(routeLink('platform/admin-task/' + ctx.id,'ملف المهمة'))
        + a.actionForm('decision','معالجة التصعيد',a.note('قرارك أو توجيهك','note')));
    },
    submit(ctx,op,input) {
      if (op !== 'decision') return;
      return a.change(ctx,input,exec + '/decisions/' + ctx.id + '/resolve','POST',{note:a.required(input,'note','اكتب نص القرار.')},'حُفظ قرار المدير العام.');
    },
  });

  register('admin-support',{
    title:'لوحة الدعم',group:'admin-support',requires:['@support'],
    async show(ctx) {
      const data = await ctx.api(support + '/dashboard?workspace_v2=1');
      const counts = {...(data?.counts ?? data?.metrics ?? data?.summary),...data};
      const number = new Intl.NumberFormat('ar-YE-u-nu-latn');
      const totals = [
        ['المهام المسندة إليك',counts.assigned,'assigned','list'],
        ['المهام المستلمة',counts.received,'received','inbox'],
        ['محادثات الدعم المفتوحة',counts.open_tickets,'open_tickets','mail'],
        ['بانتظار المستخدم',counts.waiting_user,'waiting_user','user-circle'],
        ['المنجزة',counts.completed,'completed','check-circle'],
        ['المتأخر',counts.unreceived_overdue ?? counts.overdue,'unreceived_overdue','clock'],
      ];
      const primary = [['admin-support-receivables','مستحقات المستخدمين','coins'],
        ['admin-content-moderation','الرقابة على المحتوى','shield']];
      const permitted = ([target]) => a.screens.get(target)?.allowed();
      const t = label => a.mode()==='support' ? window.AqerSupportUI.t(label) : label;
      let receivables = primary.filter(([target])=>target==='admin-support-receivables').filter(permitted);
      let receivablesNotice = '';
      if (receivables.length) {
        try {
          // payments.review is necessary; Laravel also verifies team eligibility.
          // Keep that decision on the existing authenticated read endpoint.
          await ctx.api(a.rootPath+'/receivables');
        } catch (error) {
          if (error.status !== 403) throw error;
          receivables = [];
          receivablesNotice = window.AqerWeb.notice(t('مستحقات المستخدمين غير متاحة لهذا الحساب وفق تفويض الخادم.'));
        }
      }
      const otherTools = primary.filter(([target])=>target!=='admin-support-receivables').filter(permitted);
      const primaryRow = entries => `<div class="support-primary">${entries.map(([target,label,icon])=>`<a href="#${target}" data-view="${target}">${window.aqIcon(icon,22)}${esc(t(label))}${window.aqIcon('chevron-left',16)}</a>`).join('')}</div>`;
      return receivablesNotice + primaryRow(receivables)
        + `<div class="support-dashboard"><div class="support-totals" aria-label="حالة مهام الدعم">${totals.filter(()=>a.screens.get('admin-inbox')?.allowed())
        .map(([label,value,bucket,icon])=>`<button type="button" class="support-tile" data-web-action="platform:support-bucket/${bucket}">${window.aqIcon(icon,24)}<span>${esc(t(label))}</span><b>${Number.isInteger(value)?number.format(value):'—'}</b></button>`).join('')}</div></div>`
        + `<details class="support-tools"><summary>${esc(t('أدوات الدعم الأخرى'))}</summary>` + primaryRow(otherTools)
        + section('مساحة فريق الدعم',stats([
          ['الوارد الجديد',text(counts.inbox,counts.inbox_new),'admin-inbox'],
          ['غير مقروء',text(counts.unread_conversations,counts.unread_support_conversations),'admin-support-messages'],
        ]) + cards([['admin-inbox','المهام والوارد'],['admin-reported','البلاغات'],
        ['admin-support-messages','محادثات الدعم والتواصل الداخلي'],['admin-map','الخريطة'],
        ['admin-team','حسابات الدعم'],['admin-support-users','المستخدمون - الدعم'],['admin-support-log','سجل عمل الدعم']])) + '</details>';
    },
    action(ctx,op) {
      if (!op.startsWith('support-bucket/')) return;
      const scope=op.slice('support-bucket/'.length);
      if (!['assigned','received','open_tickets','waiting_user','completed','unreceived_overdue'].includes(scope)
          || !a.screens.get('admin-inbox')?.allowed()) throw valueError('صندوق مهام غير متاح.');
      const inbox={...ctx,route:'admin-inbox'};
      a.movePage(inbox,'clear-filters');
      a.pages(inbox,{defaults:{scope}});
      return {route:'admin-inbox'};
    },
  });

  const mapScopes = new WeakMap();
  const mapState = ctx => a.pages(ctx,{defaults:{mapFilters:{}}});
  function checkedMapFilters(ctx, input) {
    const choices=mapScopes.get(ctx.root) ?? [];
    const row=choices.find(item=>item.name===input.governorate);
    if (!row) throw valueError('اختر محافظة متاحة لحسابك.');
    return window.AqerLive.chooseFilters({...input,governorate:row.name,governorate_code:row.code});
  }
  register('admin-map',{
    title:'الخريطة',group:'admin-map',requires:['@support'],parent:'admin-support',
    async show(ctx) {
      const data=await ctx.api(support+'/dashboard?workspace_v2=1');
      // Same intersection as native 2341. Never infer permission from map pins,
      // public cities or the user's location. A failed endpoint stays an error.
      const codes=new Set(list(data,'governorate_codes','governorateCodes').map(window.AqerSupportUI.regionCode));
      const regions=await ctx.api('/marketplace/locations',{authorized:false});
      const choices=list(regions,'governorates','items','locations').flatMap(item=>{
        const code=window.AqerSupportUI.regionCode(item.governorate_code ?? item.code);
        const name=window.AqerSupportUI.regionName(text(item.governorate,item.label,item.name_ar,item.name));
        const center=[Number(item.latitude),Number(item.longitude)];
        return code && name && codes.has(code) ? [{code,name,center:center.every(Number.isFinite)?center:undefined}] : [];
      });
      mapScopes.set(ctx.root,choices);
      if (!choices.length) return section('خريطة العقارات',window.AqerSupportUI.empty('لا توجد محافظات متاحة الآن.','map')
        + button('refresh',window.AqerSupportUI.t('تحديث')));
      const state=mapState(ctx);
      const selected=choices.find(item=>item.name===state.mapFilters.governorate) ?? choices[0];
      state.mapFilters=checkedMapFilters(ctx,{...state.mapFilters,governorate:selected.name});
      return '<div class="support-scoped-map">'+window.AqerLive.scopedMapPage(state.mapFilters,choices.map(item=>[item.name,item.name]))+'</div>';
    },
    after(ctx,slot) {
      const target=slot.querySelector('[data-live-content="list"]');
      if (!target) return;
      window.AqerLive.mountScopedMap(target,{filters:mapState(ctx).mapFilters,
        initialCenter:(mapScopes.get(ctx.root)??[]).find(item=>item.name===mapState(ctx).mapFilters.governorate)?.center,
        updateFilters:filters=>{
          if (!ctx.active()) return;
          mapState(ctx).mapFilters=checkedMapFilters(ctx,filters);
          window.AqerExplore.disposeMap();
          window.aqUI.refresh();
        }});
    },
    submit(ctx,op,input) {
      if (op!=='map-filter') return;
      const values=Object.fromEntries(input.entries());
      values.types=input.getAll('types');
      mapState(ctx).mapFilters=checkedMapFilters(ctx,values);
      return {reload:true};
    },
    action(ctx,op) {
      const current=mapState(ctx).mapFilters;
      if (op==='map-reset') mapState(ctx).mapFilters=checkedMapFilters(ctx,{governorate:current.governorate});
      else if (op.startsWith('map-purpose/')) {
        const value=op.slice('map-purpose/'.length);
        if (!['sale','rent'].includes(value)) return;
        mapState(ctx).mapFilters=checkedMapFilters(ctx,{...current,purpose:current.purpose===value?'':value});
      } else if (op.startsWith('map-type/')) {
        const value=op.slice('map-type/'.length);
        mapState(ctx).mapFilters=checkedMapFilters(ctx,{...current,type:current.type===value?'':value,types:[]});
      } else return;
      return {reload:true};
    },
  });
})();
