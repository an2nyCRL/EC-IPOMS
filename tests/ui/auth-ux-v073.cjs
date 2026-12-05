/* Business Owner v0.7.3 access and invitation flow checks. Actual ESM with synthetic API responses.
 * No emails, real credentials, browser layout, or live account changes are used.
 * Run: node --experimental-vm-modules tests/ui/auth-ux-v073.cjs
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
    data.ownerItems=[copy(staff[0]),employee(7,'Second Owner','owner','active',true),employee(8,'Inactive Owner','owner','inactive',true),employee(9,'Former Owner','cashier')];
    data.staff.push(...copy(data.ownerItems.slice(1)));
    data.ownerInvitations=['pending','accepted','revoked','superseded','expired','invalidated'].map((status,index)=>({id:11+index,email:'invited'+index+'@example.invalid',status,expires_at:'2026-11-25 12:05:00',created_at:'2026-11-25 12:00:00',record_version:1,invited_by_name:'Owner Example'}));
    data.ownerSnapshot=()=>{const active=data.ownerItems.filter(u=>u.is_owner===1&&u.status==='active'&&u.usable!==false).length;return {items:data.ownerItems.map(u=>({...u,usable:u.status==='active'&&u.usable!==false,is_current_staff:u.id===1,can_demote:u.is_owner===1&&(u.status!=='active'||u.usable===false||active>1),can_deactivate:u.is_owner===1&&u.status==='active'&&(u.usable===false||active>1)})),invitations:data.ownerInvitations.map(i=>({...i,can_revoke:i.status==='pending'})),active_owner_count:active,current_staff_id:1,roles:copy(roles),limits:{items:100,invitations:100,items_total:data.ownerItems.length,invitations_total:data.ownerInvitations.length,items_truncated:false,invitations_truncated:false}};};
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
        if(route==='/owners'&&!body)return copy(data.ownerSnapshot());
        if(route==='/owners/invite'){
            for(const item of data.ownerInvitations)if(item.email.toLowerCase()===body.email.toLowerCase()&&item.status==='pending'){item.status='superseded';item.record_version++;}
            const invitation={id:Math.max(0,...data.ownerInvitations.map(item=>item.id))+1,email:body.email.toLowerCase(),status:'pending',expires_at:new Date(now+300000).toISOString(),created_at:new Date(now).toISOString(),record_version:1,invited_by_name:'Owner Example',can_revoke:true};data.ownerInvitations.unshift(invitation);
            return {invitation:copy(invitation),message:'Owner invitation sent. The link expires in 5 minutes.',expires_at:invitation.expires_at,resend_after_seconds:60};
        }
        if(route==='/owners/invitations/revoke'){const item=data.ownerInvitations.find(item=>item.id===body.id);assert.equal(body.version,item.record_version);item.status='revoked';item.record_version++;return {message:'Owner invitation revoked.',invitation:copy(item)};}
        if(route==='/owners/access'){
            const user=data.ownerItems.find(item=>item.id===body.id);assert.equal(body.version,user.record_version);
            if(body.operation==='demote'){user.is_owner=0;user.role=body.role;user.profile_label=roles.find(role=>role.value===body.role).label;}else user.status='inactive';user.record_version++;
            const stored=data.staff.find(item=>item.id===user.id);if(stored)Object.assign(stored,user);
            return {message:'Owner access updated. Sign in again if this is your account.',user:copy(user),logout:user.id===1,active_owner_count:data.ownerSnapshot().active_owner_count};
        }
        if(route==='/auth/options')return copy(data.options);
        if(route==='/auth/link-info')return copy(data.link);
        if(route==='/auth/link-complete')return data.link.purpose==='owner_invite'?{message:'Business Owner access is ready. Sign in with your account.',awaiting_approval:false,logout:true}:{message:'Account created. Waiting for approval.',awaiting_approval:true};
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

const inviteForm='[data-aa-owner-invite] form',editorForm='[data-aa-owner-editor] form';
const problem=(message,code='VALIDATION',extra={})=>Object.assign(new Error(message),{code,...extra});
const posts=(h,route)=>h.calls.filter(call=>call.route===route&&call.body!==undefined);
const checkBox=(h,selector,value=true)=>{const box=h.q(selector);box.checked=value;box.dispatchEvent(new h.w.Event('change',{bubbles:true}));};
const inviteValues=(h,email='new-owner@example.invalid',reason='Co-owner joins café management')=>{h.fill(inviteForm+' [name=email]',email);h.fill(inviteForm+' [name=reason]',reason);checkBox(h,inviteForm+' [name=acknowledged]');};
const editValues=(h,reason='Responsibilities changed',role='lead')=>{if(h.document.querySelector(editorForm+' [name=role]'))h.fill(editorForm+' [name=role]',role);h.fill(editorForm+' [name=reason]',reason);checkBox(h,editorForm+' [name=acknowledged]');};
const openOwners=async(h,extra={})=>{await h.mount('staff',extra);await h.click('[data-aa-access-view=owners]');};
const ownerLink=(existing=false)=>({purpose:'owner_invite',existing_account:existing,email:'invited-person@example.invalid',full_name:existing?'Current Employee':'',username:existing?'currentemployee':'',invited_by:'Owner Example',expires_at:'2026-11-25 12:05:00',password_min:6,password_max:15});
function assertLabels(h){
    const ids=[...h.root.querySelectorAll('[id]')].map(el=>el.id);assert.equal(new Set(ids).size,ids.length,'IDs must be unique.');
    for(const field of h.root.querySelectorAll('input:not([type=hidden]),select,textarea'))assert(field.labels?.length,'Field has no associated label: '+field.name);
    for(const button of h.root.querySelectorAll('button')){assert(button.hasAttribute('type'),'Explicit button type required.');assert(button.getAttribute('aria-label')||button.textContent.trim(),'Button has no accessible name.');}
    for(const field of h.root.querySelectorAll('[aria-describedby],[aria-controls]'))for(const attr of ['aria-describedby','aria-controls'])for(const id of (field.getAttribute(attr)||'').split(/\s+/).filter(Boolean))assert(h.document.getElementById(id),'Missing '+attr+' target '+id);
}

(async()=>{
    await test('Owners are a lazy-loaded Staff access section, and employee choices never promote an owner',async()=>{
        const h=await harness({respond:({route,body},{data})=>route==='/staff/access'&&!body?{users:copy(data.staff),roles:[...copy(roles),{value:'owner',label:'Business Owner'}]}:undefined});
        try{await h.mount('staff');assert.equal(h.q('h1').textContent,'Staff access');assert.equal(posts(h,'/owners').length,0);assert.equal(h.calls.filter(call=>call.route==='/owners').length,0);
            await h.click('[data-aa-filter=active]');assert(!h.document.querySelector('[data-aa-staff="1"]'));assert(!h.document.querySelector('[data-aa-staff="7"]'));assert(!h.document.querySelector('[data-aa-access-panel=employees] option[value=owner]'));
            h.fill('[data-aa-staff="3"] [name=role]','kitchen');await h.click('[data-aa-access-view=owners]');assert(h.q('[data-aa-access-panel=employees]').hidden);assert(!h.q('[data-aa-access-panel=owners]').hidden);assert.equal(h.calls.filter(call=>call.route==='/owners').length,1);assert(h.root.textContent.includes('Staff activity report'));
            await h.click('[data-aa-access-view=employees]');assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'kitchen');await h.click('[data-aa-access-view=owners]');assert.equal(h.calls.filter(call=>call.route==='/owners').length,1);assertLabels(h);
        }finally{h.close();}
    });
    await test('Owner cards use server permissions, distinguish former and inactive owners, and explain last-owner protection',async()=>{
        const h=await harness();try{h.data.ownerItems.find(u=>u.id===7).status='inactive';await openOwners(h);
            assert(h.q('[data-aa-owner="1"]').textContent.includes('last active, verified Business Owner'));assert(!h.document.querySelector('[data-aa-owner-change="1"]'));
            assert(h.q('[data-aa-owner="8"]').textContent.includes('Inactive owner'));assert(h.q('[data-aa-owner-change="8"][data-aa-owner-operation=demote]'));assert(!h.document.querySelector('[data-aa-owner-change="8"][data-aa-owner-operation=deactivate]'));
            assert(h.q('[data-aa-owner="9"]').textContent.includes('Former owner'));assert(!h.document.querySelector('[data-aa-owner-change="9"]'));assert(h.q('[data-aa-owner="9"]').textContent.includes('Employees section'));
            await h.click('[data-aa-owner-change="8"]');assert(h.q('[data-aa-owner-editor]').textContent.includes('account stays inactive'));assert(!h.document.querySelector(editorForm+' option[value=owner]'));assertLabels(h);
        }finally{h.close();}
    });
    await test('Invitation states have human labels, safe actions and a bounded-history notice',async()=>{
        const h=await harness();try{const base=h.data.ownerSnapshot;h.data.ownerSnapshot=()=>{const snapshot=base();snapshot.limits={...snapshot.limits,items_truncated:true,items_total:150};return snapshot;};await openOwners(h);
            const labels=['Awaiting acceptance','Accepted','Revoked','Replaced by a newer link','Expired','No longer valid'];for(let i=0;i<labels.length;i++)assert(h.q(`[data-aa-owner-invitation="${11+i}"]`).textContent.includes(labels[i]));
            assert(h.q('[data-aa-owner-revoke="11"]'));assert(!h.document.querySelector('[data-aa-owner-invitation="12"] button'));assert(h.q('[data-aa-owner-resend="16"]'));assert.equal(h.document.querySelectorAll('[data-aa-owner-revoke]').length,1);assert(h.root.textContent.includes('4 of 150'));assertLabels(h);
        }finally{h.close();}
    });
    await test('Inviting an owner validates email, reason and explicit access confirmation uniformly',async()=>{
        const h=await harness();try{await openOwners(h);await h.click('[data-aa-owner-open-invite]');await h.submit(inviteForm);
            for(const name of ['email','reason','acknowledged'])assert(h.q(inviteForm+` [data-aa-error=${name}]`).textContent);assert.equal(h.document.activeElement,h.q(inviteForm+' [name=email]'));assert.equal(posts(h,'/owners/invite').length,0);
            h.fill(inviteForm+' [name=email]','bad email');h.fill(inviteForm+' [name=reason]','Additional manager');checkBox(h,inviteForm+' [name=acknowledged]');await h.submit(inviteForm);assert.equal(h.q(inviteForm+' [data-aa-error=email]').textContent,'Enter a valid email address.');assert.equal(posts(h,'/owners/invite').length,0);
        }finally{h.close();}
    });
    await test('An invitation locks the whole Staff access workspace, blocks duplicate submits and sends only the intended fields',async()=>{
        const pending=defer();let request;const h=await harness({respond:call=>{if(call.route==='/owners/invite'){request=call;return pending.promise;}}});
        try{await openOwners(h);await h.click('[data-aa-owner-open-invite]');inviteValues(h,'  trusted@example.invalid  ','  Trusted co-owner  ');await h.submit(inviteForm);await h.submit(inviteForm);
            assert.deepEqual(request.body,{email:'trusted@example.invalid',reason:'Trusted co-owner'});assert.equal(posts(h,'/owners/invite').length,1);assert(h.q('[data-aa-access-view=employees]').disabled);assert(h.q(inviteForm+' [name=email]').readOnly);assert(h.q(inviteForm+' [name=acknowledged]').disabled);assert.equal(h.q(inviteForm).getAttribute('aria-busy'),'true');
            pending.resolve({message:'Invitation sent.',resend_after_seconds:60});await settle();assert.equal(h.q(inviteForm+' [name=email]').value,'');assert.equal(h.q(inviteForm+' [name=reason]').value,'');assert(!h.q(inviteForm+' [name=acknowledged]').checked);assert(!h.q('[data-aa-access-view=employees]').disabled);assert(h.q('[data-aa-owner-result]').textContent.includes('Invitation sent'));
        }finally{h.close();}
    });
    await test('Owner invitation errors and password confirmation preserve the draft without automatic retry',async()=>{
        let attempts=0;const h=await harness({respond:call=>{if(call.route==='/owners/invite'&&++attempts===1)return Promise.reject(problem('Confirm your password.','REAUTH_REQUIRED',{status:428}));}});
        try{let reauth=0;await openOwners(h,{reauthenticate:async()=>{reauth++;return true;}});await h.click('[data-aa-owner-open-invite]');inviteValues(h);await h.submit(inviteForm);
            assert.equal(reauth,1);assert.equal(attempts,1);assert(h.q(inviteForm+' .aa-form-error').textContent.includes('Review the owner invitation'));assert.equal(h.q(inviteForm+' [name=email]').value,'new-owner@example.invalid');assert.equal(h.q(inviteForm+' [name=reason]').value,'Co-owner joins café management');assert(h.q(inviteForm+' [name=acknowledged]').checked);
            await h.submit(inviteForm);assert.equal(attempts,2);assert(h.root.textContent.includes('new-owner@example.invalid'));assert.equal(h.q(inviteForm+' [name=email]').value,'');
        }finally{h.close();}
    });
    await test('Rejected invitation email keeps editable entries and shows the server field error',async()=>{
        const h=await harness({respond:call=>call.route==='/owners/invite'?Promise.reject(problem('This address cannot be invited.','VALIDATION',{fields:{email:'This address already belongs to an owner.'}})):undefined});
        try{await openOwners(h);await h.click('[data-aa-owner-open-invite]');inviteValues(h);await h.submit(inviteForm);assert.equal(h.document.activeElement,h.q(inviteForm+' [name=email]'));assert.equal(h.q(inviteForm+' [data-aa-error=email]').textContent,'This address already belongs to an owner.');assert.equal(h.q(inviteForm+' [name=reason]').value,'Co-owner joins café management');assert(!h.q(inviteForm+' [name=email]').readOnly);
        }finally{h.close();}
    });
    await test('Initial owner-list failure can be retried without disturbing employee drafts',async()=>{
        let reads=0;const h=await harness({respond:call=>call.route==='/owners'&&++reads===1?Promise.reject(new Error('Synthetic temporary read failure.')):undefined});
        try{await h.mount('staff');await h.click('[data-aa-filter=active]');h.fill('[data-aa-staff="3"] [name=role]','inventory_viewer');await h.click('[data-aa-access-view=owners]');assert(h.q('[data-aa-access-panel=owners]').textContent.includes('Synthetic temporary read failure'));await h.click('[data-aa-owner-reload]');assert(h.q('[data-aa-owner="1"]'));await h.click('[data-aa-access-view=employees]');assert.equal(h.q('[data-aa-staff="3"] [name=role]').value,'inventory_viewer');assert.equal(reads,2);
        }finally{h.close();}
    });
    await test('Demotion collects an employee role, reason and confirmation, then updates both owner and employee views',async()=>{
        const h=await harness();try{await openOwners(h);await h.click('[data-aa-owner-change="7"][data-aa-owner-operation=demote]');await h.submit(editorForm);assert.equal(posts(h,'/owners/access').length,0);assert.equal(h.document.activeElement,h.q(editorForm+' [name=role]'));assert(h.q(editorForm+' [data-aa-error=reason]').textContent);assert(h.q(editorForm+' [data-aa-error=acknowledged]').textContent);
            editValues(h,'Operations role changed','kitchen');await h.submit(editorForm);assert.deepEqual(posts(h,'/owners/access')[0].body,{id:7,version:1,reason:'Operations role changed',operation:'demote',role:'kitchen'});assert(h.q('[data-aa-owner="7"]').textContent.includes('Former owner'));assert(h.q('[data-aa-owner="1"]').textContent.includes('last active, verified'));assert(!h.document.querySelector('[data-aa-owner-editor]'));
            await h.click('[data-aa-access-view=employees]');await h.click('[data-aa-filter=active]');assert.equal(h.q('[data-aa-staff="7"] [name=role]').value,'kitchen');assert.equal(posts(h,'/staff/access').length,0);
        }finally{h.close();}
    });
    await test('Self-demotion and self-deactivation warn before submission and complete sign-out even after the old view detaches',async()=>{
        for(const operation of ['demote','deactivate']){
            let signedOut;const h=await harness({respond:(call,{root})=>{if(call.route==='/owners/access'){root.remove();return {message:'Your owner access changed. Sign in again.',logout:true};}}});
            try{await openOwners(h,{onSignedOut:message=>signedOut=message});await h.click(`[data-aa-owner-change="1"][data-aa-owner-operation=${operation}]`);assert(h.q('[data-aa-owner-editor]').textContent.includes('You are changing your own account'));editValues(h);await h.submit(editorForm);
                assert.equal(signedOut,'Your owner access changed. Sign in again.');const request=posts(h,'/owners/access')[0];assert.equal(request.options.deferLogout,true);assert.equal(request.body.operation,operation);assert.equal(request.body.role,operation==='demote'?'lead':undefined);
            }finally{h.close();}
        }
    });
    await test('Stale owner access blocks blind retry, retains drafts and requires a fresh confirmation after review',async()=>{
        let writes=0;const h=await harness({respond:(call,{data})=>{if(call.route==='/owners/access'&&++writes===1){data.ownerItems.find(u=>u.id===7).record_version=2;return Promise.reject(problem('This record changed.','STALE_RECORD',{status:409}));}}});
        try{await openOwners(h);await h.click('[data-aa-owner-change="7"][data-aa-owner-operation=demote]');editValues(h,'My retained explanation','inventory');await h.submit(editorForm);assert(h.q(editorForm+' [type=submit]').disabled);assert(!h.q('[data-aa-owner-review]').hidden);await h.submit(editorForm);assert.equal(writes,1);await h.click('[data-aa-owner-review] [data-aa-owner-reload]');
            assert.equal(h.q(editorForm+' [name=reason]').value,'My retained explanation');assert.equal(h.q(editorForm+' [name=role]').value,'inventory');assert(!h.q(editorForm+' [name=acknowledged]').checked);assert(!h.q(editorForm+' [type=submit]').disabled);assert.equal(writes,1);checkBox(h,editorForm+' [name=acknowledged]');await h.submit(editorForm);assert.equal(writes,2);assert.equal(posts(h,'/owners/access').at(-1).body.version,2);
        }finally{h.close();}
    });
    await test('The server last-owner guard is reflected after refresh and leaves the proposed change disabled',async()=>{
        const h=await harness({respond:(call,{data})=>{if(call.route==='/owners/access'){data.ownerItems.find(u=>u.id===1).status='inactive';return Promise.reject(problem('The last usable owner must remain.','LAST_OWNER',{status:409}));}}});
        try{await openOwners(h);await h.click('[data-aa-owner-change="7"][data-aa-owner-operation=deactivate]');editValues(h,'Change planned before other owner left');await h.submit(editorForm);assert(h.q(editorForm+' [type=submit]').disabled);await h.click('[data-aa-owner-review] [data-aa-owner-reload]');assert(h.q('[data-aa-owner="7"]').textContent.includes('last active, verified'));assert(h.q(editorForm+' [type=submit]').disabled);assert.equal(h.q(editorForm+' [name=reason]').value,'Change planned before other owner left');assert.equal(posts(h,'/owners/access').length,1);assert(!h.document.querySelector('[data-aa-owner-change="7"]'));
        }finally{h.close();}
    });
    await test('Closing and switching owner changes keeps each reason under the correct action',async()=>{
        const h=await harness();try{await openOwners(h);await h.click('[data-aa-owner-change="7"][data-aa-owner-operation=demote]');editValues(h,'Demotion draft','cashier');await h.click('[data-aa-owner-change="8"][data-aa-owner-operation=demote]');assert.equal(h.q(editorForm+' [name=reason]').value,'');editValues(h,'Inactive owner draft','inventory_viewer');await h.click('[data-aa-owner-change="7"][data-aa-owner-operation=demote]');assert.equal(h.q(editorForm+' [name=reason]').value,'Demotion draft');assert.equal(h.q(editorForm+' [name=role]').value,'cashier');await h.click('[data-aa-owner-cancel]');assert(!h.document.querySelector(editorForm));await h.click('[data-aa-owner-change="8"][data-aa-owner-operation=demote]');assert.equal(h.q(editorForm+' [name=reason]').value,'Inactive owner draft');assert.equal(posts(h,'/owners/access').length,0);
        }finally{h.close();}
    });
    await test('Revocation sends the current version and reason, then removes active actions from the revoked link',async()=>{
        const h=await harness();try{await openOwners(h);await h.click('[data-aa-owner-revoke="11"]');assert(h.q('[data-aa-owner-editor]').textContent.includes('emailed link will stop working'));assert(!h.document.querySelector(editorForm+' [name=role]'));editValues(h,'Wrong recipient was selected');await h.submit(editorForm);assert.deepEqual(posts(h,'/owners/invitations/revoke')[0].body,{id:11,version:1,reason:'Wrong recipient was selected'});assert(h.q('[data-aa-owner-invitation="11"]').textContent.includes('Revoked'));assert(!h.document.querySelector('[data-aa-owner-revoke="11"]'));assert(!h.document.querySelector('[data-aa-owner-editor]'));
        }finally{h.close();}
    });
    await test('Replacing an invitation preserves the separate new-invitation draft and respects the per-email cooldown',async()=>{
        const h=await harness();try{await openOwners(h);await h.click('[data-aa-owner-open-invite]');inviteValues(h,'other-draft@example.invalid','Unrelated invitation draft');await h.click('[data-aa-owner-resend="11"]');editValues(h,'Original link expired before use');await h.submit(editorForm);
            assert.deepEqual(posts(h,'/owners/invite')[0].body,{email:'invited0@example.invalid',reason:'Original link expired before use'});assert.equal(h.q(inviteForm+' [name=email]').value,'other-draft@example.invalid');assert.equal(h.q(inviteForm+' [name=reason]').value,'Unrelated invitation draft');assert(h.q(inviteForm+' [name=acknowledged]').checked);assert(h.q('[data-aa-owner-invitation="11"]').textContent.includes('Replaced by a newer link'));
            const latest=h.data.ownerInvitations.find(i=>i.email==='invited0@example.invalid'&&i.status==='pending');assert(h.q(`[data-aa-owner-resend="${latest.id}"]`).disabled);h.fill(inviteForm+' [name=email]','INVITED0@example.invalid');assert(h.q(inviteForm+' [type=submit]').disabled);await h.submit(inviteForm);assert.equal(posts(h,'/owners/invite').length,1);await h.advance(61000);assert(!h.q(inviteForm+' [type=submit]').disabled);assert(!h.q(`[data-aa-owner-resend="${latest.id}"]`).disabled);
        }finally{h.close();}
    });
    await test('An expired or accepted invitation discovered during revoke is reviewed without retrying a dead action',async()=>{
        const h=await harness({respond:(call,{data})=>{if(call.route==='/owners/invitations/revoke'){data.ownerInvitations.find(i=>i.id===11).status='expired';return Promise.reject(problem('This invitation can no longer be revoked.','INVITATION_STATE',{status:409}));}}});
        try{await openOwners(h);await h.click('[data-aa-owner-revoke="11"]');editValues(h,'Cancel old invitation');await h.submit(editorForm);await h.click('[data-aa-owner-review] [data-aa-owner-reload]');assert(h.q(editorForm+' [type=submit]').disabled);assert(h.q('[data-aa-owner-editor]').closest('details').open);assert.equal(h.q(editorForm+' [name=reason]').value,'Cancel old invitation');assert.equal(posts(h,'/owners/invitations/revoke').length,1);assertLabels(h);
        }finally{h.close();}
    });
    await test('Invalidated invitations can be deliberately reissued by a remaining owner without a public setup shortcut',async()=>{
        const h=await harness();try{await openOwners(h);const button=h.q('[data-aa-owner-resend="16"]');assert.equal(button.textContent,'Invite again');await h.click('[data-aa-owner-resend="16"]');assert(h.q('[data-aa-owner-editor]').textContent.includes('grants full access'));assert.equal(posts(h,'/owners/invite').length,0);await h.submit(editorForm);assert.equal(posts(h,'/owners/invite').length,0);editValues(h,'The original inviting owner has left');await h.submit(editorForm);assert.deepEqual(posts(h,'/owners/invite')[0].body,{email:'invited5@example.invalid',reason:'The original inviting owner has left'});assert.equal(posts(h,'/auth/register').length,0);assert(!h.document.querySelector('[data-aa-action=owner]'));assert(h.data.ownerInvitations.some(item=>item.email==='invited5@example.invalid'&&item.status==='pending'));
        }finally{h.close();}
    });
    await test('Throttled replacement invitations keep the reason and confirmation without sending another request automatically',async()=>{
        const h=await harness({respond:call=>call.route==='/owners/invite'?Promise.reject(problem('Wait before sending another owner invitation.','THROTTLED',{status:429})):undefined});
        try{await openOwners(h);await h.click('[data-aa-owner-resend="11"]');editValues(h,'Needs a replacement link');await h.submit(editorForm);assert.equal(posts(h,'/owners/invite').length,1);assert.equal(h.q(editorForm+' [name=reason]').value,'Needs a replacement link');assert(h.q(editorForm+' [name=acknowledged]').checked);assert(h.q(editorForm+' .aa-form-error').textContent.includes('Wait before sending'));await h.advance(61000);assert.equal(posts(h,'/owners/invite').length,1);
        }finally{h.close();}
    });
    await test('A saved change followed by a failed list refresh reports the saved state and blocks an accidental repeat',async()=>{
        let reads=0;const h=await harness({respond:call=>call.route==='/owners'&&++reads===2?Promise.reject(new Error('Synthetic list failure.')):undefined});
        try{await openOwners(h);await h.click('[data-aa-owner-revoke="11"]');editValues(h);await h.submit(editorForm);assert(h.q('[data-aa-owner-result]').textContent.includes('The change was saved'));assert(!h.document.querySelector('[data-aa-owner-editor]'));assert(h.q(inviteForm+' [type=submit]').disabled);assert.equal(posts(h,'/owners/invitations/revoke').length,1);await h.click('[data-aa-owner-reload]');assert(!h.q(inviteForm+' [type=submit]').disabled);assert(!h.document.querySelector('[data-aa-owner-revoke="11"]'));assert.equal(posts(h,'/owners/invitations/revoke').length,1);
        }finally{h.close();}
    });
    await test('A new recipient creates an owner from the bound email with uniform errors and explicit full-access acceptance',async()=>{
        const h=await harness();try{h.data.link=ownerLink();await h.mount('auth',{token:'synthetic-owner-invite'});assert.equal(h.q('h1').textContent,'Create your owner account.');assert(!h.document.querySelector('[name=email]'));assert(h.root.textContent.includes('invited-person@example.invalid'));await h.submit('form');assert.equal(h.document.activeElement,h.q('[name=full_name]'));for(const name of ['full_name','username','password','confirmation','acknowledged'])assert(h.q(`[data-aa-error=${name}]`).textContent);assert.equal(posts(h,'/auth/link-complete').length,0);
            h.fill('[name=full_name]','  New Business Owner  ');h.fill('[name=username]','  newowner  ');h.fill('[name=password]','NewOwner-57!');h.fill('[name=confirmation]','NewOwner-57!');checkBox(h,'[name=acknowledged]');assertLabels(h);await h.submit('form');assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-owner-invite',full_name:'New Business Owner',username:'newowner',password:'NewOwner-57!',confirmation:'NewOwner-57!'});assert.equal(h.q('h1').textContent,'Owner access is ready.');assert.equal(posts(h,'/auth/register').length,0);await h.click('[data-aa-action=login]');assert.equal(h.q('h1').textContent,'Welcome back.');assert(!h.document.querySelector('[data-aa-action=owner]'));
        }finally{h.close();}
    });
    await test('An existing employee accepts the same account using only its current password, without setting or resetting one',async()=>{
        const h=await harness();try{let authenticated=0;h.data.link=ownerLink(true);await h.mount('auth',{token:'synthetic-existing-owner-invite',onAuthenticated:()=>authenticated++});assert.equal(h.q('h1').textContent,'Accept owner access.');assert(h.root.textContent.includes('Current Employee · currentemployee'));assert(!h.document.querySelector('[name=password]'));assert(!h.document.querySelector('[name=confirmation]'));assert(!h.document.querySelector('[name=username]'));assert.equal(h.q('[name=current_password]').autocomplete,'current-password');await h.submit('form');assert(h.q('[data-aa-error=current_password]').textContent);assert.equal(posts(h,'/auth/link-complete').length,0);
            h.fill('[name=current_password]','Synthetic existing password');checkBox(h,'[name=acknowledged]');await h.click('[data-aa-reveal]');assert.equal(h.q('[name=current_password]').type,'text');assertLabels(h);await h.submit('form');assert.deepEqual(posts(h,'/auth/link-complete')[0].body,{token:'synthetic-existing-owner-invite',current_password:'Synthetic existing password'});assert.equal(posts(h,'/auth/reset-request').length,0);assert.equal(authenticated,0);assert.equal(h.q('h1').textContent,'Owner access is ready.');
        }finally{h.close();}
    });
    await test('Recipient validation errors preserve entries, focus the exact field and mask revealed passwords while pending',async()=>{
        const waiting=defer();const h=await harness({respond:call=>call.route==='/auth/link-complete'?waiting.promise:undefined});
        try{h.data.link=ownerLink(true);await h.mount('auth',{token:'synthetic-existing-owner-invite'});h.fill('[name=current_password]','Wrong synthetic password');checkBox(h,'[name=acknowledged]');await h.click('[data-aa-reveal]');await h.submit('form');await h.submit('form');assert.equal(h.q('[name=current_password]').type,'password');assert(h.q('[data-aa-action=login]').disabled);assert.equal(posts(h,'/auth/link-complete').length,1);waiting.reject(problem('Password was not accepted.','VALIDATION',{fields:{current_password:'Enter your current password correctly.'}}));await settle();assert.equal(h.q('[name=current_password]').value,'Wrong synthetic password');assert.equal(h.document.activeElement,h.q('[name=current_password]'));assert(h.q('[name=acknowledged]').checked);assert(!h.q('[data-aa-action=login]').disabled);
        }finally{h.close();}
    });
    await test('Expired or revoked owner links explain who can resend them and never offer public owner setup',async()=>{
        for(const stage of ['inspection','completion']){
            const h=await harness({respond:call=>call.route===(stage==='inspection'?'/auth/link-info':'/auth/link-complete')?Promise.reject(problem('This invitation is no longer valid.','INVALID_LINK',{status:422,details:{purpose:'owner_invite'}})):undefined});
            try{h.data.link=ownerLink(true);await h.mount('auth',{token:'synthetic-expired-owner-invite'});if(stage==='completion'){h.fill('[name=current_password]','Synthetic existing password');checkBox(h,'[name=acknowledged]');await h.submit('form');}assert.equal(h.q('h1').textContent,'Owner invitation unavailable.');assert(h.root.textContent.includes('Ask an existing Business Owner'));assert(!h.document.querySelector('[data-aa-action=owner]'));assert(!h.document.querySelector('[data-aa-action=register]'));assert(!h.document.querySelector('form'));assert.equal(posts(h,'/auth/register').length,0);assert.equal(posts(h,'/owners/invite').length,0);
            }finally{h.close();}
        }
    });
    await test('An unknown account link cannot infer or route into public owner setup',async()=>{
        const h=await harness({respond:call=>call.route==='/auth/link-info'?Promise.reject(problem('This link is invalid.','INVALID_LINK',{status:422})):undefined});
        try{await h.mount('auth',{token:'synthetic-unknown-token'});assert.equal(h.q('h1').textContent,'Request a new link.');assert(!h.document.querySelector('[data-aa-action=owner]'));assert(h.root.textContent.includes('ask an existing Business Owner'));assert.equal(posts(h,'/auth/register').length,0);
        }finally{h.close();}
    });
    const files=['auth-v064.js','auth-v064.css'];const result={generated_at:new Date().toISOString(),passed:checks.filter(check=>check.pass).length,failed:checks.filter(check=>!check.pass).length,scope:'Focused v0.7.3 Business Owner management and emailed invitation UI tests against the actual auth ES module with synthetic APIs. No rendered browser, production account action, live email or backend-delivery claim.',sources:Object.fromEntries(files.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/auth-ux-v073-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
