// Behavioral async prospect-search test: enqueue 202 + polling lifecycle.
const assert=require('assert');const fs=require('fs');const path=require('path');const vm=require('vm');
let fetchImpl,fetchCalls=[];const elements={};let submitHandler,openHandler;const storage=new Map();
function el(id){if(!elements[id])elements[id]={id,value:'',disabled:false,textContent:'Search prospects',innerHTML:'',isConnected:true,addEventListener(type,fn){if(id==='ai-sales-prospect-form'&&type==='submit')submitHandler=fn;if(id==='openProspectSearchBtn'&&type==='click')openHandler=fn;}};return elements[id];}
const context={console,setTimeout,clearTimeout,AbortController,URLSearchParams,alert:()=>{},__AI_SALES_POLL_MS:1,sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},crypto:{randomUUID:()=>'12345678-1234-1234-1234-123456789abc'},fetch:async(...a)=>{fetchCalls.push(a);return fetchImpl(...a);},CustomEvent:class{},FormData:class{append(){}}};
context.window=context;context.addEventListener=()=>{};
context.document={getElementById:el,createElement:()=>({style:{},dataset:{},remove(){}}),head:{appendChild(){}},addEventListener(){},dispatchEvent(){},querySelector:()=>null,querySelectorAll:()=>[]};
vm.createContext(context);vm.runInContext(fs.readFileSync(path.join(__dirname,'../../public/js/sys-admin/aiSales.js'),'utf8'),context);
const resp=(status,body)=>({ok:status<300,status,json:async()=>body});
(async()=>{
  await context.loadAiSales();openHandler();assert(submitHandler);
  el('prospectCountry').value='Mexico';el('prospectCity').value='Guadalajara';el('prospectIndustry').value='Logistics';el('prospectLimit').value='5';
  const run=async()=>{fetchCalls=[];await submitHandler({preventDefault(){}});return el('ai-sales-prospect-results').innerHTML;};
  // Temporary polling network error, then PROCESSING, then COMPLETED.
  let n=0;fetchImpl=async(url)=>{n++;if(n===1)return resp(202,{success:true,data:{job_id:7,status:'PENDING'}});if(n===2)throw new TypeError('secret');if(n===3)return resp(200,{success:true,data:{job_id:7,status:'PROCESSING'}});return resp(200,{success:true,data:{job_id:7,status:'COMPLETED',companies:[]}});};
  let html=await run();assert(html.includes('No prospects found'));assert.strictEqual(fetchCalls.length,4);assert(!storage.has('aiSalesDiscoveryJob'));
  assert(JSON.parse(fetchCalls[0][1].body).idempotency_key.length>=8);
  // Terminal failure, sanitized.
  n=0;fetchImpl=async()=>{n++;return n===1?resp(202,{success:true,data:{job_id:8,status:'PENDING'}}):resp(200,{success:true,data:{job_id:8,status:'FAILED',error:'Prospect discovery failed. Please try a new search.'}});};
  html=await run();assert(html.includes('Prospect discovery failed'));
  // Enqueue HTTP error does not leak provider body.
  fetchImpl=async()=>resp(502,{success:false,message:'Bearer secret-token'});
  html=await run();assert(html.includes('HTTP 502'));assert(!html.includes('secret-token'));
  // Non-JSON enqueue response.
  fetchImpl=async()=>({ok:false,status:500,json:async()=>{throw new Error('secret');}});
  html=await run();assert(html.includes('HTTP 500'));assert(!html.includes('secret'));
  console.log('AiSalesProspectSearchTest OK');
})().catch(e=>{console.error(e);process.exit(1);});
