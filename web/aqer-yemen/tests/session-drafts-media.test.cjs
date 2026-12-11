const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const dist = path.join(__dirname,'../dist');
const copy = value => JSON.parse(JSON.stringify(value));
const tick = () => new Promise(resolve=>setImmediate(resolve));
const key = '11111111-1111-4111-8111-111111111111';
const photo = '22222222-2222-4222-8222-222222222222';
const secondPhoto = '33333333-3333-4333-8333-333333333333';
function env(fetch = async()=>{throw Error('Unexpected network');}) {
  const storageWrites=[], views=new Map();
  const window={AQER_API_BASE:'http://127.0.0.1:8765/api',AQER_LEGACY_MEDIA_ORIGINS:['https://synthetic.supabase.co'],
    location:{hostname:'127.0.0.1'},addEventListener(){},
    aqUI:{view:()=> 'login',refresh(){},authNavigation(){},esc:value=>String(value??'')},
    AqerWeb:{page:value=>value,anchor:()=>'',notice:value=>value},
    AqerPlatform:{register:(key,value)=>views.set(key,value),esc:value=>String(value??'')},
  };
  const document={querySelector:()=>null,querySelectorAll:()=>[],addEventListener(){}};
  const context=vm.createContext({window,document,console,URL,URLSearchParams,Date,Intl,AbortController,FormData,File,Blob,Response,
    crypto:webcrypto,setTimeout,clearTimeout,fetch,
    localStorage:{getItem:()=>null,setItem:(...args)=>storageWrites.push(args)},
    sessionStorage:{getItem:()=>null,setItem:(...args)=>storageWrites.push(args)}});
  const run=name=>vm.runInContext(readFileSync(path.join(dist,name),'utf8'),context,{filename:name});
  for (const name of ['web-api.js','web-auth.js','web-listing-sai.js','web-listing-schema.js','web-account-drafts.js']) run(name);
  return {window,context,run,storageWrites,views};
}
function transport() {
  let row=null, lose=null, forced=0;
  const calls=[];
  const api=async(path,options={})=>{
    const method=options.method||'GET'; calls.push({path,method,body:options.body});
    if(forced) throw Object.assign(Error('forced'),{status:forced});
    if(method==='GET') {if(!row) throw Object.assign(Error('missing'),{status:404}); return copy(row);}
    if(method==='PUT') {
      if(options.body.expected_revision !== (row?.revision||0)) throw Object.assign(Error('conflict'),{status:409});
      row={key,revision:(row?.revision||0)+1,property_id:options.body.property_id||row?.property_id||null,
        payload:copy(options.body.payload),images:row?.images||[],title:options.body.payload.fields?.title||''};
    } else {
      const imageKey=path.split('/').at(-1);
      if(method==='DELETE') {
        if(options.body.expected_revision!==row.revision) throw Object.assign(Error('conflict'),{status:409});
        row.images=row.images.filter(image=>image.key!==imageKey); row.revision++;
      } else {
        if(+options.body.get('expected_revision')!==row.revision) throw Object.assign(Error('conflict'),{status:409});
        assert.ok(row.payload.image_order.includes(imageKey));
        assert.ok(options.body.get('image') instanceof File);
        row.images.push({key:imageKey,url:'http://127.0.0.1:8765/api'+path}); row.revision++;
      }
    }
    if(lose===method) {lose=null;throw Error('response lost after commit');}
    return copy(row);
  };
  return {api,calls,get row(){return row;},set row(value){row=value;},lose:method=>{lose=method;},force:status=>{forced=status;}};
}
const payload={editor_version:11,media_version:1,draft_kind:'saved',type:'house',purpose:'sale',currency:'YER',sai_policy_version:2,
  fields:{title:'مسودة اختبار اصطناعي'},image_order:[photo]};
function draft(t,row=null,actor={scope:1}) {
  const {window}=env();
  return new window.AqerListingDrafts.DraftSession({api:t.api,scope:actor.scope,currentScope:()=>actor.scope,key,row});
}
const imageFiles=()=>new Map([[photo,new File(['synthetic bytes'],'one.png',{type:'image/png'})]]);

test('shared draft payload round trip preserves Flutter units, conditions and accepted Sai basis on text edit',()=>{
  const {window}=env();
  const original={...payload,area_unit:'libna_sanaani',parking:'no',facade:'east',latitude:15.3,longitude:44.2,
    fields:{title:'قديم',area:'100',phone:'+967700000099',fixed_sai_amount:'50',price:'1000'},
    rental_conditions:[{kind:'special',text:'شرط محفوظ'}],sai_amount_type:'fixed',sai_choice_confirmed:true,sai_choice_basis:'sale|YER|1000.00',sai_terms_accepted:true};
  const next=window.AqerListingDrafts.toPayload({title:'عنوان جديد',address:'عنوان كامل',area_value:'100',contact_phone:'+967700000099'},original);
  assert.equal(next.fields.title,'عنوان جديد');assert.equal(next.fields.area,'100');assert.equal(next.area_unit,'libna_sanaani');
  assert.equal(next.sai_choice_basis,original.sai_choice_basis);assert.equal(next.sai_choice_confirmed,true);
  assert.deepEqual(copy(next.rental_conditions),original.rental_conditions);
  const restored=window.AqerListingDrafts.toProperty({payload:next,property_id:42});
  assert.equal(restored.id,42);assert.equal(restored.area_value,'100');assert.equal(restored.has_parking,false);assert.equal(restored.address,'عنوان كامل');
  assert.equal(original.fields.title,'قديم');
});
test('partial account draft saves sequential revisions and uploads singular image with the current revision',async()=>{
  const t=transport(), model=draft(t);const row=await model.save(payload,imageFiles());
  assert.equal(row.revision,2);assert.equal(model.revision,2);assert.equal(row.images.length,1);
  assert.deepEqual(t.calls.map(call=>call.method),['PUT','POST']);
  assert.equal(t.calls[0].body.expected_revision,0);assert.equal(t.calls[1].body.get('expected_revision'),'1');
  assert.match(t.calls[0].body.payload.checkpoint_key,/^[a-f0-9-]{36}$/);
});
test('lost checkpoint response reconciles the same draft key instead of creating another draft',async()=>{
  const t=transport(), model=draft(t);t.lose('PUT');
  await assert.rejects(model.save(payload,imageFiles()),/response lost/);
  assert.equal(model.revision,0);assert.equal(t.row.revision,1);
  await model.save(payload,imageFiles());
  assert.equal(t.calls[1].method,'GET');assert.equal(t.row.images.length,1);
  assert.ok(t.calls.every(call=>call.path.startsWith('/listing-editor-drafts/'+key)));
});
test('lost image response is recovered without uploading successful bytes again',async()=>{
  const t=transport(),model=draft(t);t.lose('POST');
  await assert.rejects(model.save(payload,imageFiles()),/response lost/);
  await model.save(payload,imageFiles());
  assert.equal(t.calls.filter(call=>call.method==='POST').length,1);assert.equal(t.row.images.length,1);
  assert.equal(model.revision,t.row.revision);
});
test('a different device checkpoint produces a conflict without overwriting its version or losing local files',async()=>{
  const t=transport(),model=draft(t), files=imageFiles();
  await model.save(payload,files);
  t.row={...t.row,revision:3,payload:{...t.row.payload,checkpoint_key:'99999999-9999-4999-8999-999999999999',fields:{title:'تعديل الجهاز الآخر'}}};
  await assert.rejects(model.save(payload,files),error=>error.status===409);
  assert.equal(model.revision,2);assert.equal(t.row.payload.fields.title,'تعديل الجهاز الآخر');assert.equal(files.size,1);
  const count=t.calls.length;
  await assert.rejects(model.save(payload,files),error=>error.status===409);assert.equal(t.calls.length,count);
  assert.equal((await model.inspect()).revision,3);assert.equal(model.revision,2);
});
test('expiry stops writes on the expired key and preserves all local bytes',async()=>{
  const t=transport(),model=draft(t),files=imageFiles();t.force(410);
  await assert.rejects(model.save(payload,files),error=>error.code==='draft_expired');
  const count=t.calls.length;await assert.rejects(model.save(payload,files),error=>error.status===410);
  assert.equal(t.calls.length,count);assert.equal(files.size,1);assert.equal(model.key,key);
});
test('account switch during a write discards its reply and prevents any write under the new account',async()=>{
  let resolve;const actor={scope:1};
  const t={api:()=>new Promise(done=>{resolve=done;})};const model=draft(t,null,actor);
  const pending=model.save({...payload,image_order:[]});await tick();actor.scope=2;
  resolve({key,revision:1,payload,images:[],property_id:null});
  await assert.rejects(pending,error=>error.code==='SESSION_CHANGED');assert.equal(model.revision,0);
  await assert.rejects(model.save(payload),error=>error.code==='SESSION_CHANGED');
});
test('interrupted property promotion remaps draft photo aliases and reuses the same property identity',async()=>{
  const t=transport(),model=draft(t);await model.save(payload,imageFiles());
  model.promotionPending=true;
  t.row={...t.row,revision:3,property_id:42,images:[],payload:{...t.row.payload,image_order:['property-501'],promoted_image_keys:{[photo]:'property-501'}}};
  await model.save(payload,imageFiles());
  assert.equal(t.calls.filter(call=>call.method==='POST').length,1);
  assert.deepEqual(t.row.payload.image_order,['property-501']);assert.equal(t.row.property_id,42);
  // A subsequent checkpoint no longer carries promoted_image_keys. The open
  // editor still has its original File; repeated retries must remember its ID.
  await model.save({...payload,image_order:['property-501',photo]},imageFiles());
  assert.equal(t.calls.filter(call=>call.method==='POST').length,1);
  assert.deepEqual(t.row.payload.image_order,['property-501']);
  assert.equal(model.mediaKey(photo),'property-501');
});
test('removing a temporary photo before lost promotion reconciliation stays removed across editor saves',async()=>{
  const {window}=env(), drafts=window.AqerListingDrafts;
  Object.assign(window.AqerPlatform,{links:()=>'',documentLink:()=>'',valueError:message=>Error(message)});
  window.AqerListingEditor={read:()=>({title:'مسودة اختبار اصطناعي',type:'house',purpose:'sale',currency:'YER'})};
  let click,row=null;const calls=[];
  const file=new File(['synthetic bytes'],'one.png',{type:'image/png'});
  const form={addEventListener(){},querySelector:selector=>selector==='[name="images"]' ? {files:[file]}
    : selector==='[name="proof_documents"]' ? {files:[]}
      : selector==='[name="replace_images"]' ? {checked:false} : null};
  const ctx={scope:window.AqerAuth.scope(),active:()=>true,
    root:{querySelector:selector=>selector==='.account-draft-tools' ? {addEventListener:(name,handler)=>{click=handler;}} : null},
    api:async(url,options={})=>{
      const method=options.method||'GET';calls.push({url,method});
      assert.match(url,/^\/listing-editor-drafts\//);
      if(method==='GET') return copy(row);
      if(method==='PUT') {
        assert.equal(options.body.expected_revision,row?.revision||0);
        row={key:url.split('/').at(-1),revision:(row?.revision||0)+1,property_id:options.body.property_id||null,
          payload:copy(options.body.payload),images:row?.images||[]};
      } else if(method==='POST') {
        assert.equal(+options.body.get('expected_revision'),row.revision);
        const imageKey=url.split('/').at(-1);
        assert.ok(row.payload.image_order.includes(imageKey));
        row.images.push({key:imageKey});row.revision++;
      } else throw Error('Unexpected draft mutation '+method);
      return copy(row);
    }};
  const event=(kind,value)=>({preventDefault(){},target:{closest:selector=>
    selector===(kind==='remove' ? '[data-draft-remove]' : '[data-draft-op]')
      ? {dataset:kind==='remove' ? {draftRemove:value} : {draftOp:value}} : null}});
  drafts.decorate(ctx,{id:42,status:'draft',type:'house',images:[]},true);
  drafts.after(ctx,form);
  await drafts.beforeSave(ctx,form,new FormData());
  assert.equal(row.images.length,1);
  const temporary=row.payload.image_order[0];
  // The Property transaction committed, but the open editor still displays the
  // temporary key because its response was lost. Remove that visible photo.
  row={...row,revision:row.revision+1,images:[],payload:{...row.payload,
    image_order:['property-501'],promoted_image_keys:{[temporary]:'property-501'}}};
  await click(event('remove',temporary));
  await click(event('operation','save'));
  assert.deepEqual(row.payload.image_order,[]);
  const firstSavedRevision=row.revision;
  // The unchanged input still contains the same File. Its canonical property
  // key must remain excluded on every later checkpoint, not reappear.
  await click(event('operation','save'));
  assert.equal(row.revision,firstSavedRevision+1);
  assert.deepEqual(row.payload.image_order,[]);
  assert.equal(row.property_id,42);
  assert.equal(calls.filter(call=>call.method==='POST').length,1);
  assert.equal(calls.filter(call=>call.method==='GET').length,1);
});
test('explicit photo removal and replacement retain revision protection and ordered media',async()=>{
  const t=transport(),model=draft(t);await model.save(payload,imageFiles());
  await model.save({...payload,image_order:[secondPhoto]},new Map([[secondPhoto,new File(['other'],'two.png',{type:'image/png'})]]));
  assert.deepEqual(t.calls.slice(-4).map(call=>call.method),['PUT','POST','PUT','DELETE']);
  assert.equal(t.calls.at(-3).body.get('expected_revision'),'3');assert.equal(t.calls.at(-1).body.expected_revision,5);
  assert.equal(t.row.images[0].key,secondPhoto);assert.equal(t.row.images.length,1);
});
test('restored draft with an unfinished missing image cannot silently promote a truncated image set',async()=>{
  const t=transport(),model=draft(t);
  await assert.rejects(model.save(payload),error=>error.code==='draft_missing_image');
  assert.equal(t.row,null);assert.equal(t.calls.length,0);
});

test('failed replacement upload keeps previous remote photos and their recovery order until retry succeeds',async()=>{
  const t=transport();let fail=false;
  const model=draft({api:async(path,options)=>{
    if(fail && options?.method==='POST') throw Error('offline before upload');
    return t.api(path,options);
  }});
  await model.save(payload,imageFiles());
  const replacement={...payload,image_order:[secondPhoto]},files=new Map([[secondPhoto,new File(['new'],'new.png',{type:'image/png'})]]);
  fail=true;
  await assert.rejects(model.save(replacement,files),/offline/);
  assert.equal(t.row.images[0].key,photo);
  assert.ok(t.row.payload.image_order.includes(photo));
  assert.equal(t.calls.filter(call=>call.method==='DELETE').length,0);
  fail=false;await model.save(replacement,files);
  assert.equal(t.row.images.length,1);assert.equal(t.row.images[0].key,secondPhoto);
});

test('invalid replacement bytes cannot mutate an existing remote draft',async()=>{
  const t=transport(),model=draft(t);await model.save(payload,imageFiles());const before=copy(t.row),count=t.calls.length;
  await assert.rejects(model.save({...payload,image_order:[secondPhoto]},new Map([[secondPhoto,new File(['not an image'],'bad.txt',{type:'text/plain'})]])),error=>error.code==='draft_invalid_image');
  assert.equal(t.calls.length,count);assert.deepEqual(t.row,before);
});

test('capacity overflow refuses replacement before writing or deleting any saved photo',async()=>{
  const t=transport();const keys=Array.from({length:12},(_,i)=>`${String(i+10).padStart(8,'0')}-1111-4111-8111-111111111111`);
  t.row={key,revision:5,payload:{...payload,image_order:keys},images:keys.map(key=>({key,url:'synthetic'})),property_id:42};
  const model=draft(t,t.row),before=copy(t.row);
  await assert.rejects(model.save(payload,imageFiles()),error=>error.code==='draft_replacement_capacity');
  assert.equal(t.calls.length,0);assert.deepEqual(t.row,before);
});

test('legacy floor checkpoint requires the matching, editable owned listing and retains its floor',()=>{
  const {window}=env();
  const {checkpointIssue}=window.AqerListingDrafts;
  const original={id:42,type:'floor',floor_number:'11',is_owner:true};
  assert.equal(checkpointIssue(original),'');
  assert.match(checkpointIssue({...original,is_owner:false}),/يملكه حسابك/);
  assert.match(checkpointIssue({...original,review_status:'under_review'}),/يمكن تعديله/);
  assert.match(checkpointIssue({id:43,type:'apartment',floor_number:'8'}),/الدور التاريخي/);
  const apartment={id:43,type:'apartment',floor_number:'8',is_owner:true};
  assert.equal(checkpointIssue(apartment,{type:'apartment',floor_number:'الثامن'}),'');
  assert.match(checkpointIssue(apartment,{type:'apartment',floor_number:'9'}),/الدور التاريخي/);
  assert.match(checkpointIssue({}, {...apartment,property_id:43}),/الدور التاريخي/);
  assert.equal(checkpointIssue({id:44,type:'apartment',floor_number:'3'}),'');
  assert.equal(original.type,'floor');assert.equal(original.floor_number,'11');
});

test('unanswered optional draft choices stay unanswered after restoring and saving again',()=>{
  const {window}=env(), drafts=window.AqerListingDrafts;
  const payload=drafts.toPayload({has_parking:'',has_elevator:''});
  assert.equal(payload.parking,null);assert.equal(payload.elevator,null);
  const restored=drafts.toProperty({payload});
  assert.equal(restored.has_parking,null);assert.equal(restored.has_elevator,null);
  assert.equal(drafts.toProperty({payload:{parking:'no'}}).has_parking,false);
  assert.equal(drafts.toProperty({payload:{parking:'yes'}}).has_parking,true);
});

const json=(data,status=200)=>new Response(JSON.stringify(data),{status,headers:{'Content-Type':'application/json'}});
async function login(e) {e.window.AqerAuth.submit('auth-start',{contact:'+967700000099'});await tick();e.window.AqerAuth.submit('auth-verify',{code:'123456'});await tick();assert.equal(e.window.AqerAuth.signedIn(),true);}
function authData(url,actor=1) {
  if(url.endsWith('/start'))return json({data:{}});
  if(url.endsWith('/verify'))return json({data:{token:'synthetic-'+actor,user:{id:actor,name:'اختبار',roles:[],permissions:[]}}});
}
test('reload starts without stored credentials and explicitly requires sign-in under the Bearer-only contract',async()=>{
  const e=env();const restored=await e.window.AqerAuth.restore();
  assert.equal(restored.requiresLogin,true);assert.equal(restored.reason,'persistent-session-not-configured');
  assert.equal(e.storageWrites.length,0);assert.equal(e.window.AqerAuth.signedIn(),false);
});
test('surviving in-memory session revalidates account and role claims through auth/me without credential persistence',async()=>{
  const e=env(async url=>authData(url)||json({data:{user:{id:1,name:'محدّث',roles:['support'],permissions:['listings.review']}}}));
  await login(e);const scope=e.window.AqerAuth.scope();
  assert.equal((await e.window.AqerAuth.refresh()).restored,true);assert.equal(e.window.AqerAuth.account().roles[0],'support');
  assert.ok(e.window.AqerAuth.scope()>scope);assert.equal(e.storageWrites.length,0);
});

test('logout between request resolution and refresh continuation cannot resurrect a previous credential',async()=>{
  for(let depth=1;depth<=8;depth++) {
    let e;
    const schedule=remaining=>queueMicrotask(()=>remaining ? schedule(remaining-1) : e.window.AqerAuth.action('auth-logout'));
    e=env(async url=>authData(url)|| (url.endsWith('/me') ? {ok:true,status:200,json(){
      schedule(depth);return Promise.resolve({data:{user:{id:1,name:'اختبار',roles:['support'],permissions:[]}}});
    }} : json({})));
    await login(e);
    try {await e.window.AqerAuth.refresh();} catch(error) {assert.equal(error.code,'SESSION_CHANGED');}
    await tick();
    assert.equal(e.window.AqerAuth.signedIn(),false,'logout microtask depth '+depth);
  }
});
test('logout purges locally and aborts private requests before waiting for the remote logout response',async()=>{
  let logoutResolve,privateSignal;
  const e=env(async(url,options)=>{
    const auth=authData(url);if(auth)return auth;
    if(url.endsWith('/logout'))return new Promise(resolve=>{logoutResolve=resolve;});
    privateSignal=options.signal;
    return new Promise((resolve,reject)=>options.signal.addEventListener('abort',()=>reject(Object.assign(Error('abort'),{name:'AbortError'}))));
  });await login(e);
  const scope=e.window.AqerAuth.scope();
  const pending=assert.rejects(e.window.AqerAuth.file('/listing-documents/1'),error=>error.code==='SESSION_CHANGED');
  e.window.AqerAuth.action('auth-logout');
  assert.equal(e.window.AqerAuth.signedIn(),false);assert.ok(e.window.AqerAuth.scope()>scope);assert.equal(privateSignal.aborted,true);
  logoutResolve(json({}));await pending;await tick();
});
test('bound contexts cannot use a different account credential and a denied file keeps a valid session',async()=>{
  let count=0;const e=env(async url=>{count++;return authData(url)||json({},403);});await login(e);
  const countBefore=count;
  await assert.rejects(e.window.AqerAuth.request('/properties',{authorized:true,scope:0}),error=>error.code==='SESSION_CHANGED');
  assert.equal(count,countBefore);
  await assert.rejects(e.window.AqerAuth.file('/property-media/7?variant=card'),error=>error.status===403);
  assert.equal(e.window.AqerAuth.signedIn(),true);
  await assert.rejects(e.window.AqerAuth.file('/property-media/7?token=unsafe'),/Invalid private file path/);
});
test('private card sources require exact API origin and do not pass credentials to a foreign endpoint',()=>{
  const e=env();e.run('web-private-media.js');
  const media=e.window.AqerPrivateMedia;
  assert.equal(media.source('http://127.0.0.1:8765/api/property-media/7?variant=card').path,'/property-media/7?variant=card');
  assert.equal(media.source('http://127.0.0.1:8765/api/property-media/7?variant=card&v=v2-wm-bf7611483e0689ad9ccd7').path,'/property-media/7?variant=card&v=v2-wm-bf7611483e0689ad9ccd7');
  assert.equal(media.source('https://foreign.example/api/property-media/7'),null);
  assert.equal(media.source('https://synthetic.supabase.co/public.jpg').url,'https://synthetic.supabase.co/public.jpg');
  assert.equal(media.source('https://unknown.supabase.co/public.jpg'),null);
  assert.equal(media.source('https://images.example/public.jpg'),null);
  assert.match(media.markup('http://127.0.0.1:8765/api/property-media/7?variant=card'),/data-account-photo=/);
  assert.doesNotMatch(media.markup('http://127.0.0.1:8765/api/property-media/7?variant=card'),/ src=/);
});

test('a visible private card releases its Blob URL immediately when the account logs out',async()=>{
  const e=env(async url=>authData(url)|| (url.endsWith('/logout') ? json({}) : new Response('synthetic',{headers:{'Content-Type':'image/png'}})));
  await login(e);
  const revoked=[];
  e.context.URL=class extends URL {
    static createObjectURL(){return 'blob:synthetic-private';}
    static revokeObjectURL(value){revoked.push(value);}
  };
  e.run('web-private-media.js');
  const node={isConnected:true,dataset:{accountPhoto:'/property-media/7?variant=card'},src:'',
    removeAttribute(name){if(name==='src')this.src='';if(name==='data-photo-loaded')delete this.dataset.photoLoaded;}};
  await e.window.AqerPrivateMedia.mount({querySelectorAll:()=>[node]},e.window.AqerAuth.scope());
  assert.equal(node.src,'blob:synthetic-private');
  e.window.AqerAuth.action('auth-logout');
  assert.equal(node.src,'');assert.deepEqual(revoked,['blob:synthetic-private']);
  await tick();
});

test('Storage resume uses durable offsets after a lost chunk reply and hidden Range',async()=>{
  const {window}=env();
  const size=1024*1024+23, file=new File([new Uint8Array(size)],'listing.jpg',{type:'image/jpeg'});
  const controller=new AbortController(), ranges=[], progress=[];
  const url='https://storage.googleapis.com/upload/storage/v1/b/aqer-synthetic/o?upload_id=synthetic';
  let persisted=0, fallbacks=0;
  await window.AqerListingDrafts.sendResumable(url,file,controller.signal,value=>progress.push(value),
    async()=>{ fallbacks++; return persisted; },
    async(requestUrl,range,blob,type,signal)=>{
      assert.equal(requestUrl,url); assert.equal(type,'image/jpeg'); assert.equal(signal,controller.signal);
      ranges.push(range);
      if (range.startsWith('bytes */')) return {status:308,range:null};
      if (!persisted) {
        assert.equal(blob.size,1024*1024);
        persisted=blob.size;
        throw Object.assign(Error('synthetic connection interruption'),{code:'draft_upload_transport'});
      }
      assert.equal(blob.size,23);
      return {status:201};
    });
  assert.deepEqual(ranges,[`bytes */${size}`,`bytes 0-1048575/${size}`,`bytes */${size}`,`bytes 1048576-${size-1}/${size}`]);
  assert.equal(fallbacks,2);
  assert.equal(progress.at(-1),size);
});

test('one cancelled photo cannot send bytes while a different upload may proceed',async()=>{
  const {window}=env();
  const {sendResumable}=window.AqerListingDrafts;
  const file=new File(['synthetic'],'listing.jpg',{type:'image/jpeg'}), key='synthetic';
  const url='https://storage.googleapis.com/upload/storage/v1/b/aqer-synthetic/o?upload_id='+key;
  const cancel=new AbortController();cancel.abort();
  let calls=0;
  const put=async(_,range)=>{
    calls++;
    return range.startsWith('bytes */')?{status:308,range:null}:{status:200};
  };
  await assert.rejects(sendResumable(url,file,cancel.signal,()=>{},async()=>0,put),{code:'draft_upload_cancelled'});
  await assert.rejects(sendResumable('https://private.example.test/?upload_id=secret',file,new AbortController().signal,()=>{},async()=>0,put));
  assert.equal(calls,0);
  await sendResumable(url,file,new AbortController().signal,()=>{},async()=>0,put);
  assert.equal(calls,2);
});

test('direct draft confirms two images individually and retries only the failed image',async()=>{
  const {window,context}=env();
  const seeded={key,revision:1,payload:{...payload,image_order:[photo,secondPhoto]},images:[],uploads:[],direct_uploads:true};
  let row=copy(seeded), failFirst=true;
  const transfers=[], completed=[];
  context.XMLHttpRequest=class {
    upload={};
    open(method,url){ this.key=new URL(url).searchParams.get('upload_id'); }
    setRequestHeader(name,value){ if(name==='Content-Range') this.range=value; }
    getResponseHeader(){ return null; }
    send(){
      if (this.range.startsWith('bytes */')) this.status=308;
      else {
        transfers.push(this.key);
        this.status=failFirst && this.key===photo ? 422 : 200;
      }
      queueMicrotask(()=>{this.onload();this.onloadend();});
    }
  };
  const api=async(path,options={})=>{
    if (options.method==='PUT') {
      assert.equal(options.body.expected_revision,row.revision);
      row.payload=copy(options.body.payload);row.revision++;
    } else if (options.method==='POST') {
      const image=path.split('/')[4];
      if(path.endsWith('/offset')) return {offset:0};
      if(path.endsWith('/complete')){
        completed.push(image);
        row.images.push({key:image,url:'/fixture/'+image});
        row.revision++;
        return {status:'processing'};
      }
      assert.match(options.body.sha256,/^[a-f0-9]{64}$/);
      return {status:'issued',upload_url:'https://storage.googleapis.com/upload/storage/v1/b/fixture/o?upload_id='+image};
    }
    return copy(row);
  };
  const model=new window.AqerListingDrafts.DraftSession({api,key,row:seeded,scope:1,currentScope:()=>1});
  const files=imageFiles();files.set(secondPhoto,new File(['fixture two'],'two.jpg',{type:'image/jpeg'}));
  const both={...payload,image_order:[photo,secondPhoto]};
  await assert.rejects(model.save(both,files),{code:'draft_upload_incomplete'});
  assert.deepEqual(completed,[secondPhoto]);
  assert.equal(model.row.images.length,1);
  assert.equal(model.row.payload.fields.title,payload.fields.title);
  failFirst=false;
  await model.save(both,files,null,photo);
  assert.deepEqual(transfers,[photo,secondPhoto,photo]);
  assert.deepEqual(completed,[secondPhoto,photo]);
  assert.equal(model.row.images.length,2);
});
