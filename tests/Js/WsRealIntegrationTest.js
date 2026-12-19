// Real HTTP + WebSocket integration using installed bridge deps
// (public/node_modules: express 5.1.0, ws 8.18.3, cors 2.8.5).
// Run from repo root: node tests/Js/WsRealIntegrationTest.js
const assert = require('assert');
const crypto = require('crypto');
const http = require('http');
const { spawn } = require('child_process');
const path = require('path');
process.env.NOTIFY_TOKEN = 'test-secret';
process.env.WS_PORT = '0'; process.env.BRIDGE_PORT = '0';
const { app, server, wss } = require('../../public/ws-server.js');
const WebSocket = require('../../public/node_modules/ws');
function token(uid, scope, expOffset=600){const exp=Math.floor(Date.now()/1000)+expOffset;const sig=crypto.createHmac('sha256','test-secret').update(uid+'.'+exp+'.'+scope).digest('hex');return exp+'.'+scope+'.'+sig;}
function tokenWithExp(uid, scope, expOffset){const exp=Math.floor(Date.now()/1000)+expOffset;const sig=crypto.createHmac('sha256','test-secret').update(uid+'.'+exp+'.'+scope).digest('hex');return {value:exp+'.'+scope+'.'+sig,exp};}
function post(port, body, tok){return new Promise((resolve,reject)=>{const data=JSON.stringify(body);const req=http.request({host:'127.0.0.1',port,path:'/notify',method:'POST',headers:{'Content-Type':'application/json','Content-Length':Buffer.byteLength(data),...(tok?{'X-Notify-Token':tok}:{})}},res=>{let b='';res.on('data',c=>b+=c);res.on('end',()=>resolve({status:res.statusCode,body:b}));});req.on('error',reject);req.end(data);});}
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
const watchdog=setTimeout(()=>{console.error('WsRealIntegrationTest timeout');process.exit(1);},30000);
const openSockets=[]; let bridgeServer=null; let child=null;
async function cleanup(){openSockets.forEach(ws=>{try{ws.terminate();}catch(e){}});if(child)child.kill('SIGKILL');if(bridgeServer)await new Promise(r=>bridgeServer.close(r));try{wss.close();}catch(e){}await new Promise(r=>server.close(r));}
(async()=>{
try{
  await new Promise(r=>server.listen(0,'127.0.0.1',r));
  const bridge=app.listen(0,'127.0.0.1'); bridgeServer=bridge; await new Promise(r=>bridge.on('listening',r));
  const wsPort=server.address().port, bridgePort=bridge.address().port;
  const mk=()=>new Promise((res,rej)=>{const ws=new WebSocket('ws://127.0.0.1:'+wsPort);openSockets.push(ws);ws.msgs=[];ws.on('message',m=>ws.msgs.push(JSON.parse(m.toString())));ws.on('open',()=>res(ws));ws.on('error',rej);});
  const admin=await mk(), user2=await mk(), anon=await mk(), expired=await mk();
  admin.send(JSON.stringify({type:'identify',user_id:1,ws_token:token(1,'admin')}));
  user2.send(JSON.stringify({type:'identify',user_id:2,ws_token:token(2,'user')}));
  expired.send(JSON.stringify({type:'identify',user_id:3,ws_token:token(3,'admin',-10)}));
  anon.send(JSON.stringify({type:'identify',user_id:1})); // self-reported, no token
  anon.send('null'); anon.send('[1]'); anon.send('"x"'); anon.send('not json');
  await sleep(150);
  // AI Sales event: admin only
  let r=await post(bridgePort,{type:'ai_sales.operational_status',conversation_id:5,kind:'draft_job',status:'COMPLETED'},'test-secret');
  assert.strictEqual(r.status,200);
  // private notification to user 2 only
  r=await post(bridgePort,{type:'notification',message:'private',to_user_id:2},'test-secret'); assert.strictEqual(r.status,200);
  // direct_message broadcast rejected, private accepted
  r=await post(bridgePort,{type:'direct_message',message:'x',to_user_id:'all'},'test-secret'); assert.strictEqual(r.status,400,'direct_message all rejected');
  r=await post(bridgePort,{type:'direct_message',message:'x'},'test-secret'); assert.strictEqual(r.status,400);
  r=await post(bridgePort,{type:'notification',message:'x'},'test-secret'); assert.strictEqual(r.status,400,'private without recipient rejected');
  r=await post(bridgePort,{type:'notification',message:'bcast',to_user_id:'all'},'test-secret'); assert.strictEqual(r.status,200);
  // unauthenticated bridge rejected
  r=await post(bridgePort,{type:'notification',message:'x',to_user_id:2},null); assert.strictEqual(r.status,401);
  r=await post(bridgePort,{type:'notification',message:'x',to_user_id:2},'wrong'); assert.strictEqual(r.status,401);
  // WS direct_message isolation
  user2.send(JSON.stringify({type:'direct_message',to_user_id:1,message:'hi admin'}));
  anon.send(JSON.stringify({type:'direct_message',to_user_id:1,message:'spoof'}));
  await sleep(250);
  const has=(ws,t,m)=>ws.msgs.some(x=>x.type===t&&(!m||x.message===m));
  assert(has(admin,'ai_sales.operational_status'),'admin receives ai_sales');
  assert(!has(user2,'ai_sales.operational_status'),'user scope no ai_sales');
  assert(!has(anon,'ai_sales.operational_status'),'anon no ai_sales');
  assert(!has(expired,'ai_sales.operational_status'),'expired no ai_sales');
  assert(has(user2,'notification','private')&&!has(admin,'notification','private'),'private isolation');
  assert(has(admin,'notification','bcast')&&has(user2,'notification','bcast')&&!has(anon,'notification','bcast'),'broadcast authenticated only');
  assert(has(admin,'direct_message','hi admin')&&!has(admin,'direct_message','spoof'),'direct_message authenticated only');
  // force_logout recipient isolation + invalid recipient rejected
  r=await post(bridgePort,{type:'force_logout',to_user_id:2},'test-secret'); assert.strictEqual(r.status,200);
  r=await post(bridgePort,{type:'force_logout'},'test-secret'); assert.strictEqual(r.status,400);
  r=await post(bridgePort,{type:'force_logout',to_user_id:'all'},'test-secret'); assert.strictEqual(r.status,400);
  await sleep(200);
  assert(has(user2,'force_logout')&&!has(admin,'force_logout')&&!has(anon,'force_logout'),'force_logout isolation');

  // expiration AFTER successful identification: short-lived
  // token identifies, then expires; private delivery and
  // direct_message sending must both stop.
  const shortLived=await mk();
  // 3s lifetime: integer-second exp rounding can shave up to
  // 1s, so a 1s token may already be expired before the first
  // delivery on a slow runner. Anchor every wait to the actual
  // signed exp timestamp instead of fixed sleeps.
  const shortToken=tokenWithExp(4,'user',3);
  const waitFor=async(pred,deadlineMs,label)=>{while(!pred()){if(Date.now()>=deadlineMs)throw new Error('timeout waiting for '+label);await sleep(10);}};
  shortLived.send(JSON.stringify({type:'identify',user_id:4,ws_token:shortToken.value}));
  // No identify ack exists; delivery of this private event is
  // the observable proof identification succeeded pre-expiry.
  // Retry the post until delivered or exp approaches, so a
  // slow identify cannot race the assertion.
  const preExpiryDeadline=shortToken.exp*1000-250;
  while(!has(shortLived,'notification','before-expiry')){
    assert(Date.now()<preExpiryDeadline,'token still valid while awaiting initial delivery');
    r=await post(bridgePort,{type:'notification',message:'before-expiry',to_user_id:4},'test-secret'); assert.strictEqual(r.status,200);
    await waitFor(()=>has(shortLived,'notification','before-expiry'),Math.min(Date.now()+250,preExpiryDeadline),'before-expiry delivery').catch(async e=>{if(Date.now()>=preExpiryDeadline)throw e;});
  }
  assert(Date.now()<shortToken.exp*1000,'identified before expiry receives');
  // Wait until the signed exp has actually passed (+margin),
  // however long that takes from here.
  await waitFor(()=>Date.now()>=shortToken.exp*1000+250,shortToken.exp*1000+10000,'token expiration');
  r=await post(bridgePort,{type:'notification',message:'after-expiry',to_user_id:4},'test-secret'); assert.strictEqual(r.status,200);
  shortLived.send(JSON.stringify({type:'direct_message',to_user_id:1,message:'expired-sender'}));
  await sleep(250);
  assert(!has(shortLived,'notification','after-expiry'),'expired identity receives nothing');
  assert(!has(admin,'direct_message','expired-sender'),'expired sender cannot direct_message');

  // reconnect: fresh socket + fresh token resynchronizes
  user2.close(); await sleep(150);
  const user2b=await mk();
  user2b.send(JSON.stringify({type:'identify',user_id:2,ws_token:token(2,'user')}));
  await sleep(150);
  r=await post(bridgePort,{type:'notification',message:'after-reconnect',to_user_id:2},'test-secret'); assert.strictEqual(r.status,200);
  await sleep(200);
  assert(has(user2b,'notification','after-reconnect'),'reconnected client receives');

  // unconfigured bridge authentication fails closed (503)
  child=spawn(process.execPath,['-e',`
    const {app}=require(${JSON.stringify(path.join(__dirname,'../../public/ws-server.js'))});
    const s=app.listen(0,'127.0.0.1',()=>console.log('PORT='+s.address().port));
  `],{env:{...process.env,NOTIFY_TOKEN:'',WS_PORT:'0',BRIDGE_PORT:'0'},stdio:['ignore','pipe','pipe']});
  const childPort=await new Promise((resolve,reject)=>{
    let buf='';const to=setTimeout(()=>reject(new Error('child bridge timeout: '+buf)),10000);
    child.stdout.on('data',c=>{buf+=c;const m=buf.match(/PORT=(\d+)/);if(m){clearTimeout(to);resolve(Number(m[1]));}});
    child.on('exit',code=>{clearTimeout(to);reject(new Error('child bridge exited '+code+' '+buf));});
  });
  r=await post(childPort,{type:'notification',message:'x',to_user_id:2},null);
  assert.strictEqual(r.status,503,'unconfigured bridge fails closed');
  r=await post(childPort,{type:'ai_sales.operational_status',conversation_id:5,kind:'draft_job',status:'COMPLETED'},'anything');
  assert.strictEqual(r.status,503,'unconfigured bridge rejects ai_sales too');
  child.kill('SIGKILL'); child=null;

  clearTimeout(watchdog);
  await cleanup();
  console.log('WsRealIntegrationTest OK');
  process.exit(0);
}catch(e){clearTimeout(watchdog);await cleanup().catch(()=>{});throw e;}
})().catch(e=>{console.error(e);process.exit(1);});
