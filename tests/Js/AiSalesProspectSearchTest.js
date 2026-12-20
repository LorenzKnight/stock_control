// Behavioral prospect-search error test: drives the real form submit handler.
const assert=require('assert');const fs=require('fs');const path=require('path');const vm=require('vm');
let fetchImpl,fetchCalls=0;const elements={};let submitHandler,openHandler;
function el(id){if(!elements[id])elements[id]={id,value:'',disabled:false,textContent:'Search prospects',innerHTML:'',isConnected:true,addEventListener(type,fn){if(id==='ai-sales-prospect-form'&&type==='submit')submitHandler=fn;if(id==='openProspectSearchBtn'&&type==='click')openHandler=fn;}};return elements[id];}
const context={console,setTimeout,clearTimeout,AbortController,URLSearchParams,alert:()=>{},fetch:async(...a)=>{fetchCalls++;return fetchImpl(...a);},CustomEvent:class{},FormData:class{append(){}}};
context.window=context;context.addEventListener=()=>{};
context.document={getElementById:el,createElement:()=>({style:{},dataset:{},remove(){}}),head:{appendChild(){}},addEventListener(){},dispatchEvent(){},querySelector:()=>null,querySelectorAll:()=>[]};
vm.createContext(context);vm.runInContext(fs.readFileSync(path.join(__dirname,'../../public/js/sys-admin/aiSales.js'),'utf8'),context);
(async()=>{
  await context.loadAiSales();assert(openHandler,'open handler registered');openHandler();assert(submitHandler,'submit handler registered');
  el('prospectCountry').value='Mexico';el('prospectCity').value='Guadalajara';el('prospectIndustry').value='Ferreterías';el('prospectLimit').value='5';
  const run=async()=>{fetchCalls=0;await submitHandler({preventDefault(){}});assert.strictEqual(fetchCalls,1,'exactly one fetch, no duplicate retry');return el('ai-sales-prospect-results').innerHTML;};
  fetchImpl=async()=>{throw new TypeError('Failed to fetch secret');};
  let html=await run();assert(html.includes('Connection failed'));assert(!html.includes('secret'));
  fetchImpl=async()=>({ok:false,status:502,json:async()=>({success:false,message:'Bearer secret-token'})});
  html=await run();assert(html.includes('HTTP 502'));assert(!html.includes('secret-token'));
  fetchImpl=async()=>({ok:false,status:500,json:async()=>{throw new Error('not json secret');}});
  html=await run();assert(html.includes('HTTP 500'));assert(!html.includes('secret'));
  fetchImpl=async()=>({ok:true,status:200,json:async()=>{const e=new Error('aborted secret');e.name='AbortError';throw e;}});
  html=await run();assert(html.includes('timed out'));assert(!html.includes('secret'));
  console.log('AiSalesProspectSearchTest OK');
})().catch(e=>{console.error(e);process.exit(1);});
