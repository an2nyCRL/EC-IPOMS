/* SMS v0.7.5 UI contracts against the actual account ESM and synthetic APIs.
 * No PHP fixture, live browser, network, real credentials, email or SMS is used.
 * Run: node --experimental-vm-modules tests/ui/sms-verification-v075.cjs
 * ECIPOMS_DOM_MODULES may point to a directory containing jsdom.
 */
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'):'jsdom');
const base=path.resolve(__dirname,'../..'),source=path.join(base,'public/assets/auth-v064.js');
const copy=value=>JSON.parse(JSON.stringify(value));
const roles=[['lead','Lead Operator'],['cashier','Cashier'],['kitchen','Kitchen Staff'],['inventory','Inventory Staff'],['inventory_viewer','Inventory Viewer']].map(([value,label])=>({value,label}));
const sms={enabled:true,registration_required:true,expires_seconds:300,resend_after_seconds:60};
const password='Synthetic secure café password';
const invalidCodeMessage='The code could not be verified. Check the code and try again, or wait before requesting another code.';
const genericRequestMessage='If this request can continue, a verification code will be sent. The code lasts 5 minutes.';
const problem=(message,code='VALIDATION',details={})=>Object.assign(new Error(message),{code,details});
const defer=()=>{let resolve,reject;const promise=new Promise((yes,no)=>{resolve=yes;reject=no;});return {promise,resolve,reject};};
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function settle(){for(let i=0;i<8;i++)await tick();}
const checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,5)});console.log('FAIL '+name+': '+error.message);}}

async function harness(config={}){
    const calls=[],errors=[],intervals=new Map(),challenges=new Map();let intervalId=0,challengeId=0,now=Date.UTC(2026,11,4,12);
    const data={
        options:{roles:copy(roles),owner_setup_allowed:true,employee_registration_allowed:true,sms:copy(sms)},
        profile:{user:{id:3,username:'syntheticcashier',email:'cashier@example.invalid',full_name:'Synthetic Cashier',role:'cashier',profile_label:'Cashier'},contacts:{phone:'09175550001',emergency_name:'Synthetic Sibling',emergency_relationship:'Sibling',emergency_phone:'09175550002'},version:1,sms:{enabled:true,verified:true,masked_phone:'+63••••••0011',verified_at:'2026-12-01 12:00:00'}},
        link:{purpose:'owner_invite',existing_account:false,email:'invited-owner@example.invalid',full_name:'',username:'',invited_by:'Synthetic Owner',expires_at:new Date(now+300000).toISOString(),sms:copy(sms)}
    };
    if(config.configure)config.configure(data);
    const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',error=>errors.push(error.message));
    const dom=new JSDOM('<!doctype html><html><body><div id="fixture"></div></body></html>',{url:'https://fixture.invalid/',pretendToBeVisual:true,runScripts:'outside-only',virtualConsole});
    const w=dom.window,document=w.document,root=document.querySelector('#fixture');
    w.Date.now=()=>now;
    w.setInterval=(fn,ms)=>{const id=++intervalId;intervals.set(id,{fn,ms});return id;};w.clearInterval=id=>intervals.delete(id);
    w.fetch=()=>{throw new Error('Network is forbidden in this synthetic test.');};
    w.Storage.prototype.setItem=()=>{throw new Error('SMS codes, proofs and drafts must not be persisted in browser storage.');};
    w.addEventListener('error',event=>errors.push(event.error?.message||event.message));
    const nextChallenge=purpose=>{
        const id='synthetic-challenge-'+(++challengeId);challenges.set(id,{purpose});
        return {challenge_id:id,expires_at:new Date(now+300000).toISOString(),expires_seconds:300,resend_after_seconds:60,message:purpose==='account_phone'?'A verification code was sent.':genericRequestMessage};
    };
    const api=async(route,body,options)=>{
        const request={route,body:body===undefined?undefined:copy(body),options:options===undefined?undefined:copy(options)};calls.push(request);
        if(config.respond){const response=config.respond(request,{data,root,w,document,calls,nextChallenge,now:()=>now});if(response!==undefined)return await response;}
        if(route==='/auth/options')return copy(data.options);
        if(route==='/auth/sms/request')return nextChallenge(body.purpose);
        if(route==='/auth/sms/verify'){
            const challenge=challenges.get(body.challenge_id);assert(challenge,'Verification must use an issued challenge.');
            return {proof:'synthetic-proof-'+body.challenge_id,purpose:challenge.purpose,expires_at:new Date(now+300000).toISOString(),message:'Mobile number verified.'};
        }
        if(route==='/auth/register'||route==='/auth/reset-request')return {message:'Open the email link within five minutes.'};
        if(route==='/auth/sms/reset')return {message:'Password reset. Sign in with your new password.',logout:true};
        if(route==='/auth/link-info')return copy(data.link);
        if(route==='/auth/link-complete')return {message:'Business Owner access is ready. Sign in with your account.',logout:true};
        if(route==='/auth/login')return {message:'Signed in.'};
        if(route==='/account/profile')return copy(data.profile);
        if(route==='/account/sms/request')return nextChallenge('account_phone');
        if(route==='/account/sms/verify')return {message:'Recovery number verified. Sign in again.',logout:true};
        throw new Error('Unexpected synthetic endpoint '+route);
    };
    const module=new vm.SourceTextModule(fs.readFileSync(source,'utf8'),{context:dom.getInternalVMContext(),identifier:source});
    await module.link(()=>{throw new Error('Account module unexpectedly imports another module.');});await module.evaluate();
    const q=selector=>{const element=document.querySelector(selector);assert(element,'Element missing: '+selector);return element;};
    const fill=(selector,value)=>{const el=q(selector);el.value=value;el.dispatchEvent(new w.Event(el.tagName==='SELECT'?'change':'input',{bubbles:true}));return el;};
    const check=(selector,value=true)=>{const el=q(selector);el.checked=value;el.dispatchEvent(new w.Event('change',{bubbles:true}));};
    const click=async selector=>{q(selector).click();await settle();};
    const submit=async(selector='form')=>{q(selector).dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await settle();};
    const mount=async(kind='auth',extra={})=>{await module.namespace[kind==='account'?'mountAccount':'mountAuth']({root,api,token:null,...extra});await settle();};
    return {root,w,document,q,fill,check,click,submit,mount,api,calls,errors,data,intervals,
        advance:async ms=>{now+=ms;for(const [id,timer]of [...intervals])if(intervals.has(id))timer.fn();await settle();},
        close:()=>{assert.deepEqual(errors,[],'Unexpected DOM/runtime errors.');assert.equal(w.localStorage.length,0);assert.equal(w.sessionStorage.length,0);dom.window.close();}};
}
const posts=(h,route)=>h.calls.filter(call=>call.route===route&&call.body!==undefined);
const registerValues=(h,owner=false)=>{h.fill('[name=full_name]','Synthetic New Employee');h.fill('[name=username]','newemployee');h.fill('[name=email]','newemployee@example.invalid');if(!owner)h.fill('[name=requested_role]','kitchen');h.fill('[name=phone]','(0917) 123-4567');};
async function registrationCode(h,owner=false){await h.mount();await h.click('[data-aa-action='+(owner?'owner':'register')+']');registerValues(h,owner);await h.submit();assert(h.document.querySelector('[name=code]'));}
async function recoveryCode(h){await h.mount();await h.click('[data-aa-action=forgot]');await h.click('[data-aa-action=recovery-sms]');h.fill('[name=identifier]','syntheticcashier');await h.submit();assert(h.document.querySelector('[name=code]'));}
async function verify(h,selector='form'){h.fill('[name=code]','123456');await h.submit(selector);}
async function ownerCode(h){await h.mount('auth',{token:'synthetic-owner-invite'});h.fill('[name=full_name]','Synthetic Invited Owner');h.fill('[name=username]','invitedowner');h.fill('[name=phone]','+63 917 123 4567');await h.submit();}
const account='[data-aa-recovery-mobile]';
async function accountCode(h,extra={}){await h.mount('account',extra);h.q(account).closest('details').open=true;h.fill(account+' [name=phone]','09171234567');h.fill(account+' [name=current_password]',password);await h.submit(account+' form');}
function assertLabels(h){
    const ids=[...h.root.querySelectorAll('[id]')].map(el=>el.id);assert.equal(new Set(ids).size,ids.length,'IDs must be unique.');
    for(const field of h.root.querySelectorAll('input:not([type=hidden]),select,textarea'))assert(field.labels?.length,'Missing field label: '+field.name);
    for(const button of h.root.querySelectorAll('button')){assert(button.hasAttribute('type'),'Button type must be explicit.');assert(button.getAttribute('aria-label')||button.textContent.trim(),'Button needs an accessible name.');}
    for(const el of h.root.querySelectorAll('[aria-describedby],[aria-controls]'))for(const attr of ['aria-describedby','aria-controls'])for(const id of (el.getAttribute(attr)||'').split(/\s+/).filter(Boolean))assert(h.document.getElementById(id),'Missing '+attr+' target '+id);
}

(async()=>{
    await test('Required registration has uniform inline errors, valid labels, and no native required popups',async()=>{
        const h=await harness();try{await h.mount();await h.click('[data-aa-action=register]');await h.submit();for(const name of ['full_name','username','email','phone']){assert(h.q('[data-aa-error='+name+']').textContent);assert.equal(h.q('[name='+name+']').getAttribute('aria-invalid'),'true');}assert.equal(h.document.activeElement,h.q('[name=full_name]'));assert(h.q('form').noValidate);assert.equal(h.root.querySelectorAll('[required]').length,0);assert.equal(posts(h,'/auth/sms/request').length,0);assertLabels(h);
        }finally{h.close();}
    });
    await test('Registration validates Philippine mobile numbers and sends only allowed identity fields after SMS verification',async()=>{
        const h=await harness();try{await h.mount();await h.click('[data-aa-action=register]');registerValues(h);h.fill('[name=phone]','+15551234567');await h.submit();assert(h.q('[data-aa-error=phone]').textContent.includes('Philippine'));assert.equal(posts(h,'/auth/sms/request').length,0);h.fill('[name=phone]','(0917) 123-4567');await h.submit();assert.deepEqual(posts(h,'/auth/sms/request')[0].body,{purpose:'registration',email:'newemployee@example.invalid',phone:'09171234567'});assert.equal(posts(h,'/auth/register').length,0);assert.equal(h.q('[name=code]').autocomplete,'one-time-code');assert.equal(h.q('[name=code]').getAttribute('inputmode'),'numeric');assert.equal(h.q('[name=code]').maxLength,6);assertLabels(h);await verify(h);assert.deepEqual(posts(h,'/auth/sms/verify')[0].body,{challenge_id:'synthetic-challenge-1',code:'123456'});assert.deepEqual(posts(h,'/auth/register')[0].body,{full_name:'Synthetic New Employee',username:'newemployee',email:'newemployee@example.invalid',requested_role:'kitchen',kind:'employee',phone_proof:'synthetic-proof-synthetic-challenge-1'});assert.equal(h.q('h1').textContent,'Check your email.');
        }finally{h.close();}
    });
    await test('First-owner registration also verifies a phone and never sends an employee role',async()=>{
        const h=await harness();try{await registrationCode(h,true);await verify(h);const body=posts(h,'/auth/register')[0].body;assert.equal(body.kind,'owner');assert.equal(body.phone_proof,'synthetic-proof-synthetic-challenge-1');assert(!('requested_role'in body));assert(!('phone'in body));
        }finally{h.close();}
    });
    await test('SMS-backed employee and first-owner email instructions require the same browser',async()=>{
        for(const owner of [false,true]){
            const h=await harness();try{await registrationCode(h,owner);await verify(h);assert(h.q('.aa-sms-browser').textContent.includes('same browser you used to verify your mobile number'));assert(h.q('.aa-sms-browser').textContent.includes('If you switch browsers, start registration again.'));await h.advance(61000);await h.click('[data-aa-action=resend]');assert(h.document.querySelector('.aa-sms-browser'));assert.equal(posts(h,'/auth/register').length,2);
            }finally{h.close();}
        }
    });
    await test('Password completion shows same-browser guidance from the actual SMS binding even when SMS is later disabled',async()=>{
        for(const purpose of ['staff_signup','owner_setup'])for(const bound of [true,false]){
            const h=await harness({configure:data=>{data.options.sms={enabled:false,registration_required:false};data.link={purpose,full_name:'Synthetic Signup',username:'syntheticsignup',email:'signup@example.invalid',requested_role:'kitchen',sms:{enabled:false,registration_required:false,same_browser_required:bound}};}});try{await h.mount('auth',{token:'synthetic-signup-link'});assert.equal(h.q('h1').textContent,'Finish your registration.');assert.equal(Boolean(h.document.querySelector('.aa-sms-browser')),bound);assert(h.document.querySelector('[name=password]'));assert.equal(posts(h,'/auth/sms/request').length,0);assert.equal(posts(h,'/auth/link-complete').length,0);
            }finally{h.close();}
        }
    });
    await test('A signup browser-context mismatch restarts verification with public identity drafts and no password',async()=>{
        const h=await harness({configure:data=>{data.link={purpose:'staff_signup',full_name:'Synthetic Signup',username:'syntheticsignup',email:'signup@example.invalid',requested_role:'kitchen',sms:{...sms,same_browser_required:true}};},respond:call=>call.route==='/auth/link-complete'?Promise.reject(problem('Open this link in the browser used for mobile verification, or restart registration.','INVALID_LINK',{purpose:'staff_signup'})):undefined});try{await h.mount('auth',{token:'synthetic-signup-link'});h.fill('[name=password]',password);h.fill('[name=confirmation]',password);await h.submit();assert.equal(h.q('[name=full_name]').value,'Synthetic Signup');assert.equal(h.q('[name=username]').value,'syntheticsignup');assert.equal(h.q('[name=email]').value,'signup@example.invalid');assert.equal(h.q('[name=requested_role]').value,'kitchen');assert.equal(h.q('[name=phone]').value,'');assert(!h.document.querySelector('[name=password]'));assert.equal(h.q('[type=submit]').textContent,'Send SMS code');assert(h.root.textContent.includes('Verify your mobile number again below'));assert.equal(posts(h,'/auth/link-complete').length,1);assert.equal(posts(h,'/auth/register').length,0);assert.equal(posts(h,'/auth/sms/request').length,0);
        }finally{h.close();}
    });
    await test('An unavailable required SMS configuration blocks account creation while email recovery remains usable',async()=>{
        const h=await harness({configure:data=>{data.options.sms={enabled:false,registration_required:true,unavailable:true};data.link.sms=copy(data.options.sms);}});try{for(const mode of ['register','owner']){await h.mount('auth',{mode});assert(!h.document.querySelector('form'));assert(h.root.textContent.includes('SMS verification service is unavailable'));}await h.mount('auth',{mode:'forgot'});assert(h.root.textContent.includes('still request an email link'));assert(!h.document.querySelector('[data-aa-action=recovery-sms]'));h.fill('[name=identifier]','syntheticcashier');await h.submit();assert.equal(posts(h,'/auth/reset-request').length,1);assert.equal(posts(h,'/auth/sms/request').length,0);await h.mount('auth',{token:'synthetic-owner-invite'});assert(!h.document.querySelector('form'));assert(h.root.textContent.includes('SMS verification is unavailable'));assert.equal(posts(h,'/auth/register').length,0);assert.equal(posts(h,'/auth/link-complete').length,0);
        }finally{h.close();}
    });
    await test('Missing SMS options retain the email-only registration and account contracts',async()=>{
        const h=await harness({configure:data=>{delete data.options.sms;delete data.profile.sms;}});try{await h.mount('auth',{mode:'register'});assert(!h.document.querySelector('[name=phone]'));h.fill('[name=full_name]','Old flow');h.fill('[name=username]','oldflow');h.fill('[name=email]','oldflow@example.invalid');await h.submit();assert.equal(posts(h,'/auth/register').length,1);assert(!('phone_proof'in posts(h,'/auth/register')[0].body));assert(!h.document.querySelector('.aa-sms-browser'));assert.equal(posts(h,'/auth/sms/request').length,0);await h.mount('account');assert(!h.document.querySelector(account));
        }finally{h.close();}
    });
    await test('Incomplete or nonnumeric codes stay inline and never invoke verification',async()=>{
        const h=await harness();try{await registrationCode(h);for(const value of ['','12345','12345x','1234567']){h.fill('[name=code]',value);await h.submit();assert(h.q('[data-aa-error=code]').textContent.includes('six-digit'));assert.equal(h.document.activeElement,h.q('[name=code]'));}assert.equal(posts(h,'/auth/sms/verify').length,0);assert.equal(posts(h,'/auth/register').length,0);
        }finally{h.close();}
    });
    await test('A rejected code is cleared with a focused server error and permits a corrected code',async()=>{
        let attempts=0;const h=await harness({respond:call=>call.route==='/auth/sms/verify'&&++attempts===1?Promise.reject(problem(invalidCodeMessage,'INVALID_CODE',{fields:{code:invalidCodeMessage},retryable:true})):undefined});try{await registrationCode(h);await verify(h);assert.equal(h.q('[name=code]').value,'');assert.equal(h.q('[data-aa-error=code]').textContent,invalidCodeMessage);assert(!h.q('[type=submit]').disabled);assert.equal(posts(h,'/auth/register').length,0);await verify(h);assert.equal(posts(h,'/auth/register').length,1);
        }finally{h.close();}
    });
    await test('Uniform public code errors keep the same retry controls and preserve email recovery without revealing attempts',async()=>{
        const h=await harness({respond:call=>call.route==='/auth/sms/verify'?Promise.reject(problem(invalidCodeMessage,'INVALID_CODE',{fields:{code:invalidCodeMessage},retryable:true})):undefined});try{await recoveryCode(h);assert(h.root.textContent.includes('After 5 incorrect attempts'));assert(h.root.textContent.includes('Resending does not reset this limit'));for(let i=0;i<6;i++){await verify(h);assert.equal(h.q('[name=code]').value,'');assert.equal(h.q('[data-aa-error=code]').textContent,invalidCodeMessage);assert(!h.q('[type=submit]').disabled);assert(h.q('[data-aa-sms-expired]').hidden);assert(h.q('[data-aa-sms-resend]').disabled);assert(h.q('[data-aa-sms-cooldown]').textContent.includes('60'));assert(!h.q('[data-aa-sms-alternative]').disabled);}await h.advance(61000);assert(!h.q('[data-aa-sms-resend]').disabled);assert.equal(posts(h,'/auth/sms/request').length,1);await h.click('[data-aa-sms-alternative]');assert.equal(h.q('[name=identifier]').value,'syntheticcashier');assert.equal(h.q('[data-aa-action=recovery-email]').getAttribute('aria-pressed'),'true');await h.submit();assert.equal(posts(h,'/auth/reset-request').length,1);assert.equal(posts(h,'/auth/sms/reset').length,0);
        }finally{h.close();}
    });
    await test('Opaque public registration requests show identical conditional instructions without assuming delivery',async()=>{
        const screens=[];
        for(const opaqueId of ['eligible-synthetic-challenge','decoy-synthetic-challenge','throttled-synthetic-challenge']){
            const h=await harness({respond:call=>call.route==='/auth/sms/request'?{challenge_id:opaqueId,expires_seconds:300,resend_after_seconds:60,expires_at:'2026-12-04T12:05:00Z',message:genericRequestMessage}:call.route==='/auth/sms/verify'?Promise.reject(problem(invalidCodeMessage,'INVALID_CODE',{fields:{code:invalidCodeMessage},retryable:true})):undefined});try{await registrationCode(h);assert(h.q('.aa-subtitle').textContent.startsWith('If this request can continue'));assert(!h.root.textContent.includes(opaqueId));assert(h.q('[data-aa-sms-resend]').disabled);await verify(h);assert.equal(h.q('[data-aa-error=code]').textContent,invalidCodeMessage);assert(!h.q('[type=submit]').disabled);assert.equal(posts(h,'/auth/register').length,0);screens.push(h.q('.auth-box').textContent);
            }finally{h.close();}
        }
        assert.equal(screens[0],screens[1]);assert.equal(screens[1],screens[2]);
    });
    await test('Resend waits 60 seconds, is deliberate, and verification uses the replacement challenge',async()=>{
        const h=await harness();try{await registrationCode(h);assert(h.q('[data-aa-sms-resend]').disabled);await h.click('[data-aa-sms-resend]');assert.equal(posts(h,'/auth/sms/request').length,1);await h.advance(61000);assert.equal(posts(h,'/auth/sms/request').length,1);assert(!h.q('[data-aa-sms-resend]').disabled);await h.click('[data-aa-sms-resend]');assert.equal(posts(h,'/auth/sms/request').length,2);assert(h.q('[data-aa-sms-resend]').disabled);await verify(h);assert.equal(posts(h,'/auth/sms/verify')[0].body.challenge_id,'synthetic-challenge-2');
        }finally{h.close();}
    });
    await test('Pending verification freezes code and navigation across timer ticks and duplicate submits',async()=>{
        const waiting=defer();const h=await harness({respond:call=>call.route==='/auth/sms/verify'?waiting.promise:undefined});try{await registrationCode(h);await verify(h);await h.submit();assert.equal(posts(h,'/auth/sms/verify').length,1);assert(h.q('[name=code]').readOnly);for(const selector of ['[data-aa-sms-edit]','[data-aa-sms-cancel]','[data-aa-sms-resend]'])assert(h.q(selector).disabled);await h.advance(61000);assert(h.q('[data-aa-sms-resend]').disabled);await h.click('[data-aa-sms-edit]');assert(h.document.querySelector('[name=code]'));waiting.reject(problem('Try the latest code.','INVALID_CODE',{retryable:true,fields:{code:'Incorrect code.'}}));await settle();assert(!h.q('[name=code]').readOnly);assert(!h.q('[data-aa-sms-edit]').disabled);assert.equal(posts(h,'/auth/register').length,0);
        }finally{h.close();}
    });
    await test('A slow resend stays disabled after cooldown ticks and cannot send duplicate requests',async()=>{
        const waiting=defer();let requests=0;const h=await harness({respond:call=>call.route==='/auth/sms/request'&&++requests===2?waiting.promise:undefined});try{await registrationCode(h);await h.advance(61000);await h.click('[data-aa-sms-resend]');await h.advance(61000);assert(h.q('[data-aa-sms-resend]').disabled);assert(h.q('[data-aa-sms-edit]').disabled);await h.click('[data-aa-sms-resend]');assert.equal(posts(h,'/auth/sms/request').length,2);waiting.resolve({challenge_id:'synthetic-replacement',expires_seconds:300,resend_after_seconds:60,message:genericRequestMessage});await settle();assert.equal(h.q('[data-aa-sms-result]').textContent,genericRequestMessage);assert(h.q('[data-aa-sms-cooldown]').textContent.includes('60'));assert(!h.q('[data-aa-sms-edit]').disabled);await h.advance(61000);assert(!h.q('[data-aa-sms-resend]').disabled);assert.equal(posts(h,'/auth/sms/request').length,2);
        }finally{h.close();}
    });
    await test('Five-minute code expiry clears the input and keeps editable registration drafts',async()=>{
        const h=await harness();try{await registrationCode(h);h.fill('[name=code]','123456');await h.advance(300001);assert.equal(h.q('[name=code]').value,'');assert(h.q('[type=submit]').disabled);assert(!h.q('[data-aa-sms-expired]').hidden);assert(!h.q('[data-aa-sms-resend]').disabled);await h.submit();assert.equal(posts(h,'/auth/sms/verify').length,0);await h.click('[data-aa-sms-edit]');assert.equal(h.q('[name=full_name]').value,'Synthetic New Employee');assert.equal(h.q('[name=email]').value,'newemployee@example.invalid');assert.equal(h.q('[name=requested_role]').value,'kitchen');assert.equal(h.q('[name=phone]').value,'09171234567');assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    await test('Expired registration proof on email resend restarts SMS while keeping only nonsecret drafts',async()=>{
        const h=await harness();try{await registrationCode(h);await verify(h);await h.advance(300001);await h.click('[data-aa-action=resend]');assert(h.document.querySelector('[name=phone]'));assert(h.root.textContent.includes('mobile verification expired'));assert.equal(h.q('[name=email]').value,'newemployee@example.invalid');assert.equal(h.q('[name=phone]').value,'09171234567');assert.equal(posts(h,'/auth/register').length,1);assert.equal(h.q('[type=submit]').textContent,'Send SMS code');await h.submit();assert.equal(posts(h,'/auth/sms/request').length,2);
        }finally{h.close();}
    });
    await test('Server proof expiry also returns registration to verification without losing its draft',async()=>{
        let saves=0;const h=await harness({respond:call=>call.route==='/auth/register'&&++saves===2?Promise.reject(problem('Mobile verification is required.','SMS_PROOF_REQUIRED')):undefined});try{await registrationCode(h);await verify(h);await h.advance(61000);await h.click('[data-aa-action=resend]');assert.equal(h.q('[name=username]').value,'newemployee');assert.equal(h.q('[type=submit]').textContent,'Send SMS code');assert.equal(posts(h,'/auth/register').length,2);assert.equal(posts(h,'/auth/sms/request').length,1);
        }finally{h.close();}
    });
    await test('A non-proof registration failure can retry the same unexpired proof without sending another SMS',async()=>{
        let saves=0;const h=await harness({respond:call=>call.route==='/auth/register'&&++saves===1?Promise.reject(problem('Email delivery is temporarily unavailable.','MAIL_DELIVERY')):undefined});try{await registrationCode(h);await verify(h);assert.equal(h.q('[type=submit]').textContent,'Send verification link');assert(h.q('.aa-form-error').textContent.includes('Email delivery'));assert.equal(h.q('[name=email]').value,'newemployee@example.invalid');await h.submit();assert.equal(posts(h,'/auth/sms/request').length,1);assert.equal(posts(h,'/auth/register').length,2);assert.equal(posts(h,'/auth/register')[0].body.phone_proof,posts(h,'/auth/register')[1].body.phone_proof);assert.equal(h.q('h1').textContent,'Check your email.');
        }finally{h.close();}
    });
    await test('Editing a verified registration identity requires a fresh phone proof before its new email request',async()=>{
        let saves=0;const h=await harness({respond:call=>call.route==='/auth/register'&&++saves===1?Promise.reject(problem('Choose another username.','VALIDATION',{fields:{username:'Username is unavailable.'}})):undefined});try{await registrationCode(h);await verify(h);h.fill('[name=username]','anotheremployee');assert.equal(h.q('[type=submit]').textContent,'Send SMS code');await h.submit();assert.equal(posts(h,'/auth/sms/request').length,2);assert.equal(posts(h,'/auth/register').length,1);await verify(h);assert.equal(posts(h,'/auth/register')[1].body.username,'anotheremployee');assert.notEqual(posts(h,'/auth/register')[0].body.phone_proof,posts(h,'/auth/register')[1].body.phone_proof);
        }finally{h.close();}
    });
    await test('SMS recovery keeps recipient details generic and resets through labeled password/reveal controls',async()=>{
        const h=await harness();try{await recoveryCode(h);assert.deepEqual(posts(h,'/auth/sms/request')[0].body,{purpose:'password_reset',identifier:'syntheticcashier'});assert(h.root.textContent.includes('If this account has'));assert(!h.root.textContent.includes('0011'));await verify(h);assert.equal(h.q('h1').textContent,'Choose a new password.');await h.submit();assert(h.q('[data-aa-error=password]').textContent);assert(h.q('[data-aa-error=confirmation]').textContent);assert.equal(posts(h,'/auth/sms/reset').length,0);h.fill('[name=password]',password);h.fill('[name=confirmation]','Different synthetic password');await h.submit();assert(h.q('[data-aa-error=confirmation]').textContent.includes('do not match'));h.fill('[name=confirmation]',password);await h.click('[data-aa-reveal]');assert.equal(h.q('[name=password]').type,'text');assert.equal(h.q('[data-aa-reveal]').getAttribute('aria-pressed'),'true');assertLabels(h);await h.submit();const saved=posts(h,'/auth/sms/reset')[0];assert.deepEqual(saved.body,{proof:'synthetic-proof-synthetic-challenge-1',password,confirmation:password});assert.equal(saved.options.deferLogout,true);assert.equal(h.q('h1').textContent,'Password reset.');await h.click('[data-aa-action=login]');assert.equal(h.q('h1').textContent,'Welcome back.');assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    await test('Expired reset proof discards passwords and returns to SMS request with the identifier preserved',async()=>{
        const h=await harness();try{await recoveryCode(h);await verify(h);h.fill('[name=password]',password);h.fill('[name=confirmation]',password);await h.advance(300001);assert.equal(h.q('[name=identifier]').value,'syntheticcashier');assert.equal(h.q('[data-aa-action=recovery-sms]').getAttribute('aria-pressed'),'true');assert(h.root.textContent.includes('SMS verification expired'));assert(!h.document.querySelector('[name=password]'));assert.equal(posts(h,'/auth/sms/reset').length,0);
        }finally{h.close();}
    });
    await test('Server reset-proof rejection recovers to a new SMS request without automatic replay',async()=>{
        const h=await harness({respond:call=>call.route==='/auth/sms/reset'?Promise.reject(problem('This proof is no longer valid.','INVALID_PROOF')):undefined});try{await recoveryCode(h);await verify(h);h.fill('[name=password]',password);h.fill('[name=confirmation]',password);await h.submit();assert.equal(h.q('[name=identifier]').value,'syntheticcashier');assert.equal(posts(h,'/auth/sms/reset').length,1);assert.equal(posts(h,'/auth/sms/request').length,1);assert(!h.document.querySelector('[name=password]'));
        }finally{h.close();}
    });
    await test('Replacing the auth mount ignores late SMS requests and late verification success',async()=>{
        for(const route of ['/auth/sms/request','/auth/sms/verify']){
            const waiting=defer();const h=await harness({respond:call=>call.route===route?waiting.promise:undefined});try{if(route.endsWith('request')){await h.mount('auth',{mode:'register'});registerValues(h);await h.submit();}else{await registrationCode(h);await verify(h);}await h.mount();waiting.resolve(route.endsWith('request')?{challenge_id:'late-challenge',expires_seconds:300,resend_after_seconds:60}:{proof:'late-proof',purpose:'registration',expires_at:'2026-12-04T12:05:00Z'});await settle();assert.equal(h.q('h1').textContent,'Welcome back.');assert(!h.document.querySelector('[name=code]'));assert.equal(posts(h,'/auth/register').length,0);assert.equal(h.intervals.size,0);
            }finally{h.close();}
        }
    });
    await test('SMS timers clean up on editing, canceling, remounting and detached views',async()=>{
        for(const leave of ['edit','cancel','remount','detach']){
            const h=await harness();try{await registrationCode(h);assert.equal(h.intervals.size,1);if(leave==='edit'||leave==='cancel')await h.click('[data-aa-sms-'+leave+']');else if(leave==='remount')await h.mount();else{h.root.remove();await h.advance(1000);}assert.equal(h.intervals.size,0);assert.equal(posts(h,'/auth/sms/verify').length,0);
            }finally{h.close();}
        }
    });
    await test('New invited owners verify their bound email and mobile before choosing a password',async()=>{
        const h=await harness();try{await h.mount('auth',{token:'synthetic-owner-invite'});assert(!h.document.querySelector('[name=password]'));assert(!h.document.querySelector('[name=email]'));await h.submit();for(const name of ['full_name','username','phone'])assert(h.q('[data-aa-error='+name+']').textContent);h.fill('[name=full_name]','Synthetic Invited Owner');h.fill('[name=username]','invitedowner');h.fill('[name=phone]','+63 917 123 4567');await h.submit();assert.deepEqual(posts(h,'/auth/sms/request')[0].body,{purpose:'registration',email:'invited-owner@example.invalid',phone:'+639171234567'});await verify(h);assert.equal(h.q('[name=full_name]').value,'Synthetic Invited Owner');assert.equal(h.q('[name=username]').value,'invitedowner');assert(!h.document.querySelector('[name=phone]'));h.fill('[name=password]',password);h.fill('[name=confirmation]',password);h.check('[name=acknowledged]');assertLabels(h);await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-owner-invite',full_name:'Synthetic Invited Owner',username:'invitedowner',password,confirmation:password,phone_proof:'synthetic-proof-synthetic-challenge-1'});assert.equal(h.q('h1').textContent,'Owner access is ready.');assert.equal(posts(h,'/auth/register').length,0);
        }finally{h.close();}
    });
    await test('Existing employees accept owner promotion with their current password and no new SMS enrollment',async()=>{
        const h=await harness({configure:data=>Object.assign(data.link,{existing_account:true,full_name:'Existing Employee',username:'existingemployee'})});try{await h.mount('auth',{token:'existing-owner-invite'});assert.equal(h.q('h1').textContent,'Accept owner access.');assert(!h.document.querySelector('[name=phone]'));assert(!h.document.querySelector('[name=password]'));h.fill('[name=current_password]',password);h.check('[name=acknowledged]');await h.submit();assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'existing-owner-invite',current_password:password});assert.equal(posts(h,'/auth/sms/request').length,0);
        }finally{h.close();}
    });
    await test('Changing an invited owner mobile number keeps names, discards passwords and retains the original invitation',async()=>{
        const h=await harness();try{await ownerCode(h);await verify(h);h.fill('[name=full_name]','Edited Invited Owner');h.fill('[name=password]',password);h.fill('[name=confirmation]',password);await h.click('[data-aa-action=owner-phone]');assert.equal(h.q('[name=full_name]').value,'Edited Invited Owner');assert.equal(h.q('[name=phone]').value,'+639171234567');assert(!h.document.querySelector('[name=password]'));assert.equal(posts(h,'/auth/link-info').length,1);assert.equal(posts(h,'/auth/link-complete').length,0);await h.submit();await verify(h);h.fill('[name=password]',password);h.fill('[name=confirmation]',password);h.check('[name=acknowledged]');await h.submit();assert.equal(posts(h,'/auth/link-complete')[0].body.token,'synthetic-owner-invite');assert.equal(posts(h,'/auth/link-complete')[0].body.full_name,'Edited Invited Owner');
        }finally{h.close();}
    });
    await test('An invitation expiring during SMS verification routes only to owner-invitation recovery',async()=>{
        const h=await harness();try{await ownerCode(h);await h.advance(300001);assert.equal(h.q('h1').textContent,'Owner invitation unavailable.');assert(h.root.textContent.includes('Ask an existing Business Owner'));assert(!h.document.querySelector('[data-aa-action=owner]'));assert(!h.document.querySelector('[data-aa-action=register]'));assert(!h.document.querySelector('form'));assert.equal(posts(h,'/auth/link-complete').length,0);assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    await test('An invited owner proof rejection keeps names and asks for mobile verification again',async()=>{
        const h=await harness({respond:call=>call.route==='/auth/link-complete'?Promise.reject(problem('Phone proof expired.','SMS_PROOF_REQUIRED')):undefined});try{await ownerCode(h);await verify(h);h.fill('[name=password]',password);h.fill('[name=confirmation]',password);h.check('[name=acknowledged]');await h.submit();assert.equal(h.q('[name=full_name]').value,'Synthetic Invited Owner');assert.equal(h.q('[name=username]').value,'invitedowner');assert(h.document.querySelector('[name=phone]'));assert(!h.document.querySelector('[name=password]'));assert.equal(posts(h,'/auth/link-complete').length,1);assert.equal(posts(h,'/auth/sms/request').length,1);
        }finally{h.close();}
    });
    await test('My Account separates verified SMS recovery from optional contact and emergency numbers',async()=>{
        const h=await harness();try{await h.mount('account');assert.equal(h.q('[data-aa-profile] [name=phone]').value,'09175550001');assert.equal(h.q('[data-aa-profile] [name=emergency_phone]').value,'09175550002');assert.equal(h.q(account+' [name=phone]').value,'');assert(h.q(account).textContent.includes('+63••••••0011'));assert(h.q('[data-aa-profile]').textContent.includes('does not change your SMS recovery number'));await h.submit(account+' form');assert(h.q(account+' [data-aa-error=phone]').textContent);assert(h.q(account+' [data-aa-error=current_password]').textContent);assert.equal(h.document.activeElement,h.q(account+' [name=phone]'));assert(h.q(account).closest('details').open);assert.equal(posts(h,'/account/sms/request').length,0);assertLabels(h);
        }finally{h.close();}
    });
    await test('Recovery enrollment clears the current password, verifies the challenge and completes deferred sign-out',async()=>{
        let signedOut;const h=await harness();try{await accountCode(h,{onSignedOut:message=>signedOut=message});assert.deepEqual(posts(h,'/account/sms/request')[0].body,{phone:'09171234567',current_password:password});assert(!h.document.querySelector(account+' [name=current_password]'));assert.equal(h.q('[data-aa-profile] [name=phone]').value,'09175550001');h.fill('[data-aa-profile] [name=full_name]','Unsaved personal details');await verify(h,account+' form');assert.deepEqual(posts(h,'/account/sms/verify')[0].body,{challenge_id:'synthetic-challenge-1',code:'123456'});assert.equal(posts(h,'/account/sms/verify')[0].options.deferLogout,true);assert.equal(signedOut,'Recovery number verified. Sign in again.');assert.equal(h.q('[data-aa-profile] [name=full_name]').value,'Unsaved personal details');assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    await test('Authenticated account-code exhaustion still uses its precise cooldown and disables further verification',async()=>{
        const h=await harness({respond:call=>call.route==='/account/sms/verify'?Promise.reject(problem('Too many incorrect codes. Wait before trying again.','INVALID_CODE',{fields:{code:'Too many incorrect codes.'},retryable:false,attempts_remaining:0,retry_after_seconds:3590})):undefined});try{await accountCode(h);await verify(h,account+' form');assert(h.q(account+' [type=submit]').disabled);assert(h.q('[data-aa-sms-resend]').disabled);assert(h.q('[data-aa-sms-cooldown]').textContent.includes('3590'));assert(!h.q('[data-aa-sms-expired]').hidden);await h.advance(61000);assert(h.q('[data-aa-sms-resend]').disabled);assert.equal(posts(h,'/account/sms/request').length,1);assert(!h.q('[data-aa-sms-cancel]').disabled);
        }finally{h.close();}
    });
    await test('Enrollment request failures keep the number and require re-entering the current password',async()=>{
        const h=await harness({respond:call=>call.route==='/account/sms/request'?Promise.reject(problem('Password not accepted.','VALIDATION',{fields:{current_password:'Enter the correct current password.'}})):undefined});try{await accountCode(h);assert.equal(h.q(account+' [name=phone]').value,'09171234567');assert.equal(h.q(account+' [name=current_password]').value,'');assert.equal(h.document.activeElement,h.q(account+' [name=current_password]'));assert(h.q(account+' [data-aa-error=current_password]').textContent.includes('correct'));assert.equal(posts(h,'/account/sms/verify').length,0);
        }finally{h.close();}
    });
    await test('Account resend asks for the current password again and does not store or automatically replay it',async()=>{
        const h=await harness();try{await accountCode(h);await h.advance(61000);await h.click('[data-aa-sms-resend]');assert(h.root.textContent.includes('Confirm your password again'));assert.equal(h.q(account+' [name=phone]').value,'09171234567');assert.equal(h.q(account+' [name=current_password]').value,'');assert.equal(posts(h,'/account/sms/request').length,1);await h.submit(account+' form');assert.equal(posts(h,'/account/sms/request').length,1);h.fill(account+' [name=current_password]',password);await h.submit(account+' form');assert.equal(posts(h,'/account/sms/request').length,2);assert(h.document.querySelector(account+' [name=code]'));
        }finally{h.close();}
    });
    await test('Account code cancellation preserves other forms and closes only recovery settings',async()=>{
        const h=await harness();try{await accountCode(h);h.fill('[data-aa-profile] [name=full_name]','Retained profile draft');h.fill('[data-aa-email] [name=new_email]','draft@example.invalid');await h.click('[data-aa-sms-cancel]');assert(!h.q(account).closest('details').open);assert.equal(h.document.activeElement,h.q(account).closest('details').querySelector('summary'));assert.equal(h.q('[data-aa-profile] [name=full_name]').value,'Retained profile draft');assert.equal(h.q('[data-aa-email] [name=new_email]').value,'draft@example.invalid');assert.equal(h.q(account+' [name=current_password]').value,'');assert.equal(h.intervals.size,0);assert.equal(posts(h,'/account/sms/verify').length,0);
        }finally{h.close();}
    });
    await test('A successful recovery-number verification still signs out when the old account view detaches',async()=>{
        let signedOut;const h=await harness({respond:(call,{root})=>{if(call.route==='/account/sms/verify'){root.remove();return {logout:true,message:'Recovery number changed. Sign in again.'};}}});try{await accountCode(h,{onSignedOut:message=>signedOut=message});await verify(h,account+' form');assert.equal(signedOut,'Recovery number changed. Sign in again.');assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    await test('A stale account enrollment request cannot replace a newer account view',async()=>{
        const waiting=defer();const h=await harness({respond:call=>call.route==='/account/sms/request'?waiting.promise:undefined});try{await accountCode(h);await h.mount('account');waiting.resolve({challenge_id:'late-account-challenge',expires_seconds:300,resend_after_seconds:60});await settle();assert(!h.document.querySelector('[name=code]'));assert(h.document.querySelector(account+' [name=current_password]'));assert.equal(h.intervals.size,0);
        }finally{h.close();}
    });
    const results={suite:'sms-verification-v075',executed_at:new Date().toISOString(),command:'ECIPOMS_DOM_MODULES=<jsdom-directory> node --experimental-vm-modules tests/ui/sms-verification-v075.cjs',runtime:{node:process.version,jsdom:require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom/package.json'):'jsdom/package.json').version},source_sha256:Object.fromEntries(['public/assets/auth-v064.js','public/assets/auth-v064.css','tests/ui/sms-verification-v075.cjs'].map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,file))).digest('hex')])),limitations:['Actual account UI module in jsdom with synthetic API data; no live SMS, email, backend, browser layout, autofill integration or carrier delivery tested.'],passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,checks};
    fs.writeFileSync(path.join(base,'tests/ui/sms-verification-v075-results.json'),JSON.stringify(results,null,2)+'\n');
    console.log(JSON.stringify({passed:results.passed,failed:results.failed}));if(results.failed)process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
