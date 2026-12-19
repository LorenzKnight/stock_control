// Real HTTP + WebSocket integration using installed bridge deps
// (public/node_modules: express 5.1.0, ws 8.18.3, cors 2.8.5).
// Run from repo root: node tests/Js/WsRealIntegrationTest.js
const assert = require('assert');
const crypto = require('crypto');
const http = require('http');
process.env.NOTIFY_TOKEN = 'test-secret';
process.env.WS_PORT = '0'; process.env.BRIDGE_PORT = '0';
const { app, server, wss } = require('../../public/ws-server.js');
const WebSocket = require('../../public/node_modules/ws');
function token(uid, scope, expOffset=600){const exp=Math.floor(Date.now()/1000)+expOffset;const sig=crypto.createHmac('sha256','test-secret').update(uid+'.'+exp+'.'+scope).digest('hex');return exp+'.'+scope+'.'+sig;}
function post(port, body, tok){return new Promise((resolve,reject)=>{const data=JSON.stringify(body);const req=http.request({host:'127.0.0.1',port,path:'/notify',method:'POST',headers:{'Content-Type':'application/json','Content-Length':Buffer.byteLength(data),...(tok?{'X-Notify-Token':tok}:{})}},res=>{let b='';res.on('data',c=>b+=c);res.on('end',()=>resolve({status:res.statusCode,body:b}));});req.on('error',reject);req.end(data);});}
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{
  await new Promise(r=>server.listen(0,'127.0.0.1',r));
  const bridge=app.listen(0,'127.0.0.1'); await new Promise(r=>bridge.on('listening',r));
  const wsPort=server.address().port, bridgePort=bridge.address().port;
  const mk=()=>new Promise((res,rej)=>{const ws=new WebSocket('ws://127.0.0.1:'+wsPort);ws.msgs=[];ws.on('message',m=>ws.msgs.push(JSON.parse(m.toString())));ws.on('open',()=>res(ws));ws.on('error',rej);});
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
  [admin,user2,anon,expired].forEach(ws=>ws.close());
  bridge.close(); wss.close(); server.close();
  console.log('WsRealIntegrationTest OK');
  process.exit(0);
})().catch(e=>{console.error(e);process.exit(1);});
