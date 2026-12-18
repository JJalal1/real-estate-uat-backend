const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {webcrypto}=require('node:crypto');
const vm=require('node:vm');

function fakeWorker() {
  const listeners=new Map(), records=new Map(), shown=[], opened=[], messages=[], clients=[];
  const scope='https://aqer.example.test/app/';
  const self={
    location:new URL(scope+'aqer-push-sw.js'),
    registration:{
      scope,
      async showNotification(title,options) {
        shown.push({title,...options,close(){this.closed=true;}});
      },
      async getNotifications(){return shown;},
    },
    clients:{async claim(){},async matchAll(){return clients;},async openWindow(url){opened.push(url);}},
    addEventListener(name,callback){listeners.set(name,callback);},
  };
  let txn=Promise.resolve();
  const indexedDB={open() {
    const request={};
    queueMicrotask(()=>{
      request.result={close(){},transaction(){
        const tx={objectStore(){
          return {get(key) {
            const read={};
            txn=txn.then(()=>new Promise(resolve=>queueMicrotask(()=>{
              read.result=structuredClone(records.get(key));
              read.onsuccess();
              tx.oncomplete();
              resolve();
            })));
            return read;
          },put(value,key){records.set(key,structuredClone(value));}};
        }};
        return tx;
      }};
      request.onsuccess();
    });
    return request;
  }};
  vm.runInNewContext(readFileSync(require.resolve('../dist/aqer-push-sw.js'),'utf8'),{self,URL,indexedDB,crypto:webcrypto});
  async function dispatch(type,event) {
    let done;
    listeners.get(type)({...event,waitUntil(value){done=value;}});
    return await done;
  }
  async function command(data) {
    let receipt;
    await dispatch('message',{data,source:{url:scope},ports:[{postMessage(value){receipt=value;}}]});
    return receipt;
  }
  const push=(id,actor,hash) => dispatch('push',{data:{json:()=>({data:{
    notification_id:id,recipient_id:actor,registration_hash:hash,route:'https://untrusted.test',body:'sentinel',
  }})}});
  const addClient = url => clients.push({url,async focus(){},postMessage(message){messages.push({url,...message});}});
  return {command,push,shown,opened,dispatch,messages,addClient};
}

test('Web Push keeps only an account-bound receipt, ignores replays, and opens the authenticated notice route',async()=>{
  const worker=fakeWorker(), hash='a'.repeat(64);
  assert.equal((await worker.command({action:'bind',actor:'45',hash})).active,true);
  await worker.push('17','44',hash);
  await worker.push('17','45','b'.repeat(64));
  assert.equal(worker.shown.length,0);
  await worker.push('17','45',hash);
  await worker.push('17','45',hash);
  assert.equal(worker.shown.length,1);
  const notice=worker.shown[0];
  assert.equal(notice.title,'عقاري');
  assert.equal(JSON.stringify(notice).includes('sentinel'),false);
  await worker.dispatch('notificationclick',{notification:notice});
  assert.deepEqual(worker.opened,['https://aqer.example.test/app/#platform/push-notice/17']);
  await worker.command({action:'clear-foreign',actor:'46'});
  assert.equal(notice.closed,true);
  await worker.push('18','45',hash);
  await worker.dispatch('notificationclick',{notification:notice});
  assert.equal(worker.shown.length,1);
  assert.equal(worker.opened.length,1);
});

test('foreground push only invalidates the matched account inbox on controlled URLs, with no notification content', async () => {
  const worker=fakeWorker(), hash='a'.repeat(64);
  const app='https://aqer.example.test/app/#home';
  worker.addClient(app);
  worker.addClient('https://aqer.example.test/another-site/');
  await worker.command({action:'bind',actor:'45',hash});
  await worker.push('17','46',hash);
  await worker.push('17','45',hash);
  await worker.push('17','45',hash);
  await worker.command({action:'clear',actor:'45'});
  await worker.push('18','45',hash);
  assert.deepEqual(worker.messages,[{url:app,type:'aqer-inbox-changed',actor:'45'}]);
});
