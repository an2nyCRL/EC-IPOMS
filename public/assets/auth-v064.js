/* Account access uses the server session only. Tokens and passwords are never stored. */
const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const eye = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
const eyeClosed = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="m3 3 18 18M10.6 5.1A12.8 12.8 0 0 1 12 5c6.5 0 10 7 10 7a19 19 0 0 1-3.2 4.2M6.2 6.2A19.6 19.6 0 0 0 2 12s3.5 7 10 7c1.9 0 3.6-.6 5-1.5M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
const passwordPolicy={min:6,max:15};
const passwordHint=`${passwordPolicy.min}–${passwordPolicy.max} characters. Spaces are allowed.`;
let fieldSequence = 0;
const mounts=new WeakMap();
const roleDescriptions={
    owner:'Manage staff access, settings and the café’s operations.',
    lead:'Manage orders, kitchen service, inventory, reports and daily closing.',
    cashier:'Take orders, collect payments and manage dining tables.',
    kitchen:'Prepare food, manage Unli servings and refills, and confirm handoff.',
    inventory:'Receive supplies, record stock use and counts, and request purchases.',
    inventory_viewer:'View stock, batches, purchase history and inventory reports. Stock changes are disabled.'
};
function mounted(root){const marker={};mounts.set(root,marker);return ()=>root.isConnected&&mounts.get(root)===marker;}
function focus(element,reveal=false){
    if(!element?.isConnected)return;
    if(reveal)for(let section=element.closest('details');section;section=section.parentElement?.closest('details'))section.open=true;
    element.focus({preventScroll:!reveal});
}
function roleLabel(roles,value){return roles.find(r=>r.value===value||r.label===value)?.label||(['owner','Business Owner'].includes(value)?'Business Owner':'Employee');}
function recordIdentity(user){
    return `<dl class="aa-record-identity"><div><dt>Username</dt><dd>${esc(user.username)}</dd></div><div><dt>Email address</dt><dd>${esc(user.email)}</dd></div></dl>`;
}
function bindRoleHelp(select){
    if(!select)return;
    const note=document.createElement('p');note.className='aa-hint aa-role-help';note.id=select.id+'-help';
    select.closest('.aa-field').querySelector('.aa-error').before(note);select.setAttribute('aria-describedby',select.id+'-error '+note.id);
    const update=()=>{note.textContent=roleDescriptions[select.value]||'Select the access needed for this employee’s work.';};
    select.addEventListener('change',update);update();
}
function input(name,label,{type='text',value='',autocomplete='',hint='',max=null,textMax=null,mode=''}={}) {
    const id=`access-${++fieldSequence}`;
    return `<div class="aa-field"><label for="${id}">${esc(label)}</label><div class="${type==='password'?'aa-password':''}"><input id="${id}" name="${esc(name)}" type="${type}" value="${esc(value)}" ${autocomplete?`autocomplete="${esc(autocomplete)}"`:''} ${max?`maxlength="${max}"`:''} ${textMax?`data-aa-text-max="${textMax}"`:''} ${mode?`inputmode="${mode}"`:''} ${['password','email'].includes(type)||['username','identifier'].includes(name)?'autocapitalize="none" spellcheck="false"':''} aria-describedby="${id}-error${hint?' '+id+'-hint':''}">${type==='password'?`<button type="button" class="aa-reveal" data-aa-reveal="${id}" aria-controls="${id}" aria-label="Show ${esc(label.toLowerCase())}" aria-pressed="false">${eye}</button>`:''}</div>${hint?`<small class="aa-hint" id="${id}-hint">${esc(hint)}</small>`:''}<span class="aa-error" id="${id}-error" data-aa-error="${esc(name)}" aria-live="polite"></span></div>`;
}
function select(name,label,items,value='') {
    const id=`access-${++fieldSequence}`;
    return `<div class="aa-field"><label for="${id}">${esc(label)}</label><select id="${id}" name="${esc(name)}" aria-describedby="${id}-error">${items.map(o=>`<option value="${esc(o.value)}" ${o.value===value?'selected':''}>${esc(o.label)}</option>`).join('')}</select><span class="aa-error" id="${id}-error" data-aa-error="${esc(name)}" aria-live="polite"></span></div>`;
}
function reasonInput(value='') {
    const id=`access-${++fieldSequence}`;
    return `<div class="aa-field"><label for="${id}">Reason for this change</label><textarea id="${id}" name="reason" rows="3" data-aa-text-max="255" aria-describedby="${id}-hint ${id}-error">${esc(value)}</textarea><small class="aa-hint" id="${id}-hint">A brief explanation for the activity log. Do not include passwords or private contact details.</small><span class="aa-error" id="${id}-error" data-aa-error="reason" aria-live="polite"></span></div>`;
}
function acknowledge(label,checked=false) {
    const id=`access-${++fieldSequence}`;
    return `<div class="aa-field aa-acknowledge"><label for="${id}"><input id="${id}" type="checkbox" name="acknowledged" ${checked?'checked':''} aria-describedby="${id}-error"><span>${esc(label)}</span></label><span class="aa-error" id="${id}-error" data-aa-error="acknowledged" aria-live="polite"></span></div>`;
}
function accountTime(value) {
    if(!value)return 'Not recorded';
    const stamp=String(value),date=new Date(/(?:Z|[+-]\d{2}:?\d{2})$/.test(stamp)?stamp:stamp.replace(' ','T')+'Z');
    return Number.isNaN(date.getTime())?'Not available':date.toLocaleString('en-PH',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Manila'});
}
function form(body,button,secondary='') {
    const submit=`<button class="primary aa-submit" type="submit">${esc(button)}</button>`;
    return `<form class="aa-form" novalidate>${body}<p class="aa-form-error" role="alert" tabindex="-1"></p><p class="aa-form-status" role="status"></p>${secondary?`<div class="aa-form-actions">${submit}${secondary}</div>`:submit}</form>`;
}
function revealWithin(root) {
    root.querySelectorAll('[data-aa-reveal]').forEach(button => button.addEventListener('click', event => {
        event.stopPropagation();
        const element=root.querySelector(`#${button.dataset.aaReveal}`);
        const visible=element.type==='password';element.type=visible?'text':'password';
        button.setAttribute('aria-pressed',String(visible));
        button.innerHTML=visible?eyeClosed:eye;
        button.setAttribute('aria-label',(visible?'Hide ':'Show ')+element.closest('.aa-field').querySelector('label').textContent.toLowerCase());
    }));
}
function clearErrors(form) {
    form.querySelectorAll('[data-aa-error]').forEach(el=>{el.textContent='';});
    form.querySelectorAll('[aria-invalid]').forEach(el=>el.removeAttribute('aria-invalid'));
    const box=form.querySelector('.aa-form-error');if(box)box.textContent='';
}
function showErrors(form,error) {
    if(!form.isConnected||error?.code==='STALE_RESPONSE')return;
    const errors=error.fields||error.details?.fields||{};let first=null;
    for(const [name,message] of Object.entries(errors)){
        const field=form.elements.namedItem(name);
        const target=[...form.querySelectorAll('[data-aa-error]')].find(el=>el.dataset.aaError===name);
        if(target)target.textContent=message;
        if(field?.setAttribute){field.setAttribute('aria-invalid','true');first??=field;}
    }
    const summary=form.querySelector('.aa-form-error');summary.textContent=error.message||'The request could not be completed. Please try again.';
    focus(form.querySelector('[aria-invalid=true]')||first||summary,true);
}
function required(data,fields) {
    const errors={};
    for(const [key,message] of Object.entries(fields))if(!String(data[key]??'').trim())errors[key]=message;
    return errors;
}
function passwordErrors(data) {
    const errors=required(data,{password:'Enter a password.',confirmation:'Confirm your password.'});
    // The server normalizes before hashing. Do not use HTML maxlength: it counts
    // UTF-16 code units and would reject valid emoji or decomposed characters.
    const password=String(data.password??'').normalize('NFC'),confirmation=String(data.confirmation??'').normalize('NFC');
    const length=Array.from(password).length;
    if(!errors.password&&(length<passwordPolicy.min||length>passwordPolicy.max||password.includes('\0')))errors.password='Use '+passwordHint;
    if(!errors.confirmation&&password!==confirmation)errors.confirmation='The passwords do not match.';
    return errors;
}
function textErrors(data,form) {
    const errors={};
    for(const field of form.querySelectorAll('[data-aa-text-max]')){
        const maximum=Number(field.dataset.aaTextMax),value=String(data[field.name]??'').normalize('NFC').trim();
        data[field.name]=value;
        if(Array.from(value).length>maximum||/[\u0000-\u0008\u000B\u000C\u000E-\u001F\uD800-\uDFFF]/u.test(value))errors[field.name]=`Use a valid value of ${maximum} characters or fewer.`;
    }
    return errors;
}
function lockControls(scope){
    const states=[...scope.querySelectorAll('input,select,textarea,button')].map(el=>[el,el.disabled,el.readOnly]);
    for(const [el]of states){if((el.tagName==='INPUT'&&!['checkbox','radio','file','hidden'].includes(el.type))||el.tagName==='TEXTAREA')el.readOnly=true;else el.disabled=true;}
    return ()=>{for(const [el,disabled,readOnly]of states){el.disabled=disabled;if(readOnly!==undefined)el.readOnly=readOnly;}};
}
function bindForm(form,validate,submit,{scope=form,loading='Saving…',settled=()=>{}}={}) {
    let busy=false;
    form.addEventListener('submit',async event=>{
        event.preventDefault();event.stopPropagation();if(busy||scope.querySelector('form[aria-busy=true]')||form.querySelector('[type=submit]').disabled)return;
        clearErrors(form);const data=Object.fromEntries(new FormData(form));
        const errors={...textErrors(data,form),...(validate(data,form)||{})};
        if(Object.keys(errors).length){showErrors(form,{message:'Complete the highlighted fields.',fields:errors});return;}
        busy=true;const button=form.querySelector('[type=submit]'),label=button.textContent,unlock=lockControls(scope);form.setAttribute('aria-busy','true');button.textContent=loading;
        form.querySelector('.aa-form-status').textContent=loading;
        form.querySelectorAll('.aa-password input').forEach(el=>el.type='password');
        form.querySelectorAll('[data-aa-reveal]').forEach(el=>{el.setAttribute('aria-pressed','false');el.innerHTML=eye;el.setAttribute('aria-label','Show '+el.closest('.aa-field').querySelector('label').textContent.toLowerCase());});
        let failure;
        try{await submit(data,form);}catch(error){failure=error;}finally{busy=false;unlock();button.textContent=label;form.removeAttribute('aria-busy');form.querySelector('.aa-form-status').textContent='';settled();}
        if(failure)showErrors(form,failure);
    });
    const editing=event=>{const name=event.target.name;if(!name||busy)return;event.target.removeAttribute('aria-invalid');for(const message of form.querySelectorAll('[data-aa-error]'))if(message.dataset.aaError===name)message.textContent='';form.querySelector('.aa-form-error').textContent='';};
    form.addEventListener('input',editing);form.addEventListener('change',editing);
    revealWithin(form);
}
function frame(root,title,subtitle,body) {
    root.innerHTML=`<div class="auth aa-auth"><aside class="auth-aside"><div class="wordmark"><span class="emblem">e</span><div><strong>Eclissi</strong><small>CAFE &amp; KITCHEN</small></div></div><div><div class="eyebrow">OPERATIONS, TOGETHER</div><h2>Good service<br>starts here.</h2><p>A focused workspace for the front counter, kitchen and everyone keeping the café running.</p></div><small>EC-IPOMS / Private staff access</small></aside><main class="auth-main"><section class="auth-box" aria-labelledby="aa-page-title"><span class="emblem" aria-hidden="true">e</span><h1 id="aa-page-title" tabindex="-1">${esc(title)}</h1><p class="aa-subtitle">${esc(subtitle)}</p>${body}</section></main></div>`;
    focus(root.querySelector('#aa-page-title'));
}
function action(root,name,fn){root.querySelector(`[data-aa-action="${name}"]`)?.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();if(event.currentTarget.disabled||root.querySelector('form[aria-busy=true]'))return;fn();});}
export function takeAccountLink() {
    const url=new URL(window.location.href);if(!url.searchParams.has('account_link'))return null;
    const token=url.searchParams.get('account_link')||'';url.searchParams.delete('account_link');
    history.replaceState(null,'',url.pathname+(url.search?'?'+url.searchParams.toString():'')+url.hash);
    return token;
}

/** api(path,body) must use the existing JSON/CSRF bridge and return its data value. */
export async function mountAuth(ctx) {
    const root=ctx.root||document.querySelector('#app'),api=ctx.api;
    const active=mounted(root),drafts={login:{},register:{},owner:{},forgot:{}};
    let token=ctx.token??takeAccountLink();
    const suppliedToken=token!==null;
    let mode=suppliedToken?'link':(ctx.mode||'login');
    let options={roles:[],owner_setup_allowed:false,employee_registration_allowed:false};
    const remember=data=>{if(!drafts[mode])return;for(const name of ['full_name','username','email','requested_role','identifier'])if(data[name]!==undefined)drafts[mode][name]=data[name];};
    const switchTo=next=>{const current=root.querySelector('form');if(current)remember(Object.fromEntries(new FormData(current)));token=null;mode=next;render();};
    const formOptions=loading=>({scope:root.querySelector('.auth-box'),loading});
    const render=()=>{
        if(!active())return;
        if(mode==='login'){
            frame(root,'Welcome back.','Sign in with your individual account.',form(input('username','Username',{value:drafts.login.username||'',autocomplete:'username',max:50})+input('password','Password',{type:'password',autocomplete:'current-password'}),'Sign in')+`<div class="auth-links">${options.employee_registration_allowed?'<button type="button" class="quiet" data-aa-action="register">Create employee account</button>':''}<button type="button" class="quiet" data-aa-action="forgot">Forgot your password?</button></div>${options.owner_setup_allowed?'<button class="quiet aa-owner-setup" type="button" data-aa-action="owner">Set up Business Owner account</button>':''}${ctx.state?.terminal&&ctx.onTerminal?'<button class="quiet" type="button" data-aa-action="terminal">Use staff PIN</button>':''}<p class="hint subsection">Use your own account. Keep your password private.</p>`);
            bindForm(root.querySelector('form'),data=>{data.username=data.username.trim();return required(data,{username:'Enter your username.',password:'Enter your password.'});},async data=>{remember(data);const result=await api('/auth/login',data);if(!active())return;token=null;await ctx.onAuthenticated?.(result);},formOptions('Signing in…'));
            if(!options.owner_setup_allowed&&!options.employee_registration_allowed)root.querySelector('.auth-box').insertAdjacentHTML('beforeend','<p class="notice">Account setup is unavailable. Contact the Business Owner or the person who installed the system.</p>');
            action(root,'register',()=>switchTo('register'));action(root,'forgot',()=>{drafts.forgot.identifier??=root.querySelector('[name=username]').value;switchTo('forgot');});action(root,'owner',()=>switchTo('owner'));action(root,'terminal',()=>ctx.onTerminal?.());
        }else if(mode==='register'||mode==='owner'){
            const owner=mode==='owner';
            const available=owner?options.owner_setup_allowed:options.employee_registration_allowed;
            const draft=drafts[mode];
            frame(root,owner?'Create your owner account.':'Join the café team.',owner?'Use the email address configured during installation. We will send a link to verify it.':'Create your account, verify your email, then ask the Business Owner to approve the access you need.',available?form(input('full_name','Full name',{value:draft.full_name||'',autocomplete:'name',textMax:100})+input('username','Username',{value:draft.username||'',autocomplete:'username',max:50,hint:'3–50 characters. Start with a letter.'})+input('email','Email address',{type:'email',value:draft.email||'',autocomplete:'email',max:254})+(owner?'':select('requested_role','Requested role',options.roles,draft.requested_role||'cashier')),'Send verification link')+'<button class="quiet" type="button" data-aa-action="login">Back to sign in</button>':'<p class="notice">'+(owner?'Owner setup is already complete or has not been enabled by the installer.':'A Business Owner must complete setup before employees can register.')+'</p><button class="quiet" type="button" data-aa-action="login">Back to sign in</button>');
            if(available)bindForm(root.querySelector('form'),data=>{
                for(const name of ['full_name','username','email'])data[name]=data[name].trim();
                const errors=required(data,{full_name:'Enter your full name.',username:'Enter a username.',email:'Enter your email address.'});
                if(data.username&&!/^[A-Za-z][A-Za-z0-9_.-]{2,49}$/.test(data.username))errors.username='Use 3–50 letters, numbers, dots, underscores, or hyphens. Start with a letter.';
                if(data.email&&root.querySelector('[name=email]').validity.typeMismatch)errors.email='Enter a valid email address.';
                return errors;
            },async data=>{remember(data);const request={...data,kind:owner?'owner':'employee'};const result=await api('/auth/register',request);if(active())sent(result,()=>api('/auth/register',request),owner?'owner':'register');},formOptions('Sending link…'));
            bindRoleHelp(root.querySelector('[name=requested_role]'));
            action(root,'login',()=>switchTo('login'));
        }else if(mode==='forgot'){
            frame(root,'Reset your password.','Enter your username or verified email. We will email a link that expires in 5 minutes.',form(input('identifier','Username or email address',{value:drafts.forgot.identifier||'',autocomplete:'username',max:254}),'Send reset link')+'<button class="quiet" type="button" data-aa-action="login">Back to sign in</button>');
            bindForm(root.querySelector('form'),data=>{data.identifier=data.identifier.trim();return required(data,{identifier:'Enter your username or email address.'});},async data=>{remember(data);const result=await api('/auth/reset-request',data);if(active())sent(result,()=>api('/auth/reset-request',data),'forgot');},formOptions('Sending link…'));
            action(root,'login',()=>switchTo('login'));
        }
    };
    const sent=(result,resend,returnMode)=>{
        frame(root,'Check your email.',result.message,'<p class="notice">Open the latest link within 5 minutes. Check your spam folder if it has not arrived.</p><p class="aa-feedback" tabindex="-1" role="status"></p><div class="aa-actions"><button type="button" data-aa-action="resend">Resend link</button><button type="button" class="quiet" data-aa-action="edit">'+(returnMode==='forgot'?'Use a different username or email':'Change registration details')+'</button><button type="button" class="quiet" data-aa-action="login">Back to sign in</button></div><p class="aa-hint" data-aa-cooldown aria-live="off"></p>');
        const screen=root.querySelector('.auth-box'),current=()=>active()&&screen.isConnected;
        const button=root.querySelector('[data-aa-action=resend]');let ready=Date.now()+60000,resending=false;
        const cooldown=()=>{if(!current()){clearInterval(timer);return;}const remaining=Math.max(0,Math.ceil((ready-Date.now())/1000));button.disabled=resending||remaining>0;screen.querySelector('[data-aa-cooldown]').textContent=remaining?`You can resend in ${remaining} seconds.`:'';};
        const timer=setInterval(cooldown,1000);cooldown();
        action(root,'resend',async()=>{if(resending)return;resending=true;const unlock=lockControls(screen);screen.setAttribute('aria-busy','true');button.textContent='Sending…';try{const r=await resend();if(current())screen.querySelector('.aa-feedback').textContent=r.message;}catch(error){if(current()&&error.code!=='STALE_RESPONSE')screen.querySelector('.aa-feedback').textContent=error.message;}finally{resending=false;unlock();screen.removeAttribute('aria-busy');ready=Date.now()+60000;button.textContent='Resend link';cooldown();if(current())focus(screen.querySelector('.aa-feedback'));}});
        action(root,'edit',()=>{clearInterval(timer);switchTo(returnMode);});
        action(root,'login',()=>{clearInterval(timer);switchTo('login');});
    };
    const ownerInvitationUnavailable=error=>{
        token=null;frame(root,'Owner invitation unavailable.',error.message,'<p class="notice">Ask an existing Business Owner to send you a new owner invitation. Expired, revoked or replaced invitations cannot be used.</p><button class="primary" type="button" data-aa-action="login">Go to sign in</button>');
        action(root,'login',()=>switchTo('login'));
    };
    const failure=error=>{
        if(!active()||error.code==='STALE_RESPONSE')return;
        if(error.details?.purpose==='owner_invite'){ownerInvitationUnavailable(error);return;}
        token=null;frame(root,'Request a new link.',error.message,'<p class="aa-hint">For an owner invitation, ask an existing Business Owner to send a new invitation.</p><div class="aa-actions"><button class="primary" type="button" data-aa-action="forgot">Reset password</button>'+(options.employee_registration_allowed?'<button class="quiet" type="button" data-aa-action="register">Register again</button>':'')+'<button class="quiet" type="button" data-aa-action="login">Back to sign in</button></div>');
        for(const next of ['forgot','register','login'])action(root,next,()=>switchTo(next));
    };
    const recoverLink=(info,error)=>{
        if(!active())return;token=null;
        if(info.purpose==='owner_invite'){ownerInvitationUnavailable(error);return;}
        if(info.purpose==='email_change'){
            frame(root,'Request a new email link.',error.message,'<p class="notice">Sign in, open My account, then choose Change email address to send another link.</p><button class="primary" type="button" data-aa-action="login">Go to sign in</button>');
            action(root,'login',()=>switchTo('login'));return;
        }
        mode=info.purpose==='password_reset'?'forgot':info.purpose==='owner_setup'?'owner':'register';
        if(mode!=='forgot'){
            for(const name of ['full_name','username','email'])if(info[name])drafts[mode][name]=info[name];
            const role=options.roles.find(item=>item.value===info.requested_role||item.label===info.requested_role);if(role)drafts[mode].requested_role=role.value;
        }
        render();
        const notice=document.createElement('p');notice.className='notice aa-link-recovery';notice.tabIndex=-1;notice.setAttribute('role','alert');
        notice.textContent=error.message+' '+(mode==='forgot'?'Request a new reset link below.':'Your registration details are kept. Send a new verification link below.');
        const form=root.querySelector('form');if(form)form.before(notice);else root.querySelector('.auth-box').append(notice);
        focus(notice,true);
    };
    frame(root,'Opening account access.','Please wait while the sign-in options load.','<p class="aa-loading" role="status">Loading…</p>');
    try{options=await api('/auth/options');if(!active())return;}catch(error){if(!active()||error.code==='STALE_RESPONSE')return;frame(root,'Account access unavailable.',error.message,'<button type="button" class="primary" data-aa-action="retry">Try again</button>');action(root,'retry',()=>mountAuth({...ctx,token}));return;}
    if(mode!=='link'){render();return;}
    frame(root,'Checking your link.','This will only check the link. You will confirm the change below.','<p role="status">Please wait…</p>');
    try{
        const info=await api('/auth/link-info',{token});if(!active())return;const reset=info.purpose==='password_reset';
        const complete=async data=>{try{return await api('/auth/link-complete',{token,...data},{deferLogout:true});}catch(error){if(error.code==='INVALID_LINK'){recoverLink(info,error);return null;}throw error;}};
        if(info.purpose==='owner_invite'){
            const existing=Boolean(info.existing_account);
            const identity=`<dl class="aa-identity aa-invitation-identity"><div><dt>Invited email</dt><dd>${esc(info.email)}</dd></div><div><dt>Invited by</dt><dd>${esc(info.invited_by||'A Business Owner')}</dd></div><div><dt>Link expires</dt><dd>${esc(accountTime(info.expires_at))}</dd></div>${existing?`<div><dt>Your account</dt><dd>${esc(info.full_name)} · ${esc(info.username)}</dd></div>`:''}</dl>`;
            const fields=existing?input('current_password','Current password',{type:'password',autocomplete:'current-password',hint:'Use the password for the account shown above. Your password will stay the same.'}):input('full_name','Full name',{value:info.full_name||'',autocomplete:'name',textMax:100})+input('username','Username',{value:info.username||'',autocomplete:'username',max:50,hint:'3–50 characters. Start with a letter.'})+input('password','Password',{type:'password',autocomplete:'new-password',hint:passwordHint})+input('confirmation','Confirm password',{type:'password',autocomplete:'new-password'});
            frame(root,existing?'Accept owner access.':'Create your owner account.',existing?'This invitation updates your existing account. Your account history stays with you.':'Create an account for the email address invited by an existing Business Owner.',identity+`<p class="notice aa-owner-warning">Business Owners can manage staff access, sales, payments, inventory, reports and security settings.</p>`+form(fields+acknowledge('I understand that this grants full Business Owner access.'),existing?'Accept Business Owner access':'Create owner account')+'<button type="button" class="quiet" data-aa-action="login">Cancel and sign in</button>');
            bindForm(root.querySelector('form'),data=>{
                const errors=existing?required(data,{current_password:'Enter your current password.'}):passwordErrors(data);
                if(!existing){data.full_name=data.full_name.trim();data.username=data.username.trim();Object.assign(errors,required(data,{full_name:'Enter your full name.',username:'Enter a username.'}));if(data.username&&!/^[A-Za-z][A-Za-z0-9_.-]{2,49}$/.test(data.username))errors.username='Use 3–50 letters, numbers, dots, underscores, or hyphens. Start with a letter.';}
                if(data.acknowledged!=='on')errors.acknowledged='Confirm that you understand the access being granted.';
                return errors;
            },async data=>{
                const values=existing?{current_password:data.current_password}:{full_name:data.full_name,username:data.username,password:data.password,confirmation:data.confirmation};
                const result=await complete(values);if(!result||!active())return;token=null;options.owner_setup_allowed=false;options.employee_registration_allowed=true;
                frame(root,'Owner access is ready.',result.message||'Sign in with your account to use Business Owner access.','<button class="primary" type="button" data-aa-action="login">Go to sign in</button>');action(root,'login',()=>switchTo('login'));
            },formOptions(existing?'Accepting owner access…':'Creating owner account…'));
            action(root,'login',()=>switchTo('login'));return;
        }
        if(info.purpose==='email_change'){
            frame(root,'Confirm your email address.',info.new_email,form('<p class="aa-hint">This address will receive future account and password recovery emails. Your other sessions will be signed out.</p>','Confirm email change')+'<button type="button" class="quiet" data-aa-action="login">Cancel and sign in</button>');
            bindForm(root.querySelector('form'),()=>({}),async()=>{const result=await complete({});if(!result||!active())return;token=null;frame(root,'Email address updated.',result.message,'<button class="primary" type="button" data-aa-action="login">Go to sign in</button>');action(root,'login',()=>switchTo('login'));},formOptions('Confirming email…'));
            action(root,'login',()=>switchTo('login'));return;
        }
        frame(root,reset?'Choose a new password.':'Finish your registration.',reset?'Your other sessions will be signed out when the password is reset.':`${info.full_name} · ${info.username} · ${roleLabel(options.roles,info.requested_role)}`,form((reset?'':`<p class="aa-hint">${esc(info.email)}</p>`)+input('password','Password',{type:'password',autocomplete:'new-password',hint:passwordHint})+input('confirmation','Confirm password',{type:'password',autocomplete:'new-password'}),reset?'Reset password':'Verify email and create account')+'<button type="button" class="quiet" data-aa-action="login">Back to sign in</button>');
        bindForm(root.querySelector('form'),passwordErrors,async data=>{
            const result=await complete(data);if(!result||!active())return;token=null;
            if(info.purpose==='owner_setup'){options.owner_setup_allowed=false;options.employee_registration_allowed=true;}
            frame(root,result.awaiting_approval?'Waiting for approval.':'You’re all set.',result.message,'<button class="primary" type="button" data-aa-action="login">Go to sign in</button>');action(root,'login',()=>switchTo('login'));
        },formOptions(reset?'Resetting password…':'Creating account…'));
        action(root,'login',()=>switchTo('login'));
    }catch(error){failure(error);}
}

export async function mountAccount(ctx) {
    const root=ctx.root||document.querySelector('#content'),api=ctx.api;
    const active=mounted(root);
    const result=await api('/account/profile'),u=result.user,c=result.contacts;
    if(!active())return;
    const security=(title,description,body)=>`<details class="card aa-section aa-security-section"><summary><span><strong>${esc(title)}</strong><small>${esc(description)}</small></span></summary><div class="aa-security-body">${body}</div></details>`;
    root.innerHTML=`<div class="page-title"><div><h1 tabindex="-1">My account</h1><p>Manage your contact details and sign-in.</p></div></div>
        <div class="aa-account-grid"><section class="card aa-section"><h2>Personal information</h2><dl class="aa-identity"><div><dt>Username</dt><dd>${esc(u.username)}</dd></div><div><dt>Email</dt><dd>${esc(u.email)}</dd></div><div><dt>Role</dt><dd>${esc(u.profile_label)}</dd></div></dl>
        <div data-aa-profile>${form(`<div class="aa-form-grid">${input('full_name','Full name',{value:u.full_name,autocomplete:'name',textMax:100})}${input('phone','Contact number (optional)',{type:'tel',value:c.phone,autocomplete:'tel',textMax:30})}</div><fieldset class="aa-emergency"><legend>Emergency contact <span>Optional</span></legend><p class="aa-hint">A family member or another trusted contact. Visible only to you and Business Owners.</p><div class="aa-form-grid">${input('emergency_name','Contact name',{value:c.emergency_name,textMax:100})}${input('emergency_relationship','Relationship',{value:c.emergency_relationship,textMax:60,hint:'For example, sibling or partner.'})}</div>${input('emergency_phone','Emergency contact number',{type:'tel',value:c.emergency_phone,textMax:30})}</fieldset>`,'Save details')}</div><div class="aa-profile-review" data-aa-profile-review hidden><p data-aa-profile-review-message tabindex="-1" role="status"></p><button type="button" data-aa-profile-refresh>Review latest details</button></div><p class="aa-feedback" data-aa-profile-result tabindex="-1" role="status"></p></section>
        <div class="aa-account-stack"><div class="aa-security-heading"><h2>Sign-in & security</h2><p class="aa-hint">Open the setting you want to change.</p></div>
        ${security('Change password','Update the password for your account.',`<p class="aa-hint">Changing your password signs you out of all devices.</p><div data-aa-password>${form(input('current_password','Current password',{type:'password',autocomplete:'current-password'})+input('password','New password',{type:'password',autocomplete:'new-password',hint:passwordHint})+input('confirmation','Confirm password',{type:'password',autocomplete:'new-password'}),'Change password')}</div>`)}
        ${['cashier','lead','kitchen'].includes(u.role)?security('Personal POS PIN','Set a six-digit PIN for an enrolled café terminal.',`<p class="aa-hint">Your password confirms PIN changes. Avoid repeated digits and simple sequences.</p><div data-aa-pin>${form(input('current_password','Current password',{type:'password',autocomplete:'current-password'})+input('pin','New six-digit PIN',{type:'password',autocomplete:'new-password',mode:'numeric',max:6})+input('confirmation','Confirm PIN',{type:'password',autocomplete:'new-password',mode:'numeric',max:6}),'Save PIN')}</div><p class="aa-feedback" data-aa-pin-result tabindex="-1" role="status"></p>`):''}
        ${security('Change email address','Use a different email for account messages and recovery.',`<p class="aa-hint">Confirm your password, then open the link sent to your new email within 5 minutes. Your current email will be notified.</p><div data-aa-email>${form(input('current_password','Current password',{type:'password',autocomplete:'current-password'})+input('new_email','New email address',{type:'email',autocomplete:'email',max:254}),'Send confirmation link')}</div><p class="aa-feedback" data-aa-email-result tabindex="-1" role="status"></p>`)}</div></div>`;
    focus(root.querySelector('h1'));
    const profileForm=root.querySelector('[data-aa-profile] form'),profileFeedback=root.querySelector('[data-aa-profile-result]'),review=root.querySelector('[data-aa-profile-review]');
    const profileNames=['full_name','phone','emergency_name','emergency_relationship','emergency_phone'];
    const valuesOf=record=>Object.fromEntries(profileNames.map(name=>[name,String(name==='full_name'?record.user.full_name:record.contacts[name]??'')]));
    let version=result.version,baseline=valuesOf(result),needsRefresh=false;
    const removeReview=name=>{
        const field=profileForm.elements.namedItem(name),note=profileForm.querySelector(`[data-aa-remote="${name}"]`);if(!note)return;
        field.setAttribute('aria-describedby',field.getAttribute('aria-describedby').split(' ').filter(id=>id!==note.id).join(' '));note.remove();
    };
    const resetReview=()=>{needsRefresh=false;review.hidden=true;for(const name of profileNames)removeReview(name);};
    bindForm(profileForm,data=>{
        const errors=required(data,{full_name:'Enter your full name.'});
        for(const name of ['phone','emergency_phone']){const value=data[name].trim(),digits=value.replace(/\D/g,'');if(value&&(!/^\+?[0-9 ()-]+$/.test(value)||digits.length<7||digits.length>15))errors[name]='Use 7–15 digits, with an optional + prefix.';}
        return errors;
    },async data=>{
        let saved;
        try{saved=await api('/account/profile',{...data,version});}
        catch(error){
            if(active()&&error.code==='STALE_RECORD'){needsRefresh=true;review.hidden=false;review.querySelector('[data-aa-profile-refresh]').hidden=false;review.querySelector('[data-aa-profile-review-message]').textContent='Your details changed in another session. Review the latest details before saving. Your entries are kept.';}
            throw error;
        }
        if(!active())return;version=saved.version;baseline=valuesOf(saved);resetReview();
        for(const name of profileNames)profileForm.elements.namedItem(name).value=baseline[name];
        profileFeedback.textContent=saved.message;focus(profileFeedback,true);
        try{await ctx.onUpdated?.(saved.user);}catch{if(active())profileFeedback.textContent='Your details are saved. Refresh the page to update your name in the navigation.';}
    },{scope:root,loading:'Saving details…',settled:()=>{profileForm.querySelector('[type=submit]').disabled=needsRefresh;}});
    root.querySelector('[data-aa-profile-refresh]').addEventListener('click',async event=>{
        if(event.currentTarget.disabled||root.querySelector('form[aria-busy=true]'))return;
        const draft=Object.fromEntries(new FormData(profileForm)),button=event.currentTarget,unlock=lockControls(root),message=review.querySelector('[data-aa-profile-review-message]');
        profileForm.setAttribute('aria-busy','true');button.textContent='Loading latest details…';message.textContent='Loading latest details. Your entries are kept.';
        try{
            const fresh=await api('/account/profile');if(!active())return;
            const latest=valuesOf(fresh);let firstConflict=null;
            for(const name of profileNames){
                const field=profileForm.elements.namedItem(name),edited=String(draft[name]).trim()!==baseline[name].trim();removeReview(name);
                if(!edited)field.value=latest[name];
                else if(latest[name]!==baseline[name]&&String(draft[name]).trim()!==latest[name].trim()){
                    const note=document.createElement('div');note.className='aa-remote-value';note.dataset.aaRemote=name;note.id=field.id+'-current';
                    note.innerHTML=`<p>Currently saved: <strong>${esc(latest[name]||'Not provided')}</strong>. Your entry is kept.</p><button type="button" class="quiet" data-aa-use-saved="${name}">Use saved value</button>`;
                    field.closest('.aa-field').append(note);field.setAttribute('aria-describedby',field.getAttribute('aria-describedby')+' '+note.id);firstConflict??=field;
                }
            }
            version=fresh.version;baseline=latest;needsRefresh=false;clearErrors(profileForm);button.hidden=true;
            message.textContent=firstConflict?'Latest details loaded. Review the saved values beside your changes, then save.':'Latest details loaded. Your unsaved edits are kept. Review them, then save.';
            focus(firstConflict||message,true);
        }catch(error){if(active()&&error.code!=='STALE_RESPONSE'){message.textContent=error.message;focus(message,true);}}
        finally{unlock();profileForm.removeAttribute('aria-busy');button.textContent='Review latest details';profileForm.querySelector('[type=submit]').disabled=needsRefresh;}
    });
    profileForm.addEventListener('click',event=>{
        const button=event.target.closest('[data-aa-use-saved]');if(!button||button.disabled)return;const name=button.dataset.aaUseSaved;
        const field=profileForm.elements.namedItem(name);field.value=baseline[name];removeReview(name);field.dispatchEvent(new Event('input',{bubbles:true}));focus(field,true);
    });
    profileForm.addEventListener('input',event=>{if(profileNames.includes(event.target.name)&&event.target.value.trim()===baseline[event.target.name].trim())removeReview(event.target.name);});
    bindForm(root.querySelector('[data-aa-password] form'),data=>({...required(data,{current_password:'Enter your current password.'}),...passwordErrors(data)}),async data=>{const saved=await api('/account/password',data,{deferLogout:true});if(!active()&&!saved.logout)return;ctx.toast?.(saved.message);await ctx.onSignedOut?.(saved.message);},{scope:root,loading:'Changing password…'});
    const pin=root.querySelector('[data-aa-pin] form');if(pin)bindForm(pin,data=>{
        const errors=required(data,{current_password:'Enter your current password.',pin:'Enter a six-digit PIN.',confirmation:'Confirm your PIN.'});
        if(!errors.pin&&!/^\d{6}$/.test(data.pin))errors.pin='Use exactly six digits.';
        if(!errors.pin&&!errors.confirmation&&data.pin!==data.confirmation)errors.confirmation='The PINs do not match.';return errors;
    },async(data,form)=>{const saved=await api('/account/pin',data);if(!active())return;form.reset();const feedback=root.querySelector('[data-aa-pin-result]');feedback.textContent=saved.message;focus(feedback,true);},{scope:root,loading:'Saving PIN…'});
    bindForm(root.querySelector('[data-aa-email] form'),data=>{
        const errors=required(data,{current_password:'Enter your current password.',new_email:'Enter your new email address.'});
        if(data.new_email&&root.querySelector('[name=new_email]').validity.typeMismatch)errors.new_email='Enter a valid email address.';return errors;
    },async(data,form)=>{const sent=await api('/account/email',data);if(!active())return;form.querySelector('[name=current_password]').value='';const feedback=root.querySelector('[data-aa-email-result]');feedback.textContent=sent.message;focus(feedback,true);},{scope:root,loading:'Sending link…'});
    for(const name of ['profile','pin','email']){
        const section=root.querySelector(`[data-aa-${name}]`),feedback=root.querySelector(`[data-aa-${name}-result]`);if(!section||!feedback)continue;
        for(const event of ['input','change','submit'])section.querySelector('form').addEventListener(event,()=>{feedback.textContent='';});
    }
}

function ownerAccessPanel(ctx) {
    const {root,scope,api}=ctx,active=()=>ctx.active()&&root.isConnected;
    let data=null,loading=false,unavailable=false,editing=null,inviteOpen=false,feedback='',feedbackError=false,cooldownTimer=null;
    const inviteDraft={email:'',reason:'',acknowledged:''},actionDrafts=new Map(),cooldowns=new Map();
    const busy=()=>loading||Boolean(scope.querySelector('form[aria-busy=true]'));
    const invitationLabels={pending:'Awaiting acceptance',accepted:'Accepted',revoked:'Revoked',superseded:'Replaced by a newer link',expired:'Expired',invalidated:'No longer valid'};
    const ownerRoles=()=>data?.roles?.filter(role=>role.value!=='owner')||[];
    const editorKey=()=>editing?`${editing.kind}:${editing.id}:${editing.operation||''}`:'';
    const draftValues=form=>Object.fromEntries([...form.elements].filter(field=>field.name).map(field=>[field.name,field.type==='checkbox'?(field.checked?'on':''):field.value]));
    const remember=()=>{
        const invitation=root.querySelector('[data-aa-owner-invite] form');if(invitation)Object.assign(inviteDraft,draftValues(invitation));
        const disclosure=root.querySelector('[data-aa-owner-invite]');if(disclosure)inviteOpen=disclosure.open;
        const editor=root.querySelector('[data-aa-owner-editor] form');if(editor&&editing)actionDrafts.set(editorKey(),draftValues(editor));
    };
    const target=()=>editing?(editing.kind==='access'?data.items:data.invitations).find(item=>Number(item.id)===editing.id):null;
    const allowed=()=>{const item=target();return Boolean(item&&(editing.kind==='resend'?['pending','expired','revoked','superseded','invalidated'].includes(item.status):editing.kind==='revoke'?item.can_revoke:editing.operation==='demote'?item.can_demote:item.can_deactivate));};
    const updateInviteButton=()=>{
        const form=root.querySelector('[data-aa-owner-invite] form');if(!form)return;
        const email=form.elements.namedItem('email').value.trim().toLowerCase(),remaining=Math.max(0,Math.ceil(((cooldowns.get(email)||0)-Date.now())/1000));
        form.querySelector('[type=submit]').disabled=unavailable||remaining>0;
        root.querySelector('[data-aa-owner-cooldown]').textContent=remaining?`A link was just sent to this address. You can send a replacement in ${remaining} seconds.`:'';
        root.querySelectorAll('[data-aa-owner-resend]').forEach(button=>{const item=data.invitations.find(item=>Number(item.id)===Number(button.dataset.aaOwnerResend)),wait=Math.max(0,Math.ceil(((cooldowns.get(item.email.toLowerCase())||0)-Date.now())/1000));button.disabled=unavailable||wait>0;button.textContent=wait?`New link in ${wait}s`:item.status==='pending'?'Send a new link':'Invite again';});
    };
    const startCooldown=()=>{
        if(cooldownTimer!==null)return;
        cooldownTimer=setInterval(()=>{if(!active()||![...cooldowns.values()].some(until=>until>Date.now())){clearInterval(cooldownTimer);cooldownTimer=null;}if(active()&&!busy())updateInviteButton();},1000);
    };
    const send=async(path,values,change)=>{
        try{return await api(path,values,{deferLogout:Boolean(ctx.onSignedOut)});}
        catch(error){
            if(!active()||error.code==='STALE_RESPONSE')throw error;
            if(error.code==='REAUTH_REQUIRED'||error.status===428){const ok=await (ctx.reauthenticate?ctx.reauthenticate():promptReauthentication({api}));throw new Error(ok?`Password confirmed. Review the ${change}, then submit again.`:'Password confirmation cancelled. No owner access change was saved.');}
            if(editing&&['STALE_RECORD','LAST_OWNER','OWNER_STATE','INVITATION_STATE'].includes(error.code)){
                editing.reviewRequired=true;
                const review=root.querySelector('[data-aa-owner-review]');if(review){review.hidden=false;review.querySelector('p').textContent='Owner access changed. Load the latest details before trying again. Your entries are kept.';}
            }
            throw error;
        }
    };
    const editorMarkup=()=>{
        if(!editing)return '';
        const item=target();if(!item)return `<section class="card aa-section aa-owner-editor" data-aa-owner-editor><h3 tabindex="-1">This record is no longer in the current list.</h3><p>Your earlier entries are kept for this page. Refresh owner access or close this change.</p><button type="button" data-aa-owner-cancel>Close change</button></section>`;
        const draft=actionDrafts.get(editorKey())||{},revoke=editing.kind==='revoke',resend=editing.kind==='resend',demote=editing.operation==='demote',self=editing.kind==='access'&&Number(item.id)===Number(data.current_staff_id),name=revoke||resend?item.email:item.full_name;
        const title=resend?`Send a new owner invitation to ${name}`:revoke?`Revoke invitation to ${name}`:demote?`Change ${name} to an employee`:`Deactivate ${name}’s account`;
        const consequence=resend?'This sends a new five-minute link and replaces any earlier invitation to this email. Accepting grants full access to staff, sales, payments, inventory, reports and security settings.':revoke?'The emailed link will stop working. The invitation stays in the activity history.':demote?(item.status==='inactive'?'This removes Business Owner access. The account stays inactive.':'This removes Business Owner access and ends current sign-in sessions. The selected employee role will apply on the next sign-in.'):'This ends current sign-in sessions and prevents the account from signing in. Its orders and activity history are kept.';
        const warning=self?'<p class="notice aa-owner-warning">You are changing your own account. You will be signed out and lose Business Owner access.</p>':'';
        const choices=demote?select('role','Employee role',[{value:'',label:'Choose an employee role'},...ownerRoles()],draft.role||''):'';
        return `<section class="card aa-section aa-owner-editor" data-aa-owner-editor><h3 tabindex="-1">${esc(title)}</h3><p class="aa-hint">${esc(consequence)}</p>${warning}${!allowed()?'<p class="notice">This action is no longer available for the current account or invitation. Close this change and review the latest status.</p>':''}${form(choices+reasonInput(draft.reason||'')+acknowledge(resend?'I trust this person with full Business Owner access.':revoke?'I understand that this invitation will no longer work.':`I understand that ${self?'my account':name} will lose Business Owner access.`,draft.acknowledged==='on'),resend?'Send replacement invitation':revoke?'Revoke invitation':demote?'Change to employee':'Deactivate account')}<div class="aa-profile-review" data-aa-owner-review ${editing.reviewRequired?'':'hidden'}><p>Owner access changed. Load the latest details before trying again. Your entries are kept.</p><button type="button" data-aa-owner-reload>Load latest details</button></div><button type="button" class="quiet" data-aa-owner-cancel>Close change</button></section>`;
    };
    const render=()=>{
        if(!active())return;
        if(!data){root.innerHTML=`<section class="card aa-section"><h2 tabindex="-1">Business Owners</h2><p role="${unavailable?'alert':'status'}">${esc(feedback||'Loading owner access…')}</p>${unavailable?'<button type="button" data-aa-owner-reload>Try again</button>':''}</section>`;return;}
        const owners=data.items.filter(item=>Number(item.is_owner)===1),former=data.items.filter(item=>Number(item.is_owner)!==1),pending=data.invitations.filter(item=>item.status==='pending'),history=data.invitations.filter(item=>item.status!=='pending');
        const ownerCard=item=>{
            const current=Number(item.id)===Number(data.current_staff_id),isOwner=Number(item.is_owner)===1,protectedOwner=isOwner&&item.usable&&Number(data.active_owner_count)<=1;
            return `<section class="card aa-section aa-owner-record" data-aa-owner="${Number(item.id)}" aria-labelledby="aa-owner-title-${Number(item.id)}"><div class="aa-staff-head"><div><h3 tabindex="-1" id="aa-owner-title-${Number(item.id)}">${esc(item.full_name)}${current?' <span class="aa-you">You</span>':''}</h3></div><span class="badge ${item.status==='active'?'active':'inactive'}">${isOwner?(item.status==='active'?'Active owner':'Inactive owner'):'Former owner'}</span></div>${recordIdentity(item)}<p class="aa-current-role"><span>${isOwner?'Account access':'Current employee role'}</span><strong>${isOwner?'Business Owner':esc(item.profile_label||roleLabel(ownerRoles(),item.role))}</strong></p><p class="aa-hint aa-access-note">${isOwner?(item.status==='active'?'Full access to this café’s operations and account settings.':'Owner designation retained. Sign-in is disabled.'):(item.status==='active'?'Employee account is active.':'Employee account is inactive.')}</p>${protectedOwner?'<p class="notice aa-owner-protected">This is the last active, verified Business Owner. Another owner must accept an invitation before this account can be changed.</p>':''}${isOwner&&!item.usable&&item.status==='active'?'<p class="notice">This account does not currently meet the verified sign-in requirements.</p>':''}${item.can_demote||item.can_deactivate?`<div class="aa-actions aa-owner-actions">${item.can_demote?`<button type="button" data-aa-owner-change="${Number(item.id)}" data-aa-owner-operation="demote" ${unavailable?'disabled':''}>Change to employee</button>`:''}${item.can_deactivate?`<button type="button" class="quiet aa-danger-action" data-aa-owner-change="${Number(item.id)}" data-aa-owner-operation="deactivate" ${unavailable?'disabled':''}>Deactivate account</button>`:''}</div>`:!isOwner?'<p class="aa-hint aa-owner-actions">Employee access can be managed in the Employees section.</p>':''}${editing?.kind==='access'&&editing.id===Number(item.id)?editorMarkup():''}</section>`;
        };
        const invitationRow=item=>`<li data-aa-owner-invitation="${Number(item.id)}"><div><div class="aa-invitation-head"><strong>${esc(item.email)}</strong><span class="badge ${item.status==='pending'?'pending':item.status==='accepted'?'active':'inactive'}">${esc(invitationLabels[item.status]||'Status unavailable')}</span></div><dl class="aa-invitation-meta"><div><dt>Invited by</dt><dd>${esc(item.invited_by_name||'a Business Owner')}</dd></div><div><dt>Requested</dt><dd>${esc(accountTime(item.created_at))}</dd></div><div><dt>${item.status==='pending'?'Link expires':'Link expiry'}</dt><dd>${esc(accountTime(item.expires_at))}</dd></div></dl></div><div class="aa-actions">${['pending','expired','revoked','superseded','invalidated'].includes(item.status)?`<button type="button" data-aa-owner-resend="${Number(item.id)}" ${unavailable?'disabled':''}>${item.status==='pending'?'Send a new link':'Invite again'}</button>`:''}${item.can_revoke?`<button type="button" class="quiet aa-danger-action" data-aa-owner-revoke="${Number(item.id)}" ${unavailable?'disabled':''}>Revoke invitation</button>`:''}</div>${editing?.kind!=='access'&&editing?.id===Number(item.id)?editorMarkup():''}</li>`;
        root.innerHTML=`<div class="aa-owner-heading"><div><h2 tabindex="-1">Business Owners</h2><p class="aa-hint">${Number(data.active_owner_count)} active, verified owner${Number(data.active_owner_count)===1?'':'s'}. At least one must remain.</p></div><button type="button" class="primary" data-aa-owner-open-invite ${unavailable?'disabled':''}>Invite owner</button></div><p class="notice aa-owner-warning">Business Owners have full access to staff, sales, payments, inventory, reports and security settings. Employee roles are managed separately.</p><p class="aa-hint">Owner access changes appear in the Staff activity report, visible to Business Owners.</p><p class="aa-feedback ${feedbackError?'aa-feedback-error':''}" data-aa-owner-result tabindex="-1" role="status">${esc(feedback)}</p>${unavailable?'<p class="notice">Refresh owner access before making another change.</p><button type="button" data-aa-owner-reload>Refresh owner access</button>':''}<details class="card aa-security-section aa-owner-invite" data-aa-owner-invite ${inviteOpen?'open':''}><summary><span><strong>Invite a Business Owner</strong><small>Send a five-minute link to a trusted person’s email.</small></span></summary><div class="aa-security-body"><p class="aa-hint">An existing employee keeps their account and confirms their current password. A new person creates their account from the link. A replacement invitation cancels the previous link to that email.</p>${form(input('email','Owner’s email address',{type:'email',value:inviteDraft.email,autocomplete:'email',max:254})+reasonInput(inviteDraft.reason)+acknowledge('I trust this person with full Business Owner access.',inviteDraft.acknowledged==='on'),'Send owner invitation')}<p class="aa-hint" data-aa-owner-cooldown role="status" aria-live="off"></p></div></details><div class="aa-owner-list">${owners.map(ownerCard).join('')||'<p class="notice">No current Business Owner accounts were returned. Refresh the list before continuing.</p>'}</div>${former.length?`<details class="aa-owner-history" ${editing?.kind==='access'&&former.some(item=>Number(item.id)===editing.id)?'open':''}><summary>Former owners (${former.length})</summary><div class="aa-owner-list">${former.map(ownerCard).join('')}</div></details>`:''}<section class="card aa-section aa-owner-invitations"><h3>Pending invitations</h3>${pending.length?`<ul class="aa-invitation-list">${pending.map(invitationRow).join('')}</ul>`:'<p class="aa-hint">No invitations are waiting for acceptance.</p>'}${history.length?`<details class="aa-owner-history" ${editing?.kind!=='access'&&history.some(item=>Number(item.id)===editing?.id)?'open':''}><summary>Invitation history (${history.length})</summary><ul class="aa-invitation-list">${history.map(invitationRow).join('')}</ul></details>`:''}</section>${data.limits?.items_truncated||data.limits?.invitations_truncated?`<p class="aa-hint">Showing ${data.items.length} of ${Number(data.limits.items_total)||data.items.length} current and former owner accounts, and ${data.invitations.length} of ${Number(data.limits.invitations_total)||data.invitations.length} invitations. Recent records appear first within each group. Full change history remains in the Staff activity report.</p>`:''}${editing&&!target()?editorMarkup():''}`;
        const inviteForm=root.querySelector('[data-aa-owner-invite] form');inviteForm.setAttribute('aria-label','Invite a Business Owner');
        bindForm(inviteForm,values=>{
            values.email=values.email.trim();values.reason=values.reason.trim();
            const errors=required(values,{email:'Enter the owner’s email address.',reason:'Explain why this person needs owner access.'});
            if(values.email&&inviteForm.elements.namedItem('email').validity.typeMismatch)errors.email='Enter a valid email address.';
            if(values.acknowledged!=='on')errors.acknowledged='Confirm that this person should have full Business Owner access.';
            return errors;
        },async values=>{
            remember();const saved=await send('/owners/invite',{email:values.email,reason:values.reason},'owner invitation');if(!active())return;
            cooldowns.set(values.email.toLowerCase(),Date.now()+Math.max(60,Number(saved.resend_after_seconds)||60)*1000);startCooldown();
            Object.assign(inviteDraft,{email:'',reason:'',acknowledged:''});inviteForm.reset();for(const name of ['email','reason'])inviteForm.elements.namedItem(name).value='';inviteForm.elements.namedItem('acknowledged').checked=false;
            await refresh({message:saved.message||'Owner invitation sent. The link expires in 5 minutes.',afterSave:true});
        },{scope,loading:'Sending invitation…',settled:updateInviteButton});
        inviteForm.addEventListener('input',()=>{if(!busy()){feedback='';root.querySelector('[data-aa-owner-result]').textContent='';updateInviteButton();}});
        updateInviteButton();
        const editor=root.querySelector('[data-aa-owner-editor] form');if(editor&&editing){
            editor.setAttribute('aria-label',root.querySelector('[data-aa-owner-editor] h3').textContent);bindRoleHelp(editor.querySelector('[name=role]'));
            const updateEditor=()=>{editor.querySelector('[type=submit]').disabled=unavailable||Boolean(editing?.reviewRequired)||!allowed();};
            bindForm(editor,values=>{
                values.reason=values.reason.trim();const errors=required(values,{reason:'Enter a reason for this change.'});
                if(editing.operation==='demote'&&!ownerRoles().some(role=>role.value===values.role))errors.role='Choose an employee role.';
                if(values.acknowledged!=='on')errors.acknowledged='Confirm that you understand this change.';
                return errors;
            },async values=>{
                remember();const revoke=editing.kind==='revoke',resend=editing.kind==='resend',item=target(),payload=resend?{email:item.email,reason:values.reason}:{id:editing.id,version:editing.version,reason:values.reason};
                if(!revoke&&!resend){payload.operation=editing.operation;if(editing.operation==='demote')payload.role=values.role;}
                if(resend&&(cooldowns.get(item.email.toLowerCase())||0)>Date.now())throw new Error('A replacement link was just sent. Wait one minute before sending another.');
                const saved=await send(resend?'/owners/invite':revoke?'/owners/invitations/revoke':'/owners/access',payload,resend?'replacement owner invitation':revoke?'invitation revocation':editing.operation==='demote'?'change to employee access':'account deactivation');
                if(saved.logout){ctx.onSignedOut?.(saved.message);return;}
                if(!active())return;if(saved.user)ctx.onUserUpdated?.(saved.user);if(resend){cooldowns.set(item.email.toLowerCase(),Date.now()+Math.max(60,Number(saved.resend_after_seconds)||60)*1000);startCooldown();}actionDrafts.delete(editorKey());editing=null;
                await refresh({message:saved.message||'Owner access updated.',afterSave:true});
            },{scope,loading:'Updating owner access…',settled:updateEditor});updateEditor();
        }
    };
    const refresh=async({message='',afterSave=false}={})=>{
        if(loading||!active())return;remember();loading=true;const unlock=lockControls(scope);root.setAttribute('aria-busy','true');
        try{
            const fresh=await api('/owners');if(!active())return;data=fresh;unavailable=false;
            if(editing){const current=target();if(current)editing.version=Number(current.record_version);editing.reviewRequired=false;const draft=actionDrafts.get(editorKey());if(draft)draft.acknowledged='';}
            feedback=message||(editing?'Latest details loaded. Review the status and confirm the change again.':'Owner access refreshed.');feedbackError=false;render();
            if(message||editing)focus(root.querySelector('[data-aa-owner-result]'),true);
        }catch(error){
            if(!active()||error.code==='STALE_RESPONSE')return;unavailable=true;feedback=(afterSave?'The change was saved, but the owner list could not be refreshed. ':'')+(error.message||'Owner access could not be loaded.');feedbackError=true;render();focus(root.querySelector('[data-aa-owner-result]')||root.querySelector('[role=alert]'),true);
        }finally{loading=false;root.removeAttribute('aria-busy');unlock();if(active())updateInviteButton();}
    };
    root.addEventListener('click',async event=>{
        const button=event.target.closest('button');if(!button||!active()||button.disabled||busy())return;
        if(!['aaOwnerOpenInvite','aaOwnerChange','aaOwnerRevoke','aaOwnerResend','aaOwnerCancel','aaOwnerReload'].some(name=>name in button.dataset))return;
        event.preventDefault();event.stopPropagation();remember();
        if('aaOwnerOpenInvite'in button.dataset){inviteOpen=true;root.querySelector('[data-aa-owner-invite]').open=true;focus(root.querySelector('[data-aa-owner-invite] [name=email]'),true);return;}
        if('aaOwnerReload'in button.dataset){await refresh();return;}
        if('aaOwnerCancel'in button.dataset){const previous=editing;editing=null;render();focus(root.querySelector(previous?.kind==='resend'?`[data-aa-owner-resend="${previous.id}"]`:previous?.kind==='revoke'?`[data-aa-owner-revoke="${previous.id}"]`:`[data-aa-owner-change="${previous?.id}"]`)||root.querySelector('h2'),true);return;}
        const revoke='aaOwnerRevoke'in button.dataset,resend='aaOwnerResend'in button.dataset,id=Number(resend?button.dataset.aaOwnerResend:revoke?button.dataset.aaOwnerRevoke:button.dataset.aaOwnerChange),item=(revoke||resend?data.invitations:data.items).find(item=>Number(item.id)===id);
        if(!item)return;editing={kind:resend?'resend':revoke?'revoke':'access',id,operation:revoke||resend?undefined:button.dataset.aaOwnerOperation,version:Number(item.record_version),reviewRequired:false};render();focus(root.querySelector('[data-aa-owner-editor] h3'),true);
    });
    render();
    return {refresh,load:()=>data?Promise.resolve():refresh()};
}

export async function mountStaff(ctx) {
    const root=ctx.root||document.querySelector('#content'),api=ctx.api;
    const active=mounted(root);
    const data=await api('/staff/access');
    if(!active())return;
    data.roles=data.roles.filter(role=>role.value!=='owner');
    let view=data.users.some(u=>u.status==='pending')?'pending':'active',query='',refreshing=false,section='employees';
    const drafts=new Map(),expandedContacts=new Set();
    const statusLabels={pending:'Awaiting approval',active:'Active',inactive:'Inactive',rejected:'Not approved'};
    const viewLabels={pending:'Waiting for approval',active:'Active',inactive:'Inactive',rejected:'Not approved',all:'All accounts'};
    const busy=()=>refreshing||Boolean(root.querySelector('form[aria-busy=true], [data-aa-access-panel=owners][aria-busy=true]'));
    root.innerHTML=`<div class="page-title"><div><h1 tabindex="-1">Staff access</h1><p>Manage employee accounts and Business Owner access.</p></div><button type="button" data-aa-refresh>Refresh</button></div><nav class="aa-access-sections tabs" aria-label="Staff access sections"><button type="button" class="active" data-aa-access-view="employees" aria-pressed="true" aria-controls="aa-employee-access">Employees</button><button type="button" data-aa-access-view="owners" aria-pressed="false" aria-controls="aa-owner-access">Owners</button></nav><section id="aa-employee-access" data-aa-access-panel="employees" aria-label="Employee accounts"><p class="notice">Employees create and verify their own accounts. Business Owners approve the final role before staff can sign in.</p><div class="aa-staff-toolbar"><label for="aa-staff-search">Find an employee<input id="aa-staff-search" type="search" placeholder="Name, username or email" autocomplete="off"></label><button type="button" class="quiet" data-aa-clear>Clear search</button></div><nav class="aa-staff-tabs tabs" aria-label="Account status"></nav><p class="aa-feedback" data-aa-staff-result tabindex="-1" role="status"></p><p class="aa-hint" data-aa-staff-count role="status" aria-live="polite"></p><div class="aa-staff-list"></div></section><section id="aa-owner-access" data-aa-access-panel="owners" aria-label="Business Owner access" hidden></section>`;
    const owners=ownerAccessPanel({...ctx,root:root.querySelector('[data-aa-access-panel=owners]'),scope:root,active,onUserUpdated:user=>{data.users=data.users.map(item=>Number(item.id)===Number(user.id)?{...item,...user}:item);drafts.delete(Number(user.id));render();}});
    root.querySelectorAll('[data-aa-access-view]').forEach(button=>button.addEventListener('click',async()=>{
        if(busy()||section===button.dataset.aaAccessView)return;section=button.dataset.aaAccessView;
        root.querySelectorAll('[data-aa-access-view]').forEach(tab=>{const selected=tab.dataset.aaAccessView===section;tab.classList.toggle('active',selected);tab.setAttribute('aria-pressed',String(selected));});
        root.querySelectorAll('[data-aa-access-panel]').forEach(panel=>panel.hidden=panel.dataset.aaAccessPanel!==section);
        if(section==='owners')await owners.load();
        if(active())focus(button);
    }));
    const render=()=>{
        if(!active())return;
        root.querySelectorAll('[data-aa-staff]').forEach(card=>{const details=card.querySelector('.aa-contact-details');if(!details)return;const id=Number(card.dataset.aaStaff);if(details.open)expandedContacts.add(id);else expandedContacts.delete(id);});
        const employees=data.users.filter(user=>Number(user.is_owner)!==1);
        const views=['pending','active','inactive',...(employees.some(u=>u.status==='rejected')?['rejected']:[]),'all'];
        root.querySelector('.aa-staff-tabs').innerHTML=views.map(status=>`<button type="button" data-aa-filter="${status}" aria-pressed="${view===status}" class="${view===status?'active':''}">${viewLabels[status]} <span>${employees.filter(u=>status==='all'||u.status===status).length}</span></button>`).join('');
        const term=query.trim().toLowerCase(),matches=employees.filter(u=>[u.full_name,u.username,u.email].some(value=>String(value).toLowerCase().includes(term)));
        const rows=matches.filter(u=>view==='all'||u.status===view).sort((a,b)=>(a.status==='pending'?0:1)-(b.status==='pending'?0:1)||a.full_name.localeCompare(b.full_name));
        root.querySelector('[data-aa-clear]').disabled=!query;
        root.querySelector('[data-aa-staff-count]').textContent=`${rows.length} account${rows.length===1?'':'s'} shown · ${viewLabels[view]}${drafts.size?' · Unsaved role choices are kept while you browse.':''}`;
        const empty=term?`<p>No employees match your search${view==='all'?'':' in “'+viewLabels[view]+'”'}.</p>${view!=='all'&&matches.length?`<button type="button" data-aa-filter="all">Search all accounts (${matches.length})</button>`:''}`:`<p>${view==='pending'?'No accounts are waiting for approval.':'No accounts in this view.'}</p>${view!=='all'?'<button type="button" data-aa-filter="all">View all accounts</button>':''}`;
        root.querySelector('.aa-staff-list').innerHTML=rows.map(u=>{
            const contacts=u.contacts||{},pending=u.status==='pending',owner=Number(u.is_owner)===1;
            const chosen=drafts.get(Number(u.id))??(pending?u.requested_role:u.role),value=data.roles.some(r=>r.value===chosen)?chosen:'';
            const contactRows=[['phone','Phone'],['emergency_name','Emergency contact'],['emergency_relationship','Relationship'],['emergency_phone','Emergency phone']];
            const privateDetails=contactRows.some(([name])=>contacts[name])?`<details class="aa-contact-details" ${expandedContacts.has(Number(u.id))?'open':''}><summary>Private contact details</summary><dl class="aa-identity">${contactRows.map(([name,label])=>`<div><dt>${label}</dt><dd${contacts[name]?'':' class="aa-value-empty"'}>${esc(contacts[name]||'Not provided')}</dd></div>`).join('')}</dl></details>`:'<p class="aa-hint aa-no-contacts">No contact details added.</p>';
            const accessForm=owner?'<p class="aa-hint">Business Owner access is protected from employee role changes.</p>':u.status==='rejected'?'<p class="aa-hint">This registration was not approved. Sign-in is disabled.</p>':form(select('role',pending?'Role to approve':u.status==='inactive'?'Role on reactivation':'Access role',[{value:'',label:'Choose a role'},...data.roles],value)+`<input type="hidden" name="staff_id" value="${Number(u.id)}"><input type="hidden" name="version" value="${Number(u.record_version)}"><input type="hidden" name="decision" value="${pending?'approve':u.status==='inactive'?'reactivate':'role'}">`,pending?'Approve account':u.status==='inactive'?'Reactivate account':'Save role',['pending','active'].includes(u.status)?`<button type="button" class="quiet aa-secondary-action" data-aa-secondary="${pending?'reject':'deactivate'}">${pending?'Reject registration':'Deactivate account'}</button>`:'');
            return `<section class="card aa-section ${pending?'aa-staff-pending':''}" data-aa-staff="${Number(u.id)}" aria-labelledby="aa-staff-title-${Number(u.id)}"><div class="aa-staff-head"><div><h2 tabindex="-1" id="aa-staff-title-${Number(u.id)}">${esc(u.full_name)}</h2></div><span class="badge ${esc(u.status)}">${esc(statusLabels[u.status]||u.status)}</span></div>${recordIdentity(u)}<p class="aa-current-role"><span>${pending?'Requested role':u.status==='inactive'?'Previous access role':u.status==='rejected'?'Requested role':'Current access role'}:</span> <strong>${esc(pending||u.status==='rejected'?roleLabel(data.roles,u.requested_role):u.profile_label)}</strong></p>${pending?'<p class="aa-hint aa-access-note">Email verified. Access starts after you approve a role.</p>':''}<div class="aa-staff-decision">${accessForm}</div>${privateDetails}</section>`;
        }).join('')||`<section class="card empty aa-staff-empty">${empty}</section>`;
        root.querySelectorAll('[data-aa-staff]').forEach(card=>{
            const form=card.querySelector('form');if(!form)return;
            const id=Number(card.dataset.aaStaff),u=data.users.find(item=>Number(item.id)===id),role=form.querySelector('[name=role]');
            form.setAttribute('aria-label','Account access for '+u.full_name);
            bindRoleHelp(role);
            const updateButton=()=>{form.querySelector('[type=submit]').disabled=u.status==='active'&&role.value===u.role;};
            role.addEventListener('change',()=>{if(role.value===(u.status==='pending'?u.requested_role:u.role))drafts.delete(id);else drafts.set(id,role.value);updateButton();});updateButton();
            const send=async values=>{
                let saved;
                try{saved=await api('/staff/access',values);}catch(error){
                    if(!active()||error.code==='STALE_RESPONSE')return;
                    if(error.code!=='REAUTH_REQUIRED'&&error.status!==428)throw error;
                    const ok=await (ctx.reauthenticate?ctx.reauthenticate():promptReauthentication({api}));
                    const change={approve:'account approval',reject:'registration rejection',deactivate:'account deactivation',reactivate:'account reactivation',role:'role change'}[values.decision]||'access change';
                    throw new Error(ok?`Password confirmed. Review the ${change}, then submit again.`:'Password confirmation cancelled. No access change was saved.');
                }
                if(!active())return;
                if(saved.user)data.users=data.users.map(item=>Number(item.id)===id?{...item,...saved.user}:item);
                else{const fresh=await api('/staff/access');if(!active())return;data.users=fresh.users;}
                drafts.delete(id);render();
                const feedback=root.querySelector('[data-aa-staff-result]');feedback.textContent=u.full_name+': '+(saved.message||'Employee access updated.');focus(root.querySelector(`[data-aa-staff="${id}"] h2`)||(view==='pending'?root.querySelector('.aa-staff-pending h2'):null)||feedback,true);ctx.toast?.(saved.message||'Employee access updated.');
            };
            bindForm(form,values=>data.roles.some(r=>r.value===values.role)?{}:{role:'Choose an employee role.'},send,{scope:root,loading:'Updating access…'});
            card.querySelector('[data-aa-secondary]')?.addEventListener('click',async event=>{
                event.preventDefault();event.stopPropagation();if(busy())return;const button=event.currentTarget,decision=button.dataset.aaSecondary;
                if(!confirm(`${decision==='reject'?'Reject registration for':'Deactivate'} ${u.full_name}?${decision==='deactivate'?' Their current sessions will end.':''}`))return;
                const values=Object.fromEntries(new FormData(form));values.decision=decision;delete values.role;
                clearErrors(form);form.setAttribute('aria-busy','true');const unlock=lockControls(root),label=button.textContent;button.textContent=decision==='reject'?'Rejecting registration…':'Deactivating account…';form.querySelector('.aa-form-status').textContent=button.textContent;
                let failure;try{await send(values);}catch(error){failure=error;}finally{unlock();form.removeAttribute('aria-busy');button.textContent=label;form.querySelector('.aa-form-status').textContent='';}if(failure)showErrors(form,failure);
            });
        });
    };
    root.addEventListener('click',event=>{const button=event.target.closest('[data-aa-filter]');if(!active()||!button||busy())return;event.preventDefault();event.stopPropagation();view=button.dataset.aaFilter;render();focus(root.querySelector(`[data-aa-filter="${view}"]`));});
    root.querySelector('#aa-staff-search').addEventListener('input',event=>{if(busy())return;query=event.target.value;render();});
    root.querySelector('[data-aa-clear]').addEventListener('click',()=>{if(busy())return;query='';root.querySelector('#aa-staff-search').value='';render();focus(root.querySelector('#aa-staff-search'));});
    root.querySelector('[data-aa-refresh]').addEventListener('click',async()=>{
        if(busy())return;if(section==='owners'){await owners.refresh();return;}refreshing=true;const unlock=lockControls(root),feedback=root.querySelector('[data-aa-staff-result]');feedback.textContent='Refreshing accounts…';
        try{const fresh=await api('/staff/access');if(!active())return;data.users=fresh.users;data.roles=fresh.roles.filter(role=>role.value!=='owner');render();feedback.textContent='Accounts refreshed. Review any unsaved role choices.';}
        catch(error){if(active()&&error.code!=='STALE_RESPONSE'){feedback.textContent=error.message;focus(feedback);}}finally{refreshing=false;unlock();}
    });
    render();focus(root.querySelector('h1'));
}

let pendingReauthentication=null;
export function promptReauthentication({api,onVerified}={}) {
    if(!pendingReauthentication)pendingReauthentication=new Promise(resolve=>{
        const dialog=document.createElement('dialog');dialog.className='aa-reauth';
        const previous=document.activeElement,id='aa-reauth-'+(++fieldSequence);
        dialog.setAttribute('aria-labelledby',id);dialog.setAttribute('aria-describedby',id+'-description');
        dialog.innerHTML=`<div class="aa-section"><h2 id="${id}">Confirm your password</h2><p id="${id}-description">Enter your password to continue. Then review and submit your original form again.</p>${form(input('password','Password',{type:'password',autocomplete:'current-password'}),'Confirm password')}<button type="button" class="quiet" data-aa-action="cancel">Cancel</button></div>`;
        let confirmed=false;document.body.append(dialog);
        dialog.addEventListener('close',()=>{dialog.remove();pendingReauthentication=null;resolve(confirmed);queueMicrotask(()=>{if(previous?.isConnected&&!previous.disabled)focus(previous);});},{once:true});
        const busy=()=>dialog.querySelector('form').getAttribute('aria-busy')==='true';
        dialog.addEventListener('cancel',event=>{if(busy())event.preventDefault();});
        action(dialog,'cancel',()=>{if(!busy())dialog.close();});
        bindForm(dialog.querySelector('form'),data=>required(data,{password:'Enter your password.'}),async data=>{await api('/auth/reauth',data);confirmed=true;dialog.close();},{scope:dialog,loading:'Confirming…'});
        dialog.showModal();dialog.querySelector('input').focus();
    });
    return pendingReauthentication.then(async verified=>{if(verified)await onVerified?.();return verified;});
}
