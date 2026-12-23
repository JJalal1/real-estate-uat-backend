const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');

function environment(status=200) {
  const storage=new Map([['aqer.web.logout-pending','1'],['aqer.web.session-revision','4']]);
  let accept;
  const nodes={accept:{disabled:false,addEventListener:(_,fn)=>accept=fn},status:{textContent:''},
    'invitation-id':{value:'00000000-0000-4000-8000-000000000001'},'invitation-secret':{value:'a'.repeat(64)}};
  const calls=[],navigation=[];
  let locked=false;
  const context=vm.createContext({document:{getElementById:key=>nodes[key]},Date,
    navigator:{locks:{request:async(name,options,fn)=>{assert.equal(name,'aqer-web-session');locked=true;try{return await fn();}finally{locked=false;}}}},
    localStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,String(value)),removeItem:key=>storage.delete(key)},
    location:{replace:target=>navigation.push(target)},
    fetch:async(url,options)=>{calls.push({url,locked});return {ok:status===200,json:async()=>({data:{scope:'infrastructure.read',expires_at:new Date(Date.now()+600000).toISOString()}})};},
  });
  vm.runInContext(fs.readFileSync(path.join(__dirname,'../../../backend-api-runtime/public/infrastructure-invitation.js'),'utf8'),context);
  return {accept:()=>accept(),storage,navigation,nodes,calls};
}

test('a newly accepted console session supersedes a pending logout under the shared cookie lock',async()=>{
  const e=environment();await e.accept();
  assert.equal(e.storage.get('aqer.web.logout-pending'),undefined);
  assert.equal(e.storage.get('aqer.web.session-revision'),'5');
  assert.equal(e.calls[0].locked,true);
  assert.deepEqual(e.navigation,['/#admin-infrastructure']);
  assert.equal(e.nodes['invitation-secret'].value,'');
});

test('a rejected invitation cannot clear a pending logout or navigate to the console',async()=>{
  const e=environment(403);await e.accept();
  assert.equal(e.storage.get('aqer.web.logout-pending'),'1');
  assert.equal(e.storage.get('aqer.web.session-revision'),'4');
  assert.deepEqual(e.navigation,[]);
});
