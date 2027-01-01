(() => {
  'use strict';

  const p = window.AqerPlatform;
  const web = window.AqerWeb;
  const { register, surface, links, rows, row, text, details, form, field, button, plain, id, list, esc } = p;
  const icon = (name, size) => window.aqIcon?.(name, size) ?? '';
  const cities = () => window.aqUI.cityOptions;
  const types = [['apartment','شقة'],['house','منزل'],['villa','فيلا'],['building','عمارة'],['floor','دور'],
    ['land','أرض'],['shop','محل'],['office','مكتب'],['farm','مزرعة']];
  const select = (title,name,choices,value='') => window.aqUI.select(title,name,choices,value);
  const catalog = 'server-catalog';
  let listingMap;
  const listingEditorSnapshots = new WeakMap();
  const listingSteps = new WeakMap();
  const uncertainSave = 'تعذّر تأكيد حفظ المسودة. بياناتك وصورك ما زالت في النموذج. راجع إعلانات حسابك قبل إعادة الحفظ.';
  const listingLink = record => {
    const key = id(record.id);
    return key ? `<a class="web-row" href="#live-property/${key}" data-web-detail="live-property/${key}">
      <span><strong>${esc(text(record.title,'إعلان عقاري'))}</strong><small>${esc(text(record.governorate,record.address))}</small></span></a>` : '';
  };
  const platformListings = (data, keys = ['properties','items']) => rows(list(data,keys).map(listingLink).filter(Boolean));

  const brokerFilters = new WeakMap();
  register('live-brokers', {
    title:'دليل الدلالين والمكاتب',parent:'brokers',authorized:false,
    async show(ctx) {
      const saved = brokerFilters.get(ctx.root) || {search:'',governorate:'',account_type:'',page:1};
      const query = new URLSearchParams({page:saved.page,per_page:15});
      if (saved.search) query.set('search',saved.search);
      if (saved.governorate) { query.set('governorate',saved.governorate); query.set('region_only','1'); }
      if (saved.account_type) query.set('account_type',saved.account_type);
      const response = await window.AqerAuth.request('/brokers?' + query);
      const found = list(response?.data,['brokers','items']);
      const content = found.map(item => row(text(item.office_name,item.name,'ملف معلن'),
        text(item.governorate,item.account_type), id(item.id) ? 'platform/advertiser/' + id(item.id) : ''));
      const pages = response?.meta;
      return surface('دليل الدلالين والمكاتب من خادم الاختبار',
        form('broker-filter',field('اسم الدلال أو المكتب','search',{value:saved.search,max:120})
          + select('المحافظة','governorate',cities(),saved.governorate)
          + select('نوع الحساب','account_type',[['','الكل'],['broker','دلال'],['office','مكتب']],saved.account_type),'بحث')
        + rows(content) + '<div class="web-actions">' + (saved.page > 1 ? button('broker-prev','السابق') : '')
        + (Number(pages?.last_page) > saved.page ? button('broker-next','التالي') : '') + '</div>');
    },
    submit(ctx,op,input) {
      if (op !== 'broker-filter') return;
      brokerFilters.set(ctx.root,{search:plain(input,'search').slice(0,120),governorate:plain(input,'governorate'),
        account_type:plain(input,'account_type'),page:1});
      return { reload:true };
    },
    action(ctx,op) {
      const saved = brokerFilters.get(ctx.root) || {search:'',governorate:'',account_type:'',page:1};
      if (!['broker-prev','broker-next'].includes(op)) return;
      brokerFilters.set(ctx.root,{...saved,page:Math.min(500,Math.max(1,saved.page + (op.endsWith('next') ? 1 : -1)))});
      return { reload:true };
    },
  });

  register('advertiser', {
    detail:true,title:'الملف العام للمعلن',parent:'live-brokers',authorized:false,
    async show(ctx) {
      const [profile, properties, rating] = await Promise.all([
        ctx.api('/advertisers/' + ctx.id + '/profile'),
        ctx.api('/properties?advertiser_id=' + ctx.id + '&per_page=12'),
        ctx.api('/advertisers/' + ctx.id + '/ratings/summary',{authorized:window.AqerAuth.signedIn()}).catch(() => null),
      ]);
      return surface(text(profile.office_name,profile.name,'المعلن'),details([
        ['المحافظة',profile.governorate],['نبذة',text(profile.bio,profile.public_bio)],
        ['التقييم',text(rating?.average,rating?.rating_average,profile.rating_average)],
        ['عدد التقييمات',text(rating?.count,rating?.rating_count,profile.rating_count)],
      ]) + (rating?.my_rating?.status === 'hidden' ? web.notice('تقييمك مخفي عن الزوار. يمكنك التواصل مع الدعم بشأن القرار.') : '')
        + links(['platform/contact-advertiser/' + ctx.id,'راسل المعلن','primary'],
        ['platform/report-advertiser/' + ctx.id,'الإبلاغ عن المعلن'])
        + (window.AqerAuth.signedIn() ? form('rating',select('التقييم من خمس نجوم','rating',
          [[1,'نجمة'],[2,'نجمتان'],[3,'ثلاث نجوم'],[4,'أربع نجوم'],[5,'خمس نجوم']],5)
          + '<label>تعليق اختياري<textarea name="comment" maxlength="1000" rows="3"></textarea></label>',
          'احفظ التقييم','يتحقق الخادم من وجود صفقة مؤكدة بين الطرفين.') : ''))
        + surface('إعلانات المعلن',platformListings(properties));
    },
    async submit(ctx,op,input) {
      if (op !== 'rating') return;
      const value = Number(plain(input,'rating'));
      if (![1,2,3,4,5].includes(value)) throw p.valueError('اختر تقييمًا من نجمة إلى خمس نجوم.');
      const saved=await ctx.api('/advertisers/' + ctx.id + '/rating',
        {method:'PUT',authorized:true,body:{rating:value,comment:plain(input,'comment')}});
      if (!id(saved?.my_rating?.id) || saved.my_rating.rating !== value) {
        throw p.valueError('تعذّر تأكيد حفظ التقييم. راجع حالة تقييمك قبل إعادة الإرسال.');
      }
      return {reload:true,message:'حُفظ تقييمك.'};
    },
  });

  register('favorites-account', {
    title:'مفضلة الحساب',parent:'saved',
    async show(ctx) {
      const result = await ctx.api('/favorites');
      const items = list(result,['favorites','items','properties']).map(item=>item.property ?? item);
      return surface('المفضلة المرتبطة بحسابك',platformListings(items) + links([catalog,'تصفّح الإعلانات'],['account','حسابي']));
    },
  });

  register('listing-engagement', {
    title:'التفاعل مع الإعلان',parent:catalog,detail:true,authorized:false,
    async show(ctx) {
      const signed = window.AqerAuth.signedIn();
      const comments = await ctx.api('/properties/' + ctx.id + '/comments',{authorized:signed});
      const commentsMarkup = rows(list(comments,['comments','items']).map(item =>
        row(text(item.author?.name,item.user_name,item.author_name,'مستخدم عقاري'),text(item.body,item.comment,item.text))
        + (signed && id(item.id) && !item.is_owner && !item.is_mine
          ? links(['platform/report-comment/' + id(item.id),'أبلغ عن التعليق']) : '')));
      return surface('التعليقات والتواصل',links(['live-property/' + ctx.id,'العودة إلى الإعلان'],
        ['platform/contact-property/' + ctx.id,'التواصل مع المعلن','primary'],['platform/report-property/' + ctx.id,'الإبلاغ عن الإعلان'])
        + commentsMarkup
        + (signed ? form('comment',p.paragraph('تعليقك','body',1000),'انشر التعليق')
          + '<div class="web-actions">' + button('favorite-save','احفظ في مفضلة الحساب') + button('favorite-remove','أزل من مفضلة الحساب') + '</div>'
          : links(['login','سجّل الدخول للتعليق والحفظ'])));
    },
    async submit(ctx,op,input) {
      if (op !== 'comment') return;
      const body = plain(input,'body');
      if (body.length < 2) throw p.valueError('اكتب تعليقًا من حرفين على الأقل.');
      const saved=await ctx.api('/properties/' + ctx.id + '/comments',{method:'POST',body:{body},authorized:true});
      if (!id(saved?.id) || typeof saved.body !== 'string') throw p.valueError('تعذّر تأكيد حفظ التعليق. راجع التعليقات قبل إعادة الإرسال.');
      return {reload:true,message:'تم إرسال التعليق.'};
    },
    async action(ctx,op) {
      if (!['favorite-save','favorite-remove'].includes(op)) return;
      await ctx.api('/properties/' + ctx.id + '/favorite',{method:op === 'favorite-save' ? 'PUT' : 'DELETE',authorized:true});
      return {message:op === 'favorite-save' ? 'حُفظ الإعلان في حسابك.' : 'أُزيل الإعلان من مفضلة حسابك.'};
    },
  });

  for (const [key,target,label] of [['report-property','listing','إعلان'],['report-advertiser','advertiser','معلن'],
    ['report-image','listing_image','صورة إعلان'],['report-video','listing_video','فيديو إعلان'],['report-comment','comment','تعليق'],['report-rating','rating','تقييم']]) {
    register(key, {
      title:'بلاغ عن ' + label,parent:catalog,detail:true,
      ...(target === 'listing_image' ? {keyPattern:/^[1-9]\d{0,11}-[1-9]\d{0,11}$/} : {}),
      ...(target === 'listing_video' ? {keyPattern:/^[1-9]\d{0,11}-[0-9a-f-]{36}$/i} : {}),
      async show(ctx) {
        let photo = '';
        if (target === 'listing_image') {
          const [property, image] = ctx.id.split('-');
          const listing = await ctx.api('/properties/' + property,{authorized:false});
          const images = list(listing,['images']);
          const index = images.findIndex(item => id(item.id) === image);
          if (index === -1) return surface('بلاغ عن صورة',web.notice('الصورة لم تعد متاحة في هذا الإعلان.'));
          photo = '<p>' + esc(text(listing.title)) + ' · ' + esc('الصورة ' + (index + 1)) + '</p>';
          const preview = window.AqerApi.mediaUrl(images[index].variants?.thumb ?? images[index].url);
          if (preview) photo += '<img' + window.AqerApi.mediaAttributes(preview) + ' width="160" src="' + esc(preview) + '" alt="الصورة المشار إليها في البلاغ">';
        }
        if (target === 'listing_video') {
          const separator = ctx.id.indexOf('-');
          const listing = await ctx.api('/properties/' + ctx.id.slice(0, separator), {authorized:false});
          if (listing.video?.id !== ctx.id.slice(separator + 1)) return surface('بلاغ عن فيديو', web.notice('الفيديو لم يعد متاحًا.'));
          photo = '<p>' + esc(text(listing.title)) + '</p>';
        }
        return surface('إرسال بلاغ عن ' + label,photo + form('report',
          select('سبب البلاغ','reason',[['fraud','احتيال'],['misleading','معلومات مضللة'],['duplicate','تكرار'],
            ['spam','محتوى مزعج'],['abuse','إساءة'],['privacy','خصوصية'],['harassment','مضايقة'],
            ['impersonation','انتحال الصفة'],['dangerous_content','تهديد أو محتوى خطر'],
            ['child_safety','سلامة القاصرين'],['extortion','ابتزاز'],['threat','تهديد مباشر'],
            ['intellectual_property','انتهاك حقوق المحتوى'],['other','أخرى']])
          + p.paragraph('تفاصيل البلاغ','details',5000),'إرسال البلاغ'));
      },
      async submit(ctx,op,input) {
        if (op !== 'report') return;
        const why = plain(input,'reason'), body = plain(input,'details');
        if (body.length < 5) throw p.valueError('أضف تفاصيل واضحة للبلاغ.');
        const [property, image] = target === 'listing_image' ? ctx.id.split('-') : ['',ctx.id];
        const videoSeparator = ctx.id.indexOf('-');
        let receipt;
        try {
          receipt = await ctx.api('/reports',{method:'POST',body:{target_type:target,
            target_id:target === 'listing_video' ? Number(ctx.id.slice(0, videoSeparator)) : Number(image),
            ...(target === 'listing_video' ? {video_id:ctx.id.slice(videoSeparator + 1)} : {}),
            ...(property ? {property_id:Number(property)} : {}),reason:why,details:body}});
        } catch (error) {
          if (error.code !== 'report_already_received') throw error;
          receipt = {reference:error.reference};
        }
        const reference = typeof receipt?.reference === 'string' ? receipt.reference : '';
        if (ctx.active()) ctx.root.querySelector('[data-platform-body]').innerHTML = surface('تم استلام البلاغ',
          (reference ? '<p>' + esc('رقم البلاغ ' + reference) + '</p>' + links(['platform/report-status/'+reference,'متابعة البلاغ']) : '')
          + links(['help-cases','طلبات الدعم']));
      },
    });
  }

  for (const [key,endpoint] of [['contact-property','/properties/'],['contact-advertiser','/brokers/']]) {
    register(key, {
      title:'التواصل مع المعلن',parent:catalog,detail:true,
      show() {
        return surface('تواصل عبر حسابك',form('open-conversation','<p>ستُفتح محادثة مرتبطة بحسابك لدى عقاري.</p>','افتح المحادثة')
          + (key === 'contact-property' ? '<div class="web-actions">' + button('phone','اعرض رقم الاتصال المتاح') + '</div><div data-contact-result></div>' : ''));
      },
      async submit(ctx,op) {
        if (op !== 'open-conversation') return;
        const data = await ctx.api(endpoint + ctx.id + '/conversation',{method:'POST',body:{}});
        const thread = id(data?.thread?.id ?? data?.thread_id ?? data?.id);
        if (!thread) throw p.valueError('لم يرجع الخادم رابط المحادثة.');
        return {route:'platform/message/' + thread};
      },
      async action(ctx,op) {
        if (op !== 'phone' || key !== 'contact-property') return;
        const data = await ctx.api('/properties/' + ctx.id + '/contact');
        const phone = p.digits(text(data?.phone,data?.contact_phone)).replace(/[\s()-]/g,'');
        const slot = ctx.root.querySelector('[data-contact-result]');
        if (/^\+?\d{7,18}$/.test(phone)) slot.innerHTML = `<a class="secondary" href="tel:${phone}"><bdi>${phone}</bdi></a>`;
        else slot.textContent = 'رقم الاتصال غير متاح لهذا الإعلان.';
      },
    });
  }

  const schema = window.AqerListingSchema;
  const positiveRent = value => Number(schema.normalize('monthly_rent',value)) > 0;
  const auth = window.AqerAuth;
  let expiryEditor=null, expiredInput=null;
  if (window.AqerApi?.webSession) {
    auth.onCookieExpiry(accountId=>{
      const current=expiryEditor;
      if (!current?.editor.isConnected || current.root.closest('[hidden]')) return;
      const values=editorValues(current.editor);
      const fields=[...values].filter(([key,value])=>value!==current.initial.get(key));
      const files=['images','proof_documents'].map(key=>[key,[...current.editor.elements.namedItem(key).files]]);
      if (fields.length || files.some(([,items])=>items.length)) expiredInput={accountId,route:current.root.dataset.platformPage,fields,files};
    });
    auth.onChange(({accountId,reason})=>{
      expiryEditor=null;
      if (expiredInput && reason !== 'cookie-expired' && accountId !== expiredInput.accountId) expiredInput=null;
    });
  }

  function mountExpiryRecovery(ctx,editor) {
    if (!window.AqerApi?.webSession || editor.dataset.expiryReady) return;
    editor.dataset.expiryReady='1';
    expiryEditor={root:ctx.root,editor,initial:editorValues(editor)};
    const retained=expiredInput;
    if (!retained || retained.accountId !== auth.accountId() || retained.route !== ctx.root.dataset.platformPage) return;
    editor.insertAdjacentHTML('afterbegin','<div class="web-actions" data-expired-recovery><p>بقيت مدخلاتك السابقة في هذه الصفحة من المتصفح.</p><button class="secondary" type="button">استعد المدخلات وراجعها</button></div>');
    const recovery=editor.querySelector('[data-expired-recovery]');
    recovery.querySelector('button').addEventListener('click',()=>{
      if (expiredInput !== retained || auth.accountId() !== retained.accountId) return;
      for (const [name,value] of retained.fields) {
        const control=editor.elements.namedItem(name);
        if (control && (!control.options || [...control.options].some(option=>option.value===value))) control.value=value;
      }
      for (const [name,files] of retained.files) {
        const list=new DataTransfer();
        for (const file of files) list.items.add(file);
        const control=editor.elements.namedItem(name);
        if (control && files.length) control.files=list.files;
      }
      expiredInput=null;
      recovery.remove();
      editor.elements.namedItem('title')?.dispatchEvent(new Event('change',{bubbles:true}));
    });
  }
  async function loadEditorProperty(ctx, key, linkedDraft = false) {
    const result = await ctx.api('/properties/'+key);
    const property = result?.property ?? result ?? {};
    if (String(property.id) === String(key) && schema.legacyListing(property) && (linkedDraft || property.status === 'draft')) {
      const envelope = await ctx.api('/properties/'+key+'/sai-management').catch(()=>null);
      if (Number(envelope?.sai_management?.sai_policy_version) === 2) return {...property,sai_policy_version:2};
    }
    return property;
  }
  const sai = window.AqerListingSai;
  const editorContexts = new WeakMap();
  const publicationStates = new WeakMap();
  const editorPolicies = new WeakMap();
  let listingErrorId = 0;

  function editorValues(editor) {
    const values = new FormData();
    for (const control of Array.from(editor.elements)) {
      if (!control.name || control.type === 'file' || ['submit','button'].includes(control.type)) continue;
      if (control.type === 'checkbox') { if (control.checked) values.append(control.name,'1'); }
      else values.append(control.name,control.value);
    }
    return values;
  }

  function listingField(key, values, draft, editing, original = draft) {
    const meta = schema.metadata[key], value = values[key];
    let choices = schema.options[key];
    if (key === 'type' && editing && original.type === 'floor') choices = [...choices,['floor','دور (إعلان سابق)']];
    if (key === 'currency' && editing && value && !choices.some(([choice]) => choice === value)) choices = [...choices,[value,value+' (العملة المسجلة)']];
    if (meta.boolean) choices = [['1','نعم'],['0','لا']];
    if (key === 'floor_number') {
      const maximum = values.type === 'apartment' ? 7 : 50;
      choices = Array.from({length:maximum+1},(_,index)=>[String(index),index === 0 ? 'الأرضي' : String(index)]);
      if (editing && schema.retainsLegacyFloor(original,values) && !choices.some(([choice])=>choice === value)) {
        choices.push([value,value+' (الدور المسجل)']);
      } else if (value && !choices.some(([choice])=>choice === value)) {
        choices.push([value,value+' (راجع الدور قبل الحفظ)']);
      }
    }
    let markup = choices ? select(meta.label,key,key === 'address_mode' ? choices : [['','اختر'],...choices],value)
      : field(meta.label,key,{value,max:meta.max ?? 24,type:['contact_phone','contact_whatsapp'].includes(key) ? 'tel' : 'text',
        inputmode:meta.number && meta.number !== 'phone' ? ['integer','floor'].includes(meta.number) ? 'numeric' : 'decimal' : ''});
    if (key === 'monthly_rent' && editing && original.purpose === 'rent' && !schema.rentProjectionKnown(original)) markup=markup.replace('<input ','<input readonly ');
    if (key === 'address' && values.address_mode === 'structured') markup=markup.replace('<input ','<input readonly ');
    return `<div data-listing-field="${key}"${schema.visible(key,values) ? '' : ' hidden'}>${markup}</div>`;
  }

  function listingFields(draft, editing, original = draft, assisted = false) {
    const values = schema.initial(draft,editing);
    const fields = keys => keys.map(key=>listingField(key,values,draft,editing,original)).join('');
    const grid = keys => '<div class="platform-listing-fields">'+fields(keys)+'</div>';
    const section = (key, title, content) => `<section class="listing-editor-section" data-listing-step="${key}" aria-labelledby="listing-section-${key}"${key === 'identity' ? '' : ' hidden'}>
      <h3 id="listing-section-${key}" tabindex="-1">${title}</h3>${content}</section>`;
    const oldRent = editing && original.purpose === 'rent' && !positiveRent(original.monthly_rent);
    const rentProposal = oldRent && schema.rentProjectionKnown(original) && positiveRent(values.monthly_rent);
    const identity = grid(['purpose','type','tenure_type','title'])
      + (window.AqerWebListingAssistant?.markup(assisted) ?? '');
    const location = grid(['governorate','address','latitude','longitude'])
      + '<details class="platform-disclosure" data-editor-address><summary>تفاصيل العنوان وطريقة كتابته</summary>'
      + '<p class="web-meta">في نمط النص الكامل يُحفظ العنوان كله في تفاصيل الشارع، مع بقاء الجغرافيا التي أدخلتها. لا نستنتج المحافظة أو المدينة من النص. في النمط المفصل تعدّل الحقول التالية ويُحدّث العنوان الكامل منها.</p>'
      + fields(['address_mode'])+grid(schema.addressKeys.filter(key=>key !== 'governorate'))+'</details>'
      + '<details class="platform-disclosure" data-editor-map><summary>اختر الموقع وحدود الأرض على الخريطة</summary>'
      + '<p class="web-meta">اضغط على الخريطة لتثبيت الموقع. لرسم الحدود، اختر وضع الحدود ثم أضف ثلاث زوايا على الأقل.</p>'
      + '<div class="web-actions"><button type="button" class="secondary" data-map-boundary>ابدأ رسم الحدود</button>'
      + '<button type="button" class="secondary" data-map-clear>امسح الحدود</button>'
      + '<button type="button" class="secondary" data-picker-location>اقترب من موقعي</button></div>'
      + (window.AqerGoogleMaps?.placesMarkup() ?? '')
      + '<p role="status" data-map-message></p><div class="platform-pin-map" data-pin-map aria-label="تحديد موقع العقار"></div></details>'
      + `<input type="hidden" name="land_boundary_geojson" value="${esc(values.land_boundary_geojson)}">`
      + '<label>مستندات العقار عند الحاجة<input name="proof_documents" type="file" accept="image/jpeg,image/png,image/webp" multiple></label>'
      + grid(['ownership_document_type','document_owner_name','owner_relationship_type','owner_relationship_note']);
    const specifications = '<p class="web-meta">أدخل المعلومات التي تساعد الباحث على مقارنة العقار بدقة.</p>'
      + grid(['floor_number','unit_number','building_reference','area_value','area_unit','bedrooms','bathrooms','has_parking','building_facade'])
      + '<p class="web-meta">اختر وحدة المساحة مع قيمتها.</p>'
      + `<input type="hidden" name="unit_occupies_entire_floor" value="${esc(values.unit_occupies_entire_floor)}">`
      + '<details class="platform-disclosure"><summary>مواصفات البحث (اختياري)</summary>'
      + grid(['parking_spaces',
        'floors_count','units_per_floor','shop_openings','section_elevator','has_separate_majlis','has_majlis_bathroom','has_yard','land_use','street_width_m',
        'office_rooms','farm_water_source','farm_crop_type'])
      + (values.unit_occupies_entire_floor === '1' ? '<p class="web-meta">نطاق الدور محفوظ كما سُجل في الإعلان السابق.</p>' : '') + '</details>'
      + `<div class="listing-media-card"><h4>صور الإعلان <bdi data-listing-photo-count>(0/12)</bdi></h4>
        <label class="listing-file-action">${icon('image', 20)}إضافة صور
          <input name="images" type="file" aria-label="إضافة صور" accept="image/jpeg,image/png,image/webp" multiple>
        </label>
        <div class="listing-photo-previews" data-listing-photo-previews></div>
        <div data-listing-remote-photos></div>
        ${editing ? '<label class="platform-toggle"><input type="checkbox" name="replace_images">استبدل الصور الحالية بالصور المختارة</label>' : ''}
      </div>
      <div class="listing-media-card" data-listing-video-card><h4>فيديو الإعلان</h4><div data-listing-video-editor></div></div>
      <label>وصف العقار (اختياري)<textarea name="description" maxlength="5000" rows="4">${esc(values.description)}</textarea></label>
      ${window.AqerWebVoice?.markup({label:'إملاء الوصف'}) ?? ''}`;
    const pricing = grid(['price','monthly_rent','currency','contact_phone','contact_whatsapp'])
      + (oldRent && !schema.rentProjectionKnown(original)
        ? web.notice('لم يُعد الخادم بيانات الإيجار اللازمة. تبقى أي قيمة مستعادة في مسودة الحساب فقط؛ تُحفظ التعديلات الأخرى دون تغيير مبلغ العقار.')
        : oldRent ? web.notice('لا يوجد إيجار شهري صالح مسجل لهذا الإعلان. يمكنك حفظ التعديلات الوصفية، أو إدخال إيجار شهري صريح عند تعديل البيانات المالية.') : '')
      + (rentProposal ? '<label class="platform-toggle"><input type="checkbox" name="confirm_monthly_rent">اعتمد الإيجار الشهري المقترح في المسودة لهذا الإعلان</label>' : '')
      + `<details class="platform-disclosure" data-listing-rental${values.purpose === 'rent' ? ' open' : ' hidden'}><summary>شروط الإيجار</summary>`
      + grid(['rental_term_months','advance_months','rental_guarantor','rental_deposit','rental_special_0','rental_special_1','rental_special_2','rental_special_3'])
      + '<p class="web-meta">الشروط الفارغة غير مختارة. يمكن إزالة شرط اختياري بإفراغه.</p></details>';
    return section('identity','نوع الإعلان والعقار',identity) + section('location','موقع العقار',location)
      + section('specifications','المواصفات',specifications) + section('pricing','السعر والتواصل',pricing);
  }

  function renderEditor(ctx, draft = {}, editing = false, options = {}) {
    // An account draft may overlay unsaved fields on an existing property.
    // Compare to the API property, not the restored editor values, on promotion.
    const original = JSON.parse(JSON.stringify(editing && options.original ? options.original : draft));
    const displayed = JSON.parse(JSON.stringify(draft));
    const fullAvailable = editing && schema.legacyListing(original) && String(original.sai_policy_version) === '2'
      && (options.linkedDraft || original.status === 'draft');
    listingEditorSnapshots.set(ctx.root,{original,displayed,editing,fullAvailable,propertyId:editing ? id(draft.id) : '',options:{title:options.title}});
    if (editing && !id(draft.id)) return surface(options.title || 'تعديل الإعلان',web.notice('تعذّر تحديد الإعلان. أعد فتحه من إعلانات حسابك.'));
    if (editing && (original.is_owner === false || original.can_edit === false)) return surface(options.title || 'تعديل الإعلان',web.notice('هذا الإعلان غير متاح للتحرير من هذا الحساب أو في حالته الحالية.'));
    return `<section class="web-surface platform-surface listing-editor-surface"><header class="listing-editor-header">
      <button type="button" class="square flat listing-editor-back" data-listing-back aria-label="الرجوع إلى الصفحة السابقة">${icon('arrow-left', 20)}</button>
      <h2>${esc(options.title || (editing ? 'تعديل إعلان عقاري' : 'إضافة عقار'))}</h2>
      <button type="button" class="square flat" data-listing-missing aria-label="نواقص الإعلان" title="نواقص الإعلان">${icon('list', 22)}</button>
      <bdi data-listing-progress aria-live="polite" aria-label="الخطوة 1 من 4">1/4</bdi></header>`
      +
      (window.AqerListingDrafts?.decorate?.(ctx,displayed,editing) || '')
      + form('listing-save',listingFields(displayed,editing,original,options.assisted)
        + (fullAvailable ? '<label class="platform-toggle listing-upgrade" hidden><input type="checkbox" name="upgrade_listing_input">أرسل النموذج الكامل بالإصدار الحالي بعد استكمال حقوله</label>' : '')
        + `<p id="listing-save-feedback" class="listing-save-feedback" role="status"></p>
           <button type="button" class="primary" data-listing-review-policy hidden>مراجعة الشروط</button>
           <div class="listing-editor-navigation"><button type="button" class="secondary" data-listing-prev>السابق</button>
           <button type="button" class="primary" data-listing-next>التالي</button></div>`,'احفظ بيانات الإعلان') + '</section>';
  }

  function mountListingSteps(editor, ctx) {
    const surface = editor.closest('.listing-editor-surface');
    const steps = Array.from(editor.querySelectorAll('[data-listing-step]'));
    const navigation = editor.querySelector('.listing-editor-navigation');
    const submit = editor.querySelector('button[type=submit]');
    const previous = navigation.querySelector('[data-listing-prev]');
    const next = navigation.querySelector('[data-listing-next]');
    const progress = surface.querySelector('[data-listing-progress]');
    const upgrade = editor.querySelector('.listing-upgrade');
    surface.querySelector('[data-listing-back]').onclick = () => document.getElementById('back').click();
    let active = 0;
    navigation.append(submit);
    editor.noValidate = true;
    const show = (index, focus = false) => {
      active = index;
      const last = index === steps.length - 1;
      steps.forEach((step, position) => { step.hidden = position !== index; });
      previous.disabled = index === 0;
      next.hidden = last;
      submit.hidden = !last;
      if (upgrade) upgrade.hidden = !last;
      progress.textContent = `${index + 1}/${steps.length}`;
      progress.setAttribute('aria-label', `الخطوة ${index + 1} من ${steps.length}`);
      if (index === 2) window.AqerWebVoice?.bind(steps[2], editor.elements.namedItem('description'), ctx.active);
      if (focus) {
        const heading = steps[index].querySelector('h3');
        heading.scrollIntoView({ block:'start' });
        heading.focus({ preventScroll:true });
      }
    };
    const reveal = control => {
      const index = steps.indexOf(control.closest('[data-listing-step]'));
      if (index >= 0 && index !== active) show(index);
      for (let parent = control.closest('details'); parent; parent = parent.parentElement.closest('details')) parent.open = true;
    };
    const invalid = section => Array.from(editor.elements).find(control => section.contains(control)
      && control.willValidate && !control.validity.valid);
    const report = control => { reveal(control); control.reportValidity(); };
    const advance = () => {
      const control = invalid(steps[active]);
      if (control) report(control);
      else show(active + 1, true);
    };
    previous.onclick = () => show(active - 1, true);
    next.onclick = advance;
    surface.querySelector('[data-listing-missing]').onclick = () => {
      const control = invalid(editor);
      const feedback = editor.querySelector('#listing-save-feedback');
      feedback.textContent = control ? 'راجع الحقل المطلوب لإكمال الإعلان.' : 'اكتملت الحقول الأساسية. تُراجع بقية الشروط عند الحفظ والإرسال.';
      if (control) report(control);
    };
    editor.addEventListener('submit', event => {
      if (active < steps.length - 1) {
        event.preventDefault();
        advance();
        return;
      }
      const control = invalid(editor);
      if (control) {
        event.preventDefault();
        report(control);
      }
    });
    listingSteps.set(editor, { reveal });
    const photos = editor.elements.namedItem('images');
    const previews = editor.querySelector('[data-listing-photo-previews]');
    const count = editor.querySelector('[data-listing-photo-count]');
    let objectUrls = [];
    function updatePhotos() {
      objectUrls.forEach(url => URL.revokeObjectURL(url));
      const files = Array.from(photos.files);
      objectUrls = files.slice(0,12).filter(file => /^image\/(jpeg|png|webp)$/.test(file.type)).map(file => URL.createObjectURL(file));
      previews.innerHTML = objectUrls.map(url => `<img src="${esc(url)}" width="74" height="74" alt="" decoding="async">`).join('');
      count.textContent = `(${files.length}/12)`;
    }
    photos.addEventListener('change', updatePhotos);
    const cleanup = new MutationObserver(() => {
      if (editor.isConnected) return;
      objectUrls.forEach(url => URL.revokeObjectURL(url));
      cleanup.disconnect();
    });
    cleanup.observe(document.body, { childList:true, subtree:true });
    show(0);
  }

  async function afterEditor(ctx, editor = ctx.root.querySelector('[data-web-form="platform:listing-save"]')) {
    const snapshot = listingEditorSnapshots.get(ctx.root);
    if (!editor || !snapshot) return;
    editorContexts.set(editor,{ctx,snapshot});
    const originalValues = schema.initial(snapshot.original,true);
    const sync = () => {
      const values = schema.read(editorValues(editor),snapshot.original,snapshot.editing);
      const full = snapshot.fullAvailable && editor.elements.namedItem('upgrade_listing_input')?.checked;
      const address=editor.elements.namedItem('address');
      if(address) address.readOnly=values.address_mode === 'structured';
      const required = new Set(['title','type','purpose','address','currency',values.purpose === 'rent' ? 'monthly_rent' : 'price',
        ...schema.required(values,snapshot.editing && !full ? schema.version(snapshot.original) ?? 1 : 9),
        ...(!snapshot.editing || full ? ['latitude','longitude'] : [])]);
      for (const section of editor.querySelectorAll('[data-listing-field]')) {
        const key=section.dataset.listingField, show=schema.visible(key,values);
        section.hidden=!show;
        for (const control of section.querySelectorAll('input,select,textarea')) {
          control.disabled=!show || key !== 'governorate' && schema.addressKeys.includes(key) && values.address_mode === 'free';
          control.required=show && !control.readOnly && required.has(key)
            && (!snapshot.editing || full || Boolean(originalValues[key]) || values.type !== snapshot.original.type || values.purpose !== snapshot.original.purpose);
        }
      }
      const rental = editor.querySelector('[data-listing-rental]');
      if (rental) rental.hidden=values.purpose !== 'rent';
      const currency=editor.elements.namedItem('currency');
      if (currency?.options) for (const option of currency.options) option.disabled=Boolean(option.value) && values.purpose === 'rent' && option.value !== 'YER'
        && !(snapshot.editing && snapshot.original.purpose === 'rent' && option.value === snapshot.original.currency);
      const areaUnit=editor.elements.namedItem('area_unit');
      if (areaUnit?.options) for (const option of areaUnit.options) option.disabled=Boolean(option.value) && values.type === 'shop' && option.value !== 'sqm';
    };
    const updateAddress = event => {
      const key=event.target.name, mode=editor.elements.namedItem('address_mode'), address=editor.elements.namedItem('address');
      if(!mode || !address || !['address','address_mode',...schema.addressKeys].includes(key)) return;
      if(mode.value === 'free') {
        // The explicit geography remains intact when switching to free text.
        const street=editor.elements.namedItem('street'); if(street) street.value=address.value;
      } else if(key !== 'address') {
        const values=Object.fromEntries(schema.addressKeys.map(name=>[name,editor.elements.namedItem(name)?.value || '']));
        address.value=schema.addressCombined(values);
      }
      sync();
    };
    if (!editor.dataset.listingReady) {
      editor.dataset.listingReady='1';
      editor.querySelector('button[type="submit"]')?.setAttribute('aria-describedby', 'listing-save-feedback');
      editor.addEventListener('input',event=>{clearListingError(event.target);updateAddress(event);});
      editor.addEventListener('change',event=>{clearListingError(event.target);updateAddress(event);sync();});
      mountListingSteps(editor, ctx);
    }
    sync();
    window.AqerWebListingAssistant?.bind(ctx, editor, snapshot);
    mountExpiryRecovery(ctx,editor);
    await window.AqerListingDrafts?.after?.(ctx,editor);
  }

  function clearListingError(control) {
    if (!control.hasAttribute('aria-invalid')) return;
    control.removeAttribute('aria-invalid');
    const help = control.nextElementSibling;
    if (!help?.matches('[data-listing-error]')) return;
    const descriptions = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== help.id);
    if (descriptions.length) control.setAttribute('aria-describedby', descriptions.join(' '));
    else control.removeAttribute('aria-describedby');
    help.remove();
  }

  function focusListingError(editor, error, rentalConditions=[]) {
    if (!editor) return error;
    const aliases = {fixed_sai_amount:'sai_value',broker_sai_rate_percent:'sai_value',sai_choice_basis:'sai_value',
      platform_terms_decision:'platform_terms',rental_conditions:'rental_term_months'};
    const nameFor=key=>{
      const special=/^rental_conditions\.([0-7])\.text$/.exec(key);
      if (special) {
        const index=Number(special[1]);
        if (rentalConditions[index]?.kind !== 'special') return '';
        const position=rentalConditions.slice(0,index).filter(row=>row.kind === 'special').length;
        return Array.from(editor.elements).filter(input=>/^rental_special_[0-3]$/.test(input.name) && input.value.trim())[position]?.name ?? '';
      }
      const name=key.split('.')[0];
      return aliases[name] || name;
    };
    const validationKeys=Object.keys(error.validationErrors ?? {});
    const mapped=(error.invalidFields ?? []).filter(key=>key !== 'rental_conditions'
      || !validationKeys.some(field=>/^rental_conditions\.\d+\.text$/.test(field)));
    const messages = new Map();
    for (const [key, values] of Object.entries(error.validationErrors || {})) {
      const name=nameFor(key);
      if (name && !messages.has(name) && values.length) messages.set(name, values[0]);
    }
    const invalidFields=new Set([...mapped.map(nameFor),...messages.keys()]);
    const invalid=Array.from(editor.elements).filter(control=>invalidFields.has(control.name));
    const labels=[];
    for (const control of invalid) {
      clearListingError(control);
      const section=control.closest('details'); if(section) section.open=true;
      control.setAttribute('aria-invalid','true');
      const title=control.labels?.[0]?.firstChild?.textContent?.trim(); if(title) labels.push(title);
      if (messages.has(control.name)) {
        const help = document.createElement('small');
        help.id = 'listing-error-' + ++listingErrorId;
        help.className = 'listing-field-error';
        help.dataset.listingError = '';
        help.textContent = messages.get(control.name);
        const existing = control.getAttribute('aria-describedby');
        control.setAttribute('aria-describedby', existing ? existing + ' ' + help.id : help.id);
        control.after(help);
      }
    }
    const first = invalid.find(control=>!control.disabled);
    if (first) { listingSteps.get(editor)?.reveal(first); first.focus(); }
    const validation=window.AqerApi?.validationText(error);
    if (validation && labels.length) {
      const summary=window.AqerApi?.moderationMessage?.(error) || 'راجع بيانات الإعلان في الحقول التالية.';
      error.inputMessage=summary+' '+labels.join('، ')+'. '+validation;
    }
    return error;
  }

  function lockEditor(editor) {
    const controls=Array.from(editor?.elements || []).filter(control=>!control.disabled);
    controls.forEach(control=>{control.disabled=true;});
    let released=false;
    return () => { if(!released) controls.forEach(control=>{control.disabled=false;}); released=true; };
  }

  function serializeListing(ctx,input) {
    const snapshot=listingEditorSnapshots.get(ctx.root) || {original:{},editing:false,propertyId:''};
    let propertyInput=input;
    // A restored account draft can know a proposed monthly amount while the
    // owner detail API omits the actual amount. Keep the proposal in the shared
    // checkpoint but do not reinterpret it as a financial edit of the property.
    if(snapshot.editing && snapshot.original.purpose === 'rent' && !positiveRent(snapshot.original.monthly_rent)
      && positiveRent(snapshot.displayed?.monthly_rent) && !input.has('confirm_monthly_rent')
      && schema.normalize('monthly_rent',input.get('monthly_rent')) === schema.normalize('monthly_rent',snapshot.displayed.monthly_rent)) {
      propertyInput=new FormData();
      for(const [key,value] of input) if(key !== 'monthly_rent') propertyInput.append(key,value);
    }
    const full = input.has('upgrade_listing_input');
    if (full && !snapshot.fullAvailable) throw p.valueError('أعد فتح مسودة الإعلان المرتبطة قبل إرسال النموذج الكامل.');
    const serialized=schema.serialize(propertyInput,snapshot.original,snapshot.editing,{full});
    const upload=new FormData();
    for(const [key,value] of Object.entries(serialized.fields)) upload.append(key,value);
    const files=input.getAll('images').filter(file=>file.size);
    if(files.length>12 || files.some(file=>file.size>8*1024*1024 || !/^image\/(jpeg|png|webp)$/.test(file.type))) {
      throw p.valueError('أرفق حتى 12 صورة JPEG أو PNG أو WebP، بحجم يصل إلى 8 ميغابايت للصورة.');
    }
    for(const file of files) upload.append('images[]',file);
    const documents=input.getAll('proof_documents').filter(file=>file.size);
    if(documents.length>5 || documents.some(file=>file.size>10*1024*1024 || !/^image\/(jpeg|png|webp)$/.test(file.type))) {
      throw p.valueError('أرفق حتى 5 صور للمستندات بحجم يصل إلى 10 ميغابايت لكل صورة.');
    }
    for(const file of documents) upload.append('proof_documents[]',file);
    if(input.has('replace_images') && files.length) upload.append('replace_images','1');
    return upload;
  }

  async function saveListing(ctx,input) {
    const editor=ctx.root.querySelector('[data-web-form="platform:listing-save"]');
    const feedback = editor?.querySelector('#listing-save-feedback');
    if (editorPolicies.has(editor)) return null;
    editor?.querySelectorAll('[aria-invalid="true"]').forEach(clearListingError);
    const snapshot=listingEditorSnapshots.get(ctx.root);
    if(!snapshot && ctx.id) throw p.valueError('أعد فتح الإعلان لتحميل بياناته قبل الحفظ.');
    let unlock=()=>{};
    let rentalConditions=[];
    const savingMessage = 'جارٍ حفظ بيانات الإعلان والصور…';
    if (feedback) {
      feedback.dataset.state = 'saving';
      feedback.textContent = savingMessage;
    }
    ctx.status?.(savingMessage);
    try {
      let upload=serializeListing(ctx,input);
      const prepared=await window.AqerListingDrafts?.beforeSave?.(ctx,editor,upload);
      if(prepared === false) { ctx.status?.(''); return null; }
      if(prepared instanceof FormData) upload=prepared;
      if(ctx.active && !ctx.active()) return null;
      if (upload.has('rental_conditions')) rentalConditions=JSON.parse(upload.get('rental_conditions'));
      unlock=lockEditor(editor);
      const data=await ctx.api('/properties'+(snapshot?.propertyId ? '/'+snapshot.propertyId : ''),{method:'POST',body:upload,policyPrompt:false});
      const saved=id(data?.property?.id ?? data?.id);
      if(!saved || snapshot?.propertyId && saved !== snapshot.propertyId) throw p.valueError(uncertainSave);
      await window.AqerListingDrafts?.saved?.(ctx,{property_id:saved,data});
      return {route:'platform/listing-status/'+saved};
    } catch(error) {
      unlock();
      const failure=error.uncertainResponse ? p.valueError(uncertainSave) : error;
      if (ctx.active?.() !== false) {
        const review = editor?.querySelector('[data-listing-review-policy]');
        if (review && error.code === 'ugc_policy_acceptance_required' && window.AqerUgc?.canPrompt(error.policy)) {
          editorPolicies.set(editor,error.policy);
          ctx.status?.('');
          feedback.dataset.state = 'policy';
          feedback.textContent = 'راجع شروط النشر لتتمكن من حفظ بيانات الإعلان.';
          review.hidden = false;
          review.onclick = () => window.AqerUgc.prompt(editorPolicies.get(editor),ctx.scope,() => {
            if (!ctx.active() || !editor.isConnected) return;
            editorPolicies.delete(editor);
            review.hidden = true;
            feedback.textContent = 'تم تسجيل الموافقة. راجع بيانات إعلانك ثم احفظها.';
            editor.querySelector('button[type=submit]').focus();
          });
          return null;
        }
        focusListingError(editor,failure,rentalConditions);
        if (feedback) {
          feedback.dataset.state = 'error';
          feedback.textContent = p.errorMessage(failure);
        }
      }
      throw failure;
    } finally {
      unlock();
      if (feedback?.dataset.state === 'saving') feedback.textContent = '';
    }
  }

  window.AqerListingEditor=Object.freeze({render:renderEditor,after:afterEditor,serialize:serializeListing,save:saveListing,loadProperty:loadEditorProperty,
    read(editor) {
      const entry=editorContexts.get(editor);
      const values=schema.read(editorValues(editor),entry?.snapshot.original,entry?.snapshot.editing);
      return {...values,rental_conditions:values.purpose === 'rent' ? schema.rental(values,entry?.snapshot.original) : []};
    },
    snapshot(root) { const data=listingEditorSnapshots.get(root); return data ? JSON.parse(JSON.stringify(data)) : null; },
  });

  function saiOptions(property,policy,mode,selected='') {
    return [['','اختر السعي'],...sai.choices(property,policy,mode).map(option=>[option.text,
      mode === 'fixed' ? `${option.text} ${property.currency}` : `${option.value}%`])];
  }

  function publicationForm(ctx,property,policy,access,envelope) {
    const management=envelope?.sai_management, basis=sai.basis(property);
    const valid=sai.policyValid(policy,property.purpose);
    publicationStates.set(ctx.root,{property,policy,access,management,basis});
    if(!valid || !basis) return web.notice(property.purpose === 'rent' && property.monthly_rent == null
      ? 'لا يمكن تأكيد السعي قبل وصول الإيجار الشهري الصحيح من الخادم. لا نستخدم السعر المسجل بديلًا عنه.'
      : 'تعذّر التحقق من السعر أو سياسة السعي الحالية. أعد فتح الإعلان بعد تحديث بيانات الخادم.')+button('reload-sai','أعد تحميل حالة الإعلان');
    const confirmed=sai.confirmed(property,management,policy), chosen=confirmed ? sai.selection(management) : null;
    const mode=chosen?.mode || 'fixed';
    const summary=confirmed ? details([['السعي المحفوظ',schema.digits(management.public_display_text) || (mode === 'fixed' ? chosen.text+' '+property.currency : chosen.value+'%')],
      ['من يتحمل السعي',management.payer_label || management.payer]])
      + '<p class="web-meta">تبقى شروط السعي المحفوظة كما هي عند إرسال الإعلان دون تغيير اختيارها.</p>'
      : web.notice(management?.configured ? 'تغير أساس السعي أو كانت الشروط من إصدار سابق. اختر السعي للسعر والعملة الحاليين.' : 'اختر نوع السعي وقيمته للسعر والعملة الحاليين.');
    return summary+form('listing-submit',select('نوع السعي','sai_amount_type',[['fixed','مبلغ ثابت'],['percentage','نسبة مئوية']],mode)
      + select('قيمة السعي','sai_value',saiOptions(property,policy,mode),chosen?.text || '')
      + `<input type="hidden" name="sai_basis" value="${esc(basis.signature)}">`
      + `<p class="web-meta" data-sai-payer>عند اختيار شروط جديدة يتحمل السعي ${esc(policy.payer_label || (policy.payer === 'tenant' ? 'المستأجر' : 'المشتري'))}.</p>`
      + (web.financialDisclosureLink?.() ?? '')
      + `<label class="platform-toggle" data-sai-terms${confirmed && sai.reusable(property,management,policy,mode,chosen.text) ? ' hidden' : ''}><input name="platform_terms" type="checkbox">${esc(policy.platform_terms_message || 'أوافق على شروط نسبة التطبيق')}</label>`
      + (access?.upgrade_required ? '<label class="platform-toggle"><input name="upgrade" type="checkbox" required>أوافق على ترقية حسابي إلى دلال لنشر إعلان إضافي</label>' : '')
      + '<label class="platform-toggle"><input name="confirm" type="checkbox" required>راجعت البيانات وأريد إرسال الإعلان للمراجعة</label>','أرسل للمراجعة');
  }

  function afterPublication(ctx) {
    const editor=ctx.root.querySelector('[data-web-form="platform:listing-submit"]'), state=publicationStates.get(ctx.root);
    if(!editor || !state?.basis) return;
    editor.addEventListener('input',event=>clearListingError(event.target));
    const mode=editor.elements.namedItem('sai_amount_type'), value=editor.elements.namedItem('sai_value');
    const sync=() => {
      const retained=sai.reusable(state.property,state.management,state.policy,mode.value,value.value);
      const needsTerms=!retained && (sai.decimal(value.value)?.value ?? 0)>0;
      const label=editor.querySelector('[data-sai-terms]'), terms=editor.elements.namedItem('platform_terms');
      label.hidden=!needsTerms; terms.disabled=!needsTerms; terms.required=needsTerms;
      value.required=true;
    };
    mode.addEventListener('change',() => {
      value.innerHTML=saiOptions(state.property,state.policy,mode.value).map(([key,label])=>`<option value="${esc(key)}">${esc(label)}</option>`).join('');
      value.value=''; sync();
    });
    value.addEventListener('change',sync); sync();
  }

  function disposePicker() {
    if (!listingMap) return;
    listingMap.remove();
    listingMap = null;
  }
  window.AqerDisposeListingMap = disposePicker;

  async function openPicker(disclosure, fallbackOnly = false) {
    const panel = disclosure.querySelector('[data-pin-map]');
    const status = disclosure.querySelector('[data-map-message]');
    if (panel.dataset.ready) {
      listingMap?.invalidateSize();
      return;
    }
    panel.dataset.ready = 'true';
    status.textContent = 'جارٍ تحميل الخريطة…';
    const validPoint = point => point?.every(Number.isFinite) && Math.abs(point[0]) <= 90 && Math.abs(point[1]) <= 180;
    try {
      const map = await window.AqerExplore.createInteractiveMap(panel, {
        picker: true, fallbackOnly,
        onFailure: () => {
          if (!panel.isConnected || !disclosure.open) { disposePicker(); delete panel.dataset.ready; return; }
          disposePicker();
          delete panel.dataset.ready;
          void openPicker(disclosure, true);
        },
      });
      if (!map || !panel.isConnected || !disclosure.open) {
        map?.remove();
        delete panel.dataset.ready;
        return;
      }
      const editor = disclosure.closest('form');
      const latitude = editor.elements.namedItem('latitude'), longitude = editor.elements.namedItem('longitude');
      const boundary = editor.elements.namedItem('land_boundary_geojson');
      const begin = disclosure.querySelector('[data-map-boundary]');
      const reset = disclosure.querySelector('[data-map-clear]');
      const locate = disclosure.querySelector('[data-picker-location]');
      const initial = latitude.value && longitude.value ? [Number(latitude.value),Number(longitude.value)] : null;
      const valid = validPoint(initial);
      map.setView(valid ? initial : [15.355,44.20],valid ? 15 : 11);
      let drawing = false, corners = [], live = true;
      if (valid) map.setPoint(initial, '#087c7c');
      try {
        const geometry = JSON.parse(boundary.value);
        if (geometry.type === 'Polygon') corners = geometry.coordinates[0].slice(0,-1);
      } catch { /* No prior boundary. */ }

      function showBoundary(update = true) {
        map.setArea(corners.map(([lon,lat])=>[lat,lon]));
        if (update) {
          boundary.value = corners.length >= 3 ? JSON.stringify({type:'Polygon',coordinates:[[...corners,corners[0]]]}) : '';
          boundary.dispatchEvent(new Event('input', { bubbles: true }));
        }
      }
      showBoundary(false);
      begin.onclick = () => {
        if (editor.elements.namedItem('type').value !== 'land') {
          status.textContent = 'رسم الحدود متاح عند اختيار نوع العقار «أرض».';
          return;
        }
        drawing = !drawing;
        begin.textContent = drawing ? 'أنهِ رسم الحدود' : 'ابدأ رسم الحدود';
        begin.setAttribute('aria-pressed',String(drawing));
        status.textContent = drawing ? 'أضف زوايا حدود الأرض على الخريطة.' : 'يمكنك الآن تثبيت نقطة الموقع.';
      };
      reset.onclick = () => { corners=[]; showBoundary(); status.textContent='مُسحت حدود الأرض.'; };
      map.onClick(([lat, rawLongitude]) => {
        const lng = ((rawLongitude + 180) % 360 + 360) % 360 - 180;
        if (drawing) {
          if (corners.length >= 30) {status.textContent='الحد الأقصى 30 نقطة.';return;}
          corners.push([Number(lng.toFixed(6)),Number(lat.toFixed(6))]);
          showBoundary();
          status.textContent = 'عدد نقاط الحدود: ' + corners.length;
        } else {
          latitude.value = lat.toFixed(6);
          longitude.value = lng.toFixed(6);
          latitude.dispatchEvent(new Event('input', { bubbles: true }));
          longitude.dispatchEvent(new Event('input', { bubbles: true }));
          map.setPoint([lat, lng], '#087c7c');
          status.textContent = 'تم تحديد موقع العقار.';
        }
      });
      locate.onclick = () => {
        if (!window.isSecureContext || !navigator.geolocation) {
          status.textContent = 'تحديد الموقع متاح من متصفح يدعم الميزة على اتصال آمن.';
          return;
        }
        locate.disabled = true;
        navigator.geolocation.getCurrentPosition(({ coords }) => {
          if (!live || !panel.isConnected) return;
          locate.disabled = false;
          const coordinates = [coords.latitude, coords.longitude];
          if (!validPoint(coordinates)) return;
          map.setView(coordinates.map(value => Number(value.toFixed(2))), 15);
          status.textContent = 'اضغط على الخريطة لتأكيد موقع العقار.';
        }, () => {
          if (!live || !panel.isConnected) return;
          locate.disabled = false;
          status.textContent = 'تعذّر تحديد موقعك. اختر الموقع على الخريطة.';
        }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 0 });
      };
      const unbindPlaces = window.AqerGoogleMaps?.bindPlaces(disclosure, map, () => {
        status.textContent = 'اضغط على الخريطة لتثبيت موقع العقار.';
      });
      listingMap = { invalidateSize: () => map.invalidateSize(), remove() {
        live = false;
        locate.disabled = false;
        begin.onclick = reset.onclick = locate.onclick = null;
        unbindPlaces?.();
        map.remove();
        delete panel.dataset.ready;
      } };
      status.textContent = 'الخريطة جاهزة لاختيار الموقع.';
    } catch {
      delete panel.dataset.ready;
      status.textContent = 'تعذّر تحميل الخريطة. يمكنك إدخال الإحداثيات في النموذج.';
    }
  }
  document.addEventListener('toggle', event => {
    if (event.target.matches?.('[data-editor-map][open]')) void openPicker(event.target);
  }, true);

  for (const [key, title, editing, assisted] of [
    ['listing-create', 'إضافة إعلان عقاري', false, false],
    ['listing-create-assisted', 'إضافة إعلان عقاري', false, true],
    ['listing-edit', 'تعديل إعلان عقاري', true, false],
  ]) {
    register(key,{
      title,parent:'account-listings',detail:editing,
      async show(ctx) {
        let draft=editing ? await loadEditorProperty(ctx,ctx.id) : {};
        if(window.AqerListingDrafts?.optionalProperty) draft=await window.AqerListingDrafts.optionalProperty(ctx,draft) ?? draft;
        return renderEditor(ctx,draft,editing,{title,assisted});
      },
      after(ctx) { return afterEditor(ctx); },
      submit(ctx,op,input) { return op === 'listing-save' ? saveListing(ctx,input) : null; },
    });
  }

  const completionLabels={all:'الكل',sold:'تم البيع',rented:'تم التأجير'};
  const reviewLabels={returned_for_correction:'مرفوض',rejected_blocked:'مرفوض',rejected_duplicate:'مرفوض',
    legacy_rejected:'مرفوض',submitted:'قيد المراجعة',under_review:'قيد المراجعة'};
  const listingLabels={published:'منشور',draft:'مسودة',paused:'متوقف',archived:'مؤرشف'};
  const isComplete = item => ['sold','rented'].includes(item?.availability_status);
  const canCorrect = item => item?.review_status === 'returned_for_correction' && item.is_owner !== false && item.can_edit === true && !isComplete(item);
  const canDeleteReturned = item => canCorrect(item) && item.can_delete === true;
  const publishedOwner = item => item?.is_owner === true && item.status === 'published' && item.availability_status === 'available';
  const canReduce = item => item?.is_owner === true && item.can_reduce_price === true;
  const accountListingPages = new WeakMap();
  const managedProperties = new WeakMap();
  const reductionButton = key => `<button type="button" class="secondary price-reduction-action" data-web-action="platform:reduce-price/${key}">${icon('price-down',18)}تخفيض السعر</button>`;
  const managedPrice = (item, key) => `<span class="managed-listing-price" data-managed-price="${key}">${window.AqerLive.propertyPrice(item)}</span>`;

  async function reducePrice(ctx, item, key) {
    if (!canReduce(item)) return;
    await window.AqerApi.loadAsset('web-price-reduction.js');
    if (!ctx.active()) return;
    await window.AqerPriceReduction.open(ctx, key, canReduce, property => {
      window.AqerLive.invalidatePrices();
      const price = ctx.root.querySelector('[data-managed-price="'+key+'"]');
      if (price && property) price.innerHTML = window.AqerLive.propertyPrice(property);
      if (property && !canReduce(property)) {
        const control = ctx.root.querySelector('[data-web-action="platform:reduce-price/'+key+'"]');
        if (control) control.hidden = true;
      }
      ctx.status(property ? 'تم تخفيض السعر.' : 'تم تخفيض السعر. حدّث الصفحة لعرض السعر الحالي.');
    });
    requestAnimationFrame(() => {
      if (ctx.active()) ctx.root.querySelector('[data-web-action="platform:reduce-price/'+key+'"]')?.focus({preventScroll:true});
    });
  }

  function accountPropertyCard(item) {
    const key=id(item.id), title=text(item.title,'إعلان');
    const status=completionLabels[item.availability_status] ?? reviewLabels[item.review_status]
      ?? listingLabels[item.status] ?? text(item.status,item.lifecycle_status);
    const reason=reviewLabels[item.review_status] === 'مرفوض' ? text(item.last_review_reason) : '';
    if(!key) return row(title,status);
    const photo=item.images?.find(image=>image.is_primary) ?? item.images?.[0] ?? item.main_image ?? item.image_urls?.[0];
    const edit=canCorrect(item) || publishedOwner(item) && item.can_edit === true;
    const reduce=canReduce(item);
    const operations=edit || reduce ? `<details class="listing-card-operations"><summary class="secondary" aria-label="إجراءات ${esc(title)}">${icon('more', 20)}</summary>
      <div class="web-actions">${edit ? p.documentLink('platform/listing-edit/'+key,'تعديل','secondary') : ''}${reduce ? reductionButton(key) : ''}${canDeleteReturned(item) ? button('erase-listing/'+key,'حذف') : ''}</div></details>` : '';
    const link=`<a class="web-row account-listing-row" href="#platform/listing-status/${key}" data-web-detail="platform/listing-status/${key}">`
      +(window.AqerPrivateMedia?.markup(photo,title) || '')
      +`<span><strong>${esc(title)}</strong><small>${esc(status)}</small>${item.status === 'published' ? managedPrice(item,key) : ''}${reason ? '<small>'+esc(reason)+'</small>' : ''}</span></a>`;
    return operations ? '<div class="listing-card-with-actions">'+link+operations+'</div>' : link;
  }

  for (const [key,title,collection] of [['account-listings','عقاراتي','active'],['completed-properties','العقارات المكتملة','completed']]) {
    register(key,{
      title,parent:collection === 'completed' ? 'broker-live' : 'my-listings',
      async show(ctx) {
        const state=accountListingPages.get(ctx.root) ?? {page:1,completion:'all',last:1};
        accountListingPages.set(ctx.root,state);
        const query='view=workspace&per_page=25&page='+state.page+'&collection='+collection
          +(collection==='completed' ? '&completion='+state.completion : '');
        const result=await ctx.raw('/properties/mine/list?'+query);
        state.last=Math.max(1,Number(result?.meta?.last_page)||1);
        if (state.page>state.last) {state.page=state.last;return this.show(ctx);}
        if (result?.meta?.collection && result.meta.collection!==collection ||
          collection==='completed' && result?.meta?.completion && result.meta.completion!==state.completion) {
          throw p.valueError('تعذّر تأكيد نوع قائمة العقارات. حدّث الصفحة.');
        }
        const items=list(result?.data,['properties','listings','items']).filter(item=>isComplete(item)===(collection==='completed')
          && (state.completion==='all' || item.availability_status===state.completion));
        state.items=new Map(items.map(item=>[id(item.id),item]));
        const nav=collection==='active'
          ? links(['listing-create','أضف إعلانًا','primary'],['account-drafts','مسودات الحساب'],['completed-properties','العقارات المكتملة'])
          : '<div class="web-actions" aria-label="تصفية العقارات المكتملة">'+Object.entries(completionLabels).map(([value,label])=>
            `<button type="button" class="secondary" data-web-action="platform:listings-completion/${value}" aria-pressed="${state.completion===value}">${label}</button>`).join('')+'</div>';
        const page=state.page;
        return surface(collection==='active'?'إعلانات حسابي':title,nav
          +(items.length?rows(items.map(accountPropertyCard)):web.notice('لا توجد عقارات في هذه القائمة.'))
          + (state.last>1 || page>1 ? '<nav class="web-actions" aria-label="صفحات إعلانات حسابي">'
            + (page>1?button('listings-prev','السابق'):'')
            + '<span>صفحة '+new Intl.NumberFormat('ar-YE-u-nu-latn').format(page)+'</span>'
            + (page<state.last?button('listings-next','التالي'):'')+'</nav>' : ''));
      },
      after(ctx,slot) {return window.AqerPrivateMedia?.mount(slot,ctx.scope);},
      action(ctx,op) {
        const state=accountListingPages.get(ctx.root);
        if (!state) return;
        if (['listings-prev','listings-next'].includes(op)) {
          state.page=Math.max(1,Math.min(state.last,state.page+(op==='listings-next'?1:-1)));
          return {reload:true};
        }
        const completion=/^listings-completion\/(all|sold|rented)$/.exec(op)?.[1];
        if (collection==='completed' && completion) {
          state.completion=completion;state.page=1;
          return {reload:true};
        }
        const reduction=/^reduce-price\/([1-9]\d{0,11})$/.exec(op)?.[1];
        if (collection==='active' && reduction) return reducePrice(ctx,state.items?.get(reduction),reduction);
        const property=/^erase-listing\/([1-9]\d{0,11})$/.exec(op)?.[1];
        const shown=state.items?.get(property);
        if (collection!=='active' || !property || !canDeleteReturned(shown)) return;
        p.confirmRemoval(ctx,{
          title:'حذف الإعلان',label:'تأكيد حذف الإعلان',description:'سيُحذف إعلان «'+text(shown.title,'العقار')+'».',
          async perform() {
            const raw=await ctx.api('/properties/'+property),current=raw?.property ?? raw;
            if (id(current?.id)!==property || current.is_owner!==true || !canDeleteReturned(current)) {
              throw p.valueError('تغيّرت حالة الإعلان. أغلق النافذة وحدّث عقاراتي قبل المتابعة.');
            }
            const receipt=await ctx.raw('/properties/'+property,{method:'DELETE'});
            if (typeof receipt?.message!=='string' || !receipt.message.trim()) throw p.valueError('تعذّر تأكيد حذف الإعلان. حدّث عقاراتي للتحقق.');
          },
          complete(current) {if (current) {window.aqUI.refresh();window.aqUI.toast('حُذف الإعلان.');}},
        });
      },
    });
  }

  register('listing-status', {
    detail:true,title:'حالة الإعلان',parent:'account-listings',
    async show(ctx) {
      const raw=await ctx.api('/properties/'+ctx.id);
      const property=raw?.property ?? raw;
      managedProperties.set(ctx.root,property);
      const state=text(property?.status,property?.lifecycle_status), review=text(property?.review_status);
      const reviewLabel={
        submitted:'أُرسل الإعلان للمراجعة.',
        under_review:'الإعلان قيد المراجعة.',
        returned_for_correction:'أعاد فريق المراجعة الإعلان للتصحيح.',
        rejected_blocked:'مُنع نشر الإعلان بقرار المراجعة.',
        rejected_duplicate:'رُفض نشر الإعلان باعتباره مكررًا.',
      }[review];
      const canSubmit=typeof property?.can_submit === 'boolean' ? property.can_submit
        : !['submitted','under_review','rejected_blocked','rejected_duplicate'].includes(review)
          && (state === 'draft' || review === 'returned_for_correction');
      const [proofs,rules]=await Promise.all([
        ctx.api('/properties/'+ctx.id+'/proof-documents'),
        canSubmit ? Promise.all([
          ctx.api('/listing-sai-policy?purpose='+encodeURIComponent(property.purpose)+'&sai_policy_version=2'),
          ctx.api('/listing-access'),ctx.api('/properties/'+ctx.id+'/sai-management'),
        ]) : null,
      ]);
      if(!rules) publicationStates.delete(ctx.root);
      return surface(text(property?.title,'حالة الإعلان'),details([['الحالة',listingLabels[state] ?? state],
        ['السعر',property?.price,() => managedPrice(property,ctx.id)],['المحافظة',property?.governorate]])
        + (reviewLabel ? web.notice(reviewLabel) : '')
        + (reviewLabel && property.is_owner === true && property.last_review_reason ? web.notice(text(property.last_review_reason)) : '')
        + links(...(property.can_edit === false ? [] : [['platform/listing-edit/'+ctx.id,'تعديل الإعلان']]),
          ['platform/listing-decision/'+ctx.id,'ملاحظات المراجعة'])
        + (canReduce(property) ? '<div class="web-actions">'+reductionButton(ctx.id)+'</div>' : '')
        + list(proofs).filter(doc=>id(doc.id)).map(doc=>button('view-proof/'+id(doc.id),text(doc.original_name,'فتح مستند العقار'))).join('')
        + (rules ? publicationForm(ctx,property,...rules) : ''));
    },
    after:afterPublication,
    async action(ctx,op) {
      if(op === 'reload-sai') return {reload:true};
      if(op === 'reduce-price/'+ctx.id) return reducePrice(ctx,managedProperties.get(ctx.root),ctx.id);
      const match=/^view-proof\/([1-9]\d{0,11})$/.exec(op);
      if(match) await window.AqerAdmin.filePreview(ctx,'/listing-documents/'+match[1],'مستند العقار');
    },
    async submit(ctx,op,input) {
      if(op !== 'listing-submit') return;
      if(!input.has('confirm')) throw p.valueError('أكّد رغبتك في إرسال الإعلان.');
      const state=publicationStates.get(ctx.root), editor=ctx.root.querySelector('[data-web-form="platform:listing-submit"]');
      if(!state?.basis || !sai.policyValid(state.policy,state.property.purpose)) throw p.valueError('أعد فتح حالة الإعلان لتحميل السعر وشروط السعي الحالية.');
      if(state.access?.upgrade_required && !input.has('upgrade')) throw p.valueError('راجع ترقية الحساب المطلوبة قبل الإرسال.');
      const mode=plain(input,'sai_amount_type'), value=plain(input,'sai_value'), propertyPath='/properties/'+ctx.id;
      const unlock=lockEditor(editor);
      try {
        const [raw,envelope]=await Promise.all([ctx.api(propertyPath),ctx.api(propertyPath+'/sai-management')]);
        const property=raw?.property ?? raw, management=envelope?.sai_management;
        const basis=sai.basis(property);
        if(!basis || basis.signature !== state.basis.signature || plain(input,'sai_basis') !== basis.signature) {
          throw p.valueError('تغير السعر أو العملة أو الغرض. أعد تحميل حالة الإعلان واختر السعي مرة أخرى.');
        }
        if(property.can_submit === false) throw p.valueError('تغيرت حالة الإعلان. أعد تحميل حالته قبل الإرسال.');
        if(state.management?.configured && management?.configured
          && String(state.management.term_id) !== String(management.term_id)) {
          throw p.valueError('تغيرت شروط السعي المحفوظة. أعد تحميل الإعلان لمراجعتها قبل الإرسال.');
        }
        if(!sai.reusable(property,management,state.policy,mode,value)) {
          let configuration;
          try { configuration=sai.configuration(property,state.policy,mode,value,input.has('platform_terms')); }
          catch(error) { throw p.valueError(error.message); }
          const result=await ctx.api(propertyPath+'/sai',{method:'PUT',body:configuration});
          if(!sai.acknowledges(property,state.policy,result,configuration)) {
            throw p.valueError('تعذّر تأكيد شروط السعي التي حفظها الخادم. لم نرسل الإعلان. أعد تحميل حالته وراجع الشروط قبل المحاولة مجددًا.');
          }
          state.management=result.sai_management;
        } else state.management=management;
        state.property=property;
        if(ctx.active && !ctx.active()) return null;
        const submitted=await ctx.api(propertyPath+'/submit',{method:'POST',body:{publish_now:true,
          ...(input.has('upgrade') ? {upgrade_to_broker:true} : {})}});
        const result=submitted?.property ?? submitted;
        if(id(result?.id) !== String(ctx.id)) throw p.valueError('تعذّر تأكيد إرسال الإعلان. راجع إعلانات حسابك قبل إعادة الإرسال.');
        return {message:result.status === 'published' ? 'تم نشر الإعلان.' : 'أُرسل الإعلان للمراجعة.',reload:true};
      } catch(error) {
        unlock();
        throw focusListingError(editor,error);
      } finally { unlock(); }
    },
  });

  register('listing-decision', {
    detail:true,title:'قرار مراجعة الإعلان',parent:'account-listings',
    async show(ctx) {
      const item = await ctx.api('/support/listing-decisions/' + ctx.id);
      return surface('قرار مراجعة الإعلان',details([['الحالة',text(item?.status,item?.decision)],
        ['الملاحظات',text(item?.reason,item?.note,item?.message)]]) + links(['platform/listing-edit/' + ctx.id,'عدّل إعلانك'])
        + form('review-decision',p.paragraph('ماذا تريد من فريق المراجعة؟','body',4000),'اطلب مراجعة القرار'));
    },
    async submit(ctx,op,input) {
      if (op !== 'review-decision') return;
      const body = plain(input,'body');
      if (body.length < 2) throw p.valueError('اكتب سبب طلب المراجعة.');
      const result = await ctx.api('/support/listing-decisions/' + ctx.id + '/review',{
        method:'POST',body:{body,client_key:crypto.randomUUID()},
      });
      const caseId = id(result?.case?.id ?? result?.case_id ?? result?.id);
      return caseId ? {route:'platform/help-case/' + caseId} : {message:'وصل طلب المراجعة إلى الدعم.'};
    },
  });

  register('live-projects', {
    title:'المشاريع العقارية المنشورة',parent:'projects',authorized:false,
    async show(ctx) {
      const result = await ctx.api('/developments');
      return surface('المشاريع في خادم الاختبار',rows(list(result,['projects','developments','items']).map(item =>
        row(text(item.name,item.title,'مشروع'),text(item.governorate,item.city,item.address),
          id(item.id) ? 'platform/development/' + id(item.id) : ''))) + links([catalog,'الإعلانات المنشورة']));
    },
  });
  register('development', {
    title:'تفاصيل المشروع العقاري',parent:'live-projects',detail:true,authorized:false,
    async show(ctx) {
      const data = await ctx.api('/developments/' + ctx.id);
      const item = data?.development ?? data?.project ?? data ?? {};
      return surface(text(item.name,item.title,'مشروع عقاري'),details([['الموقع',text(item.address,item.governorate,item.city)],
        ['الحالة',item.status],['عن المشروع',item.description]]) + links(['live-projects','ارجع إلى المشاريع']));
    },
  });

  register('property-journey', {
    title:'رحلة البحث عن عقار',parent:'account',authorized:false,
    show() {
      return '<div class="platform-grid">' + surface('ابدأ البحث',links([catalog,'الإعلانات المنشورة'],['nearby','بالقرب منك'],['saved-searches','بحوثك']))
        + surface('راجع اختياراتك',links(['favorites-account','مفضلة الحساب'],['recent','شوهد مؤخرًا'],['compare','قارن العقارات']))
        + surface('تابع التواصل والاتفاق',links(['account-inbox','الرسائل'],['agreements-live','الاتفاقات'],['rentals-live','عقود الإيجار'])) + '</div>';
    },
  });

  register('nearby', {
    title:'عقارات بالقرب منك',parent:catalog,authorized:false,
    show() {
      return surface('عقارات بالقرب منك', '<p>يمكنك طلب البحث بموقع جهازك. يعرض الموقع إعلانات الاختبار الأقرب إلى النقطة المحددة.</p>'
        + '<div class="web-actions">' + button('locate','استخدم موقعي','primary') + '</div><div data-nearby-results></div>'
        + links([catalog,'البحث حسب المحافظة']));
    },
    async action(ctx,op) {
      if (op !== 'locate') return;
      if (!navigator.geolocation) throw p.valueError('ميزة الموقع غير متاحة في هذا المتصفح.');
      const position = await new Promise((resolve,reject) => navigator.geolocation.getCurrentPosition(resolve,
        () => reject(p.valueError('تعذّر تحديد موقعك. تحقّق من إذن الموقع أو ابحث حسب المحافظة.')),
        {timeout:10000,maximumAge:60000}));
      if (!ctx.active()) return;
      const query = new URLSearchParams({latitude:position.coords.latitude.toFixed(3),
        longitude:position.coords.longitude.toFixed(3),radius_km:20,per_page:15});
      const data = await ctx.api('/properties/nearby?' + query);
      if (ctx.active()) ctx.root.querySelector('[data-nearby-results]').innerHTML = platformListings(data);
    },
  });

  register('saved-searches', {
    title:'البحوث المحفوظة',parent:catalog,authorized:false,
    show() {
      const saved = readSearches();
      return surface('البحوث على هذا المتصفح',web.notice('تُحفظ روابط البحوث هنا ويمكن فتحها مرة أخرى.')
        + rows(saved.map((s,index)=>`<div class="web-row"><a class="web-link" href="#${esc(s.route)}">${esc(s.name)}</a>
          ${button('delete/' + index,'أزل')}</div>`)) + links([catalog,'اختر فلاتر البحث']));
    },
    action(ctx,op) {
      const index = /^delete\/(\d{1,2})$/.exec(op);
      if (!index) return;
      localStorage.setItem('aqer.web.saved-searches',JSON.stringify(readSearches().filter((_,i)=> i !== Number(index[1]))));
      return {reload:true,message:'أُزيل البحث المحفوظ.'};
    },
  });
  function readSearches() {
    try {
      const value = JSON.parse(localStorage.getItem('aqer.web.saved-searches') || '[]');
      return Array.isArray(value) ? value.filter(s => s && typeof s.name === 'string'
        && /^server-catalog(?:\?|$)/.test(s.route) && s.route.length < 1600).slice(0,20) : [];
    } catch { return []; }
  }
  window.AqerSaveWebSearch = function(route) {
    const entries = readSearches();
    if (entries.some(item => item.route === route)) { window.aqUI.toast('هذا البحث محفوظ مسبقًا.'); return; }
    const filters = new URLSearchParams(route.split('?')[1]);
    const name = [filters.get('search'),filters.get('governorate'),types.find(([k])=>k===filters.get('type'))?.[1]]
      .filter(Boolean).join(' · ') || 'بحث العقارات';
    try {
      localStorage.setItem('aqer.web.saved-searches',JSON.stringify([{name,route},...entries].slice(0,20)));
      window.aqUI.toast('حُفظ البحث على هذا المتصفح.');
    } catch { window.aqUI.toast('تعذّر حفظ البحث على هذا المتصفح.'); }
  };
})();
