const assert = require('node:assert/strict');
const {test} = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const dist=path.join(__dirname,'../dist');
const clone=value=>JSON.parse(JSON.stringify(value));
const input=object=>{const result=new FormData();for(const [key,value] of Object.entries(object)) result.set(key,String(value??''));return result;};
const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

function environment() {
  const definitions=new Map();
  const window={aqUI:{cityOptions:[['صنعاء','صنعاء']],
    select:(title,name,choices,value='')=>`<label>${esc(title)}<select name="${name}">${choices.map(([key,label])=>`<option value="${key}"${String(key)===String(value)?' selected':''}>${esc(label)}</option>`).join('')}</select></label>`},
    AqerWeb:{notice:message=>`<p>${esc(message)}</p>`},AqerApi:{validationText:error=>Object.values(error.validationErrors??{}).flat().join(' ')}};
  window.AqerPlatform={register:(key,definition)=>definitions.set(key,definition),esc,
    surface:(title,body)=>`<section>${esc(title)}${body}</section>`,links:()=>'',rows:items=>items.join(''),row:title=>title,
    text:(...values)=>values.find(value=>value!==null&&value!==undefined&&value!=='')??'',
    details:values=>values.map(([name,value])=>`${esc(name)} ${esc(value)}`).join(' '),
    form:(op,fields)=>`<form data-web-form="platform:${op}">${fields}</form>`,
    field:(label,name,{value='',max=190,type='text'}={})=>`<label>${esc(label)}<input type="${type}" name="${name}" maxlength="${max}" value="${esc(value)}"></label>`,
    button:(op,label)=>`<button data-op="${op}">${esc(label)}</button>`,
    plain:(values,key)=>String(values.get(key)??'').trim(),
    id:value=>/^[1-9]\d{0,11}$/.test(String(value??''))?String(value):'',
    list:(data,keys=[])=>Array.isArray(data)?data:keys.map(key=>data?.[key]).find(Array.isArray)??[],
    valueError:message=>Object.assign(new Error(message),{inputMessage:message})};
  const document={addEventListener(){},createElement:()=>({dataset:{}})};
  const context=vm.createContext({window,document,console,FormData,File,URLSearchParams,Intl,WeakMap,Map,Set,BigInt,
    localStorage:{getItem:()=>null},crypto:{randomUUID:()=> 'synthetic'}});
  for(const file of ['web-listing-sai.js','web-listing-schema.js','platform-market.js']) vm.runInContext(fs.readFileSync(path.join(dist,file),'utf8'),context,{filename:file});
  return {window,definitions,S:window.AqerListingSchema,F:window.AqerListingSai,
    run:file=>vm.runInContext(fs.readFileSync(path.join(dist,file),'utf8'),context,{filename:file})};
}

const house={id:42,title:'بيت اصطناعي',description:'وصف العقار',type:'house',purpose:'sale',price:100000,currency:'YER',
  listing_input_version:9,sai_policy_version:2,address:'عنوان اصطناعي',latitude:15.3,longitude:44.2,area_value:100,area_unit:'libna_sanaani',
  tenure_type:'freehold',bedrooms:3,bathrooms:2,has_parking:false,building_facade:'north',floors_count:2,units_per_floor:[1,1],
  contact_phone:'770000000',status:'draft',review_status:'draft',can_edit:true,can_submit:true};
const policy={sai_policy_version:2,purpose:'sale',payer:'buyer',payer_label:'المشتري',allowed_rate_percents:[0,1,2,3,4,5],
  amount_types:['percentage','fixed'],broker_max_rate_percent:5,platform_terms_message:'شرط التطبيق'};
const fixed={configured:true,sai_policy_version:2,purpose:'sale',selection_amount_type:'fixed',selection_currency:'YER',
  selection_basis_amount:100000,sai_amount_type:'fixed',fixed_sai_amount:1000,fixed_sai_currency:'YER',
  payer:'buyer',payer_label:'المشتري',source_mode:'broker_custom',term_id:7,version:1,platform_terms_status:'accepted',
  requires_platform_terms_acceptance:false,public_display_text:'سعي محفوظ'};
function control(name) {
  return {name,labels:[{firstChild:{textContent:name}}],disabled:false,section:{open:false},
    closest(selector){return selector==='details' ? this.section : null;},
    hasAttribute(key){return Object.hasOwn(this,key);},getAttribute(key){return this[key]??null;},
    setAttribute(key,value){this[key]=value;},removeAttribute(key){delete this[key];},
    after(node){this.nextElementSibling=node;},
    focus(){this.focused=true;}};
}
function editorContext(env,original=house) {
  const controls=[control('title'),control('sai_value'),control('monthly_rent')];
  const editor={elements:controls,querySelector:()=>null,querySelectorAll:()=>[],dataset:{}};
  const ctx={id:original?.id?String(original.id):'',root:{querySelector:()=>editor},active:()=>true,api:async()=>original??{}};
  env.window.AqerListingEditor.render(ctx,original??{},Boolean(original?.id));
  return {ctx,editor,controls};
}
function publicationContext(env,{property=house,management=fixed,rules=policy}={}) {
  let record=clone(property), current=clone(management);
  const calls=[];
  const {ctx,editor,controls}=editorContext(env,record);
  let mutation;
  ctx.api=async(url,options)=>{
    calls.push({url,options});
    if(options) {
      if(mutation) return mutation(url,options);
      if(url.endsWith('/sai')) {
        const body=options.body;
        current={...current,configured:true,sai_policy_version:2,purpose:record.purpose,payer:body.sai_payer,term_id:8,
          selection_basis_amount:record.purpose==='rent'?record.monthly_rent:record.price,selection_currency:record.currency,
          selection_amount_type:body.sai_amount_type,sai_amount_type:body.sai_amount_type,fixed_sai_amount:body.fixed_sai_amount??null,
          fixed_sai_currency:body.sai_amount_type==='fixed'?record.currency:null,requested_broker_rate_percent:body.broker_sai_rate_percent??null,
          platform_terms_status:'accepted'};
        return {sai_management:clone(current)};
      }
      return {id:42,status:'draft',review_status:'submitted'};
    }
    if(url.endsWith('/proof-documents')) return [];
    if(url.endsWith('/sai-management')) return {sai_management:clone(current)};
    if(url.startsWith('/listing-sai-policy')) return clone(rules);
    if(url==='/listing-access') return {upgrade_required:false};
    if(url==='/properties/42') return clone(record);
    throw new Error('Unexpected mocked endpoint '+url);
  };
  return {ctx,editor,controls,calls,setProperty:value=>{record=clone(value);},setManagement:value=>{current=clone(value);},
    intercept:value=>{mutation=value;},spec:env.definitions.get('listing-status')};
}
const publicationInput=(overrides={})=>input({sai_amount_type:'fixed',sai_value:'1000.00',sai_basis:'sale|YER|100000.00',confirm:'1',...overrides});

test('fixed current v2 survives title/description editing without rewriting any financial field',()=>{
  const {S}=environment();
  const fields=S.serialize(input({...S.initial(house,true),title:'العنوان الجديد',description:'وصف جديد'}),house,true).fields;
  assert.deepEqual(clone(fields),{title:'العنوان الجديد',description:'وصف جديد'});
  for(const key of ['price','currency','purpose','sai_policy_version','sai_amount_type','fixed_sai_amount','listing_input_version','area_value','area_unit']) assert.equal(Object.hasOwn(fields,key),false,key);
});

test('stored area and unit are preserved together when explicitly edited, Arabic digits included',()=>{
  const {S}=environment();
  const fields=S.serialize(input({...S.initial(house,true),area_value:'١٢٠٫٥٠'}),house,true).fields;
  assert.equal(fields.area_value,'120.50'); assert.equal(fields.area_unit,'libna_sanaani');
  assert.throws(()=>S.serialize(input({...S.initial(house,true),area_unit:'unrecognized'}),house,true),/وحدة المساحة/);
});

test('schema controls every type and purpose; retired and inapplicable fields never become write facts',()=>{
  const {S}=environment();
  assert.equal(S.applies('has_elevator',house),false);
  assert.equal(S.applies('area_value',{type:'apartment',purpose:'rent'}),false);
  assert.equal(S.applies('tenure_type',{type:'land',purpose:'rent'}),false);
  assert.equal(S.applies('unit_number',{type:'floor',purpose:'sale',unit_occupies_entire_floor:true}),false);
  for(const [type] of S.options.type) for(const purpose of ['sale','rent']) {
    const values={...S.initial(house,true),type,purpose,monthly_rent:'1000',currency:'YER',area_unit:'sqm',floor_number:'2',unit_number:'4',shop_openings:'2',office_rooms:'3',
      farm_water_source:'well',farm_crop_type:'fruit',land_use:'residential',street_width_m:'8',has_yard:'1',section_elevator:'1',parking_spaces:'7',has_separate_majlis:'1',has_majlis_bathroom:'1',has_elevator:'1'};
    const fields=S.serialize(input(values),{},false).fields;
    for(const key of Object.keys(fields)) if(S.definition.fields[key]) assert.equal(S.applies(key,values),true,`${type}/${purpose}/${key}`);
    assert.equal(Object.hasOwn(fields,'has_elevator'),false);
    if(purpose==='sale') assert.equal(Object.hasOwn(fields,'monthly_rent'),false);
  }
});

test('required structure facts apply since v9 without upgrading a historical listing on edit',()=>{
  const {S}=environment();
  assert.equal(S.required(house,8).includes('floors_count'),false);
  assert.equal(S.required(house,9).includes('floors_count'),true);
  const old={...house,listing_input_version:8,floors_count:null,units_per_floor:null};
  assert.deepEqual(clone(S.serialize(input({...S.initial(old,true),title:'تعديل قديم'}),old,true).fields),{title:'تعديل قديم'});
  assert.throws(()=>S.serialize(input({...S.initial(house),floors_count:'',units_per_floor:''}),{},false),/عدد الأدوار/);
  assert.throws(()=>S.serialize(input({...S.initial(house),units_per_floor:'١، ٢، ٣'}),{},false),/يطابق عدد الأدوار/);
});

test('optional facts can be explicitly cleared; false is preserved as false and hidden stale facts are omitted',()=>{
  const {S}=environment();
  const source={...house,has_parking:true,parking_spaces:2,has_separate_majlis:true,has_majlis_bathroom:true,owner_relationship_note:'ملاحظة',contact_whatsapp:'771111111'};
  const fields=S.serialize(input({...S.initial(source,true),parking_spaces:'',has_majlis_bathroom:'0',owner_relationship_note:'',contact_whatsapp:''}),source,true).fields;
  assert.deepEqual(clone(fields),{parking_spaces:'',has_majlis_bathroom:'0',contact_whatsapp:'',owner_relationship_note:''});
  const disabled=S.serialize(input({...S.initial(source,true),has_parking:'0',parking_spaces:'80',has_separate_majlis:'0',has_majlis_bathroom:'1'}),source,true).fields;
  assert.deepEqual(clone(disabled),{has_parking:'0',has_separate_majlis:'0'});
});

test('Flutter shared draft yes/no category facts preserve their boolean meaning when restored',()=>{
  const {S}=environment();
  const restored={...house,type:'villa',has_yard:'yes',has_separate_majlis:'yes',has_majlis_bathroom:'yes',section_elevator:'no'};
  const values=S.initial(restored,false);
  assert.equal(values.has_yard,'1'); assert.equal(values.has_separate_majlis,'1');
  assert.equal(values.has_majlis_bathroom,'1'); assert.equal(values.section_elevator,'0');
  assert.equal(S.visible('has_majlis_bathroom',values),true);
  const fields=S.serialize(input(values),{},false).fields;
  assert.equal(fields.has_yard,'1'); assert.equal(fields.has_separate_majlis,'1'); assert.equal(fields.has_majlis_bathroom,'1');
});

test('shop unit change cannot silently reinterpret a non-square-metre amount',()=>{
  const {S}=environment();
  assert.throws(()=>S.serialize(input({...S.initial(house,true),type:'shop',shop_openings:'2',area_value:'120'}),house,true),/مساحة المحل/);
  const fields=S.serialize(input({...S.initial(house,true),type:'shop',shop_openings:'2',area_value:'120',area_unit:'sqm'}),house,true).fields;
  assert.equal(fields.area_value,'120.00'); assert.equal(fields.area_unit,'sqm'); assert.equal(fields.type,'shop');
  assert.equal(Object.hasOwn(fields,'bedrooms'),false);
});

test('new floor alias is rejected; existing floor identity and legacy apartment floor survive text edits',()=>{
  const {S}=environment();
  assert.throws(()=>S.serialize(input({...S.initial(house),type:'floor'}),{},false),/نطاق الدور القديم/);
  const old={...house,type:'floor',floor_number:'الدور الثامن',unit_occupies_entire_floor:true,listing_input_version:7};
  assert.deepEqual(clone(S.serialize(input({...S.initial(old,true),title:'دور محفوظ'}),old,true).fields),{title:'دور محفوظ'});
  const apartment={...house,type:'apartment',floor_number:'2',unit_number:'4'};
  assert.throws(()=>S.serialize(input({...S.initial(apartment,true),floor_number:'8'}),apartment,true),/الأرضي إلى السابع/);
  assert.equal(S.serialize(input({...S.initial(apartment,true),floor_number:'الدور الثالث'}),apartment,true).fields.floor_number,'3');
});

test('new rental uses the explicit monthly amount; existing missing rental basis never falls back to price',()=>{
  const {S,F}=environment();
  const fields=S.serialize(input({...S.initial(house),purpose:'rent',monthly_rent:'٢٬٥٠٠٫٥٠',currency:'YER'}),{},false).fields;
  assert.equal(fields.monthly_rent,'2500.50'); assert.equal(fields.price,'2500.50');
  assert.equal(Object.hasOwn(fields,'tenure_type'),false);
  const source={...house,purpose:'rent',price:60000}; delete source.listing_input_version;
  assert.equal(F.basis(source),null);
  assert.deepEqual(clone(S.serialize(input({...S.initial(source,true),title:'تعديل وصف الإيجار'}),source,true).fields),{title:'تعديل وصف الإيجار'});
  assert.throws(()=>S.serialize(input({...S.initial(source,true),monthly_rent:'20000'}),source,true),/غير مكتملة/);
});

test('rental currencies and legacy financial values stay explicit, not silently upgraded',()=>{
  const {S}=environment();
  assert.throws(()=>S.serialize(input({...S.initial(house),purpose:'rent',monthly_rent:'100',currency:'USD'}),{},false),/الريال اليمني/);
  const old={...house,purpose:'rent',currency:'USD',monthly_rent:1000,rental_term_months:12,advance_months:3,listing_input_version:5};
  const fields=S.serialize(input({...S.initial(old,true),monthly_rent:'١٢٠٠'}),old,true).fields;
  assert.equal(fields.monthly_rent,'1200.00'); assert.equal(fields.rental_term_months,'12'); assert.equal(fields.advance_months,'3');
  assert.equal(Object.hasOwn(fields,'price'),false); assert.equal(Object.hasOwn(fields,'listing_input_version'),false);
});

test('C01 keeps null, zero and explicit monthly values untouched in partial descriptive edits',()=>{
  const {S}=environment();
  for(const listing_input_version of [4,7,9]) for(const monthly_rent of [null,0,120000]) {
    const owner={...house,id:77,is_owner:true,purpose:'rent',price:360000,monthly_rent,listing_input_version,rental_term_months:12,advance_months:3};
    assert.equal(S.initial(owner,true).monthly_rent,monthly_rent == null ? '' : Number(monthly_rent).toFixed(2));
    const fields=S.serialize(input({...S.initial(owner,true),title:'وصف منقح',has_parking:'1'}),owner,true).fields;
    assert.deepEqual(clone(fields),{title:'وصف منقح',has_parking:'1'});
  }
});

test('C01 accepts an explicit correction of a null legacy monthly amount without computing its advance price',()=>{
  const {S}=environment();
  const owner={...house,id:77,is_owner:true,purpose:'rent',price:360000,monthly_rent:null,listing_input_version:4,rental_term_months:12,advance_months:3};
  const values=S.initial(owner,true);
  assert.throws(()=>S.serialize(input({...values,advance_months:'2'}),owner,true),error=>error.invalidFields[0]==='monthly_rent');
  assert.throws(()=>S.serialize(input({...values,monthly_rent:'0'}),owner,true),error=>error.invalidFields[0]==='monthly_rent');
  const {fields}=S.serialize(input({...values,monthly_rent:'١٢٠٠٠٠',advance_months:'2'}),owner,true);
  assert.equal(fields.monthly_rent,'120000.00');
  assert.equal(fields.rental_term_months,'12');
  assert.equal(fields.advance_months,'2');
  assert.equal(Object.hasOwn(fields,'price'),false);
  assert.equal(Object.hasOwn(fields,'listing_input_version'),false);
});

test('C05 full v9 form preserves an owned linked apartment or whole floor without inventing a unit',()=>{
  const {S}=environment();
  const common={...house,id:7705,is_owner:true,can_edit:true,review_status:'draft',status:'draft',listing_input_version:7,sai_policy_version:2,
    type:'apartment',floor_number:'الثامن',unit_number:'2',price:1000000,latitude:15.3694,longitude:44.191,contact_phone:'+967771234567',
    price_display_mode:'excludes_sai'};
  for (const type of ['apartment','floor']) {
    const owner={...common,type,...(type==='floor'?{unit_number:null}:{})};
    const values={...S.initial(owner,true),title:'عنوان نسخة كاملة'};
    const {fields}=S.serialize(input(values),owner,true,{full:true});
    assert.equal(fields.listing_input_version,'9');
    assert.equal(fields.sai_policy_version,'2');
    assert.equal(fields.floor_number,'الثامن');
    assert.equal(fields.type,type);
    assert.equal(fields.unit_number,type==='floor'?undefined:'2');
    assert.equal(fields.unit_occupies_entire_floor,type==='floor'?'1':'0');
    assert.equal(fields.price,'1000000.00');
    assert.equal(fields.price_display_mode,'excludes_sai');
  }
  assert.throws(()=>S.serialize(input({...S.initial(common,true),floor_number:'9'}),common,true),/الأرضي إلى السابع/);
  assert.throws(()=>S.serialize(input(S.initial(common,true)),{...common,is_owner:false},true,{full:true}),/المسودة المرتبطة/);
});

test('full rental condition editing preserves other terms, supports clear, and rejects invalid months',()=>{
  const {S}=environment();
  const source={...house,purpose:'rent',monthly_rent:100,rental_conditions:[{kind:'guarantor'},{kind:'duration',months:12},{kind:'deposit'},{kind:'special',text:'خاص محفوظ'},{kind:'advance',months:3}]};
  const fields=S.serialize(input({...S.initial(source,true),rental_term_months:'٦',advance_months:'٢'}),source,true).fields;
  assert.deepEqual(JSON.parse(fields.rental_conditions),[{kind:'guarantor'},{kind:'duration',months:6},{kind:'deposit'},{kind:'special',text:'خاص محفوظ'},{kind:'advance',months:2}]);
  assert.equal(Object.hasOwn(fields,'rental_term_months'),false);
  const cleared=S.serialize(input({...S.initial(source,true),rental_guarantor:'0',rental_special_0:'',advance_months:''}),source,true).fields;
  assert.deepEqual(JSON.parse(cleared.rental_conditions),[{kind:'duration',months:12},{kind:'deposit'}]);
  assert.throws(()=>S.serialize(input({...S.initial(source,true),rental_term_months:'3',advance_months:'4'}),source,true),/لا يمكن أن يتجاوز/);
});

test('fixed menu amounts use exact cents and policy choices, including Arabic/Persian decimals and zero',()=>{
  const {F}=environment();
  const choices=F.choices({...house,price:'123.45'},policy,'fixed').map(value=>value.text);
  assert.deepEqual(Array.from(choices),['0.00','1.23','2.46','3.70','4.93','6.17']);
  assert.equal(F.decimal('۱۲۳٬۴۵۶٫۷۸').text,'123456.78');
  for(const value of ['1,20','1e3','Infinity','2.345','-1','']) assert.equal(F.decimal(value),null,value);
  assert.equal(F.configuration({...house,price:'123.45'},policy,'fixed','۳٫۷۰',true).fixed_sai_amount,3.7);
  assert.throws(()=>F.configuration(house,policy,'fixed','1500',true),/الخيارات/);
  const zero={...fixed,selection_amount_type:'fixed',sai_amount_type:'percentage',fixed_sai_amount:null,source_mode:'platform_fallback',requested_broker_rate_percent:0};
  assert.equal(F.confirmed(house,zero,policy),true);
  assert.equal(F.selection(zero).value,0);
});

test('current fixed v2 and payer are reused without a PUT before submission',async()=>{
  const env=environment(), fixture=publicationContext(env,{management:{...fixed,payer:'seller',payer_label:'البائع'}});
  await fixture.spec.show(fixture.ctx);
  const result=await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput());
  assert.equal(result.reload,true);
  assert.deepEqual(fixture.calls.filter(call=>call.options).map(call=>[call.url,call.options.method]),[['/properties/42/submit','POST']]);
  assert.ok(fixture.calls.some(call=>call.url==='/properties/42/sai-management'));
});

test('new fixed selection sends only fixed amount and policy payer, verifies management before submit',async()=>{
  const env=environment(), fixture=publicationContext(env);
  await fixture.spec.show(fixture.ctx);
  await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({sai_value:'٢٠٠٠',platform_terms:'1',sai_payer:'seller'}));
  const write=fixture.calls.find(call=>call.options?.method==='PUT');
  assert.deepEqual(clone(write.options.body),{sai_policy_version:2,sai_choice_basis:'sale|YER|100000.00',sai_payer:'buyer',sai_amount_type:'fixed',fixed_sai_amount:2000,platform_terms_decision:'accept'});
  assert.equal(fixture.calls.at(-1).url,'/properties/42/submit');
});

test('unchanged accepted or pending terms retain consent; rejected terms require explicit new consent',async()=>{
  for(const status of ['accepted','pending']) {
    const env=environment(), fixture=publicationContext(env,{management:{...fixed,platform_terms_status:status}});
    await fixture.spec.show(fixture.ctx);
    await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput());
    assert.equal(fixture.calls.some(call=>call.options?.method==='PUT'),false,status);
  }
  const env=environment(), fixture=publicationContext(env,{management:{...fixed,platform_terms_status:'rejected'}});
  await fixture.spec.show(fixture.ctx);
  await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput()),/قبول شروط/);
  assert.equal(fixture.calls.some(call=>call.options),false);
  await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({platform_terms:'1'}));
  assert.equal(fixture.calls.find(call=>call.options?.method==='PUT').options.body.platform_terms_decision,'accept');
});

test('unchanged legacy ISO currency in current v2 remains confirmed without an exchange or new terms',async()=>{
  const env=environment(), fixture=publicationContext(env,{property:{...house,currency:'EUR'},management:{...fixed,selection_currency:'EUR',fixed_sai_currency:'EUR'}});
  await fixture.spec.show(fixture.ctx);
  await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({sai_basis:'sale|EUR|100000.00'}));
  assert.equal(fixture.calls.some(call=>call.options?.method==='PUT'),false);
});

test('percentage selection sends only rate, and zero never requires an invented consent',async()=>{
  const env=environment(), fixture=publicationContext(env);
  await fixture.spec.show(fixture.ctx);
  await fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({sai_amount_type:'percentage',sai_value:'0'}));
  const body=fixture.calls.find(call=>call.options?.method==='PUT').options.body;
  assert.equal(body.broker_sai_rate_percent,0); assert.equal(Object.hasOwn(body,'fixed_sai_amount'),false);
  assert.equal(Object.hasOwn(body,'platform_terms_decision'),false);
});

test('a changed price basis requires fresh explicit selection and never auto-writes old financial choice',async()=>{
  const env=environment(), fixture=publicationContext(env);
  await fixture.spec.show(fixture.ctx);
  fixture.setProperty({...house,price:200000});
  await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput()),/تغير السعر/);
  assert.equal(fixture.calls.filter(call=>call.options).length,0);
  const markup=await fixture.spec.show(fixture.ctx);
  assert.match(markup,/تغير أساس السعي/);
  assert.doesNotMatch(markup,/value="1000.00" selected/);
});

test('concurrent saved terms change is not overwritten by a stale editor',async()=>{
  const env=environment(), fixture=publicationContext(env);
  await fixture.spec.show(fixture.ctx);
  fixture.setManagement({...fixed,term_id:99,fixed_sai_amount:3000});
  await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({platform_terms:'1'})),/تغيرت شروط السعي/);
  assert.equal(fixture.calls.filter(call=>call.options).length,0);
});

test('missing rental basis or unsupported policy cannot expose a submission form',async()=>{
  const env=environment(), fixture=publicationContext(env,{property:{...house,purpose:'rent'}});
  const markup=await fixture.spec.show(fixture.ctx);
  assert.match(markup,/الإيجار الشهري الصحيح/);
  assert.doesNotMatch(markup,/platform:listing-submit/);
  await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput()),/أعد فتح/);
  assert.equal(fixture.calls.filter(call=>call.options).length,0);
});

test('422 retains selected fixed value, maps server field to visible control, and stops before submit',async()=>{
  const env=environment(), fixture=publicationContext(env);
  await fixture.spec.show(fixture.ctx);
  fixture.intercept(()=>{throw Object.assign(new Error('invalid'),{status:422,invalidFields:['fixed_sai_amount'],validationErrors:{fixed_sai_amount:['السعي غير صالح للسعر الحالي.']}});});
  const values=publicationInput({sai_value:'2000',platform_terms:'1'});
  await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',values),error=>error.status===422&&error.inputMessage.includes('السعي غير صالح'));
  assert.equal(values.get('sai_value'),'2000'); assert.equal(fixture.controls[1].focused,true);
  assert.equal(fixture.calls.some(call=>call.url.endsWith('/submit')),false);
});

test('malformed or mismatching successful Sai response never proceeds to publication',async()=>{
  for(const reply of [{},{sai_management:{...fixed,fixed_sai_amount:3000}}]) {
    const env=environment(), fixture=publicationContext(env);
    await fixture.spec.show(fixture.ctx); fixture.intercept(()=>reply);
    await assert.rejects(fixture.spec.submit(fixture.ctx,'listing-submit',publicationInput({sai_value:'2000',platform_terms:'1'})),/تعذّر تأكيد شروط السعي/);
    assert.equal(fixture.calls.some(call=>call.url.endsWith('/submit')),false);
  }
});

test('save hooks checkpoint before mutation; verified success is required before saved hook and navigation',async()=>{
  const env=environment(), {ctx}=editorContext(env), order=[];
  env.window.AqerListingDrafts={beforeSave:async(context,form,multipart)=>{order.push('checkpoint'); multipart.append('editor_draft_key','synthetic-draft');return multipart;},
    saved:async(context,result)=>{order.push('ack:'+result.property_id);}};
  ctx.api=async(url,options)=>{order.push('POST');assert.equal(url,'/properties/42');assert.equal(options.body.get('editor_draft_key'),'synthetic-draft');return{id:42};};
  const fields=input({...env.S.initial(house,true),title:'اسم جديد'});
  fields.append('images',new File(['synthetic'],'image.jpg',{type:'image/jpeg'}));
  assert.equal((await env.window.AqerListingEditor.save(ctx,fields)).route,'platform/listing-status/42');
  assert.deepEqual(order,['checkpoint','POST','ack:42']);
  order.length=0; ctx.api=async()=>{order.push('POST');return{};};
  await assert.rejects(env.window.AqerListingEditor.save(ctx,fields),/راجع إعلانات حسابك/);
  assert.deepEqual(order,['checkpoint','POST']); assert.equal(fields.getAll('images').length,1);
});

test('restored linked account draft compares with the API property and promotes its changed fields',async()=>{
  const env=environment(), {ctx}=editorContext(env);
  const restored={...house,title:'عنوان من مسودة الحساب',description:'وصف لم يُطبق على العقار بعد'};
  env.window.AqerListingEditor.render(ctx,restored,true,{original:house});
  const upload=env.window.AqerListingEditor.serialize(ctx,input(env.S.initial(restored,true)));
  assert.equal(upload.get('title'),restored.title); assert.equal(upload.get('description'),restored.description);
  assert.equal(upload.has('price'),false); assert.equal(upload.has('sai_policy_version'),false);
});

test('restored monthly proposal survives the account checkpoint while a text-only property edit omits uncertain financial facts',async()=>{
  const env=environment(), {ctx}=editorContext(env);
  const original={...house,purpose:'rent'}; delete original.listing_input_version;
  const restored={...original,monthly_rent:'٢٥٠٠٠',title:'عنوان مسودة الإيجار'};
  const markup=env.window.AqerListingEditor.render(ctx,restored,true,{original});
  assert.match(markup,/<input readonly[^>]*name="monthly_rent"[^>]*value="25000.00"/);
  assert.match(markup,/مسودة الحساب فقط/);
  const values=input(env.S.initial(restored,true));
  const upload=env.window.AqerListingEditor.serialize(ctx,values);
  assert.equal(upload.get('title'),restored.title);
  for(const key of ['monthly_rent','price','currency','purpose','sai_policy_version','listing_input_version']) assert.equal(upload.has(key),false,key);
  assert.equal(values.get('monthly_rent'),'25000.00');
  values.set('monthly_rent','30000');
  assert.throws(()=>env.window.AqerListingEditor.serialize(ctx,values),/غير مكتملة/);
});

test('UUID account draft route does not become a numeric property path; cancelled checkpoint sends nothing',async()=>{
  const env=environment(), {ctx}=editorContext(env,null);ctx.id='12345678-1234-4234-8234-123456789abc';
  env.window.AqerListingEditor.render(ctx,house,false);
  let calls=0;ctx.api=async url=>{calls++;assert.equal(url,'/properties');return{id:42};};
  env.window.AqerListingDrafts={beforeSave:async()=>false};
  const fields=input(env.S.initial(house,false));
  assert.equal(await env.window.AqerListingEditor.save(ctx,fields),null);assert.equal(calls,0);
  env.window.AqerListingDrafts={beforeSave:async()=>undefined};
  await env.window.AqerListingEditor.save(ctx,fields);assert.equal(calls,1);
});

test('owner data optional clears and title/description errors preserve form values and selected media',async()=>{
  const env=environment(), {ctx,controls}=editorContext(env);
  ctx.api=async()=>{throw Object.assign(new Error('rejected'),{status:422,invalidFields:['title'],validationErrors:{title:['العنوان مرفوض.']}});};
  const values=input({...env.S.initial(house,true),title:'عنوان جديد'});
  values.append('images',new File(['synthetic'],'photo.png',{type:'image/png'}));
  await assert.rejects(env.window.AqerListingEditor.save(ctx,values),error=>error.status===422&&error.inputMessage.includes('العنوان مرفوض'));
  assert.equal(values.get('title'),'عنوان جديد');assert.equal(values.getAll('images').length,1);assert.equal(controls[0].focused,true);
  assert.equal(controls[0].nextElementSibling.textContent,'العنوان مرفوض.');
  assert.equal(controls[0].getAttribute('aria-describedby'),controls[0].nextElementSibling.id);
});

test('address codec matches Flutter labelled hierarchy, legacy three parts and the city/neighborhood branch',()=>{
  const {S}=environment();
  const parts={governorate:' صنعاء ',city:'صنعاء',district:'معين',neighborhood:'الستين',street:'شارع الاختبار'};
  const composed='المحافظة: صنعاء - المدينة: صنعاء - المديرية: معين - الحي: الستين - الشارع: شارع الاختبار';
  assert.equal(S.addressCombined(parts),composed);
  const decoded=S.addressFromStored(composed);
  assert.equal(decoded.legacyMixedArea,false); assert.equal(decoded.city,'صنعاء'); assert.equal(decoded.neighborhood,'الستين');
  assert.equal(S.addressCombined(decoded),composed);
  const old=S.addressFromStored('صنعاء - معين - شارع الاختبار - قرب المدخل');
  assert.equal(old.legacyMixedArea,true); assert.equal(old.governorate,'صنعاء'); assert.equal(old.district,'معين');
  assert.equal(old.street,'شارع الاختبار - قرب المدخل'); assert.equal(S.addressCombined(old),'صنعاء - معين - شارع الاختبار - قرب المدخل');
  assert.equal(S.addressCombined({governorate:'عدن',district:'المعلا',street:'الشارع الرئيسي'}),'عدن - المعلا - الشارع الرئيسي');
});

test('unknown legacy address stays whole and a title edit never rewrites its exact stored value',()=>{
  const {S}=environment();
  const address='  قرب الباب الخلفي  -  مقابل العلامة الزرقاء - شقة ب  ';
  const source={...house,address};
  const values=S.initial(source,true);
  assert.equal(values.address_mode,'free'); assert.equal(values.street,address.trim());
  for(const key of ['governorate','city','district','neighborhood']) assert.equal(values[key],'',key);
  const result=S.serialize(input({...values,title:'عنوان جديد فقط'}),source,true).fields;
  assert.deepEqual(clone(result),{title:'عنوان جديد فقط'});
  assert.equal(source.address,address);
});

test('structured address changes compose only after an explicit hierarchy edit and preserve original formatting otherwise',()=>{
  const {S}=environment();
  const address='المحافظة: صنعاء  -  المدينة: صنعاء - المديرية: معين - الحي: حدة - الشارع: شارع قديم';
  const source={...house,address};
  const values=S.initial(source,true);
  assert.equal(values.address_mode,'structured'); assert.equal(values.neighborhood,'حدة');
  assert.deepEqual(clone(S.serialize(input({...values,title:'وصف جديد'}),source,true).fields),{title:'وصف جديد'});
  const changed=S.serialize(input({...values,street:'شارع جديد',neighborhood:'حي جديد'}),source,true).fields;
  assert.deepEqual(clone(changed),{address:'المحافظة: صنعاء - المدينة: صنعاء - المديرية: معين - الحي: حي جديد - الشارع: شارع جديد'});
});

test('a free address is saved as explicit street/details while separately entered geography remains intact',()=>{
  const {S}=environment();
  const source={...house,address:'العنوان الأصلي',governorate:'عدن',district:'المعلا'};
  const values=S.read(input({...S.initial(source,true),address:'النص الكامل الجديد — قرب البوابة'}),source,true);
  assert.equal(values.street,'النص الكامل الجديد — قرب البوابة'); assert.equal(values.address,values.street);
  assert.equal(values.governorate,'عدن'); assert.equal(values.district,'المعلا');
  const restored=S.addressDraft({payload:{editor_version:11,fields:values,location_context:{formatted_address:values.address}}});
  assert.equal(restored.address,values.address); assert.equal(restored.address_mode,'free'); assert.equal(restored.governorate,'عدن');
  assert.ok(S.addressCombined(restored).includes(values.address));
});

test('draft address selection uses structured fields over stale provider formatting and keeps pre-v11 neighborhood semantics',()=>{
  const {S}=environment();
  const row={payload:{editor_version:10,fields:{governorate:'إب',city:'إب',district:'حي قديم',street:'شارع المستخدم'},
    location_context:{formatted_address:'اسم مختلف من مزوّد الخريطة'}}};
  const value=S.addressDraft(row);
  assert.equal(value.district,''); assert.equal(value.neighborhood,'حي قديم');
  assert.equal(value.address,'المحافظة: إب - المدينة: إب - الحي: حي قديم - الشارع: شارع المستخدم');
  assert.equal(value.address_mode,'structured');
  const oldWeb=S.addressDraft({payload:{editor_version:11,fields:{governorate:'تعز'},location_context:{formatted_address:'نص كامل محفوظ قديمًا في الموقع'}}});
  assert.equal(oldWeb.street,'نص كامل محفوظ قديمًا في الموقع'); assert.equal(oldWeb.address,oldWeb.street); assert.equal(oldWeb.governorate,'تعز');
});

test('actual shared draft adapter keeps new free text and updated Flutter draft street across website round trips',()=>{
  const env=environment(), {S}=env;
  env.window.AqerAuth={scope:()=>1,onChange(){}}; env.run('web-account-drafts.js');
  const D=env.window.AqerListingDrafts;
  const free=S.read(input({...S.initial({}),address:'تفاصيل كاملة أضافها المستخدم',governorate:'عدن'}));
  const payload=D.toPayload(free);
  assert.equal(payload.fields.street,free.address); assert.equal(payload.fields.governorate,'عدن');
  assert.ok(S.addressCombined(payload.fields).includes(free.address));
  // These UI-only fields are not on the server clean() allowlist. The round
  // trip must work from the existing hierarchy and formatted address alone.
  delete payload.fields.address; delete payload.fields.address_mode;
  const restored=D.toProperty({payload,property_id:null});
  assert.equal(restored.address,free.address); assert.equal(restored.address_mode,'free');
  const flutter={editor_version:11,fields:{governorate:'صنعاء',city:'صنعاء',district:'معين',neighborhood:'حي مسجل',street:'شارع قديم'},
    location_context:{formatted_address:'معلومة خريطة قديمة'}};
  const imported=D.toProperty({payload:flutter,property_id:42},house);
  const edited=S.read(input({...S.initial(imported,true),address_mode:'free',address:'العنوان الكامل الذي عدله المستخدم'}),imported,true);
  const updated=D.toPayload(edited,flutter);
  assert.equal(updated.fields.street,'العنوان الكامل الذي عدله المستخدم');
  assert.equal(updated.fields.governorate,'صنعاء'); assert.equal(updated.fields.neighborhood,'حي مسجل');
  delete updated.fields.address; delete updated.fields.address_mode;
  assert.equal(D.toProperty({payload:updated,property_id:42},house).address,'العنوان الكامل الذي عدله المستخدم');
  assert.ok(S.addressCombined(updated.fields).includes('العنوان الكامل الذي عدله المستخدم'));
  assert.equal(S.addressCombined(updated.fields).includes('شارع قديم'),false);
});
