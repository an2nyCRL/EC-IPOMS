/* Actual application DOM interactions with disposable PHP fixture responses.
 * This does not claim browser rendering, provider settlement or live email delivery.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {openApp,fixture,settle}=require('./frontend-contracts-v070.cjs');
const base=path.resolve(__dirname,'../..'),checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.log('FAIL '+name+': '+error.message);}}
function shown(el){return !el.closest('[hidden],.hidden');}
function label(el){return el.getAttribute('aria-label')||el.getAttribute('aria-labelledby')||[...el.labels||[]].map(l=>l.textContent.trim()).join(' ')||'';}
(async()=>{
    const screens=['dashboard','pos','orders','tables','sessions','kitchen','inventory','catalog','penalties','approvals','reports','adjustments','users','billing','paymentSettings','account'];
    const a=await openApp('owner');
    try{
        for(const screen of screens)await test('Owner '+screen+' mounts with labeled controls and a single main heading',async()=>{
            await a.nav(screen);
            assert.equal(a.document.querySelectorAll('#content h1').length,1);
            const controls=[...a.q('#content').querySelectorAll('input:not([type=hidden]),select,textarea')].filter(shown);
            assert.deepEqual(controls.filter(el=>!label(el)).map(el=>el.outerHTML.slice(0,160)),[],'Unlabeled form controls');
            const ids=[...a.document.querySelectorAll('[id]')].map(el=>el.id);
            assert.deepEqual(ids.filter((id,i)=>ids.indexOf(id)!==i),[],'Duplicate element IDs');
            assert.deepEqual(a.errors,[]);
        });
        await test('Navigation exposes current page, skip link and focus after a view change',async()=>{
            await a.nav('orders');
            assert.equal(a.q('.skip-link').getAttribute('href'),'#content');
            assert.equal(a.q('.nav [aria-current=page]').dataset.page,'orders');
            assert.equal(a.document.activeElement,a.q('#content h1'));
            await a.nav('sessions');assert(a.q('.breadcrumb').textContent.includes('Unli diners'));
        });
        await test('Exact supplied QR can be enlarged without losing the payment draft',async()=>{
            a.setQr(fixture.responses.owner['/api/payment-qr']);
            await a.app.checkout(fixture.meta.pending_order_id);
            a.q('[name=method]').value='gcash';a.q('[name=method]').dispatchEvent(new a.w.Event('change',{bubbles:true}));
            a.fill('[name=merchant_reference]','SYNTHETIC-NO-PAYMENT');
            const original=a.q('#gcash-qr-panel img').getAttribute('src');
            assert.equal(original,fixture.responses.owner['/api/payment-qr'].image_data_url);
            await a.click('[data-payment-qr-expand]');
            assert(a.q('dialog.payment-qr-expanded').open);
            assert.equal(a.q('.payment-qr-expanded img').getAttribute('src'),original);
            assert(a.q('.payment-qr-expanded .payment-qr-amount').textContent.includes('Amount due'));
            await a.click('.payment-qr-expanded button');
            assert(!a.document.querySelector('dialog.payment-qr-expanded'));
            assert(a.q('#modal').open);
            assert.equal(a.q('[name=merchant_reference]').value,'SYNTHETIC-NO-PAYMENT');
            assert.equal(a.document.activeElement,a.q('[data-payment-qr-expand]'));
            a.q('#modal').close();
        });
        await test('QR settings identify the included image and retain explicit saved precedence',async()=>{
            a.setQr(fixture.responses.owner['/api/payment-qr']);await a.nav('paymentSettings');
            assert(a.q('#payment-qr-form').textContent.includes('supplied QR'));
            assert.equal(a.q('#qr-recipient').value,fixture.responses.owner['/api/payment-qr'].recipient_name);
            await a.click('#qr-preview-expand');assert(a.q('dialog.payment-qr-expanded').open);await a.click('.payment-qr-expanded button');
            a.setQr({configured:true,source:'saved',recipient_name:'Synthetic override',image_data_url:'data:image/png;base64,SYNTHETIC_ONLY',version:4});await a.nav('paymentSettings');
            assert.equal(a.q('.payment-qr-image').getAttribute('src'),'data:image/png;base64,SYNTHETIC_ONLY');
            assert(!a.q('#payment-qr-form').textContent.includes('supplied QR'));
        });
        await test('Flavor buttons add complete portions and expose completion and clear actions',async()=>{
            await a.app.orderDetail(fixture.meta.pending_order_id);await a.click('[data-act=order-first-flavors]');
            await a.click('[data-flavor-clear]');assert(a.q('#dialog-form button[type=submit]').disabled);
            assert(a.q('[data-flavor-help]').textContent.includes('2 flavor portions left'));
            await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');assert.equal(a.q('[data-flavor-count]').textContent,'3');
            await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');assert.equal(a.q('[data-flavor-count]').textContent,'6');
            assert(!a.document.querySelector('[data-flavor-step]'));assert(a.q('[data-flavor-help]').textContent.includes('ready'));
            assert(!a.q('#dialog-form button[type=submit]').disabled);a.q('#modal').close();
        });
        await test('Shared dialogs retain drafts, focus server field errors and freeze pending edits',async()=>{
            await a.nav('catalog');await a.click('[data-act=menu-new]');
            a.fill('[name=name]','Synthetic new item');a.fill('[name=category]','Synthetic food');a.fill('[name=price]','20.00');
            const fetch=a.w.fetch;let release;
            a.w.fetch=async(url,init={})=>String(url).includes('/api/catalog/menu-save')?await new Promise(resolve=>{release=()=>resolve({status:422,json:async()=>({ok:false,error:{code:'INPUT',message:'Check the item name.',details:{fields:{name:'This name is already used.'}}}})});}):fetch(url,init);
            a.q('#dialog-form').dispatchEvent(new a.w.Event('submit',{bubbles:true,cancelable:true}));await settle();
            assert(a.q('.modal-body').inert);assert.equal(a.q('#dialog-form').getAttribute('aria-busy'),'true');
            release();await settle();
            assert(a.q('#modal').open);assert.equal(a.q('[name=name]').value,'Synthetic new item');assert.equal(a.document.activeElement,a.q('[name=name]'));
            assert.equal(a.q('[name=name]').getAttribute('aria-invalid'),'true');assert(!a.q('.modal-body').inert);
            a.fill('[name=name]','Synthetic corrected item');assert.equal(a.q('[name=name]').getAttribute('aria-invalid'),'false');
            a.w.fetch=fetch;a.q('#modal').close();
        });
        await test('Completed password change returns to sign-in with the completion message',async()=>{
            await a.nav('account');
            a.fill('[data-aa-password] [name=current_password]','Synthetic old password');
            a.fill('[data-aa-password] [name=password]','Replace-42!');
            a.fill('[data-aa-password] [name=confirmation]','Replace-42!');
            await a.submit('[data-aa-password] form');
            assert.equal(a.q('.auth-box h1').textContent,'Welcome back.');
            assert(a.q('#toast').textContent.includes('Password changed.'));
            assert.equal(a.calls.filter(call=>call.path==='/api/account/password'&&call.body).length,1);
            assert.deepEqual(a.errors,[]);
        });
    }finally{a.close();}
    for(const role of ['inventory','inventory_viewer'])await test(role+' navigation uses Inventory reports without closing controls',async()=>{
        const app=await openApp(role);try{assert.equal(app.q('.nav [data-page=reports]').textContent.trim(),'Inventory reports');await app.nav('reports');assert(!app.document.querySelector('#reports-days'));assert.deepEqual(app.errors,[]);}finally{app.close();}
    });
    await test('Public receipt entry explains the customer flow without exposing staff controls',async()=>{
        const app=await openApp(null,{query:'receipt'});try{assert.equal(app.q('h1').textContent,'Your payment summary');assert(app.q('main').textContent.includes('Scan the QR shown by the cashier'));assert(!app.document.querySelector('.nav'));assert.deepEqual(app.errors,[]);}finally{app.close();}
    });
    await test('Malformed receipt links clear the URL and show a focused recovery message',async()=>{
        const app=await openApp(null,{query:'#receipt/%'});try{assert.equal(app.w.location.hash,'');assert.equal(app.q('#receipt-title').textContent,'Receipt link unavailable');assert.equal(app.document.activeElement,app.q('#receipt-title'));assert.equal(app.calls.filter(call=>call.path==='/api/receipt/token').length,0);assert.deepEqual(app.errors,[]);}finally{app.close();}
    });
    const assets=['app.js','app.css','service-v064.js','service-v064.css','flavor-picker-v072.js','payment-qr-v064.js','payment-qr-v064.css'];
    const result={release:'0.7.1',generated_at:new Date().toISOString(),passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,scope:'Actual ESM application DOM and interaction checks using jsdom and fresh synthetic PHP responses. No rendered-browser or live-payment claim.',sources:Object.fromEntries(assets.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/workspace-ux-v071-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
