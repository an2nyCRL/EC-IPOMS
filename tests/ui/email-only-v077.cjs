/* Maintained email-only regression cases for the redesigned v077 account UI.
 * Derived from v076 with only its one-time restore-to-v074 hash gate removed.
 * The historical v076 suite remains unchanged for its original release. */
/* v0.7.6 SMS retirement: actual restored account ESM with synthetic API data.
 * Deliberately stale SMS options must not create phone, code or proof requirements.
 * No browser layout, PHP fixture, network, real accounts, emails or SMS are used.
 * Run: ECIPOMS_DOM_MODULES=<jsdom-directory> node --experimental-vm-modules tests/ui/email-only-v077.cjs
 */
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'):'jsdom');
const base=path.resolve(__dirname,'../..'),source=path.join(base,'public/assets/auth-v064.js');
const copy=value=>JSON.parse(JSON.stringify(value));
const hash=file=>crypto.createHash('sha256').update(fs.readFileSync(path.join(base,file))).digest('hex');
const historicalRestorationBaseline={'public/assets/auth-v064.js':'a5d11c912f1ec391d86ce52f2a36cb62af9f67f2f744129709827ee7f95bede8','public/assets/auth-v064.css':'99671d144d51a3d355045e398c71c9b18cd36a54a23d8460f7789a291f400afa'};
const staleSms={enabled:true,registration_required:true,same_browser_required:true,expires_seconds:300,resend_after_seconds:60};
const roles=[['lead','Lead Operator'],['cashier','Cashier'],['kitchen','Kitchen Staff'],['inventory','Inventory Staff'],['inventory_viewer','Inventory Viewer']].map(([value,label])=>({value,label}));
const password='EmailOnly-57!';
const problem=(message,code='VALIDATION',details={})=>Object.assign(new Error(message),{code,details});
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function settle(){for(let i=0;i<6;i++)await tick();}
const checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,5)});console.log('FAIL '+name+': '+error.message);}}

async function harness(config={}){
    const calls=[],errors=[],intervals=new Map();let now=Date.UTC(2026,11,4,12),nextTimer=0;
    const data={options:{roles:copy(roles),owner_setup_allowed:true,employee_registration_allowed:true,sms:copy(staleSms)},link:{purpose:'staff_signup',full_name:'Synthetic Employee',username:'syntheticemployee',email:'employee@example.invalid',requested_role:'kitchen',sms:copy(staleSms)},profile:{version:1,user:{id:3,full_name:'Synthetic Cashier',username:'syntheticcashier',email:'cashier@example.invalid',role:'cashier',profile_label:'Cashier'},contacts:{phone:'09175550001',emergency_name:'Synthetic Relative',emergency_relationship:'Sibling',emergency_phone:'09175550002'},sms:{enabled:true,verified:true,masked_phone:'+63••••••0099',verified_at:'2026-12-01 12:00:00'}}};
    config.configure?.(data);
    const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',error=>errors.push(error.message));
    const dom=new JSDOM('<!doctype html><html><body><div id="fixture"></div></body></html>',{url:'https://fixture.invalid/',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole});
    const w=dom.window,document=w.document,root=document.querySelector('#fixture');
    w.Date.now=()=>now;w.setInterval=(fn,ms)=>{const id=++nextTimer;intervals.set(id,{fn,ms});return id;};w.clearInterval=id=>intervals.delete(id);
    w.fetch=()=>{throw new Error('Network is forbidden in this synthetic UI suite.');};
    w.Storage.prototype.setItem=()=>{throw new Error('Account credentials must not be stored in browser storage.');};
    w.addEventListener('error',event=>errors.push(event.error?.message||event.message));
    const api=async(route,body,options)=>{
        const call={route,body:body===undefined?undefined:copy(body),options:options===undefined?undefined:copy(options)};calls.push(call);
        assert(!route.includes('/sms/'),'Retired SMS route must never be called.');
        if(config.respond){const response=config.respond(call,{data,root,w,document,calls});if(response!==undefined)return await response;}
        if(route==='/auth/options')return copy(data.options);
        if(route==='/auth/register'||route==='/auth/reset-request')return {message:'Open the latest email link within five minutes.'};
        if(route==='/auth/link-info')return copy(data.link);
        if(route==='/auth/link-complete')return {message:'Account change completed.',awaiting_approval:data.link.purpose==='staff_signup',logout:data.link.purpose!=='staff_signup'};
        if(route==='/auth/login')return {message:'Signed in.'};
        if(route==='/account/profile'){
            if(body){data.profile.version++;data.profile.user.full_name=body.full_name;for(const name of ['phone','emergency_name','emergency_relationship','emergency_phone'])data.profile.contacts[name]=body[name];}
            return {...copy(data.profile),message:'Your account details have been saved.'};
        }
        if(route==='/account/email')return {message:'Check your new email for the five-minute link.'};
        throw new Error('Unexpected synthetic endpoint '+route);
    };
    const module=new vm.SourceTextModule(fs.readFileSync(source,'utf8'),{context:dom.getInternalVMContext(),identifier:source});await module.link(()=>{throw new Error('Unexpected module import.');});await module.evaluate();
    const q=selector=>{const el=document.querySelector(selector);assert(el,'Element missing: '+selector);return el;};
    const fill=(selector,value)=>{const el=q(selector);el.value=value;el.dispatchEvent(new w.Event(el.tagName==='SELECT'?'change':'input',{bubbles:true}));return el;};
    const check=(selector,value=true)=>{const el=q(selector);el.checked=value;el.dispatchEvent(new w.Event('change',{bubbles:true}));};
    const click=async selector=>{q(selector).click();await settle();};
    const submit=async(selector='form')=>{q(selector).dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await settle();};
    const mount=async(kind='auth',extra={})=>{await module.namespace[kind==='account'?'mountAccount':'mountAuth']({root,api,token:null,...extra});await settle();};
    return {root,w,document,q,fill,check,click,submit,mount,calls,data,
        advance:async ms=>{now+=ms;for(const [id,timer]of [...intervals])if(intervals.has(id))timer.fn();await settle();},
        close:()=>{assert.deepEqual(errors,[],'Unexpected DOM/runtime errors.');assert(!calls.some(call=>call.route.includes('/sms/')));for(const call of calls)for(const key of ['phone_proof','sms_proof','challenge_id','proof','code'])assert(!Object.hasOwn(call.body||{},key),'Retired SMS request field '+key);assert.equal(w.localStorage.length,0);assert.equal(w.sessionStorage.length,0);dom.window.close();}};
}
const posts=(h,route)=>h.calls.filter(call=>call.route===route&&call.body!==undefined);
const registrationValues=(h,owner=false)=>{h.fill('[name=full_name]','Synthetic Applicant');h.fill('[name=username]','syntheticapplicant');h.fill('[name=email]','applicant@example.invalid');if(!owner)h.fill('[name=requested_role]','kitchen');};
const passwordValues=h=>{h.fill('[name=password]',password);h.fill('[name=confirmation]',password);};
const ownerLink=existing=>({purpose:'owner_invite',existing_account:existing,email:'invited@example.invalid',full_name:existing?'Synthetic Existing Employee':'',username:existing?'existingemployee':'',invited_by:'Synthetic Owner',expires_at:'2026-12-04 12:05:00',sms:copy(staleSms)});
function assertEmailOnly(h){assert(!h.root.querySelector('[name=code],[name=phone_proof],[name=challenge_id],[data-aa-recovery-mobile],[data-aa-action=recovery-sms]'));assert(!/\bSMS\b|same browser you used to verify|Recovery mobile number/i.test(h.root.textContent));}
function assertLabels(h){const ids=[...h.root.querySelectorAll('[id]')].map(el=>el.id);assert.equal(new Set(ids).size,ids.length);for(const field of h.root.querySelectorAll('input,select,textarea'))assert(field.labels?.length,'Missing label for '+field.name);for(const button of h.root.querySelectorAll('button')){assert(button.hasAttribute('type'));assert(button.getAttribute('aria-label')||button.textContent.trim());}}

(async()=>{
    await test('Sign-in remains email-era username/password access despite stale SMS-enabled options',async()=>{
        const h=await harness();try{await h.mount();assertEmailOnly(h);assertLabels(h);await h.submit();assert(h.q('[data-aa-error=username]').textContent);assert(h.q('[data-aa-error=password]').textContent);assert.equal(posts(h,'/auth/login').length,0);h.fill('[name=username]','syntheticcashier');h.fill('[name=password]',password);await h.submit();assert.deepEqual(posts(h,'/auth/login')[0].body,{username:'syntheticcashier',password});
        }finally{h.close();}
    });
    await test('Employee self-registration sends the email-link request without a mobile number or SMS proof',async()=>{
        const h=await harness();try{await h.mount('auth',{mode:'register'});assertEmailOnly(h);assert(!h.document.querySelector('[name=phone]'));await h.submit();for(const name of ['full_name','username','email'])assert(h.q('[data-aa-error='+name+']').textContent);assert.equal(posts(h,'/auth/register').length,0);registrationValues(h);assertLabels(h);await h.submit();assert.deepEqual(posts(h,'/auth/register')[0].body,{full_name:'Synthetic Applicant',username:'syntheticapplicant',email:'applicant@example.invalid',requested_role:'kitchen',kind:'employee'});assert.equal(h.q('h1').textContent,'Check your email.');assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('Stale unavailable SMS configuration cannot block email-only employee or first-owner registration',async()=>{
        for(const mode of ['register','owner']){const h=await harness({configure:data=>{data.options.sms={enabled:false,registration_required:true,unavailable:true};}});try{await h.mount('auth',{mode});assertEmailOnly(h);assert(h.document.querySelector('form'));registrationValues(h,mode==='owner');await h.submit();assert.equal(posts(h,'/auth/register')[0].body.kind,mode==='owner'?'owner':'employee');assert.equal(h.q('h1').textContent,'Check your email.');}finally{h.close();}}
    });
    await test('First-owner setup stays a distinct installer-authorized flow with no employee role or phone requirement',async()=>{
        const h=await harness();try{await h.mount();await h.click('[data-aa-action=owner]');assert(!h.document.querySelector('[name=requested_role]'));assert(!h.document.querySelector('[name=phone]'));registrationValues(h,true);await h.submit();assert.deepEqual(posts(h,'/auth/register')[0].body,{full_name:'Synthetic Applicant',username:'syntheticapplicant',email:'applicant@example.invalid',kind:'owner'});assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('Retiring SMS does not expose public owner setup when the server disallows it',async()=>{
        const h=await harness({configure:data=>{data.options.owner_setup_allowed=false;}});try{await h.mount();assert(!h.document.querySelector('[data-aa-action=owner]'));await h.mount('auth',{mode:'owner'});assert(!h.document.querySelector('form'));assert(h.root.textContent.includes('Owner setup is already complete'));assert.equal(posts(h,'/auth/register').length,0);assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('Registration email resend retains its draft after five minutes without requiring a retired phone proof',async()=>{
        const h=await harness();try{await h.mount('auth',{mode:'register'});registrationValues(h);await h.submit();assert(h.q('[data-aa-action=resend]').disabled);await h.advance(301000);await h.click('[data-aa-action=resend]');assert.equal(posts(h,'/auth/register').length,2);assert.deepEqual(posts(h,'/auth/register')[0].body,posts(h,'/auth/register')[1].body);assertEmailOnly(h);await h.click('[data-aa-action=edit]');assert.equal(h.q('[name=email]').value,'applicant@example.invalid');assert.equal(h.q('[name=requested_role]').value,'kitchen');assert(!h.document.querySelector('[name=phone]'));
        }finally{h.close();}
    });
    await test('Forgot password offers only the email recovery link even when stale options advertise SMS',async()=>{
        const h=await harness();try{await h.mount('auth',{mode:'forgot'});assertEmailOnly(h);assert(!h.document.querySelector('[name=phone]'));await h.submit();assert(h.q('[data-aa-error=identifier]').textContent);h.fill('[name=identifier]','syntheticcashier');await h.submit();assert.deepEqual(posts(h,'/auth/reset-request')[0].body,{identifier:'syntheticcashier'});assert.equal(h.q('h1').textContent,'Check your email.');assert(h.root.textContent.includes('5 minutes'));assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('Employee and first-owner email completion ignore stale SMS and browser-binding requirements',async()=>{
        for(const purpose of ['staff_signup','owner_setup']){const h=await harness({configure:data=>{data.link.purpose=purpose;}});try{await h.mount('auth',{token:'synthetic-email-link'});assert.equal(h.q('h1').textContent,'Finish your registration.');assertEmailOnly(h);assert(!h.document.querySelector('[name=phone]'));passwordValues(h);await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-email-link',password,confirmation:password});assert.equal(posts(h,'/auth/link-complete')[0].options.deferLogout,true);assertEmailOnly(h);}finally{h.close();}}
    });
    await test('Email password reset retains confirmation and reveal controls without any mobile verification stage',async()=>{
        const h=await harness({configure:data=>{data.link.purpose='password_reset';}});try{await h.mount('auth',{token:'synthetic-reset-link'});assert.equal(h.q('h1').textContent,'Choose a new password.');assertEmailOnly(h);await h.submit();assert(h.q('[data-aa-error=password]').textContent);assert(h.q('[data-aa-error=confirmation]').textContent);passwordValues(h);await h.click('[data-aa-reveal]');assert.equal(h.q('[name=password]').type,'text');assertLabels(h);await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-reset-link',password,confirmation:password});assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('A new invited owner creates an account directly from its email invitation with explicit full-access acknowledgment',async()=>{
        const h=await harness({configure:data=>{data.link=ownerLink(false);}});try{await h.mount('auth',{token:'synthetic-owner-invite'});assert.equal(h.q('h1').textContent,'Create your owner account.');assertEmailOnly(h);assert(!h.document.querySelector('[name=phone]'));assert(!h.document.querySelector('[name=email]'));h.fill('[name=full_name]','Synthetic New Owner');h.fill('[name=username]','syntheticnewowner');passwordValues(h);await h.submit();assert(h.q('[data-aa-error=acknowledged]').textContent);assert.equal(posts(h,'/auth/link-complete').length,0);h.check('[name=acknowledged]');await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-owner-invite',full_name:'Synthetic New Owner',username:'syntheticnewowner',password,confirmation:password});assert.equal(posts(h,'/auth/register').length,0);assert.equal(h.q('h1').textContent,'Owner access is ready.');
        }finally{h.close();}
    });
    await test('An existing employee still proves the current password to accept an owner invitation',async()=>{
        const h=await harness({configure:data=>{data.link=ownerLink(true);}});try{await h.mount('auth',{token:'synthetic-existing-owner-invite'});assert.equal(h.q('h1').textContent,'Accept owner access.');assertEmailOnly(h);assert(!h.document.querySelector('[name=password]'));await h.submit();assert(h.q('[data-aa-error=current_password]').textContent);h.fill('[name=current_password]',password);h.check('[name=acknowledged]');await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-existing-owner-invite',current_password:password});assert.equal(posts(h,'/auth/register').length,0);
        }finally{h.close();}
    });
    await test('An expired owner invitation cannot fall through to public owner setup',async()=>{
        const h=await harness({respond:call=>call.route==='/auth/link-info'?Promise.reject(problem('This invitation has expired.','INVALID_LINK',{purpose:'owner_invite'})):undefined});try{await h.mount('auth',{token:'synthetic-expired-owner-invite'});assert.equal(h.q('h1').textContent,'Owner invitation unavailable.');assert(!h.document.querySelector('[data-aa-action=owner],[data-aa-action=register],form'));assert(h.root.textContent.includes('Ask an existing Business Owner'));assert.equal(posts(h,'/auth/register').length,0);assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('My Account removes SMS recovery enrollment while preserving optional contact and emergency details',async()=>{
        const h=await harness();try{await h.mount('account');assertEmailOnly(h);assert(!h.root.textContent.includes('+63••••••0099'));assert.equal(h.q('[data-aa-profile] [name=phone]').value,'09175550001');assert.equal(h.q('[data-aa-profile] [name=emergency_phone]').value,'09175550002');assertLabels(h);for(const name of ['phone','emergency_name','emergency_relationship','emergency_phone'])h.fill('[data-aa-profile] [name='+name+']','');await h.submit('[data-aa-profile] form');assert.equal(posts(h,'/account/profile').length,1);assert.equal(posts(h,'/account/profile')[0].body.phone,'');assert.equal(posts(h,'/account/profile')[0].body.emergency_phone,'');assertEmailOnly(h);
        }finally{h.close();}
    });
    await test('Account email changes continue to use the current password and a five-minute email link',async()=>{
        const h=await harness();try{await h.mount('account');h.fill('[data-aa-email] [name=current_password]',password);h.fill('[data-aa-email] [name=new_email]','replacement@example.invalid');await h.submit('[data-aa-email] form');assert.deepEqual(posts(h,'/account/email')[0].body,{current_password:password,new_email:'replacement@example.invalid'});assert.equal(h.q('[data-aa-email] [name=current_password]').value,'');assert(h.q('[data-aa-email-result]').textContent.includes('five-minute link'));assertEmailOnly(h);
        }finally{h.close();}
    });
    const report={suite:'email-only-v077',executed_at:new Date().toISOString(),command:'ECIPOMS_DOM_MODULES=<jsdom-directory> node --experimental-vm-modules tests/ui/email-only-v077.cjs',runtime:{node:process.version,jsdom:require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom/package.json'):'jsdom/package.json').version},historical_restoration_gate:'The v076-only byte-equality check against v074 is intentionally omitted: v077 redesigns both account assets. The 14 behavior tests below are unchanged.',source_sha256:Object.fromEntries([...Object.keys(historicalRestorationBaseline),'tests/ui/email-only-v077.cjs'].map(file=>[file,hash(file)])),scope:'Actual account ESM in jsdom with deliberately stale SMS metadata and synthetic APIs; no live mail, SMS, provider, browser layout or backend operations.',passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,checks};
    fs.writeFileSync(path.join(base,'tests/ui/email-only-v077-results.json'),JSON.stringify(report,null,2)+'\n');console.log(JSON.stringify({passed:report.passed,failed:report.failed}));if(report.failed)process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
