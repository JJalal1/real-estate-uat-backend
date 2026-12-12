(() => {
  'use strict';
  const a = window.AqerAdmin, p = window.AqerPlatform, web = window.AqerWeb;
  const { register, collection, section, table, actions, routeLink, list, select, field, facts, note, actionForm, caption } = a;
  const { id, text, plain, button, valueError } = p;
  const base = '/admin/listing-review', requires=['listings.moderate'], group='admin-tools';
  const queueStates = [['','الطلبات المفتوحة'],['submitted','بانتظار المراجعة'],['under_review','قيد المراجعة'],
    ['returned_for_correction','معاد للتصحيح'],['approved','معتمد'],['rejected_duplicate','مرفوض للتكرار'],['rejected_blocked','مرفوض نهائيًا']];
  const lastLoaded = new WeakMap();

  collection('admin-listings',{
    title:'الإعلانات والمراجعة',group,parent:'admin-tools',requires,path:base + '/queue',detail:'admin-listing-case',
    preview:base + '/listings/{id}',slots:['listings','properties','items'],filterKeys:['review_status'],
    filters:state=>select('حالة المراجعة','review_status',queueStates,state.review_status),
    columns:[['الإعلان','title'],['المعلن',row=>row.owner?.name],['الغرض','purpose','status'],
      ['المراجعة','review_status','status'],['تاريخ الإرسال','submitted_at','date']],
  });

  const coordinates = value => {
    const lat = Number(value?.latitude), lng = Number(value?.longitude);
    return lat >= 11 && lat <= 20.5 && lng >= 40 && lng <= 56 ? 'الموقع مسجل' : 'الموقع غير متاح';
  };
  const mediaType = [['relevant','مطابقة'],['uncertain','غير واضحة'],['unrelated','خارج موضوع الإعلان']];
  const safetyType = [['approved','مقبولة وفق قواعد النشر'],['rejected','مخالفة لقواعد النشر']];
  const compareFields = [
    ['الإعلان','title'],['الغرض','purpose'],['السعر','price'],['الحالة','review_status'],['اسم المعلن',item=>item.owner?.name],
  ];
  const dedupId = item => id(item.property_id ?? item.id);
  const mediaList = item => list(item,'images','property_images');
  const documentList = item => list(item,'proof_documents','documents');
  const candidates = item => list(item,'likely_duplicate_candidates','duplicate_candidates','candidates');

  function evidenceRows(idValue, candidate) {
    const ref = dedupId(candidate);
    return section(text(candidate.title,candidate.property_title,'إعلان مرشح للتكرار'),facts(candidate,compareFields)
      + actions(...mediaList(candidate).filter(img=>id(img.id)).map((img,i)=>
        button('candidate/' + ref + '/' + id(img.id),'صورة ' + (i+1)))));
  }

  register('admin-listing-case',{
    title:'مراجعة الإعلان',group,parent:'admin-listings',detail:true,requires,
    async show(ctx) {
      const result = await ctx.api(base + '/listings/' + ctx.id);
      const item = result?.property ?? result;
      if (!item || id(item.id) !== ctx.id) return section('مراجعة الإعلان',web.notice('الإعلان غير متاح.'));
      lastLoaded.set(ctx.root,item);
      const docs = documentList(item);
      const images = mediaList(item);
      const compare = candidates(item).filter(x=>dedupId(x));
      const events = list(item,'reviews','history','review_history');
      const active = ['submitted','under_review'].includes(item.review_status);
      const owner = item.owner ?? {};
      const canModerate = a.has('listings.moderate');
      const mediaForms = images.map((img,i)=>section('صورة ' + (i+1),
        actions(button('image/' + id(img.id), 'افتح الصورة'))
        + p.details([['ملاءمة الصورة',text(img.relevance_review?.decision,'بانتظار الفحص')],
          ...(img.safety_required ? [['سلامة الصورة',safetyType.find(([key])=>key===img.relevance_review?.safety)?.[1] ?? 'بانتظار الفحص']] : []),
          ['ملاحظة المراجع',img.relevance_review?.reason]])
        + (active && img.relevance_token && canModerate ? actionForm('media/' + id(img.id),'راجع الصورة',
          select('القرار','decision',mediaType,img.relevance_review?.decision)
          + (img.safety_required ? select('سلامة الصورة','safety',[['','اختر نتيجة مراجعة السلامة'],...safetyType],img.relevance_review?.safety) : '')
          + note('سبب القرار')) : ''))).join('');
      return section(item.title,facts(item,[...compareFields,['العملة','currency'],['الموقع',row=>coordinates(row.property_asset)],
        ['المرجع العقاري',row=>row.property_asset?.id],['آخر سبب للمراجعة','last_review_reason']])
        + actions(id(owner.id) && a.has('users.view') ? routeLink('platform/admin-person/' + id(owner.id),'ملف حساب المعلن') : ''))
        + section('الملكية والمستندات',facts(item.ownership_relationship,[['نوع المستند','document_type'],['اسم صاحب المستند','document_owner_name'],
          ['علاقته بالمعلن','relationship_type'],['تطابق الاسم','name_matches_account']])
          + (docs.length ? actions(...docs.filter(doc=>id(doc.id)).map(doc=>button('proof/' + id(doc.id),text(doc.original_name,doc.kind,'عرض المستند'))))
            : web.notice('لا توجد مستندات مرفقة.')))
        + section('صور الإعلان',images.length ? '<div class="admin-cards">' + mediaForms + '</div>' : web.notice('لا توجد صور.'))
        + (item.video?.id ? section('فيديو الإعلان',
          actions(button('video', 'شاهد الفيديو للمراجعة'))
          + (active && canModerate ? actionForm('video-review','حفظ قرار الفيديو',
            select('القرار','decision',[['','اختر نتيجة المشاهدة'],['approved','قبول الفيديو'],['rejected','رفض الفيديو وإعادته للتصحيح']],
              item.video.review === 'pending' ? '' : item.video.review) + note('سبب القرار')) : '')) : '')
        + section('مقارنة الإعلانات المرشحة للتكرار',compare.length ? '<div class="admin-cards">' + compare.map(candidate=>evidenceRows(ctx.id,candidate)).join('') : web.notice('لم تُرجع المراجعة إعلانات مرشحة للتكرار.'))
        + (active && canModerate ? section('قرار المراجعة',
          (item.review_status === 'submitted' ? actionForm('start','ابدأ المراجعة') : '')
          + actionForm('approve','اعتماد ونشر',note('ملاحظة الاعتماد','reason',false) + note('سبب تجاوز احتمال التكرار عند الحاجة','duplicate_review_reason',false))
          + actionForm('return','إعادة للتصحيح',note('التعديلات المطلوبة'))
          + (compare.length ? actionForm('reject-duplicate','رفض للتكرار',select('الإعلان المطابق','candidate_property_id',
            compare.map(row=>[dedupId(row),text(row.title,row.property_title,'إعلان ' + dedupId(row))])) + note('سبب التطابق')) : '')
          + actionForm('reject-final','رفض نهائي',note('وضح سبب الرفض النهائي'))
          + (compare.some(row=>id(row.property_asset_id ?? row.property_asset?.id)) ? actionForm('link-property','الربط بعقار قائم',
            select('العقار المرجعي','property_asset_id',compare.filter(row=>id(row.property_asset_id ?? row.property_asset?.id))
              .map(row=>[id(row.property_asset_id ?? row.property_asset?.id),text(row.title,row.property_title,'العقار المرجعي')])) + note('سبب الربط')) : '')
          + (a.has('listings.manage_blocks') && id(item.property_asset?.id) ? actionForm('transfer','نقل تمثيل العقار',
            note('سبب النقل'),'يُنقل التمثيل إلى المعلن الحالي لهذا الإعلان.') : '')) : '')
        + section('سجل القرار',table(events,[['الإجراء',row=>text(row.action,row.status)],['المراجع',row=>text(row.actor?.name,row.actor_name)],
          ['السبب','reason'],['الوقت','created_at','date']]));
    },
    async action(ctx,op) {
      const item = lastLoaded.get(ctx.root);
      if (!item) return;
      const [key,ref,photo] = op.split('/');
      if (key === 'video' && item.video) {
        const videoModule = await window.AqerApi.loadListingVideo();
        if (!ctx.active()) return;
        a.webPreview('مراجعة فيديو الإعلان',videoModule ? '<div data-admin-video></div>' : web.notice('تعذّر فتح المشغل. أعد المحاولة.'));
        videoModule?.mount(document.querySelector('#panel [data-admin-video]'),item.video,true);
        return;
      }
      if (key === 'proof' && documentList(item).some(row=>id(row.id)===ref)) {
        return a.filePreview(ctx,'/listing-documents/' + ref,'مستند الإعلان');
      }
      if (key === 'image' && mediaList(item).some(row=>id(row.id)===ref)) {
        return a.filePreview(ctx,'/property-media/' + ref,'صورة الإعلان');
      }
      if (key === 'candidate') {
        const candidate = candidates(item).find(row=>dedupId(row)===ref);
        if (candidate && mediaList(candidate).some(row=>id(row.id)===photo)) {
          return a.filePreview(ctx,base + '/listings/' + ctx.id + '/duplicates/' + ref + '/images/' + photo,'صورة الإعلان المرشح');
        }
      }
    },
    async submit(ctx,op,input) {
      a.assertConfirm(input);
      const item = lastLoaded.get(ctx.root);
      if (!item || !['submitted','under_review'].includes(item.review_status)) return;
      const path = base + '/listings/' + ctx.id + '/';
      const media = /^media\/([1-9]\d{0,11})$/.exec(op)?.[1];
      if (media) {
        const image = mediaList(item).find(row=>id(row.id)===media);
        if (!image || !/^[a-f0-9]{64}$/i.test(image.relevance_token ?? '')) throw valueError('أعد تحميل الصورة قبل مراجعتها.');
        return a.change(ctx,input,path + 'media-review','POST',{image_id:Number(media),image_token:image.relevance_token,
          ...(image.safety_required ? {safety:a.member(input,'safety',safetyType.map(([key])=>key))} : {}),
          decision:a.member(input,'decision',mediaType.map(([key])=>key)),reason:a.required(input,'reason','أدخل سبب القرار من خمسة أحرف.',5)},'حُفظت نتيجة فحص الصورة.');
      }
      if (op === 'video-review' && item.video?.id) {
        return a.change(ctx,input,path + 'video-review','POST',{
          video_id:item.video.id,decision:a.member(input,'decision',['approved','rejected']),
          reason:a.required(input,'reason','أدخل سبب القرار من خمسة أحرف.',5),
        },'حُفظ قرار مراجعة الفيديو.');
      }
      if (op === 'start' && item.review_status === 'submitted') return a.change(ctx,input,path + 'start','POST',{},'بدأت المراجعة.');
      if (op === 'approve') return a.change(ctx,input,path + 'approve','POST',{reason:plain(input,'reason'),duplicate_review_reason:plain(input,'duplicate_review_reason')},'اعتُمد الإعلان.');
      if (op === 'return' || op === 'reject-final') return a.change(ctx,input,path + op,'POST',
        {reason:a.required(input,'reason','اكتب سبب القرار بوضوح.',op==='return'?5:10)},'سُجل قرار المراجعة.');
      if (op === 'reject-duplicate') {
        const ref = a.member(input,'candidate_property_id',candidates(item).map(dedupId));
        return a.change(ctx,input,path + op,'POST',{candidate_property_id:Number(ref),reason:a.required(input,'reason','اكتب سبب التطابق.')},'سُجل رفض الإعلان للتكرار.');
      }
      if (op === 'link-property') {
        const ref = a.member(input,'property_asset_id',candidates(item).map(row=>id(row.property_asset_id ?? row.property_asset?.id)).filter(Boolean));
        return a.change(ctx,input,path + op,'POST',{property_asset_id:Number(ref),reason:a.required(input,'reason','اكتب سبب الربط.',5)},'رُبط الإعلان بالعقار.');
      }
      if (op === 'transfer' && a.has('listings.manage_blocks')) {
        const reason = a.required(input,'reason','اكتب سبب النقل من عشرة أحرف.',10);
        if (reason.length > 500) throw valueError('سبب النقل يجب أن يكون ٥٠٠ حرف أو أقل.');
        return a.change(ctx,input,path + 'transfer-representation','POST',{reason},'سُجل نقل التمثيل.');
      }
    },
  });

  collection('admin-publication-blocks',{
    title:'قيود نشر الإعلانات',group,parent:'admin-tools',requires,path:base + '/blocks',detail:'admin-publication-block',
    filterKeys:['active'],filters:state=>select('الحالة','active',[['','الكل'],['1','نشطة'],['0','مرفوعة']],state.active),
    columns:[['العقار','property_asset_id'],['الغرض','purpose','status'],['السبب','reason'],['القيد نشط','is_active'],['وقت التسجيل','created_at','date']],
  });
  register('admin-publication-block',{
    title:'تفاصيل قيد النشر',group,parent:'admin-publication-blocks',detail:true,requires,
    async show(ctx) {
      const data = await ctx.api(base + '/blocks?per_page=100');
      const item = list(data,'blocks','items').find(row=>id(row.id)===ctx.id);
      if (!item) return section('قيد النشر',web.notice('القيد غير متاح في نتائج البحث.'));
      return section('قيد نشر الإعلان',facts(item,[['معرّف العقار','property_asset_id'],['الغرض','purpose'],['السبب','reason'],
        ['القيد نشط','is_active'],['تاريخ الرفع',row=>a.prettyDate(row.lifted_at)]])
        + (item.is_active && a.has('listings.manage_blocks') ? actionForm('lift','رفع قيد النشر',note('سبب رفع القيد')) : ''));
    },
    submit(ctx,op,input) {
      if(op==='lift' && a.has('listings.manage_blocks')) return a.change(ctx,input,base + '/blocks/' + ctx.id + '/lift','POST',
        {reason:a.required(input,'reason','اكتب سبب الرفع من عشرة أحرف.',10)},'رُفع قيد النشر.');
    },
  });
})();
