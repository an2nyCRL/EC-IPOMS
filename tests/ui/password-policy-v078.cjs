/* Actual account ES module in jsdom. Synthetic API data only; no browser layout,
 * live login, mail delivery or production account changes are exercised. */
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'):'jsdom');
const base=path.resolve(__dirname,'../..'),source=path.join(base,'public/assets/auth-v064.js');
const six='k9T!x7',fifteen='Cafe!8R7x2Q4m9Z',legacy='A reliable test passphrase 456!';
const copy=value=>JSON.parse(JSON.stringify(value));
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function settle(){for(let n=0;n<5;n++)await tick();}
const checks=[];
async function test(name,run){try{await run();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,5)});console.log('FAIL '+name+': '+error.message);}}

async function harness(flow='staff_signup',config={}){
    const calls=[],errors=[];
    const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',error=>errors.push(error.message));
    const dom=new JSDOM('<!doctype html><html><body><button id="prior">Prior action</button><main id="fixture"></main></body></html>',{url:'https://fixture.invalid/',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole});
    const w=dom.window,document=w.document,root=document.querySelector('#fixture');
    w.fetch=()=>{throw new Error('Network is forbidden in this synthetic suite.');};
    w.Storage.prototype.setItem=()=>{throw new Error('Credentials must never be stored in browser storage.');};
    w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
    w.addEventListener('error',event=>errors.push(event.error?.message||event.message));
    const data={
        options:{password_min:6,password_max:15,owner_setup_allowed:true,employee_registration_allowed:true,roles:[{value:'cashier',label:'Cashier'}]},
        link:{purpose:flow==='existing_owner'?'owner_invite':flow,existing_account:flow==='existing_owner',full_name:'Synthetic Person',username:'syntheticperson',email:'synthetic@example.invalid',requested_role:'cashier',invited_by:'Synthetic Owner',expires_at:'2026-12-05 12:05:00',password_min:6,password_max:15},
        profile:{version:1,user:{id:3,username:'syntheticperson',email:'synthetic@example.invalid',full_name:'Synthetic Person',role:'cashier',profile_label:'Cashier'},contacts:{phone:'',emergency_name:'',emergency_relationship:'',emergency_phone:''}}
    };
    const api=async(route,body,options)=>{
        const call={route,body:body===undefined?undefined:copy(body),options};calls.push(call);
        if(config.respond){const response=config.respond(call);if(response!==undefined)return await response;}
        if(route==='/auth/options')return copy(data.options);
        if(route==='/auth/link-info')return copy(data.link);
        if(route==='/auth/register'||route==='/auth/reset-request')return {message:'Synthetic verification link requested.'};
        if(route==='/account/profile')return copy(data.profile);
        if(['/auth/link-complete','/account/password','/account/email','/account/pin','/auth/login','/auth/reauth'].includes(route))return {message:'Synthetic operation completed.',logout:route==='/account/password',awaiting_approval:flow==='staff_signup'};
        throw new Error('Unexpected synthetic API route '+route);
    };
    const module=new vm.SourceTextModule(fs.readFileSync(source,'utf8'),{context:dom.getInternalVMContext(),identifier:source});await module.link(()=>{throw new Error('Unexpected import.');});await module.evaluate();
    const q=selector=>{const element=document.querySelector(selector);assert(element,'Missing element: '+selector);return element;};
    const fill=(selector,value)=>{const element=q(selector);element.value=value;element.dispatchEvent(new w.Event('input',{bubbles:true}));return element;};
    const check=selector=>{q(selector).checked=true;q(selector).dispatchEvent(new w.Event('change',{bubbles:true}));};
    const click=async selector=>{q(selector).click();await settle();};
    const submit=async(selector='form')=>{q(selector).dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await settle();};
    const scope=flow==='profile'?'[data-aa-password] ':'';
    const mount=async()=>{
        if(flow==='profile')await module.namespace.mountAccount({root,api});
        else await module.namespace.mountAuth({root,api,token:flow==='login'?null:'synthetic-token'});
        await settle();
        if(flow==='owner_invite'){fill('[name=full_name]','Synthetic New Owner');fill('[name=username]','syntheticowner');check('[name=acknowledged]');}
        if(flow==='existing_owner')check('[name=acknowledged]');
        if(flow==='profile')fill(scope+'[name=current_password]',legacy);
    };
    return {root,w,document,q,fill,check,click,submit,mount,scope,calls,data,api,exports:module.namespace,
        password: (password,confirmation=password)=>{fill(scope+'[name=password]',password);fill(scope+'[name=confirmation]',confirmation);},
        close:()=>{assert.deepEqual(errors,[]);assert.equal(w.localStorage.length,0);assert.equal(w.sessionStorage.length,0);dom.window.close();}};
}
const posts=(h,route)=>h.calls.filter(call=>call.route===route&&call.body!==undefined);

module.exports={harness};
if(require.main===module)(async()=>{
    for(const flow of ['staff_signup','owner_setup','password_reset','owner_invite','profile'])await test(flow+': one 6–15 policy, consistent 5/16 errors, accepted 6/15 boundaries',async()=>{
        for(const [password,accepted]of [['k9T!x',false],[six,true],[fifteen,true],[fifteen+'6',false]]){
            const h=await harness(flow);try{
                await h.mount();const route=flow==='profile'?'/account/password':'/auth/link-complete';
                assert(h.q(h.scope+'[name=password]').closest('.aa-field').textContent.includes('6–15 characters.'));
                assert(!h.q(h.scope+'[name=password]').hasAttribute('maxlength'),'UTF-16 maxlength would reject valid Unicode passwords.');
                assert(!h.q(h.scope+'[name=confirmation]').hasAttribute('maxlength'));
                assert(h.q(h.scope+'form').noValidate);h.password(password);await h.submit(h.scope+'form');
                assert.equal(posts(h,route).length,accepted?1:0);
                if(accepted){assert.equal(posts(h,route)[0].body.password,password);assert.equal(posts(h,route)[0].body.confirmation,password);if(flow==='profile')assert.equal(posts(h,route)[0].body.current_password,legacy);}
                else {assert.equal(h.q(h.scope+'[data-aa-error=password]').textContent,'Use 6–15 characters. Spaces are allowed.');assert.equal(h.document.activeElement,h.q(h.scope+'[name=password]'));assert.equal(h.q(h.scope+'[name=password]').value,password);}
            }finally{h.close();}
        }
    });
    await test('Blank fields, mismatches and correction keep uniform inline errors and independent accessible reveal buttons',async()=>{
        const h=await harness();try{
            await h.mount();
            for(const blank of ['', '   ', '\u00A0'.repeat(6), '\u3000'.repeat(6), '\uFEFF'.repeat(6)]){h.password(blank);await h.submit();assert.equal(h.q('[data-aa-error=password]').textContent,'Enter a password.');assert.equal(h.q('[data-aa-error=confirmation]').textContent,'Confirm your password.');}
            h.password(six,'Other!');await h.submit();assert.equal(h.q('[data-aa-error=confirmation]').textContent,'The passwords do not match.');assert.equal(h.document.activeElement,h.q('[name=confirmation]'));
            h.fill('[name=confirmation]',six);assert.equal(h.q('[data-aa-error=confirmation]').textContent,'');
            const field=h.q('[name=password]'),confirmation=h.q('[name=confirmation]');
            const button=h.q('[data-aa-reveal="'+field.id+'"]'),confirmButton=h.q('[data-aa-reveal="'+confirmation.id+'"]');
            assert.equal(button.type,'button');assert.equal(button.getAttribute('aria-controls'),field.id);assert.equal(button.getAttribute('aria-label'),'Show password');
            await h.click('[data-aa-reveal="'+field.id+'"]');assert.equal(field.type,'text');assert.equal(confirmation.type,'password');assert.equal(button.getAttribute('aria-pressed'),'true');assert.equal(button.getAttribute('aria-label'),'Hide password');
            await h.click('[data-aa-reveal="'+confirmation.id+'"]');assert.equal(confirmation.type,'text');assert.equal(confirmButton.getAttribute('aria-label'),'Hide confirm password');
            await h.click('[data-aa-reveal="'+field.id+'"]');assert.equal(field.type,'password');assert.equal(button.getAttribute('aria-pressed'),'false');assert.equal(confirmation.type,'text');
            assert.equal(posts(h,'/auth/link-complete').length,0);await h.submit();assert.equal(posts(h,'/auth/link-complete').length,1);
        }finally{h.close();}
    });
    await test('Unicode input uses normalized character counts and equivalent NFC confirmation without truncating values',async()=>{
        for(const [password,accepted]of [['🍗'.repeat(5),false],['🍗'.repeat(6),true],['🍗'.repeat(15),true],['🍗'.repeat(16),false],['e\u0301'.repeat(5),false],['e\u0301'.repeat(15),true],['e\u0301'.repeat(16),false],['a\0bcd!',false]]){
            const h=await harness();try{await h.mount();h.password(password,password.normalize('NFC'));await h.submit();assert.equal(posts(h,'/auth/link-complete').length,accepted?1:0);if(accepted)assert.equal(posts(h,'/auth/link-complete')[0].body.password,password);else assert(h.q('[data-aa-error=password]').textContent);}finally{h.close();}
        }
    });
    await test('Login and an existing-owner invitation accept long existing passwords without a new-password limit',async()=>{
        for(const flow of ['login','existing_owner']){
            const h=await harness(flow);try{
                await h.mount();const name=flow==='login'?'password':'current_password';if(flow==='login')h.fill('[name=username]','syntheticperson');
                assert(!h.q('[name='+name+']').hasAttribute('maxlength'));assert(!h.q('[name='+name+']').hasAttribute('minlength'));assert(!h.q('[name='+name+']').closest('.aa-field').textContent.includes('6–15'));
                h.fill('[name='+name+']',legacy);await h.submit();assert.equal(posts(h,flow==='login'?'/auth/login':'/auth/link-complete')[0].body[name],legacy);
            }finally{h.close();}
        }
    });
    await test('Long current passwords remain available for password changes, email changes, PIN changes and reauthentication',async()=>{
        const h=await harness('profile');try{
            await h.mount();for(const field of h.root.querySelectorAll('[name=current_password]')){assert(!field.hasAttribute('maxlength'));assert(!field.hasAttribute('minlength'));}
            h.fill('[data-aa-email] [name=current_password]',legacy);h.fill('[data-aa-email] [name=new_email]','new@example.invalid');await h.submit('[data-aa-email] form');assert.equal(posts(h,'/account/email')[0].body.current_password,legacy);
            h.fill('[data-aa-pin] [name=current_password]',legacy);h.fill('[data-aa-pin] [name=pin]','693827');h.fill('[data-aa-pin] [name=confirmation]','693827');await h.submit('[data-aa-pin] form');assert.equal(posts(h,'/account/pin')[0].body.current_password,legacy);
            const promise=h.exports.promptReauthentication({api:h.api});assert(!h.q('dialog [name=password]').hasAttribute('maxlength'));h.fill('dialog [name=password]',legacy);await h.submit('dialog form');assert.equal(await promise,true);assert.equal(posts(h,'/auth/reauth')[0].body.password,legacy);
        }finally{h.close();}
    });
    await test('An owner invitation shows its expiry in Manila time regardless of the host timezone',async()=>{
        const h=await harness('owner_invite');try{await h.mount();const expiry=[...h.root.querySelectorAll('.aa-invitation-identity > div')].find(row=>row.querySelector('dt').textContent==='Link expires').querySelector('dd').textContent;
            assert.equal(expiry,new Intl.DateTimeFormat('en-PH',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Manila'}).format(new Date('2026-12-05T12:05:00Z')));
        }finally{h.close();}
    });
    const result={suite:'v0.7.8 account password UI policy',passed:checks.filter(check=>check.pass).length,failed:checks.filter(check=>!check.pass).length,
        scope:'Actual auth ES module in jsdom with synthetic API data. Covers account creation/reset/profile boundaries, Unicode matching, reveal controls and legacy current-password compatibility. No native browser rendering, live account, email delivery or production authentication claim.',
        sources:{'public/assets/auth-v064.js':crypto.createHash('sha256').update(fs.readFileSync(source)).digest('hex')},checks};
    const directory=path.join(base,'docs/qa/v0.7.8');fs.mkdirSync(directory,{recursive:true});fs.writeFileSync(path.join(directory,'password-ui-results.json'),JSON.stringify(result,null,2)+'\n');
    console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
