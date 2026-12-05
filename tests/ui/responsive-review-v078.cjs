/* Focused regressions found during the independent v0.7.8 review.
 * Uses synthetic PHP fixtures and jsdom; no live accounts or browser rendering.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {openApp,settle}=require('./frontend-contracts-v070.cjs');
const checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.log('FAIL '+name+': '+error.message);}}
function viewport(a,initial){
    let width=initial;
    a.w.matchMedia=query=>({matches:/max-width:\s*(\d+)px/.test(query)?width<=Number(query.match(/max-width:\s*(\d+)px/)[1]):false,media:query,addEventListener(){},removeEventListener(){}});
    return async value=>{width=value;a.w.dispatchEvent(new a.w.Event('resize'));await settle();};
}
(async()=>{
    await test('Moving an open phone cart to a wide layout restores the menu',async()=>{
        const a=await openApp('cashier');try{
            const resize=viewport(a,390);await a.nav('pos');await a.click('[data-act=cart-open]');
            assert(a.q('.menu-pane').hasAttribute('inert'),'Phone menu should be inert while its cart is open.');
            assert(a.q('.topbar').hasAttribute('inert'),'Phone background controls are also inert.');
            await resize(1024);
            assert(!a.q('.menu-pane').hasAttribute('inert'),'Menu remains inert after the phone cart becomes a desktop sidebar.');
            assert.equal(a.q('#pos-cart').getAttribute('role'),'region');
            assert(!a.q('#pos-cart').hasAttribute('aria-modal'));
            assert(!a.q('.topbar').hasAttribute('inert'));
        }finally{a.close();}
    });
    await test('Changing a phone cart quantity keeps keyboard focus on that control',async()=>{
        const a=await openApp('cashier');try{
            viewport(a,390);await a.nav('pos');
            const item=a.routes.cashier['/api/menu'].items.find(x=>!Number(x.is_unli)&&!x.flavor_family);
            assert(item,'Synthetic regular item is available.');
            await a.click('[data-act=cart-add][data-id="'+item.id+'"]');await a.click('[data-act=cart-open]');
            const increment=a.q('[data-act=cart-plus]'),line=increment.dataset.id;increment.focus();
            increment.click();await settle();
            assert.equal(a.document.activeElement?.dataset.act,'cart-plus','The focused cart button was destroyed and focus moved outside the cart.');
            assert.equal(a.document.activeElement?.dataset.id,line);
            assert.equal(a.q('.quantity span').textContent,'2');
        }finally{a.close();}
    });
    await test('Navigation expansion state resets when its drawer is closed by resizing',async()=>{
        const a=await openApp('cashier');try{
            const resize=viewport(a,700);await a.nav('dashboard');await a.click('.mobile-nav');
            assert.equal(a.q('.mobile-nav').getAttribute('aria-expanded'),'true');
            await resize(1200);await resize(700);
            assert(!a.q('.sidebar').classList.contains('open'));
            assert.equal(a.q('.mobile-nav').getAttribute('aria-expanded'),'false','Navigation reports expanded after its drawer has closed.');
        }finally{a.close();}
    });
    await test('Removing the final phone cart line returns focus to a visible cart control',async()=>{
        const a=await openApp('cashier');try{
            viewport(a,390);await a.nav('pos');
            const item=a.routes.cashier['/api/menu'].items.find(x=>!Number(x.is_unli)&&!x.flavor_family);
            await a.click('[data-act=cart-add][data-id="'+item.id+'"]');await a.click('[data-act=cart-open]');
            const decrement=a.q('[data-act=cart-minus]');decrement.focus();decrement.click();await settle();
            assert.equal(a.document.querySelectorAll('.cart-line').length,0);
            assert.equal(a.document.activeElement,a.q('.cart-close'));
            await a.click('.cart-close');assert(!a.q('.topbar').hasAttribute('inert'));
        }finally{a.close();}
    });
    await test('Workspace header uses the same Manila date zone as transactions',async()=>{
        const a=await openApp('cashier');try{
            const seen=[],native=a.w.Date.prototype.toLocaleDateString;
            a.w.Date.prototype.toLocaleDateString=function(locale,options){seen.push({locale,options});return native.call(this,locale,options);};
            await a.nav('dashboard');
            assert(seen.some(x=>x.locale==='en-PH'),'Header date was rendered.');
            assert(seen.filter(x=>x.locale==='en-PH').every(x=>x.options?.timeZone==='Asia/Manila'),'Header uses the device date zone rather than the café date zone.');
        }finally{a.close();}
    });
    await test('The kitchen all-diners shortcut clears a previous table-only service view',async()=>{
        const a=await openApp('owner');try{
            await a.nav('tables');const tableButton=a.q('[data-table-unli]'),tableId=tableButton.dataset.tableUnli;
            tableButton.click();await settle();
            const filtered=a.calls.filter(x=>x.path==='/api/sessions').at(-1);
            assert.equal(new URLSearchParams(filtered.query).get('table_id'),tableId,'Table-specific service was selected.');
            assert.match(a.q('.session-scope').textContent,/Showing Unli groups for Table/);
            assert(a.q('.session-scope [data-act=go-sessions]'));
            await a.nav('kitchen');
            const shortcut=[...a.document.querySelectorAll('#content button')].find(x=>x.textContent.trim()==='Active Unli diners');
            assert(shortcut,'Kitchen all-diners shortcut is available.');shortcut.click();await settle();
            const all=a.calls.filter(x=>x.path==='/api/sessions').at(-1);
            assert.equal(new URLSearchParams(all.query).get('table_id'),null,'The kitchen shortcut silently retains the prior table-only filter.');
            assert.equal(new URLSearchParams(all.query).get('view'),'active');
        }finally{a.close();}
    });
    await test('Order search uses one custom-validation path for buttons and form submission',async()=>{
        const a=await openApp('cashier');try{
            await a.nav('orders');const form=a.q('#order-filters'),before=a.calls.filter(x=>x.path==='/api/orders').length;
            assert(form.noValidate);assert.equal(a.q('[data-act=order-search]').type,'submit');
            a.fill('[name=order_search]','0');await a.submit('#order-filters');
            assert.equal(a.calls.filter(x=>x.path==='/api/orders').length,before);
            assert.equal(a.q('[name=order_search]').getAttribute('aria-invalid'),'true');
            a.fill('[name=order_search]','1');await a.click('[data-act=order-search]');
            assert.equal(a.calls.filter(x=>x.path==='/api/orders').length,before+1,'Search button sends one request.');
            await a.submit('#order-filters');
            assert.equal(a.calls.filter(x=>x.path==='/api/orders').length,before+2,'Form submission sends one request.');
            const date=a.q('[name=order_from]');date.min='2026-01-01';a.fill('[name=order_from]','2025-12-31');
            await a.submit('#order-filters');assert.match(date.closest('.field').textContent,/Choose 2026-01-01 or later/);
            date.removeAttribute('min');date.max='2026-12-31';a.fill('[name=order_from]','2027-01-01');
            await a.submit('#order-filters');assert.match(date.closest('.field').textContent,/Choose 2026-12-31 or earlier/);
        }finally{a.close();}
    });
    await test('Historical financial dates include the Manila year and keep neutral amount labels',async()=>{
        const a=await openApp('cashier');try{
            const issued='2024-12-31 18:30:00',record=a.routes.cashier['/api/order'];
            const first=a.routes.cashier['/api/orders'].items[0];first.created_at=issued;first.status='paid';
            await a.nav('orders');
            const historyDate=a.q('#order-results tbody tr td:nth-child(2)').textContent;
            assert.match(historyDate,/2025/,'A past UTC timestamp displays its Manila year in history.');
            assert(!historyDate.includes('2024'));assert(a.q('#order-results thead').textContent.includes('Order total'));
            record.order.created_at=issued;record.order.status='paid';
            record.payment={id:7006,settled_amount:record.order.total_amount,method:'cash',created_at:issued,collected_by_name:'Synthetic cashier'};
            await a.app.orderDetail(record.order.id);
            assert.match(a.q('.record-summary > div:nth-child(2) dd').textContent,/2025/);
            assert.match(a.q('.order-action-card .record-summary > div:nth-child(2) dd').textContent,/2025/);
            assert.match(a.q('.total-line.final').textContent,/Order total/);
            const original=a.w.fetch;
            a.w.fetch=async(url,init={})=>{
                const pathname=new URL(url,a.w.location.origin).pathname;
                if(pathname==='/api/invoices')return {status:200,json:async()=>({ok:true,data:{invoice_id:8006}})};
                if(pathname==='/api/invoice')return {status:200,json:async()=>({ok:true,data:{document_kind:'customer_summary',invoice_number:'SYNTHETIC-COPY',issued_at:issued,order_id:record.order.id,billing_profile:{trade_name:'Synthetic café'},items:[],total_due:record.order.total_amount,tender:record.order.total_amount,change:0,method:'cash'}})};
                return original(url,init);
            };
            await a.click('[data-act=invoice-retry]');
            assert.match(a.q('.payment-summary .receipt-meta').textContent,/2025/,'Customer payment summaries retain the historical year.');
            await a.nav('penalties');
            assert.equal(a.q('#content h1').textContent,a.q('.nav [data-page=penalties]').textContent.trim());
        }finally{a.close();}
    });
    await test('Tables, receipt settings and payment QR have intentional navigation icons',async()=>{
        const a=await openApp('owner');try{
            for(const page of ['tables','billing','paymentSettings'])assert.notEqual(a.q('.nav [data-page="'+page+'"] svg path').getAttribute('d'),'M4 4h16v16H4z');
        }finally{a.close();}
    });
    const base=path.resolve(__dirname,'../..'),sources=['app.js','app.css'];
    const report={suite:'responsive-review-v078',generated_at:new Date().toISOString(),passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,total:checks.length,scope:'Actual staged app DOM with disposable PHP fixtures. Responsive attributes, focus and navigation are checked; no rendered-browser geometry is claimed.',sources:Object.fromEntries(sources.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(__dirname,'responsive-review-v078-results.json'),JSON.stringify(report,null,2)+'\n');
    console.log(JSON.stringify(report,null,2));
    if(checks.some(x=>!x.pass))process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
