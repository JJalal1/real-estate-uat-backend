const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const path=require('node:path');
function processor(){
  let Type;const messages=[];
  class AudioWorkletProcessor {constructor(){this.port={postMessage:data=>messages.push(data)};}}
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../dist/web-voice-processor.js'),'utf8'),
    {AudioWorkletProcessor,sampleRate:16000,Float32Array,Math,registerProcessor:(_,type)=>Type=type});
  return {capture:new Type(),messages};
}
test('dictation stops once after 3 seconds of post-speech silence and emits bounded levels',()=>{
  const {capture,messages}=processor();
  const sound=new Float32Array(160).fill(.2),quiet=new Float32Array(160);
  for(let i=0;i<100;i++)capture.process([[sound]]);
  for(let i=0;i<299;i++)capture.process([[quiet]]);
  assert.equal(capture.running,true);
  capture.process([[quiet]]);
  assert.equal(capture.running,false);
  assert.equal(messages.filter(x=>x==='done').length,1);
  assert.ok(messages.filter(x=>x?.type==='level').every(x=>x.value>=0&&x.value<=1));
  assert.ok(messages.some(x=>x?.type==='level'&&x.value>0));
  capture.port.onmessage({data:'stop'});capture.process([[sound]]);
  assert.equal(messages.filter(x=>x==='done').length,1);
});
test('initial silence cannot cut a spoken request off early; the hard limit is 30 seconds',()=>{
  const {capture,messages}=processor();const quiet=new Float32Array(160);
  for(let i=0;i<2999;i++)capture.process([[quiet]]);
  assert.equal(capture.running,true);
  capture.process([[quiet]]);
  assert.equal(capture.running,false);
  assert.equal(messages.filter(x=>x==='done').length,1);
});
test('manual second tap flushes only captured samples and remains idempotent',()=>{
  const {capture,messages}=processor();capture.process([[new Float32Array(160).fill(.25)]]);
  capture.port.onmessage({data:'stop'});capture.port.onmessage({data:'stop'});
  assert.equal(messages.filter(x=>x==='done').length,1);
  assert.equal(messages.filter(x=>x instanceof Float32Array).reduce((n,x)=>n+x.length,0),160);
});
