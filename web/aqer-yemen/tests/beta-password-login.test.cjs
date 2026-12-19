const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

const dist = path.join(__dirname, '../dist');
const tick = () => new Promise(resolve => setImmediate(resolve));
const json = (value,status=200) => new Response(JSON.stringify(value),{
  status, headers:{'Content-Type':'application/json'},
});

function environment({active = true, enabled = true} = {}) {
  const origin = 'https://aqariye.com';
  const calls = [], storage = new Map();
  let view = 'login', linked = false;
  const user = {id:7,name:'Synthetic account',roles:[],permissions:[]};
  const receipt = {data:{user,web_session:{
    transport:'http_only_cookie',expires_at:new Date(Date.now()+60000).toISOString(),csrf_token:'a'.repeat(64),
  }}};
  const window = {
    location:{hostname:'aqariye.com',origin},
    AQER_WEB_SESSION:{enabled:true,siteOrigin:origin,apiOrigin:origin},
    AQARI_PRIVATE_IAP_ORIGIN:active?origin:undefined,
    navigator:{locks:{request:(_,options,action)=>action()}},
    aqUI:{view:()=>view,refresh(){},authNavigation(){},esc:value=>String(value??'')},
    AqerWeb:{page:value=>value,anchor:()=>'',notice:()=>''},
  };
  const context = vm.createContext({window,URL,URLSearchParams,FormData,Response,AbortController,
    document:{querySelector:()=>null},console,crypto:webcrypto,Date,
    localStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value),
      removeItem:key=>storage.delete(key)},setTimeout,clearTimeout,
    fetch:async (url,options)=>{
      const route=new URL(url).pathname;
      calls.push({route,method:options.method,options});
      if (route==='/api/auth/beta-password' && options.method==='GET') return enabled?json({data:{enabled:true}}):json({},404);
      if (route==='/api/auth/beta-password' && options.method==='POST') {
        assert.deepEqual(JSON.parse(options.body),{login:'synthetic@example.test',password:'test-only-pass'});
        return json({data:{user,token:'synthetic-bearer',token_expires_at:new Date(Date.now()+60000).toISOString()}});
      }
      if (route==='/api/auth/web-session') {
        assert.equal(options.headers.Authorization,'Bearer synthetic-bearer');
        linked=true;
        return json(receipt);
      }
      if (route==='/api/auth/me') return linked?json(receipt):json({},401);
      throw new Error('Unexpected network request '+route);
    },
  });
  for(const file of ['web-api.js','web-auth.js']) vm.runInContext(readFileSync(path.join(dist,file),'utf8'),context);
  return {auth:window.AqerAuth,calls,storage,setView:value=>view=value};
}

test('private Beta displays gated password form and uses the existing cookie bridge',async()=>{
  const {auth,calls,storage,setView}=environment();
  auth.render();
  await tick();
  assert.match(auth.render(),/data-web-form="auth-beta-password"/);
  auth.submit('auth-beta-password',{login:'synthetic@example.test',password:'test-only-pass'});
  await tick();await tick();await tick();
  assert.equal(auth.accountId(),7);
  assert.equal(auth.cookieSession(),true);
  assert.equal(calls.filter(call=>call.route==='/api/auth/beta-password'&&call.method==='POST').length,1);
  assert.equal(calls.filter(call=>call.route==='/api/auth/web-session').length,1);
  assert.equal(calls.some(call=>call.route.includes('/whatsapp/')||call.route.includes('/email/')),false);
  assert.equal([...storage.values()].some(value=>value.includes('synthetic-bearer')||value.includes('test-only-pass')),false);
});

test('ordinary site and disabled Beta endpoint keep existing authentication channels',async()=>{
  const ordinary=environment({active:false});
  assert.match(ordinary.auth.render(),/data-web-form="auth-start"/);
  ordinary.auth.submit('auth-beta-password',{login:'synthetic@example.test',password:'test-only-pass'});
  await tick();
  assert.equal(ordinary.calls.length,0);
  const disabled=environment({enabled:false});
  disabled.auth.render();await tick();
  assert.match(disabled.auth.render(),/data-web-form="auth-start"/);
  assert.equal(disabled.calls.length,1);
});

test('Beta registration and account recovery never offer or start OTP dispatch',async()=>{
  const {auth,calls,setView}=environment();
  auth.render();await tick();
  setView('register');
  assert.doesNotMatch(auth.render(),/data-web-form="auth-start"/);
  auth.submit('auth-start',{contact:'synthetic@example.test'});
  setView('recover-account');
  assert.doesNotMatch(auth.render(),/data-web-form="auth-recover-start"/);
  auth.submit('auth-recover-start',{login:'synthetic@example.test'});
  await tick();
  assert.equal(calls.length,1);
});
