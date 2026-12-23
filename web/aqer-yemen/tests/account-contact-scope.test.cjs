const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');

function environment(user) {
  const pages=new Map(),calls=[];
  const p={register:(key,spec)=>pages.set(key,spec),surface:(title,body)=>title+body,
    links:(...rows)=>rows.map(([key,label])=>`<a href="#${key}">${label}</a>`).join(''),
    form:(key,body)=>`<form data-op="${key}">${body}</form>`,field:(label,key,options)=>`<input name="${key}" value="${options?.value??''}">`,
    details:rows=>JSON.stringify(rows),plain:(form,key)=>String(form.get(key)??''),
    button:(key,label)=>`<button data-op="${key}">${label}</button>`,text:()=>'',esc:x=>String(x),id:x=>x,
    valueError:message=>new Error(message),digits:x=>String(x),codeInput:()=>'<input name="code">'};
  const window={AqerPlatform:p,AqerWeb:{notice:message=>`<p>${message}</p>`},
    AqerAuth:{account:()=>user,accountId:()=>user.id,refresh:async()=>{}}};
  const context=vm.createContext({window,document:{documentElement:{dataset:{}}},localStorage:{getItem:()=>null},WeakMap,WeakSet,Map,Intl,FormData});
  vm.runInContext(fs.readFileSync(path.join(__dirname,'../dist/platform-account.js'),'utf8'),context);
  const ctx={root:{},active:()=>true,api:async(route,options)=>{calls.push({route,method:options?.method??'GET'});return {user};}};
  return {pages,ctx,calls};
}

const placeholder={id:90,name:'Synthetic Account Test Name',email:'synthetic@phone.local.invalid',phone:null,email_verified_at:null,roles:[]};
test('internal placeholder is never presented as an OTP destination',async()=>{
  const e=environment(placeholder);
  const profile=await e.pages.get('account-profile').show(e.ctx);
  assert.doesNotMatch(profile,/@phone\.local\.invalid/);
  const verify=await e.pages.get('verify-email').show(e.ctx);
  assert.doesNotMatch(verify,/send-code|verify-code|@phone\.local\.invalid/);
  await assert.rejects(()=>e.pages.get('verify-email').action(e.ctx,'send-code'),/بريد/);
  assert.equal(e.calls.some(call=>call.method==='POST'),false);
});
test('read-only console session cannot offer personal contact changes or OTP actions',async()=>{
  const e=environment({...placeholder,roles:['infrastructure_reader']});
  for (const route of ['account-profile','verify-email','verify-phone']) {
    const html=await e.pages.get(route).show(e.ctx);
    assert.match(html,/قراءة/);assert.match(html,/admin-infrastructure/);
    assert.doesNotMatch(html,/<form|@phone\.local\.invalid/);
  }
  const fields=new FormData();fields.set('email','new@example.test');fields.set('name','Synthetic Account Test Name');
  await assert.rejects(()=>e.pages.get('account-profile').submit(e.ctx,'profile-save',fields),/قراءة/);
  await assert.rejects(()=>e.pages.get('verify-email').action(e.ctx,'send-code'),/قراءة/);
  assert.equal(e.calls.some(call=>call.method!=='GET'),false);
});
test('ordinary email verification shows the current saved real email',async()=>{
  const e=environment({...placeholder,email:'new@example.test'});
  assert.match(await e.pages.get('verify-email').show(e.ctx),/new@example\.test/);
  await e.pages.get('verify-email').action(e.ctx,'send-code');
  assert.equal(e.calls.some(call=>call.route==='/auth/email/request'&&call.method==='POST'),true);
});
