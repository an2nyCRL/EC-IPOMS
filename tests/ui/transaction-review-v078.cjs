/* Synthetic post-commit UI failure regressions from the v0.7.8 independent review. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {openApp,settle,fixture}=require('./frontend-contracts-v070.cjs');
const checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.log('FAIL '+name+': '+error.message);}}
const reply=data=>({status:200,json:async()=>({ok:true,data})});
(async()=>{
    await test('Saved payment remains visibly saved when its subsequent customer-copy fetch fails',async()=>{
        const a=await openApp('cashier');try{
            const savedPayments=[],original=a.w.fetch;
            const record=a.routes.cashier['/api/order'];
            record.items.forEach(x=>{x.is_unli=0;});
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/payments'&&init.method==='POST'){
                    savedPayments.push(JSON.parse(init.body));
                    return reply({payment_id:7001,change:0,invoice:{invoice_id:8001,qr_secret:null}});
                }
                if(path==='/api/invoice')return {status:503,json:async()=>({ok:false,error:{code:'TEMPORARY_COPY_FAILURE',message:'Synthetic customer-copy fetch failed after payment.'}})};
                return original(url,init);
            };
            await a.nav('orders');await a.app.orderDetail(record.order.id);await a.app.checkout(record.order.id);await settle();
            await a.submit('#dialog-form');
            assert.equal(savedPayments.length,1,'Exactly one saved payment was posted.');
            assert.equal(a.q('#modal').open,false,'Payment entry is closed after the commit.');
            assert(!a.document.querySelector('[data-act=checkout]'),'The old unpaid order still offers Proceed to payment after payment was saved.');
            const retry=a.q('[data-act=invoice-retry]');
            assert.equal(retry.dataset.id,'7001','Retry addresses only the saved payment copy.');
            assert.match(a.q('#content').textContent,/Payment.*7001.*saved|Payment recorded/i);
        }finally{a.close();}
    });
    await test('A delayed customer copy cannot overwrite a newer workspace view',async()=>{
        const a=await openApp('cashier');try{
            const original=a.w.fetch;let releaseCopy;
            a.routes.cashier['/api/order'].items.forEach(x=>{x.is_unli=0;});
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/payments'&&init.method==='POST')return reply({payment_id:7002,change:0,invoice:{invoice_id:8002}});
                if(path==='/api/invoice')return new Promise(resolve=>{releaseCopy=()=>resolve(reply({document_kind:'customer_summary',items:[],total_due:0}));});
                return original(url,init);
            };
            await a.nav('orders');await a.app.orderDetail(fixture.meta.pending_order_id);await a.app.checkout(fixture.meta.pending_order_id);
            await a.submit('#dialog-form');
            assert(releaseCopy,'Customer-copy read is pending.');assert.equal(a.q('#content h1').textContent,'Payment recorded');
            await a.nav('orders');releaseCopy();await settle();
            assert.equal(a.q('#content h1').textContent,'Order history');
            assert(!a.document.querySelector('article.receipt'));
        }finally{a.close();}
    });
    await test('An access failure after payment clears the workspace without restoring saved details',async()=>{
        const a=await openApp('cashier');try{
            const original=a.w.fetch;a.routes.cashier['/api/order'].items.forEach(x=>{x.is_unli=0;});
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/payments'&&init.method==='POST')return reply({payment_id:7003,change:0,invoice:{invoice_id:8003}});
                if(path==='/api/invoice')return {status:401,json:async()=>({ok:false,error:{code:'LOGIN_REQUIRED',message:'Synthetic session ended.'}})};
                return original(url,init);
            };
            await a.nav('orders');await a.app.checkout(fixture.meta.pending_order_id);await a.submit('#dialog-form');
            assert(!a.document.querySelector('#content'));
            assert.equal(a.q('.auth-box h1').textContent,'Welcome back.');
            assert(!a.q('#app').textContent.includes('7003'));
        }finally{a.close();}
    });
    await test('Diner registration read failure retains a saved-payment recovery action',async()=>{
        const a=await openApp('cashier');try{
            const original=a.w.fetch;a.routes.cashier['/api/order'].items.forEach(x=>{x.is_unli=0;});
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/payments'&&init.method==='POST')return reply({payment_id:7004,change:0,dining_session:{session_id:9004,roster_required:true,roster_registered:false}});
                if(path==='/api/sessions')return {status:503,json:async()=>({ok:false,error:{code:'TEMPORARY_DINER_FAILURE',message:'Synthetic diner read failed.'}})};
                return original(url,init);
            };
            await a.nav('orders');await a.app.checkout(fixture.meta.pending_order_id);await a.submit('#dialog-form');
            assert.equal(a.q('#content h1').textContent,'Payment recorded');
            assert.equal(a.q('[data-act=invoice-retry]').dataset.id,'7004');
            assert.equal(a.q('.payment-next-step [data-act=diner-register]').dataset.id,'9004');
            assert(!a.document.querySelector('[data-act=checkout]'));
        }finally{a.close();}
    });
    await test('Editing first-serving flavors cannot discard an uncertain order submission key',async()=>{
        const a=await openApp('cashier');try{
            await a.nav('pos');
            const unli=a.routes.cashier['/api/menu'].items.find(x=>Number(x.is_unli));
            await a.click('[data-act=cart-add][data-id="'+unli.id+'"]');
            const table=a.q('[name=cart_table_id]');table.value=String(fixture.meta.table_id);table.dispatchEvent(new a.w.Event('change',{bubbles:true}));
            await a.click('[data-act=cart-first-flavors]');
            await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');
            await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');
            await a.submit('#dialog-form');
            const submitted=[],statusChecks=[],original=a.w.fetch;
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/orders'&&init.method==='POST'){
                    submitted.push(JSON.parse(init.body));
                    if(submitted.length===1)throw new Error('Synthetic response lost after an order may have committed.');
                    return reply({id:fixture.meta.pending_order_id});
                }
                if(path==='/api/orders/status'){statusChecks.push(JSON.parse(init.body));return reply({found:false});}
                return original(url,init);
            };
            await a.click('[data-act=cart-save]');
            assert.equal(submitted.length,1);
            assert.match(a.q('[data-act=cart-save]').textContent,/Check.*retry/);
            assert(a.q('[name=cart_table_id]').disabled);
            assert(a.q('[name=cart_service_note]').disabled);
            assert(a.q('[data-act=cart-first-flavors]').disabled);
            await a.click('[data-act=cart-first-flavors]');
            await a.app.actions['cart-first-flavors']();
            assert(!a.q('#modal').open,'The guarded action also rejects an uncertain cart without relying only on disabled UI.');
            if(a.q('#modal').open)await a.submit('#dialog-form');
            await a.click('[data-act=cart-save]');
            assert.equal(submitted.length,2);
            assert.equal(submitted[1].submission_key,submitted[0].submission_key,'First-flavor editing discarded the uncertain attempt and created a new submission key.');
            assert.equal(statusChecks.length,1,'Retry checks the previous saved result first.');
        }finally{a.close();}
    });
    await test('Cart quantity and item-add controls enforce the same 1,000 limit as the server',async()=>{
        const a=await openApp('cashier');try{
            await a.nav('pos');const item=a.routes.cashier['/api/menu'].items.find(x=>!Number(x.is_unli)&&!x.flavor_family);
            await a.app.actions['cart-add'](String(item.id));const key=a.q('[data-act=cart-plus]').dataset.id;
            for(let count=1;count<1000;count++)a.app.actions['cart-plus'](key);
            assert.equal(a.q('.quantity span').textContent,'1000');
            assert(a.q('[data-act=cart-plus]').disabled);
            assert(a.q('[data-act=cart-add][data-id="'+item.id+'"]').disabled);
            a.app.actions['cart-plus'](key);await a.app.actions['cart-add'](String(item.id));
            assert.equal(a.q('.quantity span').textContent,'1000');
            assert.match(a.q('.cart-line').textContent,/Limit reached/);
            const original=a.w.fetch;let submitted;
            a.w.fetch=async(url,init={})=>{
                if(new URL(url,a.w.location.origin).pathname==='/api/orders'&&init.method==='POST'){submitted=JSON.parse(init.body);return reply({id:fixture.meta.pending_order_id});}
                return original(url,init);
            };
            await a.click('[data-act=cart-save]');assert.equal(submitted.items[0].quantity,1000);
        }finally{a.close();}
    });
    await test('Saved order remains visible when its detail read fails after the cart is cleared',async()=>{
        const a=await openApp('cashier');try{
            await a.nav('pos');const item=a.routes.cashier['/api/menu'].items.find(x=>!Number(x.is_unli)&&!x.flavor_family);
            await a.app.actions['cart-add'](String(item.id));
            const original=a.w.fetch;let writes=0;
            a.w.fetch=async(url,init={})=>{
                const path=new URL(url,a.w.location.origin).pathname;
                if(path==='/api/orders'&&init.method==='POST'){writes++;return reply({id:7005});}
                if(path==='/api/order')return {status:503,json:async()=>({ok:false,error:{code:'TEMPORARY_ORDER_READ',message:'Synthetic detail read failed.'}})};
                return original(url,init);
            };
            await a.click('[data-act=cart-save]');
            assert.equal(writes,1);assert.equal(a.q('#content h1').textContent,'Order saved');
            assert.equal(a.q('[data-act=order-open]').dataset.id,'7005');
            assert.match(a.q('#content').textContent,/Order #7005 is saved/);
            assert(!a.document.querySelector('[data-act=cart-save]'));
        }finally{a.close();}
    });
    const base=path.resolve(__dirname,'../..'),source=fs.readFileSync(path.join(base,'public/assets/app.js'));
    const report={suite:'transaction-review-v078',generated_at:new Date().toISOString(),passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,total:checks.length,scope:'Actual staged app DOM, synthetic HTTP fault injection and disposable PHP fixtures. No real orders, payments or accounts are changed.',app_sha256:crypto.createHash('sha256').update(source).digest('hex'),checks};
    fs.writeFileSync(path.join(__dirname,'transaction-review-v078-results.json'),JSON.stringify(report,null,2)+'\n');
    console.log(JSON.stringify(report,null,2));
    if(checks.some(x=>!x.pass))process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
