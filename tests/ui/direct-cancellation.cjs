/* Complete production app.js in jsdom with synthetic API fixtures. No real server or browser claim. */
const fs=require('fs'),path=require('path'),assert=require('assert/strict'),crypto=require('crypto');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_JSDOM_MODULE||'jsdom');
const R=process.env.ECIPOMS_SOURCE||path.resolve(__dirname,'../..');
const Q=process.env.ECIPOMS_QA||path.join(R,'tests/ui/direct-cancellation-preview');
const source=fs.readFileSync(path.join(R,'public/assets/app.js'),'utf8'),css=fs.readFileSync(path.join(R,'public/assets/app.css'),'utf8');
fs.mkdirSync(Q,{recursive:true});const checks=[];const tick=()=>new Promise(resolve=>setTimeout(resolve,25));
const owner={id:90,username:'actual_owner',full_name:'Business Owner',email:'owner@example.test',is_owner:1,role_id:1,role:'owner',access_version:1};
const demo={...owner,username:'demoowner',email:'demoowner@example.test'};
const lead={id:91,username:'operator_fixture',full_name:'Lead Operator',email:'operator@example.test',is_owner:0,role_id:3,role:'lead',access_version:1};
const order=()=>({order:{id:9,status:'pending',record_version:7,business_day_id:2,business_date:'2026-11-19',business_day_status:'closed',subtotal:24800,discount_amount:0,total_amount:24800,created_at:'2026-11-19 00:20:00'},items:[{menu_item_id:20,name:'Basket of Wings',quantity:1,unit_price:24800,line_total:24800,options:{option_label:'Original'}}],discounts:[],buyer:{},payment:null,invoice:null,billing_profile_changed:false});
const proposal={id:2,action:'order.cancel',target_id:9,target_version:1,payload:'{"confirm":true}',payload_hash:'a'.repeat(64),requested_by:91,requester:'Lead Operator',status:'pending',can_decide:false,can_execute:false,decisions:[],quorum:1,owner_only:1,expires_at:'2026-11-20 02:00:00'};

async function fixture(user=lead,scope='normal',mode='success'){
 const calls=[],errors=[],logs=[];let current=order(),currentProposals=[structuredClone(proposal)],heldRelease=null;
 const vc=new VirtualConsole();vc.on('jsdomError',e=>errors.push(e.message));for(const kind of ['log','warn','error','info'])vc.on(kind,(...x)=>logs.push(x.map(String).join(' ')));
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style></head><body><div id="app"></div><div id="toast"></div><dialog id="modal"></dialog></body></html>',{url:'https://cafe.example.test',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole:vc});
 const w=dom.window,d=w.document;w.Response=Response;w.confirm=()=>true;w.setInterval=()=>0;w.matchMedia=()=>({matches:false,addEventListener(){},removeEventListener(){}});w.scrollTo=()=>{};w.HTMLElement.prototype.scrollIntoView=function(){};
 w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
 w.PublicKeyCredential=function(){};Object.defineProperty(w.navigator,'credentials',{value:{get:async()=>{throw Error('Unexpected hardware verification');},create:async()=>{throw Error('Unexpected hardware enrollment');}}});
 w.fetch=async(url,opt={})=>{
   const u=new URL(url,w.location),p=u.pathname,body=opt.body?JSON.parse(opt.body):null;calls.push({path:p,method:opt.method||'GET',body});let data;
   if(p==='/api/state')data={csrf:'synthetic-csrf',user:null,scope:null,environment:'development',billing_mode:'demo',document_kind:'customer_summary',demo_owner_showcase:true,demo_owner_simulation:false,terminal:null,owner_setup:false,server_time:'2026-11-19 02:00:00'};
   else if(p==='/api/order')data=current;
   else if(p==='/api/orders')data={items:[{...current.order,cashier:'Lead Operator'}],page:0,page_size:50,total:1,has_more:false};
   else if(p==='/api/approvals')data={items:currentProposals,page:0,page_size:50,total:currentProposals.length,has_more:false};
   else if(p==='/api/auth/webauthn-options'&&mode==='protected')return new Response(JSON.stringify({ok:false,error:{code:'FACTOR',message:'No registered hardware key is available.'}}),{status:403,headers:{'Content-Type':'application/json'}});
   else if(p==='/api/orders/cancel'){
     if(mode==='stale')return new Response(JSON.stringify({ok:false,error:{code:'STALE_RECORD',message:'This record changed. Refresh before retrying.'}}),{status:409,headers:{'Content-Type':'application/json'}});
     if(mode==='hold')await new Promise(resolve=>{heldRelease=resolve;});
     current={...current,order:{...current.order,status:'cancelled',record_version:8}};
     if(mode==='interrupted'){mode='success';throw new TypeError('Synthetic interrupted response after save');}
     data={id:9,version:8,message:'Order cancelled.'};
   }else throw Error('Unexpected synthetic endpoint '+p);
   return new Response(JSON.stringify({ok:true,data}),{headers:{'Content-Type':'application/json'}});
 };
 w.eval(source+'\n;window.qa={setup:(user,scope)=>{state={...state,user,scope,document_kind:"customer_summary",demo_owner_simulation:user.username==="demoowner",csrf:"synthetic-csrf"};cache={approvals:['+JSON.stringify(proposal)+']};root.innerHTML="<main id=content></main>";page="orders";},open:orderDetail,cancel:id=>actions["order-cancel"](id),review:reviewApproval,execute:executeProposal,approvals:approvals,useProposals:items=>{cache.approvals=items;},close:closeDialog,page:()=>page};');
 await tick();w.qa.setup(structuredClone(user),scope);
 async function open(){await w.qa.open(9);const button=d.querySelector('[data-act=order-cancel]');assert(button,'Pending order needs a cancellation action');button.click();await tick();assert(d.querySelector('[name=reason]'),'Cancellation dialog must open');}
 function fill(reason='  Customer did not proceed with this synthetic order.  ',confirmed=true){d.querySelector('[name=reason]').value=reason;d.querySelector('[name=confirm]').checked=confirmed;}
 async function submit(){const form=d.querySelector('#dialog-form');assert(form);form.dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();}
 function snapshot(name){fs.writeFileSync(path.join(Q,name+'.html'),'<!doctype html>'+d.documentElement.outerHTML);}
 return {w,d,calls,errors,logs,open,fill,submit,snapshot,paid(){current={...current,order:{...current.order,status:'paid'},payment:{id:12,settled_amount:24800,method:'cash',refund_guard:0}};},cancelled(){current={...current,order:{...current.order,status:'cancelled',record_version:8}};},proposals(rows){currentProposals=structuredClone(rows);w.qa.useProposals(currentProposals);},release(){assert(heldRelease);heldRelease();},cancelCalls:()=>calls.filter(x=>x.path==='/api/orders/cancel'),close:()=>dom.window.close()};
}
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(e){checks.push({name,pass:false,error:e.message});console.log('FAIL '+name+': '+e.message);}}

(async()=>{
 await test('Pending order shows a direct cancellation action; opening it records nothing',async()=>{
   const f=await fixture();try{await f.w.qa.open(9);assert.equal(f.d.querySelector('[data-act=order-cancel]').textContent,'Cancel order');await f.open();assert.equal(f.cancelCalls().length,0);assert.equal(f.d.querySelector('#dialog-title').textContent,'Cancel order #9');assert(f.d.querySelector('[name=reason]').required);assert(f.d.querySelector('[name=confirm]').required);assert(!f.d.querySelector('input[type=password]'));assert(!/hardware|approval requested|independent approval/i.test(f.d.querySelector('#modal').textContent));assert.equal(f.d.querySelector('.modal-actions [data-act=close-modal]').textContent,'Keep order');f.snapshot('cancel-unpaid-order');}finally{f.close();}
 });
 await test('Empty or whitespace reason and unchecked confirmation do not submit',async()=>{
   const f=await fixture();try{await f.open();f.fill('   ',true);await f.submit();assert.equal(f.cancelCalls().length,0);assert.match(f.d.querySelector('.form-error').textContent,/reason/i);f.fill('Customer did not proceed.',false);await f.submit();assert.equal(f.cancelCalls().length,0);assert.match(f.d.querySelector('.form-error').textContent,/Confirm/);}finally{f.close();}
 });
 await test('Owner, demo owner, Lead Operator and staff PIN scope submit the same direct version-bound contract',async()=>{
   for(const [user,scope]of[[owner,'normal'],[demo,'normal'],[lead,'normal'],[lead,'pos']]){
     const f=await fixture(user,scope);try{await f.open();f.fill();await f.submit();const post=f.cancelCalls();assert.equal(post.length,1,user.username+'/'+scope);assert.deepEqual(post[0].body,{id:9,version:7,confirm:true,reason:'Customer did not proceed with this synthetic order.'});assert(!f.calls.some(x=>/\/approvals|\/auth\/(?!state)/.test(x.path)));assert(!f.d.querySelector('[data-act=order-cancel]'));assert.match(f.d.querySelector('#content').textContent,/cancelled/i);assert.equal(f.d.querySelector('#modal').innerHTML,'');assert.equal(f.w.qa.page(),'orders');}finally{f.close();}
   }
 });
 await test('Keep order closes without a cancellation or approval request',async()=>{
   const f=await fixture();try{await f.open();f.fill();f.d.querySelector('.modal-actions [data-act=close-modal]').click();await tick();assert.equal(f.cancelCalls().length,0);assert.equal(f.d.querySelector('#modal').innerHTML,'');assert(!f.calls.some(x=>x.method==='POST'));}finally{f.close();}
 });
 await test('Stale-version response is shown without automatic retry or false success',async()=>{
   const f=await fixture(lead,'normal','stale');try{await f.open();f.fill();await f.submit();assert.equal(f.cancelCalls().length,1);assert.match(f.d.querySelector('.form-error').textContent,/record changed/i);assert(f.d.querySelector('#modal').open);assert(f.d.querySelector('[data-act=order-cancel]'));await tick();assert.equal(f.cancelCalls().length,1);}finally{f.close();}
 });
 await test('Interrupted response stays uncertain; explicit retry reads saved state and avoids cancelling twice',async()=>{
   const f=await fixture(lead,'normal','interrupted');try{await f.open();f.fill();await f.submit();assert.equal(f.cancelCalls().length,1);assert.equal(f.d.querySelector('#modal').dataset.uncertain,'true');assert.match(f.d.querySelector('.form-error').textContent,/may have been saved/i);const reads=f.calls.filter(x=>x.path==='/api/order').length;await tick();assert.equal(f.cancelCalls().length,1);await f.submit();assert.equal(f.cancelCalls().length,1);assert(f.calls.filter(x=>x.path==='/api/order').length>reads);assert(!f.d.querySelector('[data-act=order-cancel]'));assert.equal(f.d.querySelector('#modal').innerHTML,'');}finally{f.close();}
 });
 await test('A second submit while the first is in flight sends only one cancellation',async()=>{
   const f=await fixture(lead,'normal','hold');try{await f.open();f.fill();await f.submit();assert.equal(f.cancelCalls().length,1);assert.equal(f.d.querySelector('#modal').dataset.busy,'true');await f.submit();assert.equal(f.cancelCalls().length,1);f.release();await tick();assert.equal(f.cancelCalls().length,1);assert.equal(f.d.querySelector('#modal').innerHTML,'');}finally{f.close();}
 });
 await test('Paid orders hide cancellation and a direct stale action opens the saved status without submitting',async()=>{
   const f=await fixture();try{f.paid();await f.w.qa.open(9);assert(!f.d.querySelector('[data-act=order-cancel]'));await f.w.qa.cancel(9);assert.equal(f.cancelCalls().length,0);assert.match(f.d.querySelector('#content').textContent,/paid/i);assert.equal(f.d.querySelector('#modal').open,false);assert.equal(f.w.qa.page(),'orders');}finally{f.close();}
 });
 await test('Old cancellation proposal Review opens the new direct form without password or approval API',async()=>{
   const f=await fixture(demo);try{await f.w.qa.review(2);assert.equal(f.d.querySelector('#dialog-title').textContent,'Cancel order #9');assert(!f.d.querySelector('input[type=password]'));f.fill();await f.submit();assert.equal(f.cancelCalls().length,1);assert(!f.calls.some(x=>x.path.includes('/approvals')||x.path.includes('/auth/')));}finally{f.close();}
 });
 await test('Old cancellation proposal Execute also requires fresh direct confirmation and reason',async()=>{
   const f=await fixture(lead);try{await f.w.qa.execute(2);assert.equal(f.d.querySelector('#dialog-title').textContent,'Cancel order #9');assert.equal(f.cancelCalls().length,0);assert.equal(f.d.querySelector('[name=reason]').value,'');assert.equal(f.d.querySelector('[name=confirm]').checked,false);f.fill();await f.submit();assert.deepEqual(Object.keys(f.cancelCalls()[0].body).sort(),['confirm','id','reason','version']);assert(!f.calls.some(x=>x.path.includes('/approvals')));}finally{f.close();}
 });
 await test('Historical cancellation requests for paid or cancelled orders open the saved order without an error or factor',async()=>{
   for(const status of ['paid','cancelled'])for(const action of ['review','execute']){
     const f=await fixture(demo);try{f[status]();await f.w.qa[action](2);assert.equal(f.w.qa.page(),'orders');assert.match(f.d.querySelector('#content').textContent,new RegExp(status));assert.equal(f.d.querySelector('#modal').open,false);assert(!f.d.querySelector('[data-act=order-cancel]'));assert.equal(f.calls.filter(x=>x.method==='POST').length,0);assert(!f.calls.some(x=>x.path.includes('/auth/')));assert.match(f.d.querySelector('#toast').textContent,/already/);if(status==='cancelled'){assert.match(f.d.querySelector('#content').textContent,/Original order total/);assert.match(f.d.querySelector('#content').textContent,/nothing to collect/);assert.doesNotMatch(f.d.querySelector('#content').textContent,/Amount due/);if(action==='review')f.snapshot('resolved-cancellation-request');}}finally{f.close();}
   }
 });
 await test('Historical cancellation rows offer one Open order action instead of duplicate Review and Execute',async()=>{
   const f=await fixture(demo);try{f.proposals([{...proposal,can_execute:true,status:'approved'}]);await f.w.qa.approvals();assert.equal(f.d.querySelector('[data-act=approval-review]').textContent,'Open order');assert.equal(f.d.querySelectorAll('[data-act=approval-execute]').length,0);assert.match(f.d.querySelector('#content').textContent,/current status or cancel it directly/);assert.equal(f.calls.filter(x=>x.method==='POST').length,0);}finally{f.close();}
 });
 await test('Other owner approval actions still request their existing hardware proof',async()=>{
   const f=await fixture(owner,'normal','protected');try{f.proposals([{...proposal,action:'order.edit',can_decide:true,payload:'{"items":[]}'}]);await f.w.qa.review(2);assert.match(f.d.querySelector('#modal').textContent,/owner hardware key/);await f.submit();const factors=f.calls.filter(x=>x.path==='/api/auth/webauthn-options');assert.equal(factors.length,1);assert.equal(factors[0].body.purpose,'approval:2:'+proposal.payload_hash);assert.equal(f.cancelCalls().length,0);assert(!f.calls.some(x=>x.path==='/api/approvals/decide'));assert.match(f.d.querySelector('.form-error').textContent,/No registered hardware key/);}finally{f.close();}
 });
 const result={suite:'direct unpaid-order cancellation UI',passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,total:checks.length,source_sha256:crypto.createHash('sha256').update(source).digest('hex'),scope:'Complete production app.js executed in jsdom with synthetic API replies. Actual DOM/forms/event dispatch/routes, stale and interrupted-response behavior; not real browser, server authorization, Docker, network or physical-device verification.',checks};
 fs.writeFileSync(path.join(R,'tests/ui/direct-cancellation-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed,total:result.total,source_sha256:result.source_sha256,snapshots:Q}));process.exitCode=result.failed?1:0;
})().catch(e=>{console.error(e.stack);process.exitCode=1;});
