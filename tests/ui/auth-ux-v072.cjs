/* Authentication v0.7.2 recovery and control-flow checks. Actual ESM with synthetic API responses.
 * No emails, real credentials, browser layout, or live account changes are used.
 * Run: node --experimental-vm-modules tests/ui/auth-ux-v072.cjs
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
    const data={options:{roles:copy(roles),owner_setup_allowed:true,employee_registration_allowed:true},staff:copy(staff),profile:{user:copy(employee(3,'Front Counter','cashier')),contacts:{...contacts},version:1},link:{purpose:'staff_signup',full_name:'New Cook',username:'newcook',email:'newcook@example.invalid',requested_role:'Kitchen Staff'}};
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
    for(const purpose of ['staff_signup','owner_setup'])await test(purpose+' expired during submission returns directly to a populated verification-request form',async()=>{
        const h=await harness({respond:({route})=>route==='/auth/link-complete'?Promise.reject(Object.assign(new Error('This link has expired.'),{code:'INVALID_LINK',status:422})):undefined});
        try{h.data.link.purpose=purpose;if(purpose==='owner_setup')h.data.link.requested_role='Business Owner';await h.mount('auth',{token:'synthetic-expired-after-loading'});
            h.fill('[name=password]','NewAccess-57!');h.fill('[name=confirmation]','NewAccess-57!');await h.submit('form');
            assert.equal(h.q('h1').textContent,purpose==='owner_setup'?'Create your owner account.':'Join the café team.');assert.equal(h.q('[name=full_name]').value,'New Cook');assert.equal(h.q('[name=email]').value,'newcook@example.invalid');assert(!h.document.querySelector('[name=password]'));assert.equal(h.document.activeElement,h.q('.aa-link-recovery'));
            assert.equal(h.calls.filter(call=>call.route==='/auth/register').length,0,'Recovery must not send mail without another explicit submit.');
            await h.submit('form');const request=h.calls.find(call=>call.route==='/auth/register');assert.equal(request.body.kind,purpose==='owner_setup'?'owner':'employee');assert.equal(request.body.requested_role,purpose==='owner_setup'?undefined:'kitchen');assert.equal(h.calls.filter(call=>call.route==='/auth/link-complete').length,1);
        }finally{h.close();}
    });
    await test('Expired reset and email-change links offer their own recovery paths without dead-token retries',async()=>{
        for(const purpose of ['password_reset','email_change']){
            const h=await harness({respond:({route})=>route==='/auth/link-complete'?Promise.reject(Object.assign(new Error('This link has expired.'),{code:'INVALID_LINK',status:422})):undefined});
            try{h.data.link={purpose,new_email:'new@example.invalid'};await h.mount('auth',{token:'synthetic-token'});
                if(purpose==='password_reset'){h.fill('[name=password]','NewAccess-57!');h.fill('[name=confirmation]','NewAccess-57!');}
                await h.submit('form');assert.equal(h.calls.filter(call=>call.route==='/auth/link-complete').length,1);
                if(purpose==='password_reset'){assert.equal(h.q('h1').textContent,'Reset your password.');h.fill('[name=identifier]','synthetic-user');await h.submit('form');assert.equal(h.calls.filter(call=>call.route==='/auth/reset-request').length,1);}
                else{assert.equal(h.q('h1').textContent,'Request a new email link.');assert(h.root.textContent.includes('Change email address'));assert(!h.document.querySelector('[data-aa-action=forgot]'));await h.click('[data-aa-action=login]');assert.equal(h.q('h1').textContent,'Welcome back.');}
            }finally{h.close();}
        }
    });
    await test('Ordinary password validation retains the current link and password draft',async()=>{
        const h=await harness({respond:({route})=>route==='/auth/link-complete'?Promise.reject(Object.assign(new Error('Choose a different password.'),{code:'VALIDATION',fields:{password:'This password is too common.'}})):undefined});
        try{await h.mount('auth',{token:'synthetic-valid-token'});h.fill('[name=password]','NewAccess-57!');h.fill('[name=confirmation]','NewAccess-57!');await h.submit('form');assert.equal(h.q('h1').textContent,'Finish your registration.');assert.equal(h.q('[name=password]').value,'NewAccess-57!');assert.equal(h.q('[data-aa-error=password]').textContent,'This password is too common.');assert.equal(h.document.activeElement,h.q('[name=password]'));assert.equal(h.calls.filter(call=>call.route==='/auth/register').length,0);
        }finally{h.close();}
    });
    await test('Conflicting account details are reviewed in place, preserving edits and untouched remote updates',async()=>{
        let conflict=true;const h=await harness({respond:({route,body},{data})=>{
            if(route==='/account/profile'&&body&&conflict){conflict=false;data.profile.version=2;data.profile.user.full_name='Other saved name';data.profile.contacts.phone='+63 917 123 4567';return Promise.reject(Object.assign(new Error('This record changed. Reload it before trying again.'),{code:'STALE_RECORD',status:409}));}
        }});
        try{await h.mount('account');h.fill('[name=full_name]','My unsaved name');h.fill('[name=emergency_name]','My unsaved contact');h.fill('[data-aa-email] [name=new_email]','other-draft@example.invalid');await h.submit('[data-aa-profile] form');
            assert(!h.q('[data-aa-profile-review]').hidden);assert(h.q('[data-aa-profile] [type=submit]').disabled);assert.equal(h.q('[name=full_name]').value,'My unsaved name');await h.submit('[data-aa-profile] form');assert.equal(h.calls.filter(call=>call.route==='/account/profile'&&call.body).length,1);
            await h.click('[data-aa-profile-refresh]');assert.equal(h.q('[name=full_name]').value,'My unsaved name');assert.equal(h.q('[name=emergency_name]').value,'My unsaved contact');assert.equal(h.q('[name=phone]').value,'+63 917 123 4567');assert(h.q('[data-aa-remote=full_name]').textContent.includes('Other saved name'));assert.equal(h.q('[data-aa-email] [name=new_email]').value,'other-draft@example.invalid');assert(!h.q('[data-aa-profile] [type=submit]').disabled);assert.equal(h.calls.filter(call=>call.route==='/account/profile'&&call.body).length,1,'Loading latest details must not replay the failed write.');
            await h.submit('[data-aa-profile] form');const save=h.calls.filter(call=>call.route==='/account/profile'&&call.body).at(-1);assert.equal(save.body.version,2);assert.equal(save.body.full_name,'My unsaved name');assert.equal(save.body.phone,'+63 917 123 4567');assert.equal(save.body.emergency_name,'My unsaved contact');assert(h.q('[data-aa-profile-review]').hidden);assert(!h.document.querySelector('[data-aa-remote]'));
        }finally{h.close();}
    });
    await test('Conflict review can retry a failed read and accept a saved value without losing another draft',async()=>{
        let writes=0,reads=0;const h=await harness({respond:({route,body},{data})=>{
            if(route!=='/account/profile')return;
            if(body&&++writes===1){data.profile.version=3;data.profile.user.full_name='Saved by another session';return Promise.reject(Object.assign(new Error('This record changed.'),{code:'STALE_RECORD',status:409}));}
            if(!body&&++reads===2)return Promise.reject(new Error('Unable to load the records. Try again.'));
        }});
        try{await h.mount('account');h.fill('[name=full_name]','Local name');h.fill('[name=emergency_relationship]','Sibling');await h.submit('[data-aa-profile] form');await h.click('[data-aa-profile-refresh]');assert(h.q('[data-aa-profile-review-message]').textContent.includes('Unable to load'));assert.equal(h.q('[name=full_name]').value,'Local name');assert(!h.q('[data-aa-profile-refresh]').disabled);assert(h.q('[data-aa-profile] [type=submit]').disabled);
            await h.click('[data-aa-profile-refresh]');await h.click('[data-aa-use-saved=full_name]');assert.equal(h.q('[name=full_name]').value,'Saved by another session');assert.equal(h.q('[name=emergency_relationship]').value,'Sibling');assert(!h.document.querySelector('[data-aa-remote=full_name]'));assert.equal(h.document.activeElement,h.q('[name=full_name]'));assert.equal(writes,1);
        }finally{h.close();}
    });
    await test('A delayed security error reopens the collapsed setting and focuses its visible field',async()=>{
        const waiting=defer();const h=await harness({respond:({route})=>route==='/account/email'?waiting.promise:undefined});
        try{await h.mount('account');const section=h.q('[data-aa-email]').closest('details');section.open=true;h.fill('[data-aa-email] [name=current_password]','Synthetic wrong password');h.fill('[data-aa-email] [name=new_email]','next@example.invalid');await h.submit('[data-aa-email] form');section.open=false;
            waiting.reject(Object.assign(new Error('Password was not accepted.'),{fields:{current_password:'Enter your current password correctly.'}}));await settle();assert(section.open);assert.equal(h.document.activeElement,h.q('[data-aa-email] [name=current_password]'));assert.equal(h.q('[data-aa-email] [name=new_email]').value,'next@example.invalid');
        }finally{h.close();}
    });
    await test('Editing a saved or sent account form clears obsolete success feedback; blank PIN errors stay specific',async()=>{
        const h=await harness();try{await h.mount('account');h.fill('[name=full_name]','Saved name');await h.submit('[data-aa-profile] form');assert(h.q('[data-aa-profile-result]').textContent);h.fill('[name=full_name]','New unsaved name');assert.equal(h.q('[data-aa-profile-result]').textContent,'');
            h.fill('[data-aa-email] [name=current_password]','Synthetic current password');h.fill('[data-aa-email] [name=new_email]','first@example.invalid');await h.submit('[data-aa-email] form');assert(h.q('[data-aa-email-result]').textContent);h.fill('[data-aa-email] [name=new_email]','second@example.invalid');assert.equal(h.q('[data-aa-email-result]').textContent,'');
            h.fill('[data-aa-pin] [name=current_password]','Synthetic current password');h.fill('[data-aa-pin] [name=pin]','   ');h.fill('[data-aa-pin] [name=confirmation]','   ');await h.submit('[data-aa-pin] form');assert.equal(h.q('[data-aa-pin] [data-aa-error=pin]').textContent,'Enter a six-digit PIN.');assert.equal(h.q('[data-aa-pin] [data-aa-error=confirmation]').textContent,'Confirm your PIN.');
        }finally{h.close();}
    });
    await test('Scoped staff search explains an empty result and finds matching accounts with one recovery action',async()=>{
        const h=await harness();try{await h.mount('staff');assert(h.q('[data-aa-clear]').disabled);h.fill('#aa-staff-search','front');assert(h.q('.aa-staff-empty').textContent.includes('Waiting for approval'));assert(h.q('.aa-staff-empty').textContent.includes('Search all accounts (1)'));await h.click('.aa-staff-empty [data-aa-filter=all]');assert.equal(h.q('#aa-staff-search').value,'front');assert.equal(h.document.querySelectorAll('[data-aa-staff]').length,1);assert(h.q('[data-aa-staff="3"]'));assert.equal(h.q('[data-aa-filter=all]').getAttribute('aria-pressed'),'true');await h.click('[data-aa-clear]');assert(h.q('[data-aa-clear]').disabled);await h.click('[data-aa-filter=rejected]');assert(h.q('[data-aa-staff="6"]').textContent.includes('Not approved'));assert(!h.document.querySelector('[data-aa-staff="6"] form'));
        }finally{h.close();}
    });
    await test('Staff primary controls precede real contact disclosures, which retain their open state',async()=>{
        const h=await harness();try{h.data.staff.find(user=>user.id===3).contacts.phone='0917 123 4567';await h.mount('staff');assert(!h.document.querySelector('[data-aa-staff="2"] details'));await h.click('[data-aa-filter=active]');const card=h.q('[data-aa-staff="3"]');assert(card.querySelector('form').compareDocumentPosition(card.querySelector('details'))&h.w.Node.DOCUMENT_POSITION_FOLLOWING);card.querySelector('details').open=true;
            h.fill('[data-aa-staff="4"] [name=role]','inventory_viewer');h.fill('[data-aa-staff="3"] [name=role]','kitchen');await h.submit('[data-aa-staff="3"] form');assert(h.q('[data-aa-staff="3"] details').open);assert.equal(h.q('[data-aa-staff="4"] [name=role]').value,'inventory_viewer');await h.click('[data-aa-filter=pending]');await h.click('[data-aa-filter=active]');assert(h.q('[data-aa-staff="3"] details').open);
        }finally{h.close();}
    });
    await test('Approving an employee keeps focus on the next pending account',async()=>{
        const h=await harness();try{h.data.staff.push(employee(7,'Prep Cook','kitchen','pending'));await h.mount('staff');await h.submit('[data-aa-staff="2"] form');assert(!h.document.querySelector('[data-aa-staff="2"]'));assert.equal(h.document.activeElement,h.q('[data-aa-staff="7"] h2'));assert(h.q('[data-aa-staff-result]').textContent.includes('New Cook'));assert.equal(h.calls.filter(call=>call.route==='/staff/access'&&call.body).length,1);
        }finally{h.close();}
    });
    await test('Reauthentication describes deactivation accurately and still requires an explicit second action',async()=>{
        let attempts=0;const h=await harness({respond:({route,body})=>route==='/staff/access'&&body&&++attempts===1?Promise.reject(Object.assign(new Error('Confirm your password.'),{code:'REAUTH_REQUIRED',status:428})):undefined});
        try{await h.mount('staff',{reauthenticate:async()=>true});await h.click('[data-aa-filter=active]');await h.click('[data-aa-staff="3"] [data-aa-secondary]');assert(h.q('[data-aa-staff="3"] .aa-form-error').textContent.includes('account deactivation'));assert(!h.q('[data-aa-staff="3"] .aa-form-error').textContent.includes('employee role'));assert.equal(attempts,1);await h.click('[data-aa-staff="3"] [data-aa-secondary]');assert.equal(attempts,2);const last=h.calls.filter(call=>call.route==='/staff/access'&&call.body).at(-1);assert.equal(last.body.role,undefined);assert.equal(last.body.decision,'deactivate');
        }finally{h.close();}
    });
    await test('Existing uniform login validation, password toggles and busy protections remain available',async()=>{
        const waiting=defer();const h=await harness({respond:({route})=>route==='/auth/login'?waiting.promise:undefined});
        try{await h.mount();await h.submit('form');assert.equal(h.q('[data-aa-error=username]').textContent,'Enter your username.');assert.equal(h.q('[data-aa-error=password]').textContent,'Enter your password.');h.fill('[name=username]','synthetic-user');h.fill('[name=password]','Synthetic password');await h.click('[data-aa-reveal]');assert.equal(h.q('[name=password]').type,'text');assert.equal(h.q('[data-aa-reveal]').getAttribute('aria-pressed'),'true');await h.submit('form');await h.submit('form');assert(h.q('[data-aa-action=forgot]').disabled);assert.equal(h.q('[name=password]').type,'password');assert.equal(h.calls.filter(call=>call.route==='/auth/login').length,1);waiting.reject(new Error('Synthetic sign-in failure.'));await settle();assert.equal(h.q('[name=password]').value,'Synthetic password');assert.equal(h.document.activeElement,h.q('.aa-form-error'));
        }finally{h.close();}
    });
    const files=['auth-v064.js','auth-v064.css'];const result={generated_at:new Date().toISOString(),passed:checks.filter(check=>check.pass).length,failed:checks.filter(check=>!check.pass).length,scope:'Focused v0.7.2 auth/account/staff DOM and request-state tests against the actual ES module with synthetic API responses. No rendered browser, production authentication or email delivery claim.',sources:Object.fromEntries(files.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/auth-ux-v072-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});

