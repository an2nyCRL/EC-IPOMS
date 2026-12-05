/* DOM/runtime contract checks against real application imports and fresh PHP fixture responses.
 * Requires jsdom in ECIPOMS_DOM_MODULES and Node --experimental-vm-modules.
 * This is not a rendered-browser, network-authentication or live-payment test.
 */
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'):'jsdom');
const base=path.resolve(__dirname,'../..');
const fixture=JSON.parse(execFileSync(process.env.ECIPOMS_PHP||'php',[path.join(__dirname,'frontend-contract-fixture-v070.php')],{maxBuffer:16*1024*1024,encoding:'utf8'}));
const copy=x=>JSON.parse(JSON.stringify(x));
const checks=[];
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function settle(){for(let i=0;i<12;i++)await tick();}
function eq(actual,expected,message){assert.deepEqual(copy(actual),copy(expected),message);}
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,3)});console.log('FAIL '+name+': '+error.message);}}

async function openApp(role=null,options={}){
    let currentRole=role,qr={configured:false,recipient_name:'',version:0,image_data_url:null},reauthNeeded=false;
    const calls=[],errors=[],intervals=[];
    const routes=copy(fixture.responses);
    const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',e=>errors.push(e.message));
    const dom=new JSDOM('<!doctype html><html><body><div id="app"></div><div id="toast"></div><dialog id="modal"></dialog></body></html>',{url:'https://fixture.test/'+(options.query||''),pretendToBeVisual:true,runScripts:'outside-only',virtualConsole});
    const w=dom.window,document=w.document;
    w.matchMedia=query=>({matches:false,media:query,addListener(){},removeListener(){},addEventListener(){},removeEventListener(){}});
    w.confirm=()=>true;w.prompt=()=>null;w.scrollTo=()=>{};
    w.setInterval=(fn,ms)=>{intervals.push({fn,ms});return intervals.length;};w.clearInterval=()=>{};
    w.URL.createObjectURL=()=> 'blob:https://fixture.test/synthetic';w.URL.revokeObjectURL=()=>{};
    w.HTMLAnchorElement.prototype.click=function(){calls.push({download:this.download});};
    w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
    w.addEventListener('error',e=>errors.push(e.error?.message||e.message));
    w.fetch=async(url,init={})=>{
        const u=new URL(url,w.location.origin),body=init.body?JSON.parse(init.body):undefined;
        const call={path:u.pathname,query:u.search,method:init.method||'GET',body};calls.push(call);
        let status=200,data;
        const fail=(code,message,http=403)=>({ok:false,error:{code,message},_status:http});
        if(u.pathname==='/api/state')data={csrf:'synthetic-csrf',environment:'test',scope:currentRole?'normal':null,user:currentRole?copy(fixture.users[currentRole]):null,server_time:fixture.meta.server_time,session:{expires_at:new Date(Date.now()+86400000).toISOString(),idle_until:new Date(Date.now()+3600000).toISOString()},document_kind:'customer_summary'};
        else if(u.pathname==='/api/auth/options')data={...copy(fixture.auth_options),...(options.authOptions||{})};
        else if(u.pathname==='/api/auth/login'){currentRole=options.loginRole||'cashier';data={message:'Signed in.'};}
        else if(u.pathname==='/api/auth/logout'){currentRole=null;data={logout:true};}
        else if(u.pathname==='/api/auth/reset-request'||u.pathname==='/api/auth/register')data={message:'Open the email link within 5 minutes.'};
        else if(u.pathname==='/api/auth/link-info')data={purpose:'password_reset',username:'synthetic'};
        else if(u.pathname==='/api/auth/link-complete'){currentRole=null;data={logout:true,message:'Your password has been reset. Sign in with your new password.'};}
        else if(u.pathname==='/api/auth/reauth'){reauthNeeded=false;data={message:'Password confirmed.'};}
        else if(u.pathname==='/api/payment-qr'){
            if(body){
                if(reauthNeeded){status=428;data=fail('REAUTH_REQUIRED','Confirm your password.',428);}
                else if(body.remove){qr={configured:false,recipient_name:'',version:0,image_data_url:null};data={message:'QR removed.'};}
                else{qr={...qr,configured:true,recipient_name:body.recipient_name,version:qr.version+1,image_data_url:body.image?.data_url||qr.image_data_url,updated_at:fixture.meta.server_time};data={message:'QR saved.'};}
            }else data=copy(qr);
        }
        else if(u.pathname==='/api/reports'&&body)data={...copy(fixture.reports[body.type]),from:body.from,to:body.to,employee_id:body.employee_id||null};
        else if(u.pathname==='/api/orders/service'&&body){for(const r of Object.values(routes)){if(r['/api/order'])r['/api/order'].service_plan={first_flavors:body.first_flavors,service_note:body.service_note};}data={id:fixture.meta.pending_order_id,version:2};}
        else if(u.pathname==='/api/service/kitchen/status'&&body){data={message:'Kitchen ticket updated.'};}
        else if(['/api/inventory','/api/inventory/receive','/api/inventory/use','/api/suppliers','/api/staff/access'].includes(u.pathname)&&body)data={id:1,message:'Saved synthetic request.'};
        else if(u.pathname==='/api/account/profile'&&body){data={...copy(routes[currentRole]['/api/account/profile']),version:Number(body.version)+1,message:'Saved synthetic details.'};data.user.full_name=body.full_name;}
        else if(u.pathname==='/api/account/password'&&body){currentRole=null;data={logout:true,message:'Password changed.'};}
        else if(u.pathname==='/api/auth/activity')data={};
        else if(currentRole){
            const key=u.pathname==='/api/sessions'&&u.searchParams.get('view')==='initial'?'/api/sessions-initial':u.pathname;
            data=routes[currentRole][key]===undefined?fail('FORBIDDEN','No authorized synthetic fixture for '+key):copy(routes[currentRole][key]);
        }else data=fail('LOGIN_REQUIRED','Sign in first.',401);
        if(data?._status){status=data._status;delete data._status;}
        if(data?.ok===false&&status===200)status=403;
        return {status,json:async()=>data?.ok===false?data:{ok:true,data}};
    };
    const context=dom.getInternalVMContext(),modules=new Map();
    async function load(file){
        if(modules.has(file))return modules.get(file);
        let code=fs.readFileSync(file,'utf8');
        if(path.basename(file)==='app.js')code+='\nexport {navigate,actions,reports,refreshOperationalQueue,orderDetail,checkout,api,canAssessSession};\n';
        const module=new vm.SourceTextModule(code,{context,identifier:file});modules.set(file,module);
        await module.link((specifier,reference)=>load(path.resolve(path.dirname(reference.identifier),specifier.split('?')[0])));
        return module;
    }
    const app=await load(path.join(base,'public/assets/app.js'));await app.evaluate();await settle();
    const q=selector=>{const el=document.querySelector(selector);assert(el,'Element missing: '+selector);return el;};
    async function click(selector){q(selector).click();await settle();}
    function fill(selector,value){const el=q(selector);el.value=value;el.dispatchEvent(new w.Event('input',{bubbles:true}));return el;}
    async function submit(selector){q(selector).dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await settle();}
    async function nav(name){await app.namespace.navigate(name);await settle();assert(document.querySelector('#content h1')?.textContent!=='Unable to load this view','View failed: '+name+' '+document.querySelector('#content')?.textContent);}
    return {w,document,calls,errors,routes,app:app.namespace,q,click,fill,submit,nav,close:()=>dom.window.close(),setQr:data=>{qr={...qr,...data};},requireReauth:()=>{reauthNeeded=true;},setRole:r=>{currentRole=r;}};
}

if(require.main===module) {
(async()=>{
    await test('Login blank fields use matching inline errors with no native required popup',async()=>{
        const a=await openApp();try{
            assert(a.q('form.aa-form').noValidate);
            for(const [username,password,missing]of [['','','username,password'],['','filled','username'],['cashier','','password']]){
                a.fill('[name=username]',username);a.fill('[name=password]',password);await a.submit('form.aa-form');
                for(const name of ['username','password'])assert.equal(Boolean(a.q('[data-aa-error='+name+']').textContent),missing.includes(name));
            }
            assert.equal(a.calls.filter(x=>x.path==='/api/auth/login').length,0);eq(a.errors,[]);
        }finally{a.close();}
    });
    await test('Password reveal toggles masking, accessible labels and pressed state',async()=>{
        const a=await openApp();try{a.fill('[name=password]','Synthetic password');await a.click('[data-aa-reveal]');assert.equal(a.q('[name=password]').type,'text');assert.equal(a.q('[data-aa-reveal]').getAttribute('aria-label'),'Hide password');await a.click('[data-aa-reveal]');assert.equal(a.q('[name=password]').type,'password');assert.equal(a.q('[data-aa-reveal]').getAttribute('aria-pressed'),'false');}finally{a.close();}
    });
    await test('Password reveal changes the eye icon as requested',async()=>{
        const a=await openApp();try{const before=a.q('[data-aa-reveal]').innerHTML;await a.click('[data-aa-reveal]');assert.notEqual(a.q('[data-aa-reveal]').innerHTML,before,'Auth eye SVG stays unchanged when password is revealed.');}finally{a.close();}
    });
    await test('Homepage employee and owner registration render correct role choices',async()=>{
        const a=await openApp(null,{authOptions:{owner_setup_allowed:true,employee_registration_allowed:true}});try{await a.click('[data-aa-action=register]');eq([...a.q('[name=requested_role]').options].map(x=>x.value),fixture.auth_options.roles.map(x=>x.value));assert(!a.document.querySelector('input[name=code]'));await a.click('[data-aa-action=login]');await a.click('[data-aa-action=owner]');assert(!a.document.querySelector('[name=requested_role]'));await a.submit('form.aa-form');for(const n of ['full_name','username','email'])assert(a.q('[data-aa-error='+n+']').textContent);eq(a.errors,[]);}finally{a.close();}
    });
    await test('Email reset link removes token from URL and retains completion message',async()=>{
        const a=await openApp(null,{query:'?account_link=synthetic-link'});try{assert.equal(a.w.location.search,'');a.fill('[name=password]','NewAccess-42!');a.fill('[name=confirmation]','NewAccess-42!');await a.submit('form.aa-form');assert.equal(a.q('.auth-box h1').textContent,'You’re all set.');assert(a.q('.auth-box').textContent.includes('password has been reset'));eq(a.errors,[]);}finally{a.close();}
    });
    for(const role of ['owner','lead','cashier','kitchen','inventory','inventory_viewer']){
        await test(role+' mounts its permitted navigation and account forms',async()=>{
            const a=await openApp(role);try{
                assert.equal(a.q('#content h1').textContent,'Overview');
                const caps=fixture.users[role].capabilities;
                for(const [page,cap]of [['pos','orders'],['orders','orders'],['tables','sessions'],['kitchen','kitchen'],['inventory','inventory.read'],['reports','reports'],['users','staff'],['paymentSettings','settings']])assert.equal(Boolean(a.document.querySelector('.nav [data-page='+page+']')),caps.includes(cap),role+' '+page);
                if(!['owner','lead'].includes(role))assert(!a.q('#content').textContent.includes('Food sales'));
                for(const page of ['pos','orders','tables','kitchen','inventory','reports','users','paymentSettings']){
                    if(!a.document.querySelector('.nav [data-page='+page+']'))continue;
                    await a.nav(page);assert(a.q('#content h1').textContent);
                    if(page==='reports')assert.equal(Boolean(a.document.querySelector('#reports-days')),['owner','lead'].includes(role));
                    if(page==='kitchen')assert(!a.q('#content').textContent.includes('₱'));
                    if(page==='inventory'&&role==='inventory_viewer')assert(!a.document.querySelector('[data-inv=receive],[data-inv=new-item],[data-inv=use]'));
                }
                await a.nav('account');for(const name of ['phone','emergency_name','emergency_relationship','emergency_phone'])assert(a.q('[name='+name+']'));
                assert.equal(Boolean(a.document.querySelector('[data-aa-pin]')),['lead','cashier','kitchen'].includes(role));eq(a.errors,[]);
            }finally{a.close();}
        });
    }
    await test('Existing table Add order keeps the visit in the POS context',async()=>{
        const a=await openApp('cashier');try{await a.nav('tables');await a.click('[data-table-add="'+fixture.meta.table_id+'"]');assert.equal(a.q('#content h1').textContent,'Point of sale');assert.equal(a.q('[name=cart_table_id]').value,String(fixture.meta.table_id));eq(a.errors,[]);}finally{a.close();}
    });
    await test('Saved unpaid order flavor buttons submit two three-piece portions',async()=>{
        const a=await openApp('cashier');try{await a.app.orderDetail(fixture.meta.pending_order_id);await a.click('[data-act=order-first-flavors]');await a.click('[data-flavor-clear]');await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');assert.equal(a.q('[data-flavor-count]').textContent,'6');await a.submit('#dialog-form');const save=a.calls.find(x=>x.path==='/api/orders/service');assert(save,'First flavors never reached the service API.');eq(save.body.first_flavors.sort((x,y)=>x.flavor_id-y.flavor_id),[{flavor_id:fixture.meta.flavor_id,pieces:3},{flavor_id:fixture.meta.second_flavor_id,pieces:3}]);assert(!a.q('#modal').open);eq(a.errors,[]);}finally{a.close();}
    });
    await test('GCash checkout displays configured image and requires merchant proof',async()=>{
        const a=await openApp('cashier');try{a.setQr({configured:true,recipient_name:'Synthetic payee',version:1,image_data_url:'data:image/png;base64,SYNTHETIC_TEST_ONLY'});await a.app.checkout(fixture.meta.pending_order_id);a.q('[name=method]').value='gcash';a.q('[name=method]').dispatchEvent(new a.w.Event('change',{bubbles:true}));assert(!a.q('#gcash-qr-panel').classList.contains('hidden'));assert.equal(a.q('#gcash-qr-panel img').getAttribute('src'),'data:image/png;base64,SYNTHETIC_TEST_ONLY');assert(a.q('#gcash-qr-panel').textContent.includes('Synthetic payee'));await a.submit('#dialog-form');assert(a.document.querySelector('[name=merchant_reference][aria-invalid=true]'));assert(a.document.querySelector('[name=merchant_verified][aria-invalid=true]'));assert.equal(a.calls.filter(x=>x.path==='/api/payments').length,0);eq(a.errors,[]);}finally{a.close();}
    });
    await test('Owner QR settings preserve draft after password confirmation without replaying save',async()=>{
        const a=await openApp('owner');try{a.setQr({configured:true,recipient_name:'Old synthetic payee',version:4,image_data_url:'data:image/png;base64,SYNTHETIC_TEST_ONLY'});a.requireReauth();await a.nav('paymentSettings');a.fill('#qr-recipient','New synthetic payee');await a.submit('#payment-qr-form');assert(a.document.querySelector('dialog.aa-reauth[open]'));a.fill('dialog.aa-reauth [name=password]','Synthetic password');await a.submit('dialog.aa-reauth form');assert.equal(a.q('#qr-recipient').value,'New synthetic payee');assert(a.q('#payment-qr-form .form-error').textContent.includes('Password confirmed'));assert.equal(a.calls.filter(x=>x.path==='/api/payment-qr'&&x.body).length,1);await a.submit('#payment-qr-form');const calls=a.calls.filter(x=>x.path==='/api/payment-qr'&&x.body);assert.equal(calls.length,2);eq(calls[1].body,{recipient_name:'New synthetic payee',image:null,version:4});assert.equal(a.q('#qr-preview-name').textContent,'New synthetic payee');eq(a.errors,[]);}finally{a.close();}
    });
    await test('Inventory receiving dialog sends expiry, supplier and quantity using shared form helpers',async()=>{
        const a=await openApp('inventory');try{await a.nav('inventory');for(const tab of ['lots','orders','suppliers','history','stock'])await a.click('[data-inv=tab][data-id='+tab+']');await a.click('[data-inv=receive]');a.fill('[name=quantity]','3');a.fill('[name=unit_cost]','20');a.fill('[name=expires_on]',new Date(Date.now()+10*86400000).toISOString().slice(0,10));await a.submit('#dialog-form');const saved=a.calls.find(x=>x.path==='/api/inventory/receive'&&x.body);assert(saved,'Receive form did not submit.');assert.equal(saved.body.quantity,'3');assert(saved.body.expires_on);assert.equal(saved.body.inventory_id,fixture.meta.inventory_id);eq(a.errors,[]);}finally{a.close();}
    });
    await test('Repeated report mount runs one closing preview handler',async()=>{
        const a=await openApp('owner');try{await a.nav('reports');await a.app.reports();await a.app.reports();await a.click('[data-report-day]');assert.equal(a.calls.filter(x=>x.path==='/api/days/preview').length,1,'Old report listeners trigger repeated preview calls.');eq(a.errors,[]);}finally{a.close();}
    });
    await test('Automatic kitchen refresh also refreshes regular food tickets',async()=>{
        const a=await openApp('kitchen');try{await a.nav('kitchen');a.routes.kitchen['/api/service/kitchen'].items[0].service_note='NEW SYNTHETIC QUEUE NOTE';await a.app.refreshOperationalQueue();assert(a.q('.regular-kitchen').textContent.includes('NEW SYNTHETIC QUEUE NOTE'));eq(a.errors,[]);}finally{a.close();}
    });
    await test('Cashier cannot see a leftover-assessment action reserved for the lead',async()=>{
        const a=await openApp('cashier');try{assert.equal(a.app.canAssessSession({released_at:null,status:'active',service_hold:0,start_time:fixture.meta.server_time}),false);}finally{a.close();}
    });
    const files=['app.js','auth-v064.js','inventory-v064.js','reports-v064.js','service-v064.js','payment-qr-v064.js'];
    const result={generated_at:new Date().toISOString(),passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,scope:'jsdom runtime/DOM checks of actual ESM application and modules, with mocked HTTP responses generated fresh from disposable PHP/PDO SQLite domain fixtures. No browser layout, real auth session, mail delivery, QR decoding or live payments claimed.',sources:Object.fromEntries(files.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/frontend-contracts-v070-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(e=>{console.error(e);process.exitCode=1;});

}
module.exports={openApp,fixture,settle};
