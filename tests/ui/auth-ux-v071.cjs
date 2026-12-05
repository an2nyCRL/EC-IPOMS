/* Focused authentication UI checks. Actual ESM, synthetic API responses only.
 * No emails, real credentials, browser layout, or live account changes are used.
 * Run: node --experimental-vm-modules tests/ui/auth-ux-v071.cjs
 * Set ECIPOMS_DOM_MODULES to a directory containing jsdom when needed.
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
const contacts={phone:'',emergency_name:'',emergency_relationship:'',emergency_phone:''};
const employee=(id,name,role,status='active',owner=false)=>({id,full_name:name,username:'synthetic'+id,email:'employee'+id+'@example.invalid',role,status,is_owner:owner?1:0,profile_label:role==='owner'?'Business Owner':roles.find(item=>item.value===role)?.label||'Unassigned',requested_role:role,record_version:1,contacts:{...contacts}});
const staff=[employee(1,'Owner Example','owner','active',true),employee(2,'New Cook','kitchen','pending'),employee(3,'Front Counter','cashier'),employee(4,'Stock Keeper','inventory'),employee(5,'Former Employee','unassigned','inactive'),employee(6,'Rejected Applicant','cashier','rejected')];
const defer=()=>{let resolve,reject;const promise=new Promise((yes,no)=>{resolve=yes;reject=no;});return {promise,resolve,reject};};
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function settle(){for(let i=0;i<6;i++)await tick();}
const checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,4)});console.log('FAIL '+name+': '+error.message);}}

async function harness(config={}){
    const calls=[],errors=[],confirmations=[],intervals=new Map();let intervalId=0,now=Date.now();
    const data={options:{roles:copy(roles),owner_setup_allowed:true,employee_registration_allowed:true},staff:copy(staff),profile:{user:copy(employee(3,'Front Counter','cashier')),contacts:{...contacts},version:1},link:{purpose:'employee_registration',full_name:'New Cook',username:'newcook',email:'newcook@example.invalid',requested_role:'Kitchen Staff'}};
    const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',error=>errors.push(error.message));
    const dom=new JSDOM('<!doctype html><html><body><button id="previous-focus">Previous action</button><div id="fixture"></div></body></html>',{url:'https://fixture.invalid/',pretendToBeVisual:true,runScripts:'outside-only',virtualConsole});
    const w=dom.window,document=w.document,root=document.querySelector('#fixture');
    w.Date.now=()=>now;
    w.confirm=message=>{confirmations.push(message);return true;};
    w.setInterval=(fn,ms)=>{const id=++intervalId;intervals.set(id,{fn,ms});return id;};w.clearInterval=id=>intervals.delete(id);
    w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
    w.addEventListener('error',event=>errors.push(event.error?.message||event.message));
    const api=async(route,body,options)=>{
        const request={route,body:body===undefined?undefined:copy(body),options:options===undefined?undefined:copy(options)};calls.push(request);
        if(config.respond){const response=config.respond(request,{data,root,w,document,calls});if(response!==undefined)return await response;}
        if(route==='/auth/options')return copy(data.options);
        if(route==='/auth/link-info')return copy(data.link);
        if(route==='/auth/link-complete')return {message:'Account created. Waiting for approval.',awaiting_approval:true};
        if(route==='/auth/register'||route==='/auth/reset-request')return {message:'Open the email link within 5 minutes.'};
        if(route==='/auth/login'||route==='/auth/reauth')return {message:'Confirmed.'};
        if(route==='/account/profile'){
            if(body){data.profile={...data.profile,version:data.profile.version+1,user:{...data.profile.user,full_name:body.full_name},contacts:Object.fromEntries(Object.keys(contacts).map(name=>[name,body[name]]))};}
            return {...copy(data.profile),message:'Your account details have been saved.'};
        }
        if(route==='/account/password')return {message:'Password changed. Sign in again.',logout:true};
        if(route==='/account/pin')return {message:'PIN saved.'};
        if(route==='/account/email')return {message:'Check your new email for the five-minute link.'};
        if(route==='/staff/access'){
            if(!body)return {users:copy(data.staff),roles:copy(roles)};
            const u=data.staff.find(item=>item.id===Number(body.staff_id));
            if(body.role){u.role=body.role;u.profile_label=roles.find(item=>item.value===body.role).label;}
            u.status=({approve:'active',reactivate:'active',deactivate:'inactive',reject:'rejected'})[body.decision]||u.status;u.record_version++;
            const user=copy(u);delete user.contacts;delete user.requested_role;
            return {user,message:'Employee access updated.'};
        }
        throw new Error('Unexpected mock endpoint '+route);
    };
    const module=new vm.SourceTextModule(fs.readFileSync(source,'utf8'),{context:dom.getInternalVMContext(),identifier:source});
    await module.link(()=>{throw new Error('Auth module unexpectedly imports another module.');});await module.evaluate();
    const q=selector=>{const element=document.querySelector(selector);assert(element,'Element missing: '+selector);return element;};
    const fill=(selector,value)=>{const element=q(selector);element.value=value;element.dispatchEvent(new w.Event(element.tagName==='SELECT'?'change':'input',{bubbles:true}));return element;};
    const click=async selector=>{q(selector).click();await settle();};
    const submit=async selector=>{q(selector).dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await settle();};
    const mount=async(kind='auth',extra={})=>{await module.namespace[({auth:'mountAuth',account:'mountAccount',staff:'mountStaff'})[kind]]({root,api,token:null,...extra});await settle();};
    return {root,w,document,q,fill,click,submit,mount,api,calls,errors,confirmations,data,exports:module.namespace,
        advance:async ms=>{now+=ms;for(const timer of [...intervals.values()])timer.fn();await settle();},
        close:()=>{assert.deepEqual(errors,[],'Unexpected DOM/runtime errors.');dom.window.close();}};
}

(async()=>{
    await test('Login blank-field errors are uniform, editable, and focus the first invalid field',async()=>{
        const h=await harness();try{await h.mount();
            assert(h.q('form').noValidate);assert.equal(h.document.querySelectorAll('h1').length,1);
            for(const [username,password,names]of [['','',['username','password']],['','present',['username']],['employee','',['password']]]){
                h.fill('[name=username]',username);h.fill('[name=password]',password);await h.submit('form');
                for(const name of ['username','password']){const err=h.q('[data-aa-error='+name+']');assert.equal(Boolean(err.textContent),names.includes(name));assert.equal(err.className,'aa-error');assert.equal(h.q('[name='+name+']').getAttribute('aria-invalid')==='true',names.includes(name));}
                assert.equal(h.document.activeElement,h.q('[name='+names[0]+']'));
            }
            h.fill('[name=username]','');await h.submit('form');h.fill('[name=username]','corrected');assert.equal(h.q('[data-aa-error=username]').textContent,'');assert(h.q('[data-aa-error=password]').textContent);
            assert.equal(h.calls.filter(call=>call.route==='/auth/login').length,0);
        }finally{h.close();}
    });
    await test('Sign-in request locks navigation, ignores duplicate submits, masks passwords, and preserves failed input',async()=>{
        const waiting=defer();const h=await harness({respond:({route})=>route==='/auth/login'?waiting.promise:undefined});try{await h.mount();
            h.fill('[name=username]','  employee  ');h.fill('[name=password]','Synthetic password');await h.click('[data-aa-reveal]');
            const eye=h.q('[data-aa-reveal]');assert.equal(eye.getAttribute('aria-controls'),h.q('[name=password]').id);assert.equal(eye.getAttribute('aria-label'),'Hide password');assert.equal(eye.getAttribute('aria-pressed'),'true');
            await h.submit('form');assert.equal(h.q('[name=password]').type,'password');assert.equal(h.q('form').getAttribute('aria-busy'),'true');assert.equal(h.q('[type=submit]').textContent,'Signing in…');assert(h.q('[data-aa-action=forgot]').disabled);assert(h.q('[name=username]').readOnly);
            await h.submit('form');await h.click('[data-aa-action=forgot]');assert.equal(h.calls.filter(call=>call.route==='/auth/login').length,1);assert.equal(h.calls.find(call=>call.route==='/auth/login').body.username,'employee');
            waiting.reject(Object.assign(new Error('Username or password was not accepted.'),{code:'CREDENTIALS'}));await settle();
            assert.equal(h.q('[name=password]').value,'Synthetic password');assert.equal(h.q('[name=username]').value,'  employee  ');assert.equal(h.document.activeElement,h.q('.aa-form-error'));assert(!h.q('[data-aa-action=forgot]').disabled);assert(!h.q('[name=username]').readOnly);assert.equal(h.q('form').getAttribute('aria-busy'),null);
        }finally{h.close();}
    });
    await test('Registration keeps non-secret drafts, explains role scope, and uses a separate owner flow',async()=>{
        const h=await harness();try{await h.mount();await h.click('[data-aa-action=register]');h.fill('[name=full_name]','New Cook');h.fill('[name=username]','newcook');h.fill('[name=email]','newcook@example.invalid');h.fill('[name=requested_role]','kitchen');
            assert(h.q('.aa-role-help').textContent.includes('refills'));assert(h.q('[name=requested_role]').getAttribute('aria-describedby').includes(h.q('.aa-role-help').id));
            await h.click('[data-aa-action=login]');await h.click('[data-aa-action=register]');for(const [name,value]of Object.entries({full_name:'New Cook',username:'newcook',email:'newcook@example.invalid',requested_role:'kitchen'}))assert.equal(h.q('[name='+name+']').value,value);
            await h.submit('form');assert.equal(h.q('h1').textContent,'Check your email.');await h.click('[data-aa-action=edit]');assert.equal(h.q('[name=email]').value,'newcook@example.invalid');
            await h.click('[data-aa-action=login]');await h.click('[data-aa-action=owner]');assert(!h.document.querySelector('[name=requested_role]'));assert.equal(h.q('[name=full_name]').value,'');assert.equal(h.document.querySelectorAll('h1').length,1);
        }finally{h.close();}
    });
    await test('Slow email resend remains disabled across timer ticks and retains edit details',async()=>{
        const waiting=defer();let sends=0;const h=await harness({respond:({route})=>route==='/auth/reset-request'&&++sends===2?waiting.promise:undefined});try{await h.mount('auth',{mode:'forgot'});h.fill('[name=identifier]','employee@example.invalid');await h.submit('form');assert(h.q('[data-aa-action=resend]').disabled);
            await h.advance(61000);assert(!h.q('[data-aa-action=resend]').disabled);await h.click('[data-aa-action=resend]');assert(h.q('[data-aa-action=resend]').disabled);assert(h.q('[data-aa-action=edit]').disabled);await h.advance(65000);assert(h.q('[data-aa-action=resend]').disabled,'Countdown must not re-enable an in-flight resend.');await h.click('[data-aa-action=resend]');assert.equal(sends,2);
            waiting.resolve({message:'A new link was sent.'});await settle();assert(h.q('[data-aa-action=resend]').disabled);assert(!h.q('[data-aa-action=edit]').disabled);assert.equal(h.document.activeElement,h.q('.aa-feedback'));await h.click('[data-aa-action=edit]');assert.equal(h.q('[name=identifier]').value,'employee@example.invalid');
        }finally{h.close();}
    });
    await test('Link completion keeps server role labels, validates blank confirmation, and clears password on leaving',async()=>{
        const h=await harness();try{await h.mount('auth',{token:'synthetic-token'});assert(h.q('.aa-subtitle').textContent.includes('Kitchen Staff'));await h.submit('form');assert.equal(h.q('[data-aa-error=password]').textContent,'Enter a password.');assert.equal(h.q('[data-aa-error=confirmation]').textContent,'Confirm your password.');
            h.fill('[name=password]','NewAccess-57!');h.fill('[name=confirmation]','OtherAccess-57!');await h.submit('form');assert.equal(h.document.activeElement,h.q('[name=confirmation]'));assert.equal(h.q('[data-aa-error=confirmation]').textContent,'The passwords do not match.');await h.click('[data-aa-action=login]');assert.equal(h.q('[name=password]').value,'');assert(!h.document.querySelector('[name=confirmation]'));
        }finally{h.close();}
    });
    await test('A superseded auth load cannot replace the current sign-in view',async()=>{
        const waiting=defer();let reads=0;const h=await harness({respond:({route})=>route==='/auth/options'&&++reads===1?waiting.promise:undefined});try{
            const first=h.mount();await settle();await h.mount('auth',{mode:'forgot'});assert.equal(h.q('h1').textContent,'Reset your password.');waiting.resolve(copy(h.data.options));await first;assert.equal(h.q('h1').textContent,'Reset your password.');
        }finally{h.close();}
    });
    await test('My Account groups optional emergency contacts and validates phone fields consistently',async()=>{
        const h=await harness();try{await h.mount('account');assert.equal(h.document.querySelectorAll('.aa-security-section').length,3);assert([...h.document.querySelectorAll('.aa-security-section')].every(el=>!el.open));assert(h.q('.aa-emergency legend').textContent.includes('Optional'));
            h.fill('[name=phone]','bad phone');h.fill('[name=emergency_phone]','123');await h.submit('[data-aa-profile] form');for(const name of ['phone','emergency_phone'])assert(h.q('[data-aa-error='+name+']').textContent.includes('7–15'));assert.equal(h.document.activeElement,h.q('[name=phone]'));assert.equal(h.calls.filter(call=>call.route==='/account/profile'&&call.body).length,0);
            h.fill('[name=phone]','+63 917 123 4567');h.fill('[name=emergency_phone]','');await h.submit('[data-aa-profile] form');assert.equal(h.calls.filter(call=>call.route==='/account/profile'&&call.body).length,1);assert(h.q('[data-aa-profile-result]').textContent.includes('saved'));assert.equal(h.document.activeElement,h.q('[data-aa-profile-result]'));
        }finally{h.close();}
    });
    await test('Profile save retains other account drafts and reports a saved state if navigation refresh fails',async()=>{
        const h=await harness();try{await h.mount('account',{onUpdated:async()=>{throw new Error('Synthetic sidebar failure.');}});h.fill('[data-aa-email] [name=new_email]','next@example.invalid');h.fill('[name=full_name]','Updated Name');await h.submit('[data-aa-profile] form');assert.equal(h.q('[data-aa-email] [name=new_email]').value,'next@example.invalid');assert(h.q('[data-aa-profile-result]').textContent.includes('details are saved'));assert.equal(h.q('[data-aa-profile] .aa-form-error').textContent,'');await h.submit('[data-aa-profile] form');assert.equal(h.calls.filter(call=>call.route==='/account/profile'&&call.body)[1].body.version,2);
        }finally{h.close();}
    });
    await test('Confirmed password-change logout still calls the sign-in callback after the account view detaches',async()=>{
        let message=null;const h=await harness({respond:({route},{root})=>{if(route==='/account/password'){root.remove();return {logout:true,message:'Password changed. Sign in again.'};}}});try{await h.mount('account',{onSignedOut:value=>{message=value;}});h.fill('[data-aa-password] [name=current_password]','Synthetic old password');h.fill('[data-aa-password] [name=password]','Changed-57!');h.fill('[data-aa-password] [name=confirmation]','Changed-57!');await h.submit('[data-aa-password] form');assert.equal(message,'Password changed. Sign in again.');assert.equal(h.calls.find(call=>call.route==='/account/password').options.deferLogout,true);
        }finally{h.close();}
    });
    await test('Pending employees are prominent, roles are explained, and legacy unassigned staff require a choice',async()=>{
        const h=await harness();try{await h.mount('staff');assert.equal(h.q('[data-aa-filter=pending]').getAttribute('aria-pressed'),'true');assert.equal(h.document.querySelectorAll('[data-aa-staff]').length,1);assert(h.q('[data-aa-staff="2"]').textContent.includes('Requested role: Kitchen Staff'));assert(h.q('.aa-role-help').textContent.includes('refills'));
            await h.click('[data-aa-filter=active]');assert(h.q('[data-aa-staff="3"] [type=submit]').disabled);assert(!h.document.querySelector('[data-aa-staff="1"] form'));
            await h.click('[data-aa-filter=inactive]');assert.equal(h.q('[data-aa-staff="5"] [name=role]').value,'');await h.submit('[data-aa-staff="5"] form');assert.equal(h.q('[data-aa-staff="5"] [data-aa-error=role]').textContent,'Choose an employee role.');assert.equal(h.calls.filter(call=>call.route==='/staff/access'&&call.body).length,0);
        }finally{h.close();}
    });
    await test('Saving one employee preserves another unsaved role through filters and search',async()=>{
        const h=await harness();try{await h.mount('staff');await h.click('[data-aa-filter=all]');h.fill('[data-aa-staff="4"] [name=role]','inventory_viewer');h.fill('[data-aa-staff="3"] [name=role]','kitchen');await h.submit('[data-aa-staff="3"] form');assert.equal(h.q('[data-aa-staff="4"] [name=role]').value,'inventory_viewer');assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'kitchen');assert(h.q('[data-aa-staff="3"] [type=submit]').disabled);
            h.fill('#aa-staff-search','stock');assert.equal(h.document.querySelectorAll('[data-aa-staff]').length,1);assert.equal(h.q('[data-aa-staff="4"] [name=role]').value,'inventory_viewer');await h.click('[data-aa-clear]');await h.click('[data-aa-filter=pending]');await h.click('[data-aa-filter=active]');assert.equal(h.q('[data-aa-staff="4"] [name=role]').value,'inventory_viewer');
        }finally{h.close();}
    });
    await test('Staff password confirmation preserves the chosen role and never replays an access change',async()=>{
        let attempts=0,reauthentications=0;const h=await harness({respond:({route,body})=>{if(route==='/staff/access'&&body&&++attempts===1)return Promise.reject(Object.assign(new Error('Confirm your password.'),{code:'REAUTH_REQUIRED',status:428}));}});try{await h.mount('staff',{reauthenticate:async()=>{reauthentications++;return true;}});h.fill('[data-aa-staff="2"] [name=role]','lead');await h.submit('[data-aa-staff="2"] form');assert.equal(attempts,1);assert.equal(reauthentications,1);assert.equal(h.q('[data-aa-staff="2"] [name=role]').value,'lead');assert(h.q('[data-aa-staff="2"] .aa-form-error').textContent.includes('submit again'));assert(!h.q('[data-aa-staff="2"] [type=submit]').disabled);await h.submit('[data-aa-staff="2"] form');assert.equal(attempts,2);assert(!h.document.querySelector('[data-aa-staff="2"]'));assert(h.q('[data-aa-staff-result]').textContent.includes('New Cook'));
        }finally{h.close();}
    });
    await test('Staff conflict keeps drafts for refresh, and deactivation carries no unintended role change',async()=>{
        let rejectOnce=true;const h=await harness({respond:({route,body})=>{if(route==='/staff/access'&&body&&rejectOnce){rejectOnce=false;return Promise.reject(Object.assign(new Error('Account changed. Refresh the employee list.'),{code:'VERSION_CONFLICT',status:409}));}}});try{await h.mount('staff');await h.click('[data-aa-filter=active]');h.fill('[data-aa-staff="3"] [name=role]','kitchen');await h.submit('[data-aa-staff="3"] form');assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'kitchen');assert(h.q('[data-aa-staff="3"] .aa-form-error').textContent.includes('Refresh'));await h.click('[data-aa-refresh]');assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'kitchen');await h.click('[data-aa-staff="3"] [data-aa-secondary]');assert(h.confirmations[0].includes('Front Counter'));assert(h.confirmations[0].includes('sessions will end'));const last=h.calls.filter(call=>call.route==='/staff/access'&&call.body).at(-1);assert.equal(last.body.decision,'deactivate');assert.equal(last.body.role,undefined);
        }finally{h.close();}
    });
    await test('Repeated staff mounts do not leave duplicate status-filter handlers',async()=>{
        const h=await harness();try{await h.mount('staff');await h.mount('staff');await h.click('[data-aa-filter=active]');h.fill('[data-aa-staff="3"] [name=role]','kitchen');await h.submit('[data-aa-staff="3"] form');assert.equal(h.calls.filter(call=>call.route==='/staff/access'&&call.body).length,1);assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'kitchen');
        }finally{h.close();}
    });
    await test('Password confirmation is one labeled dialog and restores prior focus on cancellation',async()=>{
        const h=await harness();try{h.q('#previous-focus').focus();const first=h.exports.promptReauthentication({api:h.api}),second=h.exports.promptReauthentication({api:h.api});assert.equal(h.document.querySelectorAll('dialog.aa-reauth').length,1);const dialog=h.q('dialog');assert(h.document.getElementById(dialog.getAttribute('aria-labelledby')));assert(h.document.getElementById(dialog.getAttribute('aria-describedby')));assert.equal(h.document.activeElement,h.q('dialog input'));await h.click('[data-aa-action=cancel]');assert.equal(await first,false);assert.equal(await second,false);assert.equal(h.document.activeElement,h.q('#previous-focus'));
        }finally{h.close();}
    });
    await test('Busy password confirmation blocks cancel and reports a failed password beside the form',async()=>{
        const waiting=defer();const h=await harness({respond:({route})=>route==='/auth/reauth'?waiting.promise:undefined});try{h.q('#previous-focus').focus();const result=h.exports.promptReauthentication({api:h.api});h.fill('dialog [name=password]','Synthetic password');await h.submit('dialog form');assert(h.q('[data-aa-action=cancel]').disabled);const cancelled=new h.w.Event('cancel',{cancelable:true});h.q('dialog').dispatchEvent(cancelled);assert(cancelled.defaultPrevented);await h.submit('dialog form');assert.equal(h.calls.filter(call=>call.route==='/auth/reauth').length,1);
            waiting.reject(new Error('Password was not accepted.'));await settle();assert(h.q('dialog').open);assert.equal(h.q('dialog [name=password]').value,'Synthetic password');assert.equal(h.document.activeElement,h.q('dialog .aa-form-error'));assert(!h.q('[data-aa-action=cancel]').disabled);await h.click('[data-aa-action=cancel]');assert.equal(await result,false);
        }finally{h.close();}
    });
    const files=['auth-v064.js','auth-v064.css'];const result={generated_at:new Date().toISOString(),passed:checks.filter(check=>check.pass).length,failed:checks.filter(check=>!check.pass).length,scope:'Actual authentication ES module in jsdom with synthetic API responses. Covers form errors, focus, busy state, drafts, password controls, role approval and reauthentication. No rendered-browser, mail delivery or production authentication claim.',sources:Object.fromEntries(files.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/auth-ux-v071-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
