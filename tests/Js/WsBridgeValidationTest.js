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
const { validateNotifyPayload, verifyWsToken, isAuthenticated } = require('../../public/ws-server.js');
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
const sig=crypto.createHmac('sha256','test-secret').update('7.'+exp+'.admin').digest('hex');
assert.strictEqual(verifyWsToken(7,exp+'.admin.'+sig),'admin');
assert.strictEqual(verifyWsToken(8,exp+'.admin.'+sig),null);
assert.strictEqual(verifyWsToken(7,'bad'),null);
assert.strictEqual(validateNotifyPayload({type:'ai_sales.operational_status',conversation_id:5,kind:'draft_job',status:'SENT'}),null);
assert.strictEqual(validateNotifyPayload({message:'hi',notification_type:'info',link:'/x',to_user_id:'all'}).notification_type,'info');
assert.strictEqual(validateNotifyPayload({message:'hi',link:'https://evil.example',to_user_id:2}).link,undefined);
const expPast=Math.floor(Date.now()/1000)-10; const sigPast=crypto.createHmac('sha256','test-secret').update('7.'+expPast+'.admin').digest('hex');
assert.strictEqual(verifyWsToken(7,expPast+'.admin.'+sigPast),null);

// Behavioral: long legacy message not truncated, force_logout without message accepted
const longMsg = 'x'.repeat(2000);
const legacy = validateNotifyPayload({message: longMsg, notification_type:'General', link:'/inbox', to_user_id:'all'});
assert(legacy.message.length === 2000, 'legacy not truncated');
assert(legacy.link === '/inbox' && legacy.to_user_id === 'all', 'legacy fields');
assert(validateNotifyPayload({type:'force_logout', to_user_id: 7}).type === 'force_logout', 'force_logout');
assert(validateNotifyPayload({type:'ai_sales.operational_status', conversation_id:1, kind:'send', status:'PENDING'}) === null, 'invalid combo rejected');
assert.deepStrictEqual(validateNotifyPayload({type:'force_logout', user_id: 7}), {type:'force_logout', to_user_id:7, message:''});
assert.strictEqual(validateNotifyPayload({type:'force_logout'}), null);
assert.strictEqual(call({type:'force_logout', user_id:7},'test-secret').status,200);
assert.strictEqual(validateNotifyPayload(null),null);
assert.strictEqual(validateNotifyPayload([]),null);
assert.strictEqual(validateNotifyPayload('x'),null);
assert.strictEqual(validateNotifyPayload({message:'hi',to_user_id:0}),null);
assert.strictEqual(validateNotifyPayload({message:'hi',to_user_id:'evil'}),null);
assert.strictEqual(isAuthenticated({userId:7,aiSalesAuthExp:Date.now()+1000}),true);
assert.strictEqual(isAuthenticated({userId:7,aiSalesAuthExp:Date.now()-1000}),false);
assert.strictEqual(isAuthenticated({userId:null,aiSalesAuthExp:Date.now()+1000}),false);
console.log('behavioral bridge checks passed');
console.log('WsBridgeValidationTest OK');


// PR F private recipient validation
assert.strictEqual(validateNotifyPayload({type:'notification',message:'x'}), null);
assert.strictEqual(validateNotifyPayload({type:'direct_message',message:'x'}), null);
assert.ok(validateNotifyPayload({type:'notification',message:'x',to_user_id:'all'}));
assert.ok(validateNotifyPayload({type:'notification',message:'x',to_user_id:2}));
console.log('private recipient OK');

// direct_message never broadcasts
assert.strictEqual(validateNotifyPayload({type:'direct_message',message:'x',to_user_id:'all'}),null);
assert.strictEqual(validateNotifyPayload({type:'direct_message',message:'x',to_user_id:[1,2]}),null);
assert.ok(validateNotifyPayload({type:'direct_message',message:'x',to_user_id:2}));
console.log('direct_message broadcast rejected OK');

process.exit(0);
