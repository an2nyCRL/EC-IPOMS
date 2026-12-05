/* Focused second operational pass. Real modules with synthetic HTTP and jsdom;
 * does not exercise browser painting, real payment or a production database.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {openApp,fixture,settle}=require('./frontend-contracts-v070.cjs');
const root=path.resolve(__dirname,'../..'),checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.error('FAIL '+name+': '+error.message);}}
async function app(role,run){const a=await openApp(role);try{await run(a);assert.deepEqual(a.errors,[]);}finally{a.close();}}
const change=(a,selector,value)=>{const input=a.q(selector);input.value=String(value);input.dispatchEvent(new a.w.Event('change',{bubbles:true}));};
(async()=>{
    await test('Batch waste dialog uses the balance from its latest inventory refresh',()=>app('inventory',async a=>{
        await a.nav('inventory');await a.click('[data-inv=tab][data-id=lots]');
        const data=a.routes.inventory['/api/inventory'],lot=data.lots[0],item=data.items.find(i=>i.id===lot.inventory_id);
        lot.quantity_remaining=20000;lot.record_version++;item.current_stock=20000;item.usable_stock=20000;item.record_version++;
        await a.click('[data-inv=lot-waste]');assert.match(a.q('#dialog-form').textContent,/Remaining: 2 piece\./);
        a.fill('[name=quantity]','3');a.fill('[name=reason]','Synthetic discarded quantity');await a.submit('#dialog-form');
        assert.equal(a.q('[name=quantity]').getAttribute('aria-invalid'),'true');assert(!a.calls.some(c=>c.path==='/api/inventory/use'&&c.body));
    }));
    await test('Inventory history distinguishes entries with the same month and day in different years',()=>app('inventory',async a=>{
        const data=a.routes.inventory['/api/inventory'];data.usage_entries=[2025,2026].map((year,n)=>({id:n+1,created_at:year+'-06-05 01:20:00',item_name:'Synthetic stock',kind:'usage',quantity:10000,unit:'piece',reason:'Prepared for service',recorded_by_name:'Synthetic operator'}));
        await a.nav('inventory');await a.click('[data-inv=tab][data-id=history]');change(a,'[data-inv-filter=history]','usage');
        const text=a.q('#inv-panel').textContent;assert(text.includes('2025')&&text.includes('2026'),'Historical inventory timestamps omit their year');
    }));
    await test('Read-only inventory empty states refer additions to authorized staff',()=>app('inventory_viewer',async a=>{
        const data=a.routes.inventory_viewer['/api/inventory'];data.items=[];data.lots=[];data.suppliers=[];
        await a.nav('inventory');assert.match(a.q('#inv-panel').textContent,/inventory staff|manager/i);assert(!a.document.querySelector('[data-inv=new-item]'));
        await a.click('[data-inv=tab][data-id=suppliers]');assert.match(a.q('#inv-panel').textContent,/inventory staff|manager/i);assert(!a.document.querySelector('[data-inv=supplier-new]'));
        await a.click('[data-inv=tab][data-id=orders]');assert(!a.q('#inv-panel').textContent.includes('Add a supplier to start'));
    }));
    await test('Serving from a table stays single-submit while the write is pending',()=>app('cashier',async a=>{
        const tables=a.routes.cashier['/api/service/tables'].tables;let order;
        for(const table of tables)for(const row of table.orders||[])if(Number(row.id)===fixture.meta.regular_order_id)order=row;
        assert(order);order.kitchen_status='ready';order.service_hold=0;
        await a.nav('tables');const fetch=a.w.fetch;let release,writes=0;
        a.w.fetch=async(url,init={})=>{
            if(String(url)==='/api/service/kitchen/status'&&init.body){writes++;await new Promise(resolve=>{release=resolve;});}
            return fetch(url,init);
        };
        try{
            await a.click('[data-ticket-serve]');assert.equal(writes,1);
            a.fill('#table-search','2');await settle();
            assert(a.q('[data-ticket-serve]').disabled,'Filtering recreates an enabled serving button during the same write');
            a.q('[data-ticket-serve]').click();await settle();assert.equal(writes,1);
        }finally{release?.();await settle();}
    }));
    await test('A committed table serving remains served when refreshing the table list fails',()=>app('cashier',async a=>{
        const tables=a.routes.cashier['/api/service/tables'].tables;let order;
        for(const table of tables)for(const row of table.orders||[])if(Number(row.id)===fixture.meta.regular_order_id)order=row;
        order.kitchen_status='ready';order.service_hold=0;await a.nav('tables');
        const fetch=a.w.fetch;let committed=false,writes=0;
        a.w.fetch=async(url,init={})=>{
            if(String(url)==='/api/service/kitchen/status'&&init.body){writes++;const result=await fetch(url,init);committed=true;return result;}
            if(String(url)==='/api/service/tables'&&committed)return {status:503,json:async()=>({ok:false,error:{code:'SYNTHETIC_REFRESH',message:'Table list temporarily unavailable.'}})};
            return fetch(url,init);
        };
        await a.click('[data-ticket-serve]');assert.equal(writes,1);assert(!a.document.querySelector('[data-ticket-serve]'),'Committed serving still offers Confirm served');
        assert.match(a.q('.table-refresh-error').textContent,/served.*refresh/i);assert(a.q('[data-table-refresh]'));
    }));
    await test('A committed table release closes its dialog and shows the table available after refresh failure',()=>app('cashier',async a=>{
        await a.nav('tables');const table=a.routes.cashier['/api/service/tables'].tables.find(t=>t.visit_id),id=Number(table.id);
        const fetch=a.w.fetch;let committed=false,writes=0;
        a.w.fetch=async(url,init={})=>{
            if(String(url)==='/api/service/tables/close'&&init.body){writes++;committed=true;return {status:200,json:async()=>({ok:true,data:{id:Number(table.visit_id),message:'Table released.'}})};}
            if(String(url)==='/api/service/tables'&&committed)return {status:503,json:async()=>({ok:false,error:{code:'SYNTHETIC_REFRESH',message:'Table list temporarily unavailable.'}})};
            return fetch(url,init);
        };
        await a.click('[data-table-release="'+id+'"]');a.q('[name=confirmed]').checked=true;await a.submit('#dialog-form');
        assert.equal(writes,1);assert(!a.q('#modal').open,'Committed table release left its dialog open as if save failed');
        assert(!a.document.querySelector('[data-table-release="'+id+'"]'));
        const card=a.q('[data-table-add="'+id+'"]').closest('.dining-table');assert.match(card.textContent,/Available/);assert.equal(a.q('[data-table-add="'+id+'"]').textContent,'Start order');
        assert.match(a.q('.table-refresh-error').textContent,/released.*refresh/i);
    }));
    await test('Replaying an old table release does not claim that a possibly reused table is available',()=>app('cashier',async a=>{
        await a.nav('tables');const table=a.routes.cashier['/api/service/tables'].tables.find(t=>t.visit_id),id=Number(table.id);
        const fetch=a.w.fetch;let committed=false;
        a.w.fetch=async(url,init={})=>{
            if(String(url)==='/api/service/tables/close'&&init.body){committed=true;return {status:200,json:async()=>({ok:true,data:{id:Number(table.visit_id),replayed:true}})};}
            if(String(url)==='/api/service/tables'&&committed)return {status:503,json:async()=>({ok:false,error:{code:'SYNTHETIC_REFRESH',message:'Table list temporarily unavailable.'}})};
            return fetch(url,init);
        };
        await a.click('[data-table-release="'+id+'"]');a.q('[name=confirmed]').checked=true;await a.submit('#dialog-form');
        assert(!a.q('#modal').open);assert(!a.document.querySelector('[data-table-add="'+id+'"],[data-table-release="'+id+'"]'));
        const card=[...a.document.querySelectorAll('.dining-table')].find(el=>el.querySelector('h2').textContent==='Table '+table.table_number);
        assert.match(card.textContent,/Refresh needed/);assert.match(card.textContent,/new guests/);assert.match(a.q('.table-overview').textContent,/1 awaiting refresh/);
    }));
    const sha256={};for(const file of ['public/assets/inventory-v064.js','public/assets/service-v064.js','tests/ui/operations-second-pass-v078.cjs'])sha256[file]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex');
    const output=process.env.ECIPOMS_OPERATIONS_SECOND_PASS_OUTPUT||path.join(root,'docs/qa/v0.7.8/operations-second-pass-results.json');
    const result={generated_at:new Date().toISOString(),passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,scope:'Actual application modules in jsdom with synthetic HTTP. No rendered-browser, live-payment or production-data assertion.',sha256,checks};
    fs.mkdirSync(path.dirname(output),{recursive:true});fs.writeFileSync(output,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed,output}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
