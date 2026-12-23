(() => {
  'use strict';
  const a=window.AqerAdmin, p=window.AqerPlatform, auth=window.AqerAuth, web=window.AqerWeb;
  const {esc,form,plain}=p;
  const base='/admin/infrastructure';
  const common={group:'admin-tools',parent:'admin-infrastructure',requires:['infrastructure.billing.read'],desktopOnly:true,clearOnForbidden:true};
  const providerPattern=/^(cloudflare|google-cloud|firebase|google-maps|gemini|render|supabase)$/;
  const recordPattern=/^(cloudflare|google-cloud|firebase|google-maps|gemini|render|supabase)--([1-9]\d{0,11})$/;
  const state={from:new Date().toISOString().slice(0,7)+'-01',until:new Date().toISOString().slice(0,10),environment:'all',platform:'all',page:1,service:''};
  let pageRoute;
  const knownServices=new Set();
  const labels={ok:'محدّث',partial:'بيانات جزئية',needs_permission:'تحتاج صلاحية',not_configured:'بانتظار الربط',
    service:'الخدمات',subscription:'الاشتراكات',usage:'حسب الاستخدام',cost:'بنود التكلفة',invoice:'فاتورة',payment:'دفعة',documents:'الفواتير والدفعات',
    free:'مجاني',fixed:'ثابت',mixed:'ثابت واستخدام',unknown:'غير متاح',doha:'الدوحة',frankfurt:'فرانكفورت',shared:'مشتركة',web:'الموقع',android:'أندرويد',ios:'آيفون',
    BILLING_OR_RESOURCE_READ_REQUIRED:'يلزم منح صلاحية قراءة المصدر أو الفوترة',
    CLOUDFLARE_READ_CREDENTIAL_REQUIRED:'مرجع اعتماد قراءة Cloudflare غير مجهّز',
    BILLING_EXPORT_REFERENCE_REQUIRED:'مرجع تصدير الفوترة القائم غير متاح',
    BILLING_QUERY_PERMISSION_OR_BUDGET_REQUIRED:'يلزم فحص صلاحية الاستعلام وحده المالي',
    RENDER_READ_CREDENTIAL_REQUIRED:'مرجع قراءة Render غير مجهّز',SUPABASE_READ_CREDENTIAL_REQUIRED:'مرجع قراءة Supabase غير مجهّز',
    OFFICIAL_INVOICE_IMPORT_REQUIRED:'المستند الرسمي مطلوب لإثبات المصروف',GEMINI_OFFICIAL_COST_SOURCE_REQUIRED:'عدادات Gemini متاحة؛ التكلفة الرسمية تحتاج مصدرها',
    PROVIDER_UNAVAILABLE:'تعذّرت قراءة المصدر',PROVIDER_RATE_LIMITED:'بلغت القراءة حد المزود المؤقت',BILLING_EXPORT_PENDING:'بانتظار بيانات الفوترة',
    MONITORING_PAGINATION_LIMIT:'القياسات جزئية؛ يلزم تضييق الفترة أو استكمال صفحات المصدر'};
  const names=[['admin-infrastructure','المزودون'],['admin-infrastructure-services','الخدمات'],['admin-infrastructure-subscriptions','الاشتراكات'],['admin-infrastructure-usage','حسب الاستخدام'],['admin-infrastructure-invoices','الفواتير والدفعات']];
  const money=(value,currency)=>value===null || value===undefined || !currency?'غير متاح':new Intl.NumberFormat('ar-YE',{maximumFractionDigits:6}).format(Number(value))+' '+currency;
  const date=value=>value?a.prettyDate(value):'غير متاح';
  function query(ctx) {
    if(ctx.route!==pageRoute) {
      pageRoute=ctx.route;
      state.page=1;
    }
    return new URLSearchParams(state).toString();
  }
  const describe=value=>labels[value]??value??'غير متاح';
  function syncStatus(provider) {
    const status=provider.status_code==='BILLING_EXPORT_PENDING' ? provider.status_code : provider.sync_status;
    return (provider.stale?'بيانات قديمة · ':'')+describe(status);
  }
  const tabs=()=>`<nav class="infra-nav" aria-label="الخدمات والتكاليف">${names.map(([key,title])=>a.routeLink(key,title)).join('')}</nav>`;
  function filters() {
    return form('infrastructure-filter',p.field('من تاريخ','from',{type:'date',value:state.from,required:true})
      +p.field('إلى تاريخ','until',{type:'date',value:state.until,required:true})
      +a.select('البيئة','environment',[['all','الكل'],['doha','الدوحة'],['frankfurt','فرانكفورت'],['shared','المشتركة']],state.environment)
      +a.select('المنصة','platform',[['all','الكل'],['web','الموقع'],['android','أندرويد'],['ios','آيفون'],['shared','المشتركة']],state.platform)
      +a.select('الخدمة','service',[['','الكل'],...[...knownServices].sort().map(key=>[key,key])],state.service),'عرض الفترة');
  }
  function filter(ctx,op,input) {
    if(op!=='infrastructure-filter')return;
    const from=plain(input,'from'),until=plain(input,'until');
    if(!/^\d{4}-\d{2}-\d{2}$/.test(from)||!/^\d{4}-\d{2}-\d{2}$/.test(until)||from>until)throw p.valueError('تحقق من بداية الفترة ونهايتها.');
    const environment=a.member(input,'environment',['all','doha','frankfurt','shared']);
    const platform=a.member(input,'platform',['all','web','android','ios','shared']);
    Object.assign(state,{from,until,environment,platform,page:1,service:plain(input,'service').slice(0,180)}); return {reload:true};
  }
  const note=()=>web.notice('التكلفة والرصيد المطبّق والمستحق والمدفوع حقول مستقلة. الموارد المشتركة تُحتسب مرة واحدة؛ لا تُنسب لمنصة دون قياس مثبت.')
    +(auth.account()?.roles?.includes('infrastructure_reader')?web.notice('جلسة إدارة مؤقتة للقراءة فقط؛ لا تثبت ملكية الهاتف أو البريد ولا تسمح بتعديل الحسابات.'): '');
  function table(items,columns) {
    if(!items.length)return web.notice('لا توجد سجلات مستلمة تطابق هذه الفترة؛ لا تُعد البيانات الناقصة تكلفة صفر.');
    return `<div class="admin-table-wrap" role="region" tabindex="0" aria-label="سجلات الخدمات والتكاليف"><table class="admin-table"><thead><tr>${columns.map(([title])=>`<th scope="col">${esc(title)}</th>`).join('')}</tr></thead><tbody>${items.map(item=>'<tr>'+columns.map(([title,render])=>`<td data-label="${esc(title)}">${render(item)}</td>`).join('')+'</tr>').join('')}</tbody></table></div>`;
  }
  const literal=key=>item=>esc(describe(item[key]));
  const recordRoute=(provider,id)=>'platform/admin-infrastructure-record/'+provider+'--'+id;
  function records(items,provider) {
    return table(items,[['السجل',r=>esc(r.title)],['المزود',r=>esc(r.provider?.name??provider?.name)],
      ['النوع',literal('kind')],['البيئة',literal('environment')],['المنصة',literal('platform')],
      ['التكلفة / قيمة الفاتورة',r=>esc(money(r.cost,r.currency))],['الرصيد المطبّق',r=>esc(money(r.credit,r.currency))],
      ['المستحق',r=>esc(money(r.invoice_due,r.currency))],['المدفوع المثبت',r=>esc(money(r.paid,r.currency))],
      ['الاستخدام',r=>esc(r.quantity==null?'غير متاح':String(r.quantity)+' '+(r.unit??''))],
      ['الحالة',r=>esc(describe(r.status))],['التفاصيل',r=>a.routeLink(recordRoute(r.provider?.key??provider.key,r.id),'فتح')]]);
  }
  function summary(totals) {
    return totals?.length?a.section('تكلفة الاستخدام المستلمة',a.stats(totals.map(item=>['التكلفة — '+item.currency,money(item.cost,item.currency)]))):web.notice('لم تصل بنود تكلفة موثقة لهذه الفترة.');
  }
  function lineChart(points,title,unit) {
    const byDay=new Map();
    for(const item of points) {
      const amount=item.kind==='cost'?item.cost:item.kind==='payment'?item.paid:item.quantity;
      if(amount!==null && amount!==undefined && Number.isFinite(Number(amount)))byDay.set(item.period_start.slice(0,10),(byDay.get(item.period_start.slice(0,10))??0)+Number(amount));
    }
    const values=[...byDay.entries()].sort(([x],[y])=>x.localeCompare(y));
    if(!values.length)return '';
    const max=Math.max(...values.map(([,v])=>v),0),min=Math.min(...values.map(([,v])=>v),0),span=Math.max(max-min,1e-9);
    const pointsText=values.map(([,v],i)=>`${20+(i/Math.max(1,values.length-1))*680},${155-((v-min)/span)*130}`).join(' ');
    return `<figure class="infra-chart"><figcaption>${esc(title)} — ${esc(unit)}</figcaption><svg viewBox="0 0 720 185" role="img" aria-label="${esc(title)}"><line x1="20" y1="155" x2="700" y2="155" class="infra-axis"/><polyline points="${pointsText}" fill="none" class="infra-line"/>${values.map(([day,v],i)=>`<circle cx="${20+(i/Math.max(1,values.length-1))*680}" cy="${155-((v-min)/span)*130}" r="3"><title>${esc(day+': '+v+' '+unit)}</title></circle>`).join('')}</svg><small>${esc(values[0][0])} — ${esc(values.at(-1)[0])}</small></figure>`;
  }
  function charts(items) {
    const currencies=[...new Set(items.filter(x=>x.kind==='cost'&&x.currency).map(x=>x.currency))];
    const groups=new Map();
    for(const item of items) {
      const key=(item.service_key??'المشتركة')+'|'+item.kind+'|'+(item.kind==='usage'?item.unit??'':item.currency??'');
      if(!groups.has(key))groups.set(key,[]); groups.get(key).push(item);
    }
    return currencies.map(currency=>lineChart(items.filter(x=>x.kind==='cost'&&x.currency===currency),'الإجمالي المستلم',currency)).join('')
      +[...groups.values()].slice(0,20).map(rows=>lineChart(rows,rows[0].kind==='payment'?'الدفعات المثبتة':rows[0].service_key??'المشتركة',rows[0].kind==='usage'?rows[0].unit??'':rows[0].currency??'')).join('')
      +(groups.size>20?web.notice('تظهر أول عشرين سلسلة؛ اختر خدمة محددة لعرض بقية الخدمات.'): '');
  }
  function pager(ctx,op) {
    if(!['prev','next'].includes(op))return;
    state.page=Math.max(1,state.page+(op==='next'?1:-1));return {reload:true};
  }
  a.register('admin-infrastructure',{...common,title:'الخدمات والتكاليف',parent:'admin-tools',
    async show(ctx) {
      const data=await ctx.api(base+'?'+query(ctx));
      return tabs()+a.section('الفترة والنطاق',filters())+note()+summary(data.totals)
        +a.section('المزودون',table(data.items??[],[['المزود',x=>a.routeLink('platform/admin-infrastructure-provider/'+x.key,x.name)],
          ['تكلفة الفترة',x=>esc(x.billing_parent?'ضمن Google Cloud':(x.cost_totals?.map(t=>money(t.cost,t.currency)).join('، ')||'غير متاح'))],
          ['حالة المزامنة',x=>esc(syncStatus(x))],['آخر استهلاك',x=>esc(date(x.last_usage_at))],
          ['آخر تحديث للتكلفة',x=>esc(date(x.last_cost_at))],['آخر مزامنة',x=>esc(date(x.last_synced_at))]]));
    },submit:filter,
  });
  a.register('admin-infrastructure-provider',{...common,title:'خدمات المزود',detail:true,keyPattern:providerPattern,
    async show(ctx) {
      const raw=await ctx.raw(base+'/providers/'+ctx.id+'?'+query(ctx));const data=raw.data;
      return tabs()+a.section(data.provider.name,filters()+a.facts(data.provider,[['الحالة',x=>describe(x.sync_status)],['سبب النقص',x=>describe(x.status_code)],['آخر مزامنة',x=>date(x.last_synced_at)]]))
        +note()+summary(data.totals)+a.section('الخدمات والاشتراكات والاستخدام والفواتير',records(data.items??[],data.provider))+a.pager(raw.meta,state)
        +a.section('منحنيات الاستخدام والتكلفة',charts(data.series??[])||web.notice('بانتظار قياسات المصدر.'))
        +(data.series_truncated?web.notice('المنحنى جزئي؛ اختصر الفترة أو اختر خدمة محددة.'): '');
    },submit:filter,action:pager,
  });
  for(const [key,title,kind] of [
    ['admin-infrastructure-services','الخدمات','service'],
    ['admin-infrastructure-subscriptions','الاشتراكات','subscription'],
    ['admin-infrastructure-invoices','الفواتير والدفعات','documents'],
  ]) {
    a.register(key,{...common,title,async show(ctx) {
      const raw=await ctx.raw(base+'/records?'+query(ctx)+'&kind='+kind);
      return tabs()+a.section('الفترة والنطاق',filters())+note()+a.section(title,records(raw.data?.items??[],{}))+a.pager(raw.meta,state);
    },submit:filter,action:pager});
  }
  a.register('admin-infrastructure-usage',{...common,title:'حسب الاستخدام',async show(ctx) {
    const params=query(ctx);
    const [data,raw]=await Promise.all([ctx.api(base+'/series?'+params),ctx.raw(base+'/records?'+params+'&kind=usage')]);
    for(const item of data.items??[])if(item.service_key)knownServices.add(item.service_key);
    return tabs()+a.section('الفترة والنطاق',filters())+note()+a.section('الاستخدام المستلم',charts(data.items??[])||web.notice('بانتظار قياسات موثقة.'))
      +(data.truncated?web.notice('اختصر الفترة لعرض بقية القياسات.'):'' )+a.section('سجل الاستخدام',records(raw.data?.items??[],{}))+a.pager(raw.meta,state);
  },submit:filter,action:pager});
  a.register('admin-infrastructure-record',{...common,title:'تفاصيل السجل والإيصال',detail:true,keyPattern:recordPattern,
    async show(ctx) {
      const [,provider,id]=recordPattern.exec(ctx.id); const data=await ctx.api(base+'/providers/'+provider+'/records/'+id);
      const r=data.record;
      return tabs()+a.section(r.title,a.facts(r,[['النوع',x=>describe(x.kind)],['المصدر','source'],['مرجع المشروع','project_ref'],['مرجع الحساب','account_ref'],
        ['الحالة','status'],['طريقة الفوترة',x=>describe(x.billing_method)],['بداية الفترة','period_start'],['نهاية الفترة','period_end'],
        ['التكلفة / قيمة المستند',x=>money(x.cost,x.currency)],['الرصيد المطبّق',x=>money(x.credit,x.currency)],['المستحق',x=>money(x.invoice_due,x.currency)],['المدفوع المثبت',x=>money(x.paid,x.currency)],
        ['آخر تحديث من المصدر',x=>date(x.source_updated_at)],['القيمة تقديرية',x=>x.estimated?'نعم — تقدير':'لا']])
        +a.facts(r.details??{},[['الخطة','plan_name'],['الدورة','frequency'],['التجديد','renewal_at'],['ملاحظة المصدر','source_note'],['نسبة الإسناد','project_attribution']])
        +(data.receipt_available?a.button('receipt','افتح الإيصال الرسمي'):web.notice('لا يوجد إيصال رسمي مرفق؛ حالة الاشتراك وحدها لا تثبت دفعًا.')))
        +a.section('الاستخدام والدفعات المرتبطة صراحة',records(data.linked??[],data.provider))+a.section('منحنى الاشتراك',charts(data.linked??[]));
    },async action(ctx,op) {
      if(op!=='receipt')return;
      const [,provider,id]=recordPattern.exec(ctx.id); await a.filePreview(ctx,base+'/providers/'+provider+'/records/'+id+'/receipt','الإيصال الرسمي');
    },
  });
  auth.onChange?.(()=>{knownServices.clear();Object.assign(state,{page:1,platform:'all',environment:'all',service:''});});
})();
