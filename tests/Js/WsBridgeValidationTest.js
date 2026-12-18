// Exercises the real /notify handler validation in
// public/ws-server.js with stubbed ws/express/cors
// (no package.json in repo; bridge deps live on host).
const Module = require('module');
const assert = require('assert');
process.env.NOTIFY_TOKEN = 'test-secret';
let notifyHandler = null;
const fakeApp = {
  use() {}, get() {}, listen() {},
  post(path, handler) { if (path === '/notify') notifyHandler = handler; }
};
const origLoad = Module._load;
Module._load = function (req, ...rest) {
  if (req === 'ws') return { Server: class { on() {} } };
  if (req === 'express') { const e = () => fakeApp; e.json = () => (req,res,next)=>next&&next(); return e; }
  if (req === 'cors') return () => (req,res,next)=>next&&next();
  return origLoad.call(this, req, ...rest);
};
const { validateNotifyPayload, verifyWsToken } = require('../../public/ws-server.js');
Module._load = origLoad;
assert(notifyHandler, 'notify handler registered');
function call(body, token) {
  let status = 200, json = null;
  const req = { body, get: h => h === 'X-Notify-Token' ? token : undefined };
  const res = { status(c){status=c;return this;}, json(j){json=j;return this;} };
  notifyHandler(req, res);
  return { status, json };
}
// valid operational accepted
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:5,kind:'draft_job',status:'COMPLETED',message_id:9},'test-secret').status,200);
// malformed rejected
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:0,kind:'draft_job',status:'COMPLETED'},'test-secret').status,400);
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:5,kind:'evil',status:'COMPLETED'},'test-secret').status,400);
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:5,kind:'send',status:'HACKED'},'test-secret').status,400);
assert.strictEqual(call({},'test-secret').status,400);
// unauthorized
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:5,kind:'send',status:'SENT'},'wrong').status,401);
assert.strictEqual(call({type:'ai_sales.operational_status',conversation_id:5,kind:'send',status:'SENT'},undefined).status,401);
// existing events compatible
assert.strictEqual(call({type:'ai_sales.new_inbound_message',message:'x'},'test-secret').status,200);
assert.strictEqual(call({message:'hello',to_user_id:3},'test-secret').status,200);
// whitelist strips extras
assert.deepStrictEqual(validateNotifyPayload({type:'ai_sales.operational_status',conversation_id:5,kind:'send',status:'SENT',secret:'x'}),
  {type:'ai_sales.operational_status',conversation_id:5,kind:'send',status:'SENT'});
// ws token HMAC
const crypto=require('crypto'); const exp=Math.floor(Date.now()/1000)+600;
const sig=crypto.createHmac('sha256','test-secret').update('7.'+exp).digest('hex');
assert.strictEqual(verifyWsToken(7,exp+'.'+sig),true);
assert.strictEqual(verifyWsToken(8,exp+'.'+sig),false);
assert.strictEqual(verifyWsToken(7,'bad'),false);
assert.strictEqual(validateNotifyPayload({type:'ai_sales.operational_status',conversation_id:5,kind:'draft_job',status:'SENT'}),null);
assert.strictEqual(validateNotifyPayload({message:'hi',notification_type:'info',link:'/x',to_user_id:'all'}).notification_type,'info');
assert.strictEqual(validateNotifyPayload({message:'hi',link:'https://evil.example'}).link,undefined);
const expPast=Math.floor(Date.now()/1000)-10; const sigPast=crypto.createHmac('sha256','test-secret').update('7.'+expPast).digest('hex');
assert.strictEqual(verifyWsToken(7,expPast+'.'+sigPast),false);
const fs=require('fs');
assert(fs.readFileSync('public/js/realtimeClient.js','utf8').includes('ws_token: wsToken'));
assert(fs.readFileSync('public/js/sys-admin/aiSales.js','utf8').includes("closest('.ai-sales-draft-editor-wrap')"));
assert(fs.readFileSync('public/js/sys-admin/aiSales.js','utf8').includes('ta.value = textEl'));
console.log('WsBridgeValidationTest OK');
process.exit(0);
// R1-R4 regressions (appended assertions run before exit in CI wrapper order)
