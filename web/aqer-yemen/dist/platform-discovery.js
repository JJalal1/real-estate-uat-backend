(() => {
  'use strict';

  const p=window.AqerPlatform, live=window.AqerLive, auth=window.AqerAuth, web=window.AqerWeb;
  const ui=()=>window.aqUI;
  const states=new WeakMap(), pages=new WeakMap();
  const number=new Intl.NumberFormat('ar-YE-u-nu-latn');
  let pendingSave=null, editingSearch=null;
  const notice=message=>web.notice(message);
  const fault=message=>p.valueError(message);
  const accountScope=()=>`${auth.accountId()}:${auth.scope?.() ?? 0}`;
  const summary=filters=>'<div class="criteria-tags">'+live.filterSummary(filters).map(text=>'<span>'+p.esc(text)+'</span>').join('')+'</div>';

  function checkedSearch(row) {
    if (!row || !p.id(row.id) || typeof row.name!=='string' || !row.name.trim() || row.name.length>120
      || !row.filters || typeof row.filters!=='object' || Array.isArray(row.filters)) throw fault('رد البحث المحفوظ غير مكتمل. حدّث القائمة قبل المتابعة.');
    return row;
  }

  async function readSearches(ctx) {
    const response=await ctx.raw('/saved-searches');
    if (!Array.isArray(response?.data)) throw fault('تعذّر تأكيد قائمة البحوث المحفوظة. أعد تحميلها.');
    return response.data.map(checkedSearch);
  }

  function canonicalCriteria(input) {
    const filters=live.savedFilters(input);
    // Match the existing SanaaRegion aliases before comparing the receipt.
    if (typeof filters.governorate==='string') filters.governorate=filters.governorate.replace(/(?:[أإاآ]مان[ةه]\s+العاصم[ةه]|Amanat[ _-]+(?:Al[ _-]+)?Asimah|Sana[’'ʿ]?a City)/gi,'صنعاء');
    if (filters.governorate_code==='AMANAT_AL_ASIMAH') filters.governorate_code='SANAA';
    return JSON.stringify(Object.fromEntries(Object.keys(filters).sort().map(key=>[key,filters[key]])));
  }

  function confirmedSearch(result,id,requestedFilters) {
    try {
      const row=checkedSearch(result);
      if (id && String(row.id)!==String(id)) throw new Error('Wrong saved search');
      if (!Object.keys(live.savedFilters(row.filters)).length) throw new Error('Empty saved criteria');
      if (requestedFilters && canonicalCriteria(row.filters)!==canonicalCriteria(requestedFilters)) throw new Error('Saved criteria changed');
      return row;
    } catch {
      throw fault('تعذّر تأكيد حفظ شروط البحث من رد الخادم. احتفظنا بالمدخلات؛ افتح البحوث المحفوظة للتحقق قبل إعادة الإرسال.');
    }
  }

  function searchRows(rows) {
    return rows.map(row=>{
      let criteria,canOpen=true;
      try { criteria=summary(row.filters); }
      catch (error) { canOpen=false;criteria=notice(error.inputMessage || 'تحتاج شروط هذا البحث إلى مراجعة.'); }
      const matches=Number.isInteger(row.matching_count) && row.matching_count>=0
        ? '<p class="web-meta">'+number.format(row.matching_count)+' إعلان مطابق الآن</p>' : '';
      return p.surface(row.name,criteria+matches+'<div class="web-actions">'
        +(canOpen?p.button('open-search/'+row.id,'افتح النتائج','primary'):'')
        +p.documentLink('platform/saved-search/'+row.id,'إدارة البحث','secondary')+'</div>');
    }).join('');
  }

  function enumRepair(issues) {
    if (!issues.length) return '';
    const fields = issues.map(({key,label,choices})=>ui().select(label,key,[['','اختر القيمة المقصودة'],...choices],'')
      .replace('<select ', '<select required ')).join('');
    return notice('اختَر القيمة المقصودة لكل شرط قديم غير صالح. ستبقى بقية الشروط كما هي.')
      + p.form('repair-search-enums',fields,'صحّح الشروط المحفوظة');
  }

  p.register('saved-searches',{
    title:'بحوث الحساب المحفوظة',parent:'account',
    async show(ctx) {
      const rows=await readSearches(ctx);
      states.set(ctx.root,{rows:new Map(rows.map(row=>[String(row.id),row]))});
      return p.surface('بحوث حسابك',notice('تُحفظ شروط البحث في حسابك ويمكن فتحها من أجهزتك.')
        +p.links(['save-search','احفظ البحث الحالي'],['browser-searches','روابط البحث القديمة على هذا المتصفح'],['server-catalog','ابحث عن عقار'])
        +'<div class="web-actions">'+p.button('reload','حدّث القائمة')+'</div>')
        +(rows.length?searchRows(rows):notice('لا توجد بحوث محفوظة في حسابك بعد.'));
    },
    action(ctx,operation) {
      const id=/^open-search\/([1-9]\d{0,11})$/.exec(operation)?.[1];
      if (!id) return;
      const row=states.get(ctx.root)?.rows.get(id);
      if (!row) throw fault('حدّث القائمة قبل فتح البحث.');
      live.applyFilters(row.filters);live.applyMode('grid');editingSearch=null;
      return {route:'server-catalog'};
    },
  });

  p.register('saved-search',{
    title:'إدارة البحث المحفوظ',parent:'saved-searches',detail:true,
    async show(ctx) {
      const row=(await readSearches(ctx)).find(row=>String(row.id)===ctx.id);
      if (!row) throw fault('هذا البحث غير متاح في حسابك. حدّث القائمة.');
      const issues=live.invalidSavedEnums(row.filters);
      states.set(ctx.root,{row,issues});
      let criteria,canOpen=true;
      try { criteria=summary(row.filters); } catch(error) {canOpen=false;criteria=notice(error.inputMessage || 'راجع شروط البحث.');}
      return p.surface(row.name,criteria+enumRepair(issues)
        +(canOpen?p.form('rename-search',p.field('اسم البحث','name',{value:row.name,required:true,max:120}),'احفظ الاسم'):'')
        +(canOpen?'<div class="web-actions">'+p.button('edit-search-filters','عدّل الشروط في البحث','primary')+'</div>':'')
        +p.form('delete-search','<label class="platform-toggle"><input type="checkbox" name="confirm" required> احذف هذا البحث من حسابي</label>','حذف البحث')
        +p.links(['saved-searches','بحوث حسابي']));
    },
    action(ctx,operation) {
      if (operation!=='edit-search-filters') return;
      const row=states.get(ctx.root)?.row;
      if (!row) throw fault('أعد تحميل البحث.');
      live.applyFilters(row.filters);live.applyMode('grid');editingSearch={id:String(row.id),name:row.name,scope:accountScope()};
      return {route:'server-catalog',message:'عدّل الفلاتر ثم اضغط احفظ البحث.'};
    },
    async submit(ctx,operation,input) {
      const state=states.get(ctx.root);
      if (operation==='rename-search') {
        const name=p.plain(input,'name');
        if (!name || name.length>120) throw fault('أدخل اسمًا للبحث لا يزيد عن 120 حرفًا.');
        if (!state) throw fault('أعد فتح البحث للتحقق من شروطه.');
        live.savedFilters(state.row.filters);
        const response=await ctx.api('/saved-searches/'+ctx.id,{method:'PATCH',body:{name}});
        const row=confirmedSearch(response,ctx.id,state.row.filters);
        if (row.name!==name) throw fault('تعذّر تأكيد الاسم الجديد. حدّث القائمة للتحقق.');
        return {reload:true,message:'حُفظ اسم البحث.'};
      }
      if (operation==='repair-search-enums') {
        if (!state?.issues.length) throw fault('أعد فتح البحث للتحقق من الشروط التي تحتاج تصحيحًا.');
        const corrected={...state.row.filters};
        for (const {key,label,choices} of state.issues) {
          const choice=p.plain(input,key);
          if (!choices.some(([value])=>value===choice)) throw fault('اختر قيمة صريحة لحقل «'+label+'».');
          corrected[key]=choice;
        }
        const filters=live.savedFilters(corrected);
        const response=await ctx.api('/saved-searches/'+ctx.id,{method:'PATCH',body:{filters}});
        confirmedSearch(response,ctx.id,filters);
        return {reload:true,message:'حُفظت الشروط المصححة في حسابك.'};
      }
      if (operation==='delete-search' && input.has('confirm')) {
        const response=await ctx.raw('/saved-searches/'+ctx.id,{method:'DELETE'});
        if (!response || typeof response.message!=='string') throw fault('تعذّر تأكيد الحذف. حدّث قائمة البحوث للتحقق.');
        if (editingSearch?.id===ctx.id) editingSearch=null;
        return {route:'saved-searches'};
      }
    },
  });

  p.register('save-search',{
    title:'احفظ شروط البحث',parent:'server-catalog',
    show(ctx) {
      const captured=pendingSave?.scope===accountScope()?pendingSave:null;
      const filters=live.savedFilters(captured?.filters ?? live.filters());
      const editing=editingSearch?.scope===accountScope()?editingSearch:null;
      const name=editing?.name || [filters.search,filters.governorate].filter(Boolean).join(' · ') || 'بحث العقارات';
      states.set(ctx.root,{filters,editing});
      if (!Object.keys(filters).length) return p.surface('اختر شروط البحث',notice('حدد شرطًا واحدًا على الأقل قبل حفظ البحث.')+p.links(['server-catalog','افتح البحث']));
      return p.surface(editing?'تحديث البحث «'+editing.name+'»':'حفظ البحث في حسابك',summary(filters)
        +p.form('save-account-search',p.field('اسم البحث','name',{value:name,required:true,max:120}),editing?'احفظ تغييرات البحث':'احفظ البحث')
        +p.links(['server-catalog','راجع شروط البحث'],['saved-searches','بحوث حسابي']));
    },
    async submit(ctx,operation,input) {
      if (operation!=='save-account-search') return;
      const state=states.get(ctx.root),name=p.plain(input,'name');
      if (!state || !Object.keys(state.filters).length || !name || name.length>120) throw fault('راجع اسم البحث وشروطه.');
      const editing=state.editing;
      if (editing && editing.scope!==accountScope()) throw fault('تغيّرت الجلسة. افتح البحث من حسابك مجددًا.');
      // Existing instant/daily saved-search alerts are retired server-side.
      // Saving a new search must not claim or reactivate an alert subscription.
      const result=await ctx.api('/saved-searches'+(editing?'/'+editing.id:''),{
        method:editing?'PATCH':'POST',body:{name,filters:state.filters,...(editing?{}:{alert_frequency:'off'})},
      });
      const row=confirmedSearch(result,editing?.id,state.filters);
      pendingSave=null;editingSearch=null;
      return {route:'saved-searches',message:'البحث «'+row.name+'» محفوظ في حسابك.'};
    },
  });

  const localKey='aqer.web.saved-searches';
  function localSearches() {
    try {
      const rows=JSON.parse(localStorage.getItem(localKey)||'[]');
      return Array.isArray(rows)?rows.filter(row=>row && typeof row.name==='string' && typeof row.route==='string'
        && /^server-catalog(?:\?|$)/.test(row.route) && row.route.length<1600).slice(0,20):[];
    } catch { return []; }
  }
  p.register('browser-searches',{
    title:'روابط البحث على هذا المتصفح',parent:'saved-searches',authorized:false,
    show(ctx) {
      const rows=localSearches();states.set(ctx.root,{local:rows});
      return p.surface('روابط قديمة على هذا المتصفح',notice('هذه الروابط محلية. يمكنك فتح أحدها ثم حفظ شروطه في حسابك بنفسك.')
        +p.rows(rows.map((row,index)=>'<div class="web-row"><span><strong>'+p.esc(row.name)+'</strong></span><div class="web-actions">'
          +p.button('open-browser-search/'+index,'افتح')+p.button('remove-browser-search/'+index,'إزالة')+'</div></div>'))
        +p.links(['saved-searches','بحوث حسابي']));
    },
    action(ctx,operation) {
      const match=/^(open|remove)-browser-search\/(\d{1,2})$/.exec(operation);
      if (!match) return;
      const rows=states.get(ctx.root)?.local,index=Number(match[2]),row=rows?.[index];
      if (!row) throw fault('حدّث قائمة الروابط.');
      if (match[1]==='open') {live.applyFilters(live.readRouteFilters(row.route));live.applyMode('grid');editingSearch=null;return {route:'server-catalog'};}
      try {localStorage.setItem(localKey,JSON.stringify(rows.filter((_,i)=>i!==index)));}
      catch {throw fault('تعذّر تحديث الروابط المحلية.');}
      return {reload:true};
    },
  });

  p.register('favorites-account',{
    title:'مفضلة الحساب',parent:'account',
    async show(ctx) {
      const state=pages.get(ctx.root) ?? {page:1,last:1};pages.set(ctx.root,state);
      const response=await ctx.raw('/favorites?page='+state.page+'&per_page=20');
      const meta=response?.meta;
      if (!Array.isArray(response?.data) || !Number.isInteger(meta?.current_page) || meta.current_page<1
        || !Number.isInteger(meta.last_page) || meta.last_page<1 || !Number.isInteger(meta.total) || meta.total<0) {
        throw fault('تعذّر تأكيد صفحات المفضلة. أعد تحميل القائمة.');
      }
      state.last=meta.last_page;
      if (state.page>state.last) {state.page=state.last;return this.show(ctx);}
      if (meta.current_page!==state.page) throw fault('أعاد الخادم صفحة مختلفة. حدّث المفضلة.');
      const properties=response.data.map(row=>row?.property ?? row);
      if (properties.some(row=>!row || !p.id(row.id) || row.status!=='published' || typeof row.title!=='string')) throw fault('بيانات المفضلة غير مكتملة. حدّث القائمة.');
      const cards=live.cards(properties);
      return p.surface('المفضلة المرتبطة بحسابك',cards?'<div class="live-cards">'+cards+'</div>':notice('لا توجد إعلانات متاحة في مفضلة حسابك.'))
        +'<p class="web-meta">الصفحة '+number.format(state.page)+' من '+number.format(state.last)+' · '+number.format(meta.total)+' إعلان</p>'
        +'<div class="web-actions">'+(state.page>1?p.button('favorites-prev','السابق'):'')
        +(state.page<state.last?p.button('favorites-next','التالي'):'')+p.button('reload','حدّث المفضلة')+'</div>'
        +p.links(['server-catalog','تصفّح الإعلانات'],['account','حسابي']);
    },
    action(ctx,operation) {
      if (!['favorites-next','favorites-prev'].includes(operation)) return;
      const state=pages.get(ctx.root);
      if (!state) throw fault('حدّث القائمة قبل تغيير الصفحة.');
      state.page=Math.max(1,Math.min(state.last,state.page+(operation==='favorites-next'?1:-1)));
      return {reload:true};
    },
  });

  window.AqerSaveWebSearch=async route=>{
    let filters;
    try {filters=live.savedFilters(live.readRouteFilters(route));}
    catch(error) {ui().toast(error.inputMessage || 'راجع شروط البحث.');return;}
    await auth.ready?.();
    if (!auth.signedIn()) {ui().toast('سجّل الدخول لحفظ البحث في حسابك.');ui().openWebRoute('login');return;}
    pendingSave={filters,scope:accountScope()};ui().openWebRoute('save-search');
  };
  window.AqerDiscovery={editingName:()=>editingSearch?.scope===accountScope()?editingSearch.name:'',
    cancelEdit:()=>{editingSearch=null;pendingSave=null;}};
  auth.onChange?.(()=>{pendingSave=null;editingSearch=null;});
})();
