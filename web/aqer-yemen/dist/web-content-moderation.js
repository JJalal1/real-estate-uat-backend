(() => {
  'use strict';

  const a=window.AqerAdmin, p=window.AqerPlatform, web=window.AqerWeb;
  const {section,table,facts,select,checkbox,routeLink,actions}=a;
  const {esc,form,field,plain,digits,id,valueError}=p;
  const base='/admin/content-moderation';
  const home='admin-content-moderation', rules='admin-moderation-rules', events='admin-moderation-events';
  const enforcement='admin-moderation-enforcement';
  const access=['content.moderate'];
  const pages=new WeakMap();
  const decisions={allow:'سماح',hide:'تمويه الكلمات المخالفة',block:'منع',review:'مراجعة بشرية'};
  const kinds={literal:'عبارة',regex:'نمط Regex',exception:'استثناء'};
  const statuses={pending:'بانتظار المراجعة',approved:'معتمد',rejected:'مرفوض',applied:'أُعيد الإرسال',blocked:'ممنوع'};
  const reasons={false_positive:'مطابقة غير صحيحة',context_allowed:'السياق مسموح',
    policy_violation:'مخالفة السياسة',insufficient_context:'السياق غير كافٍ'};
  const reviewChoices={approve:['false_positive','context_allowed'],reject:['policy_violation','insufficient_context']};
  const penaltyLevels={minor:'بسيطة',moderate:'متوسطة',serious:'خطيرة'};
  const penaltyStates={confirmed:'مثبتة',unproven:'غير مثبتة',reversed:'أُلغي القرار'};
  const penaltyOutcomes={none:'لا إجراء مقترح',notice:'تنبيه مقترح',capability_review:'مراجعة تقييد صلاحية محددة',senior_review:'إحالة مقترحة للمراجعة الإدارية'};
  const enforcementActions={warning:'التنبيه',hide_content:'إخفاء المحتوى مؤقتًا',restrict_comments:'تقييد التعليقات',
    restrict_messages:'تقييد المراسلة',restrict_publication:'تقييد النشر',suspend_account:'إيقاف الحساب مؤقتًا'};
  const enforcementPanels={policy:'القواعد والإصدارات',violations:'المخالفات',sanctions:'العقوبات',appeals:'اعتراضات الإنفاذ'};
  const enforcementStates={confirmed:'مثبتة',reversed:'أُلغي القرار',expired:'منتهية',active:'ساري',ended:'مرفوع',
    delivered:'سُجّل التنبيه',open:'مفتوح',under_review:'قيد المراجعة',resolved:'محسوم',closed:'مغلق',rejected:'مرفوض'};
  const violationTypes={listing:'إعلان',listing_image:'صورة إعلان',listing_video:'فيديو إعلان',comment:'تعليق',rating:'تقييم',
    advertiser:'حساب معلن',private_message:'رسالة خاصة',conversation_thread:'محادثة',public_name:'اسم ظاهر',public_text:'محتوى عام'};
  const appealOutcomes={uphold:'تأييد القرار',lift:'رفع الإجراء'};
  const publicFields={
    listing:{title:'العنوان',description:'الوصف',address:'العنوان التفصيلي'},
    comment:{body:'التعليق'},rating:{comment:'نص التقييم'},
    public_name:{name:'الاسم',display_name:'الاسم الظاهر',office_name:'اسم المكتب'},
    public_text:{title:'العنوان',body:'المحتوى',description:'الوصف',text:'النص',bio:'النبذة'},
  };
  const number=new Intl.NumberFormat('ar-YE-u-nu-latn');
  const clock=new Intl.DateTimeFormat('ar-YE-u-nu-latn',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Aden'});
  const date=value=>typeof value === 'string' && Number.isFinite(Date.parse(value)) ? clock.format(new Date(value)) : '—';
  const named=(labels,key)=>Object.hasOwn(labels,key) ? labels[key] : '—';
  const options=rows=>rows.map(({key,label})=>[key,label]);
  const choices=(labels,keys=Object.keys(labels))=>keys.filter(key=>Object.hasOwn(labels,key)).map(key=>[key,labels[key]]);
  const all=(items)=>[['','الكل'],...items];
  const revision=value=>Number.isSafeInteger(value) && value > 0;
  const confirm=a.assertConfirm;
  const ruleQuery={filterKeys:['q','kind','category','language','enabled','archived'],perPage:25};
  const eventQuery={defaults:{status:'pending'},filterKeys:['status','surface','action'],perPage:25};
  const homeFilters={filterKeys:['since','until','policy_surface']};
  const enforcementFilters={defaults:{panel:'policy'},filterKeys:['panel','user_id']};

  async function workspace(ctx) {
    const model=await ctx.api(base+'/workspace');
    if (model?.capabilities?.can_read !== true || !revision(model.revision)) {
      throw valueError('تعذّر تأكيد صلاحيات لوحة الرقابة أو إصدارها.');
    }
    return model;
  }

  function state(ctx,model,extra={}) {
    pages.set(ctx.root,{model,conflicts:new Map(),...extra});
  }

  const scopeName=(model,key)=>model.surfaces.find(row=>row.key === key)?.label ?? '—';
  const categoryName=(model,key)=>model.categories.find(row=>row.key === key)?.label ?? '—';
  const publicEvent=(model,event)=>event && id(event.id) && Object.hasOwn(publicFields,event.surface)
    && model.surfaces.some(row=>row.key === event.surface && row.public === true);
  const nav=()=>actions(routeLink(home,'إعدادات الرقابة والإحصائيات'),routeLink(rules,'القاموس والاستثناءات'),
    routeLink(events,'طابور المراجعة وسجل القرارات'));

  const hidden=(name,value)=>'<input type="hidden" name="'+name+'" value="'+esc(value)+'">';
  const versionField=value=>hidden('expected_revision',value);
  const writeForm=(key,fields,title,intro='')=>form(key,fields+'<div data-moderation-conflict></div>',title,intro);
  function enabledSelect(label,name,value) {
    return select(label,name,[['1','مفعّلة'],['0','معطّلة']],value ? '1' : '0');
  }

  function statistics(stats,model) {
    const display=value=>Number.isSafeInteger(value) && value >= 0 ? number.format(value) : '—';
    const counts=(label,items,readLabel)=>table(items ?? [],[[label,readLabel],['العدد',row=>display(row.count)]]);
    return a.stats([['إجمالي النتائج',stats.total],['بانتظار المراجعة العامة',stats.review?.pending],
      ['معتمدة',stats.review?.approved],['مرفوضة',stats.review?.rejected],['الرسائل الخاصة، إجمالي فقط',stats.private?.total]])
      +counts('السياسة',stats.by_action,row=>named(decisions,row.action))
      +counts('الموضع',stats.by_surface,row=>scopeName(model,row.surface))
      +counts('التصنيف',stats.by_category,row=>categoryName(model,row.category));
  }

  function simulationForm(model) {
    const rows=Object.entries(penaltyLevels).map(([key,label])=>
      [label,model.proposal?.[key]?.points,model.proposal?.[key]?.valid_days]);
    const thresholds=Object.entries(model.thresholds ?? {}).map(([key,row])=>
      [penaltyOutcomes[key],row?.points,row?.duration_days]);
    const fields=Object.entries(penaltyLevels).map(([key,label])=>
      select('حالة المخالفة '+label,'state_'+key,choices(penaltyStates),key === 'minor' ? 'unproven' : 'confirmed')
      +field('الأيام منذ قرار المخالفة '+label,'age_'+key,{inputmode:'numeric',value:'0',required:true,max:4})).join('');
    return section('محاكاة النقاط',
      web.notice('جرّب حالات افتراضية. القيم مقترحة والعقوبات الآلية معطّلة.')
      +table(rows,[['الدرجة',row=>row[0]],['النقاط',row=>row[1]],['مدة النقاط بالأيام',row=>row[2]]])
      +table(thresholds,[['الإجراء المقترح',row=>row[0]],['العتبة',row=>row[1]],['المدة بالأيام',row=>row[2]]])
      +form('simulate-penalties',fields,'احسب السيناريو'));
  }

  async function simulatePenalties(ctx,input) {
    if (pages.get(ctx.root)?.model?.capabilities?.can_simulate_penalties !== true) {
      throw valueError('يتطلب تشغيل المحاكاة صلاحية إدارة الإعدادات.');
    }
    const cases=Object.keys(penaltyLevels).map((severity,index)=>{
      const age=digits(plain(input,'age_'+severity));
      if (!/^\d{1,4}$/u.test(age) || Number(age) > 3650) throw valueError('أدخل عدد الأيام من 0 إلى 3650.');
      return {reference:index+1,severity,age_days:Number(age),state:a.member(input,'state_'+severity,Object.keys(penaltyStates))};
    });
    const result=await ctx.api(base+'/penalty-simulation',{method:'POST',body:{cases}});
    if (result?.mode !== 'simulation' || result.enforcement_enabled !== false
      || !Number.isSafeInteger(result.total_points) || !Object.hasOwn(penaltyOutcomes,result.result)) {
      throw valueError('تعذّر قراءة نتيجة المحاكاة.');
    }
    const duration=Number.isSafeInteger(result.duration_days) && result.duration_days > 0
      ? ' · المدة المقترحة '+number.format(result.duration_days)+' يوم' : '';
    return {message:number.format(result.total_points)+' نقطة · '+penaltyOutcomes[result.result]+duration};
  }

  a.register(home,{
    title:'الرقابة على المحتوى',group:'admin-tools',parent:'admin-tools',
    requires:['content.moderate','support.handle_reports'],clearOnForbidden:true,
    async show(ctx) {
      const manual=a.has('support.handle_reports') ? section('المراجعة البشرية للبلاغات',
        p.links(['admin-reported','افتح البلاغات وقراراتها'])) : '';
      if (!a.has('content.moderate')) return manual;
      const current=a.pages(ctx,homeFilters);
      const params=new URLSearchParams();
      for (const key of ['since','until']) if (current[key]) params.set(key,current[key]);
      const query=params.toString();
      const [model,stats]=await Promise.all([workspace(ctx),ctx.api(base+'/statistics'+(query ? '?'+query : ''))]);
      state(ctx,model);
      const simulation=model.capabilities.can_simulate_penalties === true
        ? await ctx.api(base+'/penalty-simulation') : null;

      const manage=model.capabilities.can_manage === true;
      const scopes=model.surfaces.map(row=>manage ? writeForm('surface/'+row.key,
        versionField(model.revision)+enabledSelect(esc(row.label),'enabled',row.enabled),'احفظ إعداد الموضع') : '').join('');
      const surface=model.surfaces.find(row=>row.key === current.policy_surface) ?? model.surfaces[0];
      const policyRows=model.policies.filter(row=>row.surface === surface?.key);
      const policies=manage ? policyRows.map(row=>writeForm('policy/'+row.surface+'/'+row.category,
        versionField(model.revision)+select(esc(categoryName(model,row.category)),'action',choices(decisions,model.actions),row.action),
        'احفظ السياسة')).join('') : '';
      return nav()+section('تشغيل النظام',web.notice(model.hard_enabled === true
        ? 'الفحص يعمل على المواضع المفعّلة.' : 'مفتاح تشغيل الرقابة في الخادم معطّل. تُحفظ إعدادات المواضع للتحضير.')
        +a.stats([['قواعد القاموس',model.counts?.rules],['الكلمات المستثناة',model.counts?.exceptions],
          ['طلبات تنتظر المراجعة',model.counts?.pending_review]])
        +(scopes || table(model.surfaces,[['الموضع','label'],['الرقابة',row=>row.enabled ? 'مفعّلة' : 'معطّلة']])))
        +section('سياسة التعامل حسب فئة المخالفة',form('filter',select('الموضع','policy_surface',options(model.surfaces),surface?.key)
          +hidden('since',current.since)+hidden('until',current.until),'عرض سياسات الموضع')
          +(policies || table(policyRows,[['الفئة',row=>categoryName(model,row.category)],['السياسة',row=>named(decisions,row.action)]])))
        +section('إحصائيات المخالفات',form('filter',field('من تاريخ','since',{type:'date',value:stats.period?.since})
          +field('إلى تاريخ','until',{type:'date',value:stats.period?.until})
          +hidden('policy_surface',surface?.key),'اعرض الفترة')+statistics(stats,model))
        +(simulation ? simulationForm(simulation) : '')
        +(model.capabilities.can_manage_enforcement === true ? actions(routeLink(enforcement,'الإنفاذ وسجل المخالفات')) : '')
        +manual;
    },
    submit(ctx,op,input) {
      if (op === 'filter') return a.fillQuery(ctx,input,homeFilters);
      if (op === 'simulate-penalties') return simulatePenalties(ctx,input);
      return save(ctx,op,input);
    },
    action:useLatest,
  });

  function enforcementRules(rules) {
    return table(Object.entries(penaltyLevels).map(([key,label])=>[label,rules?.severities?.[key]]),[
      ['الدرجة',row=>row[0]],['النقاط',row=>row[1]?.points],['الصلاحية بالأيام',row=>row[1]?.valid_days],
    ])+table(Object.entries(enforcementActions).map(([key,label])=>[label,rules?.actions?.[key]]),[
      ['الإجراء',row=>row[0]],['مفعّل',row=>row[1]?.enabled],['العتبة',row=>row[1]?.threshold],['المدة بالساعات',row=>row[1]?.duration_hours],
    ]);
  }

  function enforcementPolicy(data,current) {
    const {policy}=data;
    if (!revision(policy?.revision)) throw valueError('تعذّر تحديد إصدار الإنفاذ.');
    const rule=policy.rules ?? data.reference_rules;
    const numberField=(label,name,value)=>field(label,name,{inputmode:'numeric',value:String(value ?? ''),required:true,max:5});
    const levels=Object.entries(penaltyLevels).map(([key,label])=>{
      const row=rule?.severities?.[key];
      return '<fieldset><legend>'+esc(label)+'</legend>'
        +numberField('النقاط','points_'+key,row?.points)+numberField('صلاحية النقاط بالأيام','days_'+key,row?.valid_days)+'</fieldset>';
    }).join('');
    const measures=Object.entries(enforcementActions).map(([key,label])=>{
      const row=rule?.actions?.[key];
      return '<fieldset><legend>'+esc(label)+'</legend>'+enabledSelect('التفعيل','action_'+key,row?.enabled)
        +numberField('عتبة النقاط','threshold_'+key,row?.threshold)
        +(key === 'warning' ? '' : numberField('المدة بالساعات','hours_'+key,row?.duration_hours))+'</fieldset>';
    }).join('');
    const emergency=policy.emergency_stopped === true;
    const reason=field('السبب','reason',{required:true,max:400});
    const state=emergency ? 'الإيقاف الطارئ مفعّل.'
      : data.armed === true ? 'الإنفاذ متاح ضمن نطاق التشغيل المسموح.' : 'الإنفاذ غير نشط.';
    return section('تشغيل الإنفاذ',web.notice(state)
      +(data.mode === 'isolated' ? '<p>نطاق الاختبار يقتصر على الحسابات الاصطناعية المصرّح بها.</p>' : '')
      +form(emergency?'resume':'stop',versionField(policy.revision)+reason+checkbox('أؤكد الإجراء'),
        emergency?'ارفع الإيقاف الطارئ':'أوقف الإنفاذ الجديد'))
      +section('إصدار القواعد '+number.format(policy.revision),
        (!policy.rules ? web.notice('الأرقام المعروضة مرجع اختباري. احفظ القيم المعتمدة قبل استخدام الإنفاذ.') : '')
        +form('save-enforcement',versionField(policy.revision)+enabledSelect('تفعيل السياسة عند إتاحة الإنفاذ','enabled',policy.enabled)
          +levels+measures+reason,'احفظ إصدار القواعد'))
      +section('سجل الإصدارات',(data.history?.items ?? []).map(row=>'<details class="admin-operation"><summary>'
        +esc('الإصدار '+row.revision+' · '+(row.reason ?? 'التهيئة الأولى'))+'</summary>'
        +facts(row,[['حساب المحرر','actor_user_id'],['الوقت',entry=>date(entry.created_at)],['التفعيل','enabled'],['الإيقاف الطارئ','emergency_stopped']])
        +(row.rules ? enforcementRules(row.rules) : '')+'</details>').join('')+a.pager(data.history,current));
  }

  function enforcementRecords(panel,data,current) {
    const account=['الحساب','user_id'];
    const status=['الحالة',row=>named(enforcementStates,row.state ?? row.status)];
    const action=['الإجراء',row=>named(enforcementActions,row.action)];
    const columns={
      violations:[['المخالفة','id'],account,['نوع المحتوى',row=>named(violationTypes,row.content_type)],['الدرجة',row=>named(penaltyLevels,row.severity)],
        ['النقاط','points'],['إصدار القواعد','rules_version'],['الانتهاء',row=>date(row.expires_at)],status,
        ['بانتظار مراجعة الإنفاذ','enforcement_review_pending']],
      sanctions:[['المرجع','id'],account,['المخالفة','violation_id'],action,['إصدار القواعد','policy_revision'],
        ['الانتهاء',row=>date(row.expires_at)],status],
      appeals:[['مرجع الاعتراض','reference'],account,['العقوبة','sanction_id'],action,['تاريخ الاعتراض',row=>date(row.created_at)],status,
        ['النتيجة',row=>named(appealOutcomes,row.outcome)]],
    };
    const behavior=data.behavior?.confirmed_by_type;
    const summary=panel === 'violations' && behavior ? section('المخالفات السارية المثبتة للحساب '+current.user_id,
      table(Object.entries(behavior),[['نوع المحتوى',entry=>named(violationTypes,entry[0])],['العدد',entry=>entry[1]]])) : '';
    return summary+section(enforcementPanels[panel],table(data.items ?? [],columns[panel])+a.pager(data,current));
  }

  a.register(enforcement,{
    title:'الإنفاذ وسجل المخالفات',group:'admin-tools',parent:home,requires:access,hidden:true,clearOnForbidden:true,
    async show(ctx) {
      const model=await workspace(ctx);
      if (model.capabilities.can_manage_enforcement !== true) throw valueError('يتطلب الإنفاذ صلاحية إدارة الإعدادات.');
      const current=a.pages(ctx,enforcementFilters);
      const panel=Object.hasOwn(enforcementPanels,current.panel) ? current.panel : 'policy';
      const params=new URLSearchParams({page:current.page});
      if (panel !== 'policy' && current.user_id) params.set('user_id',digits(current.user_id));
      const path=base+'/enforcement'+(panel === 'policy' ? '' : '/'+panel);
      const data=await ctx.api(path+'?'+params);
      state(ctx,model);
      return form('enforcement-filter',select('العرض','panel',choices(enforcementPanels),panel)
        +field('معرّف الحساب في السجلات','user_id',{inputmode:'numeric',value:current.user_id,max:14}),'عرض')
        +(panel === 'policy' ? enforcementPolicy(data,current) : enforcementRecords(panel,data,current));
    },
    async submit(ctx,op,input) {
      if (op === 'enforcement-filter') {
        const account=digits(plain(input,'user_id'));
        if (account && !/^[1-9]\d{0,13}$/u.test(account)) throw valueError('أدخل معرّف حساب صالحًا.');
        return a.fillQuery(ctx,input,enforcementFilters);
      }
      if (pages.get(ctx.root)?.model.capabilities.can_manage_enforcement !== true) throw valueError('لا توجد صلاحية تعديل الإنفاذ.');
      const expected=Number(plain(input,'expected_revision'));
      if (!revision(expected)) throw valueError('حدّث صفحة الإنفاذ قبل الحفظ.');
      const body={expected_revision:expected,reason:a.required(input,'reason','أدخل سببًا واضحًا.')};
      let path=base+'/enforcement';
      if (op === 'stop' || op === 'resume') {
        confirm(input);
        path+='/emergency';
        body.stopped=op === 'stop';
      } else if (op === 'save-enforcement') {
        const integer=(name,min,max)=>{
          const value=digits(plain(input,name));
          if (!/^\d{1,5}$/u.test(value) || Number(value) < min || Number(value) > max) {
            throw valueError('راجع قيم النقاط والمدة والعتبات.');
          }
          return Number(value);
        };
        body.enabled=a.member(input,'enabled',['0','1']) === '1';
        body.rules={severities:Object.fromEntries(Object.keys(penaltyLevels).map(key=>[key,{
          points:integer('points_'+key,1,100),valid_days:integer('days_'+key,1,3650),
        }])),actions:Object.fromEntries(Object.keys(enforcementActions).map(key=>[key,{
          enabled:a.member(input,'action_'+key,['0','1']) === '1',threshold:integer('threshold_'+key,1,10000),
          duration_hours:key === 'warning' ? 0 : integer('hours_'+key,1,8760),
        }]))};
      } else return;
      try {
        const saved=await ctx.api(path,{method:'PATCH',body});
        if (saved?.policy?.revision !== expected+1) throw valueError('تعذّر تأكيد إصدار الإنفاذ.');
        return {reload:true,message:'حُفظ إصدار الإنفاذ.'};
      } catch (error) {
        if (error?.status === 409) throw valueError('تغيّر إصدار الإنفاذ. أعد فتح الصفحة وراجع القواعد الحالية قبل الحفظ.');
        throw error;
      }
    },
    action(ctx,op) { return a.movePage(ctx,op,enforcementFilters); },
  });

  function ruleFields(model,entry={}) {
    const picked=entry.surfaces ?? [];
    const locations=model.surfaces.map(row=>'<label class="platform-toggle"><input type="checkbox" name="surfaces" value="'
      +esc(row.key)+'"'+(picked.includes(row.key) ? ' checked' : '')+'> '+esc(row.label)+'</label>').join('');
    return select('نوع القاعدة','kind',choices(kinds),entry.kind)
      +select('التصنيف','category',options(model.categories),entry.category)
      +field('العبارة أو جسم النمط','pattern',{value:entry.pattern,required:true,max:256})
      +select('اللغة','language',model.languages.map(value=>[value,value]),entry.language)
      +'<fieldset><legend>مواضع الفحص</legend>'+locations+'<p class="web-meta">ترك المواضع فارغة يطبّق القاعدة على جميع المواضع.</p></fieldset>'
      +checkbox('القاعدة مفعّلة','enabled',entry.enabled ?? true,false)
      +checkbox('معالجة محاولات التحايل','evasion',entry.evasion ?? false,false);
  }

  function syncRuleKind(ctx,slot) {
    for (const evasion of slot.querySelectorAll('input[name=evasion]')) {
      const kind=evasion.form.elements.namedItem('kind');
      const update=()=>{evasion.disabled=kind.value === 'regex';};
      kind.addEventListener('change',update);
      update();
    }
  }

  a.register(rules,{
    title:'القاموس والاستثناءات',group:'admin-tools',parent:home,requires:access,clearOnForbidden:true,
    async show(ctx) {
      const current=a.pages(ctx,ruleQuery);
      const [model,result]=await Promise.all([workspace(ctx),a.fetchList(ctx,base+'/rules',current,ruleQuery)]);
      state(ctx,model);
      const canCreate=model.capabilities.can_manage === true && revision(result.meta?.revision);
      const newRule=canCreate ? section('أضف قاعدة أو استثناء',
        writeForm('create-rule',versionField(result.meta.revision)+ruleFields(model),'أضف إلى القاموس')) : '';
      return nav()+section('قواعد القاموس',form('filter',field('ابحث عن عبارة','q',{value:current.q,max:100})
        +select('نوع القاعدة','kind',all(choices(kinds)),current.kind)
        +select('التصنيف','category',all(options(model.categories)),current.category)
        +select('اللغة','language',all(model.languages.map(value=>[value,value])),current.language)
        +select('التفعيل','enabled',[['','الكل'],['1','مفعّلة'],['0','معطّلة']],current.enabled)
        +select('الأرشيف','archived',[['0','القواعد الحالية'],['1','القواعد المؤرشفة']],current.archived),'عرض القواعد')
        +table(result.data ?? [],[['العبارة','pattern'],['النوع',row=>named(kinds,row.kind)],['التصنيف',row=>categoryName(model,row.category)],
          ['اللغة','language'],['الحالة',row=>row.archived_at ? 'مؤرشفة' : row.enabled ? 'مفعّلة' : 'معطّلة']],{detail:'admin-moderation-rule'})
        +a.pager(result.meta,current))+newRule;
    },
    after:syncRuleKind,
    submit(ctx,op,input) {
      if (op === 'filter') return a.fillQuery(ctx,input,ruleQuery);
      return save(ctx,op,input);
    },
    action(ctx,op) { return a.movePage(ctx,op,ruleQuery) ?? useLatest(ctx,op); },
  });

  function ruleSummary(model,row) {
    return facts(row,[['العبارة','pattern'],['النوع',item=>named(kinds,item.kind)],['التصنيف',item=>categoryName(model,item.category)],
      ['اللغة','language'],['المواضع',item=>item.surfaces?.map(key=>scopeName(model,key)).join('، ') || 'جميع المواضع'],
      ['مفعّلة','enabled'],['معالجة التحايل','evasion'],['وقت الأرشفة',item=>date(item.archived_at)]]);
  }

  a.register('admin-moderation-rule',{
    title:'تفاصيل القاعدة',group:'admin-tools',parent:rules,detail:true,requires:access,clearOnForbidden:true,
    async show(ctx) {
      const [model,current]=await Promise.all([workspace(ctx),ctx.api(base+'/rules/'+ctx.id)]);
      if (id(current?.rule?.id) !== ctx.id || !revision(current.revision)) throw valueError('تعذّر تأكيد بيانات القاعدة.');
      state(ctx,model,{rule:current.rule});
      const editable=model.capabilities.can_manage === true && !current.rule.archived_at;
      return section('القاعدة الحالية',ruleSummary(model,current.rule))
        +(editable ? section('تحرير القاعدة',writeForm('edit-rule',versionField(current.revision)+ruleFields(model,current.rule),'احفظ القاعدة'))
          +section('أرشفة القاعدة',writeForm('archive-rule',versionField(current.revision)+checkbox('أؤكد أرشفة القاعدة'),'أرشف القاعدة')) : '');
    },
    after:syncRuleKind,submit:save,action:useLatest,
  });

  function eventSummary(model,event) {
    return facts(event,[['المرجع','id'],['الموضع',row=>scopeName(model,row.surface)],['الحالة',row=>named(statuses,row.status)],
      ['القرار الآلي',row=>named(decisions,row.action)],['التصنيفات',row=>(row.categories ?? []).map(key=>categoryName(model,key)).join('، ')],
      ['وقت الإحالة',row=>date(row.created_at)],['وقت حسم المراجعة',row=>date(row.resolved_at)]]);
  }

  const redactedCandidate = event => event.preview_redacted === true || event.categories?.includes('personal_data');
  function candidateRows(model,event) {
    if (redactedCandidate(event) || !['pending','approved'].includes(event.status)) return [];
    const allowed=new Set(model.surfaces.find(row=>row.key === event.surface)?.allowed_fields ?? []);
    const shown=[];
    for (const [key,value] of Object.entries(event.pending_fields ?? {})) {
      const rental=event.surface === 'listing' && /^rental_conditions\.[0-7]\.text$/.test(key);
      if (typeof value !== 'string' || !allowed.has(key) || !rental && !Object.hasOwn(publicFields[event.surface],key)) continue;
      shown.push([rental ? 'نص شرط الإيجار الخاص' : publicFields[event.surface][key],value]);
    }
    return shown;
  }

  a.register(events,{
    title:'طابور المراجعة وسجل القرارات',group:'admin-tools',parent:home,requires:access,clearOnForbidden:true,
    async show(ctx) {
      const current=a.pages(ctx,eventQuery);
      const [model,result]=await Promise.all([workspace(ctx),a.fetchList(ctx,base+'/events',current,eventQuery)]);
      const visible=(result.data ?? []).filter(item=>publicEvent(model,item));
      return nav()+section('حالات المراجعة البشرية',form('filter',select('الحالة','status',all(choices(statuses)),current.status)
        +select('الموضع','surface',all(options(model.surfaces.filter(row=>row.public === true && Object.hasOwn(publicFields,row.key)))),current.surface)
        +select('الإجراء الآلي','action',all(choices(decisions,model.actions)),current.action),'عرض الحالات')
        +table(visible,[['المرجع','id'],['الموضع',row=>scopeName(model,row.surface)],['الحالة',row=>named(statuses,row.status)],
          ['السياسة',row=>named(decisions,row.action)],['التصنيف',row=>(row.categories ?? []).map(key=>categoryName(model,key)).join('، ')],
          ['الوقت',row=>date(row.created_at)]],{detail:'admin-moderation-event'})+a.pager(result.meta,current));
    },
    submit(ctx,op,input) { if(op === 'filter') return a.fillQuery(ctx,input,eventQuery); },
    action(ctx,op) { return a.movePage(ctx,op,eventQuery); },
  });

  a.register('admin-moderation-event',{
    title:'مراجعة النص العام',group:'admin-tools',parent:events,detail:true,requires:access,clearOnForbidden:true,
    async show(ctx) {
      const [model,event]=await Promise.all([workspace(ctx),ctx.api(base+'/events/'+ctx.id)]);
      if (!publicEvent(model,event) || id(event.id) !== ctx.id) throw valueError('هذه المراجعة غير متاحة.');
      const shown=candidateRows(model,event);
      const preview=redactedCandidate(event) ? web.notice('حُجبت البيانات الشخصية من المعاينة.')
        : !['pending','approved'].includes(event.status) ? web.notice('انتهت معاينة النص لهذه الحالة.')
        : shown.length ? p.details(shown) : web.notice('لا يوجد نص متاح للمعاينة.');
      state(ctx,model,{event:{can_review:event.can_review,status:event.status,gradeable:shown.length>0}});
      const review=model.capabilities.can_review === true && event.can_review === true && event.status === 'pending' && revision(event.revision);
      return section('حالة المراجعة',eventSummary(model,event))
        +section('معاينة النص العام',preview)
        +section('سجل قرارات المراجعة',table(event.decisions ?? [],[
          ['القرار',row=>row.decision === 'approve' ? 'موافقة' : row.decision === 'reject' ? 'رفض' : '—'],
          ['السبب',row=>named(reasons,row.reason)],['مرجع المراجع',row=>id(row.reviewer_id)],['وقت القرار',row=>date(row.created_at)],
        ]))
        +(review ? section('قرار المراجعة',Object.entries(reviewChoices).map(([decision,valid])=>writeForm('decision/'+decision,
          versionField(event.revision)+select('سبب القرار','reason',choices(reasons,valid))
          +(decision === 'reject' && shown.length ? select('درجة المخالفة','severity',choices(penaltyLevels),'minor') : '')
          +checkbox('أؤكد تسجيل القرار'),
          decision === 'approve' ? 'اعتمد النص' : 'ارفض النص',
          decision === 'approve' ? 'الموافقة تتيح لصاحب النص إعادة الإرسال عبر النموذج الأصلي.' : '')).join('')) : '');
    },
    after(ctx,slot) {
      const form=slot.querySelector('[data-web-form="platform:decision/reject"]');
      if (!form) return;
      const reason=form.elements.namedItem('reason');
      const severity=form.elements.namedItem('severity');
      if (!severity) return;
      const sync=()=>{
        severity.disabled=reason.value !== 'policy_violation';
        severity.closest('label').hidden=severity.disabled;
      };
      reason.addEventListener('change',sync);
      sync();
    },
    submit:save,
  });

  function ruleBody(model,input) {
    const kind=a.member(input,'kind',Object.keys(kinds));
    const surfaces=model.surfaces.map(row=>row.key).filter(key=>input.getAll('surfaces').includes(key));
    return {kind,surfaces,pattern:a.required(input,'pattern','أدخل العبارة أو النمط.',1),
      category:a.member(input,'category',model.categories.map(row=>row.key)),
      language:a.member(input,'language',model.languages),enabled:input.has('enabled'),evasion:kind !== 'regex' && input.has('evasion')};
  }

  async function showConflict(ctx,op,current) {
    const {model}=current;
    const [kind,surface,category]=op.split('/');
    const isRule=['edit-rule','archive-rule'].includes(op);
    const isEvent=kind === 'decision';
    const source=isEvent ? base+'/events/'+ctx.id : isRule ? base+'/rules/'+ctx.id : base+'/workspace';
    // Fence the failed form before the fresh read, including when that read fails.
    current.conflicts.set(op,null);
    const editor=[...ctx.root.querySelectorAll('[data-web-form]')].find(node=>node.dataset.webForm === 'platform:'+op);
    const slot=editor?.querySelector('[data-moderation-conflict]');
    const updated=await ctx.api(source);
    if (!ctx.active() || !slot?.isConnected) return;
    let summary='', eligible=false;
    if (isEvent) {
      if (publicEvent(model,updated) && id(updated.id) === ctx.id) summary=eventSummary(model,updated);
    } else if (isRule) {
      if (id(updated?.rule?.id) === ctx.id) {
        summary=ruleSummary(model,updated.rule);
        eligible=!updated.rule.archived_at;
      }
    } else if (updated?.capabilities?.can_manage === true) {
      eligible=true;
      if (kind === 'surface') {
        const item=updated.surfaces.find(item=>item.key === surface);
        eligible=Boolean(item);
        if (item) summary=facts(item,[['التفعيل الحالي','enabled']]);
      } else if (kind === 'policy') {
        const item=updated.policies.find(item=>item.surface === surface && item.category === category);
        eligible=Boolean(item);
        if (item) summary=facts(item,[['السياسة الحالية',row=>named(decisions,row.action)]]);
      }
    }
    if (eligible && revision(updated.revision)) current.conflicts.set(op,updated.revision);
    slot.innerHTML=web.notice('النسخة الحالية · '+(revision(updated?.revision) ? number.format(updated.revision) : '—'))+summary
      +(current.conflicts.get(op) ? actions(p.button('use-revision/'+op,'اعتمد النسخة الحالية للتحرير')) : '');
  }

  function useLatest(ctx,op) {
    if (!op.startsWith('use-revision/')) return;
    const key=op.slice('use-revision/'.length);
    const current=pages.get(ctx.root), newest=current?.conflicts.get(key);
    if (!revision(newest)) return;
    const editor=[...ctx.root.querySelectorAll('[data-web-form]')].find(node=>node.dataset.webForm === 'platform:'+key);
    const control=editor?.elements.namedItem('expected_revision');
    if (!control) return;
    control.value=String(newest);
    current.conflicts.delete(key);
    editor.querySelector('[data-moderation-conflict]').replaceChildren();
    return {message:'اعتمدت النسخة الحالية للتحرير. راجع مدخلاتك ثم احفظها عند الجاهزية.'};
  }

  async function save(ctx,op,input) {
    const current=pages.get(ctx.root);
    if (!current) throw valueError('أعد فتح صفحة الرقابة لتحميل الصلاحيات والبيانات الحالية.');
    const {model}=current;
    if (current.conflicts.has(op)) throw valueError('راجع النسخة الحالية قبل إعادة الإجراء.');
    const expected=Number(plain(input,'expected_revision'));
    if (!revision(expected)) throw valueError('تعذّر تحديد إصدار السجل. أعد فتح الصفحة.');
    const [kind,surface,category]=op.split('/');
    let path,method,body={expected_revision:expected}, check=result=>result?.revision === expected+1;
    let message='حُفظ التعديل.';
    if (kind === 'decision') {
      if (model.capabilities.can_review !== true || current.event?.can_review !== true || current.event.status !== 'pending'
        || !Object.hasOwn(reviewChoices,surface)) throw valueError('هذا القرار غير متاح لهذا الحساب أو لهذه الحالة.');
      confirm(input);
      body={...body,decision:surface,reason:a.member(input,'reason',reviewChoices[surface])};
      if (surface === 'reject' && body.reason === 'policy_violation' && current.event.gradeable) {
        body.severity=a.member(input,'severity',Object.keys(penaltyLevels));
      }
      path='/events/'+ctx.id+'/decision';
      method='POST';
      const outcome=surface === 'approve' ? 'approved' : 'rejected';
      check=result=>id(result?.id) === ctx.id && result.status === outcome && result.revision === expected+1;
      message=surface === 'approve' ? 'اعتُمد النص لإعادة الإرسال عبر النموذج الأصلي.' : 'سُجّل رفض النص.';
    } else {
      if (model.capabilities.can_manage !== true) throw valueError('حسابك لا يملك صلاحية تعديل إعدادات الرقابة.');
      if (op === 'create-rule' || op === 'edit-rule' && current.rule && !current.rule.archived_at) {
        path='/rules'+(op === 'edit-rule' ? '/'+ctx.id : '');
        method=op === 'edit-rule' ? 'PATCH' : 'POST';
        body={...body,...ruleBody(model,input)};
        check=result=>result?.revision === expected+1 && Boolean(id(result.rule?.id))
          && (op === 'create-rule' || id(result.rule.id) === ctx.id);
      } else if (op === 'archive-rule' && current.rule && !current.rule.archived_at) {
        confirm(input);
        path='/rules/'+ctx.id;
        method='DELETE';
        check=result=>result?.revision === expected+1 && id(result.rule?.id) === ctx.id && Boolean(result.rule.archived_at);
        message='أُرشفت القاعدة.';
      } else if (kind === 'surface' && model.surfaces.some(row=>row.key === surface)) {
        path='/surfaces/'+surface;
        method='PATCH';
        body.enabled=a.member(input,'enabled',['0','1']) === '1';
      } else if (kind === 'policy' && model.policies.some(row=>row.surface === surface && row.category === category)) {
        path='/policies';
        method='PATCH';
        body.policies=[{surface,category,action:a.member(input,'action',model.actions)}];
      } else return;
    }
    let receipt;
    try {
      receipt=await ctx.api(base+path,{method,body});
    } catch(error) {
      if (error.status === 409 && ctx.active()) await showConflict(ctx,op,current);
      throw error;
    }
    if (!check(receipt)) throw valueError('تعذّر تأكيد الإجراء من الخادم. راجع الحالة قبل تكراره.');
    return {reload:true,message};
  }
})();
