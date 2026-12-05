/* Current UI interactions and actual portion-picker module. Synthetic disposable data only. */
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),crypto=require('node:crypto');
const {openApp,fixture,settle}=require('./frontend-contracts-v070.cjs');
const {JSDOM}=require(path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'));
const base=path.resolve(__dirname,'../..'),checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack?.split('\n').slice(0,3)});console.log('FAIL '+name+': '+error.message);}}
const esc=value=>String(value).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const flavors=Array.from({length:10},(_,i)=>({id:i+1,name:i===0?'Garlic & Parmesan':'Flavor '+(i+1),family:i>6?'heat':'wing'}));
async function picker({diners=1,selected=[],refill=false,available=flavors}={}){
    const dom=new JSDOM('<form><main></main><button type="submit">Save flavors</button></form>',{runScripts:'outside-only'}),w=dom.window;
    const module=new vm.SourceTextModule(fs.readFileSync(path.join(base,'public/assets/flavor-picker-v072.js'),'utf8'),{context:dom.getInternalVMContext()});
    await module.link(()=>{throw new Error('Unexpected import');});await module.evaluate();const m=module.namespace;
    w.document.querySelector('main').innerHTML=m.flavorPickerMarkup(available,selected,diners*6,esc,{diners,mode:refill?'refill':'initial'});m.bindFlavorPicker(w.document);
    return {w,m,q:s=>w.document.querySelector(s),tap:id=>w.document.querySelector('[data-flavor-toggle="'+id+'"]').click(),read:()=>JSON.parse(JSON.stringify(m.readFlavorChoices(w.document))),close:()=>w.close()};
}
async function withApp(role,fn){const a=await openApp(role);try{await fn(a);assert.deepEqual(a.errors,[]);}finally{a.close();}}
const change=(a,selector,value)=>{const x=a.q(selector);x.value=value;x.dispatchEvent(new a.w.Event('change',{bubbles:true}));};
const reply=data=>({status:200,json:async()=>({ok:true,data})});

(async()=>{
    await test('A flavor tap adds three pieces and two distinct taps complete one first serving',async()=>{
        const p=await picker();try{assert(p.q('button[type=submit]').disabled);p.tap(1);assert.equal(p.q('[name=flavor_1]').value,'3');assert.equal(p.q('[data-flavor-count]').textContent,'3');assert(p.q('button[type=submit]').disabled);p.tap(2);assert.deepEqual(p.read().sort((a,b)=>a.flavor_id-b.flavor_id),[{flavor_id:1,pieces:3},{flavor_id:2,pieces:3}]);assert(!p.q('button[type=submit]').disabled);assert(p.q('[data-flavor-toggle="3"]').disabled);assert(!p.q('input[type=number]'));}finally{p.close();}
    });
    await test('Tapping a selected flavor removes its whole portion and permits a replacement',async()=>{
        const p=await picker();try{p.tap(1);p.tap(2);p.tap(1);assert.equal(p.q('[name=flavor_1]').value,'0');assert(!p.q('[data-flavor-toggle="3"]').disabled);p.tap(3);assert.deepEqual(p.read().map(x=>x.pieces),[3,3]);assert.equal(p.q('[data-flavor-toggle="1"]').getAttribute('aria-pressed'),'false');}finally{p.close();}
    });
    await test('Group shortcut assigns the two selected flavors to every diner without unit steppers',async()=>{
        const p=await picker({diners:4});try{p.tap(1);p.tap(2);assert(!p.q('[data-flavor-for-all]').disabled);p.q('[data-flavor-for-all]').click();assert.deepEqual(p.read().map(x=>x.pieces),[12,12]);assert.equal(p.q('[data-flavor-count]').textContent,'24');assert(!p.q('button[type=submit]').disabled);assert(p.q('[data-flavor-for-all]').disabled);}finally{p.close();}
    });
    await test('Group direct diner counts allow mixed preferences and reject one flavor above the diner count',async()=>{
        const p=await picker({diners:3});try{for(const id of [1,2,3]){p.tap(id);const input=p.q('[data-flavor-diners="'+id+'"]');input.value='2';input.dispatchEvent(new p.w.Event('input',{bubbles:true}));}assert.deepEqual(p.read().map(x=>x.pieces),[6,6,6]);const input=p.q('[data-flavor-diners="1"]');input.value='4';input.dispatchEvent(new p.w.Event('input',{bubbles:true}));assert(p.q('button[type=submit]').disabled);assert.throws(()=>p.read(),/two different flavors/);assert(!p.q('[data-flavor-error]').hidden);}finally{p.close();}
    });
    await test('Legacy four-plus-two and single-flavor-six choices require explicit correction',async()=>{
        for(const selected of [[{flavor_id:1,pieces:4},{flavor_id:2,pieces:2}],[{flavor_id:1,pieces:6}]]){const p=await picker({selected});try{assert(p.q('button[type=submit]').disabled);assert.throws(()=>p.read());p.q('[data-flavor-clear]').click();p.tap(1);p.tap(2);assert.deepEqual(p.read().map(x=>x.pieces),[3,3]);}finally{p.close();}}
    });
    await test('Refills accept one three-piece portion and cap the round at two distinct flavors per selected diner',async()=>{
        const p=await picker({refill:true});try{p.tap(1);assert(!p.q('button[type=submit]').disabled);assert.equal(p.read()[0].pieces,3);p.tap(2);assert.equal(p.read().length,2);assert(p.q('[data-flavor-toggle="3"]').disabled);}finally{p.close();}
    });
    await test('Flavor search preserves selection, offers an empty-state reset and escapes flavor names',async()=>{
        const p=await picker();try{p.tap(1);const input=p.q('[data-flavor-search]');input.value='no such flavor';input.dispatchEvent(new p.w.Event('input',{bubbles:true}));assert(!p.q('[data-flavor-no-results]').hidden);assert.equal(p.q('[name=flavor_1]').value,'3');p.q('[data-flavor-search-clear]').click();assert.equal(input.value,'');assert.equal(p.w.document.activeElement,input);assert(p.q('[data-flavor-card="1"]').textContent.includes('Garlic & Parmesan'));}finally{p.close();}
    });
    await test('Missing or unavailable flavors cannot silently complete a first serving',async()=>{
        const p=await picker({selected:[{flavor_id:1,pieces:3},{flavor_id:99,pieces:3}],available:flavors.slice(0,1)});try{assert(p.q('[data-flavor-unavailable]'));assert(p.q('button[type=submit]').disabled);assert.throws(()=>p.read());}finally{p.close();}
    });
    await test('Unpaid historical choices route to review before payment instead of failing after collection',async()=>withApp('cashier',async a=>{
        a.routes.cashier['/api/order'].service_plan.first_flavors=[{flavor_id:fixture.meta.flavor_id,pieces:6}];await a.app.checkout(fixture.meta.pending_order_id);assert(a.q('.flavor-picker'));assert(!a.document.querySelector('[name=method]'));assert(a.q('#dialog-form button[type=submit]').disabled);assert.equal(a.calls.filter(x=>x.path==='/api/payments').length,0);
    }));
    await test('Cancelling Clear order preserves the flavor choices and kitchen note',async()=>withApp('cashier',async a=>{
        await a.nav('pos');const item=a.routes.cashier['/api/menu'].items.find(x=>Number(x.is_unli));await a.app.actions['cart-add'](String(item.id));change(a,'[name=cart_table_id]',fixture.meta.table_id);a.fill('[name=cart_service_note]','Synthetic keep this note');await a.click('[data-act=cart-first-flavors]');await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');await a.submit('#dialog-form');a.w.confirm=()=>false;await a.click('[data-act=cart-clear]');assert.equal(a.q('[name=cart_service_note]').value,'Synthetic keep this note');assert(a.q('.order-service-box').textContent.includes('Two flavors per diner selected.'));
    }));
    await test('Removing the last Unli line clears its first-serving choices before a regular order saves',async()=>withApp('cashier',async a=>{
        await a.nav('pos');const items=a.routes.cashier['/api/menu'].items,unli=items.find(x=>Number(x.is_unli)),regular=items.find(x=>!Number(x.is_unli));await a.app.actions['cart-add'](String(unli.id));change(a,'[name=cart_table_id]',fixture.meta.table_id);await a.click('[data-act=cart-first-flavors]');await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');await a.submit('#dialog-form');await a.app.actions['cart-add'](String(regular.id));await a.app.actions['cart-minus'](unli.id+':0');const fetch=a.w.fetch;let body;a.w.fetch=async(url,init={})=>String(url)==='/api/orders'&&init.body?(body=JSON.parse(init.body),reply({id:fixture.meta.pending_order_id})):fetch(url,init);await a.click('[data-act=cart-save]');assert.deepEqual(body.first_flavors,[]);assert(!body.items.some(x=>x.menu_item_id===unli.id));
    }));
    await test('Table search, availability filters and clear state remain usable after refresh',async()=>withApp('owner',async a=>{
        await a.nav('tables');await a.click('[data-table-filter=available]');assert.equal(a.document.querySelectorAll('.dining-table').length,1);a.fill('#table-search','no match');assert(a.q('[data-table-reset]'));await a.click('[data-table-refresh]');assert.equal(a.q('#table-search').value,'no match');assert.equal(a.q('[data-table-filter=available]').getAttribute('aria-pressed'),'true');await a.click('[data-table-reset]');assert.equal(a.document.querySelectorAll('.dining-table').length,3);assert.equal(a.document.activeElement,a.q('#table-search'));
    }));
    await test('Menu table editor excludes occupied regular visits, not only Unli groups',async()=>withApp('owner',async a=>{
        const occupied=a.routes.owner['/api/menu'].tables.find(t=>t.visit_id);occupied.active_session_count=0;await a.nav('catalog');await a.click('[data-act=catalog-tab][data-id=tables]');assert(!a.document.querySelector('[data-act=table-edit][data-id="'+occupied.id+'"]'));assert(a.q('#content').textContent.includes('Release the table'));
    }));
    await test('Held kitchen orders hide preparation and handoff but retain cancellation',async()=>withApp('kitchen',async a=>{
        const regular=a.routes.kitchen['/api/service/kitchen'].items[0];regular.service_hold=1;regular.status='ready';for(const s of a.routes.kitchen['/api/sessions-initial'].items)s.service_hold=1;await a.nav('kitchen');assert(!a.document.querySelector('[data-act=food-ticket-status]'));assert(!a.document.querySelector('[data-act=batch-prep]'));assert(!a.document.querySelector('[data-act=initial-served]'));assert(a.q('[data-act=food-ticket-cancel]'));
    }));
    await test('Day-closing table shortcut opens the table workspace',async()=>withApp('owner',async a=>{
        await a.nav('reports');await a.click('[data-report-day]');assert(a.q('[data-act=closing-task][data-id=tables]'));await a.click('[data-act=closing-task][data-id=tables]');assert.equal(a.q('#content h1').textContent,'Tables & dining');assert(!a.q('#modal').open);
    }));
    await test('Order filters show an inline reversed-date error without sending a search',async()=>withApp('cashier',async a=>{
        await a.nav('orders');const before=a.calls.filter(x=>x.path==='/api/orders').length;a.fill('[name=order_from]','2026-11-25');a.fill('[name=order_to]','2026-11-20');await a.click('[data-act=order-search]');assert.equal(a.calls.filter(x=>x.path==='/api/orders').length,before);assert.equal(a.document.activeElement,a.q('[name=order_to]'));assert.equal(a.q('[name=order_to]').getAttribute('aria-invalid'),'true');
    }));
    await test('Selecting an additional order item starts at one and irrelevant student evidence is hidden',async()=>withApp('cashier',async a=>{
        await a.app.orderDetail(fixture.meta.pending_order_id);await a.click('[data-act=order-edit]');assert(a.q('[name=add_quantity]').disabled);assert(a.q('#edit-student-evidence').hidden);const regular=a.routes.cashier['/api/menu'].items.find(x=>!Number(x.is_unli));change(a,'[name=add_item]',regular.id);assert.equal(a.q('[name=add_quantity]').value,'1');assert.equal(a.q('[name=add_quantity]').min,'1');assert(!a.q('[name=add_quantity]').disabled);change(a,'[name=add_item]','');assert.equal(a.q('[name=add_quantity]').value,'0');assert(a.q('[name=add_quantity]').disabled);
    }));
    await test('Cash and noncash payment controls preserve cash tender and never claim receipt verification automatically',async()=>withApp('cashier',async a=>{
        await a.app.checkout(fixture.meta.pending_order_id);a.fill('[name=amount]','500.00');change(a,'[name=method]','gcash');assert.equal(a.q('[name=amount]').value,'449.00');assert(a.q('[name=amount]').readOnly);assert(a.q('#change-preview').textContent.includes('to verify'));assert(!a.q('[name=merchant_verified]').checked);change(a,'[name=method]','cash');assert.equal(a.q('[name=amount]').value,'500.00');assert(!a.q('[name=amount]').readOnly);
    }));
    await test('Receipt settings keep an intentionally empty thank-you message and freeze pending edits',async()=>withApp('owner',async a=>{
        a.routes.owner['/api/billing/settings'].profile.footer_note='';await a.nav('billing');assert.equal(a.q('[name=footer_note]').value,'');const fetch=a.w.fetch;let release;a.w.fetch=async(url,init={})=>String(url)==='/api/billing/summary-settings'?new Promise(resolve=>release=()=>resolve(reply({message:'Saved'}))):fetch(url,init);const form=a.q('[data-form=summary-settings]');form.dispatchEvent(new a.w.Event('submit',{bubbles:true,cancelable:true}));await settle();assert(form.inert);assert.equal(form.getAttribute('aria-busy'),'true');release();await settle();assert.equal(a.q('[name=footer_note]').value,'');
    }));
    await test('Kitchen polling restores button focus and visibly reports interrupted updates',async()=>withApp('kitchen',async a=>{
        await a.nav('kitchen');a.q('[data-act=refresh]').focus();await a.app.refreshOperationalQueue();assert.equal(a.document.activeElement,a.q('[data-act=refresh]'));const fetch=a.w.fetch;a.w.fetch=async(url,init)=>String(url).includes('poll=1')?Promise.reject(new Error('Synthetic offline')):fetch(url,init);await a.app.refreshOperationalQueue();assert.equal(a.q('[data-queue-status]').dataset.stale,'true');assert(a.q('[data-queue-status]').textContent.includes('last loaded'));a.w.fetch=fetch;await a.app.refreshOperationalQueue();assert.equal(a.q('[data-queue-status]').dataset.stale,'false');
    }));
    await test('An older in-flight kitchen poll cannot overwrite a newer completed action',async()=>withApp('kitchen',async a=>{
        await a.nav('kitchen');const fetch=a.w.fetch,releases=[];a.w.fetch=async(url,init={})=>{const response=await fetch(url,init);if(String(url).includes('poll=1'))return new Promise(resolve=>releases.push(()=>resolve(response)));if(String(url)==='/api/service/kitchen/status')a.routes.kitchen['/api/service/kitchen'].items[0].status='ready';return response;};const poll=a.app.refreshOperationalQueue();await settle();const ticket=a.routes.kitchen['/api/service/kitchen'].items[0];await a.app.actions['food-ticket-status'](ticket.id+':'+ticket.record_version+':ready');assert(a.q('.regular-kitchen').textContent.includes('Ready to serve'));releases.forEach(fn=>fn());await poll;assert(a.q('.regular-kitchen').textContent.includes('Ready to serve'));
    }));
    await test('Closing refresh preserves the physical count and explanation while requiring fresh confirmation',async()=>withApp('owner',async a=>{
        const r=a.routes.owner['/api/days/preview'];r.operational_blockers=[];r.current_day={...r.day,status:'open',record_version:1};await a.nav('reports');await a.click('[data-report-day]');a.fill('[name=counted_cash]','1500.25');a.fill('[name=variance_reason]','Synthetic counted difference');a.q('[name=confirm]').checked=true;r.expected_cash+=100;await a.click('[data-closing-refresh]');assert.equal(a.q('[name=counted_cash]').value,'1500.25');assert.equal(a.q('[name=variance_reason]').value,'Synthetic counted difference');assert(!a.q('[name=confirm]').checked);assert(a.q('#modal').textContent.includes('Latest figures loaded'));
    }));
    await test('A fresh closed-day status suppresses close controls despite a cached-open list',async()=>withApp('owner',async a=>{
        const r=a.routes.owner['/api/days/preview'];r.current_day={...r.day,status:'closed',record_version:2};r.counted_cash=r.expected_cash;r.variance=0;await a.nav('reports');await a.click('[data-report-day]');assert(!a.document.querySelector('[name=counted_cash]'));assert(!a.document.querySelector('#dialog-form button[type=submit]'));assert(a.q('#modal').textContent.includes('saved closing snapshot'));
    }));
    await test('Stale closing figures disable resubmission and focus an explicit refresh that retains cash',async()=>withApp('owner',async a=>{
        const r=a.routes.owner['/api/days/preview'];r.operational_blockers=[];r.current_day={...r.day,status:'open',record_version:1};await a.nav('reports');await a.click('[data-report-day]');a.fill('[name=counted_cash]',(r.expected_cash/100).toFixed(2));a.q('[name=confirm]').checked=true;const fetch=a.w.fetch;a.w.fetch=async(url,init={})=>String(url)==='/api/days/close'?{status:409,json:async()=>({ok:false,error:{code:'STALE_REPORT',message:'Ledger changed.'}})}:fetch(url,init);await a.submit('#dialog-form');assert(a.q('#dialog-form button[type=submit]').disabled);assert.equal(a.document.activeElement,a.q('[data-closing-refresh]'));const count=a.q('[name=counted_cash]').value;await a.click('[data-closing-refresh]');assert.equal(a.q('[name=counted_cash]').value,count);assert(!a.q('[name=confirm]').checked);assert(!a.q('#dialog-form button[type=submit]').disabled);
    }));
    await test('Changing benefit type resets document-specific details and verification assertions',async()=>withApp('cashier',async a=>{
        a.routes.cashier['/api/menu'].discounts=[{id:71,name:'Synthetic senior benefit',kind:'senior',status:'active'},{id:72,name:'Synthetic PWD benefit',kind:'pwd',status:'active'}];a.routes.cashier['/api/billing/verification-guide']={sources:[{id:'synthetic-senior',name:'Synthetic issuer',benefits:['senior'],url:'',scope:''},{id:'synthetic-pwd',name:'Synthetic issuer',benefits:['pwd'],url:'',scope:''}]};await a.app.orderDetail(fixture.meta.pending_order_id);await a.click('[data-act=discount]');a.fill('[name=id_number]','SYNTHETIC-ONLY');a.fill('[name=issuing_office]','Synthetic issuer');for(const n of ['physically_verified','holder_matches_document','document_details_checked','signature_collected'])a.q('[name='+n+']').checked=true;change(a,'[name=registry_check]','operator_matched');change(a,'[name=registry_source]','synthetic-senior');change(a,'[name=discount_id]','72');assert.equal(a.q('[name=id_number]').value,'');assert.equal(a.q('[name=issuing_office]').value,'');assert.equal(a.q('[name=registry_check]').value,'not_checked');assert.equal(a.q('[name=registry_source]').value,'none');assert.equal(a.q('[name=document_type]').value,'pwd_id');for(const n of ['physically_verified','holder_matches_document','document_details_checked','signature_collected'])assert(!a.q('[name='+n+']').checked);
    }));
    await test('Creating a replacement receipt link explains invalidation and waits for confirmation',async()=>withApp('cashier',async a=>{
        await a.app.actions['qr-rotate']('42');assert(a.q('#modal').textContent.includes('previously shared'));assert.equal(a.calls.filter(x=>x.path==='/api/invoices/qr').length,0);await a.click('[data-act=close-modal]');assert.equal(a.calls.filter(x=>x.path==='/api/invoices/qr').length,0);
    }));
    await test('Validation opens collapsed menu options before focusing a required field',async()=>withApp('owner',async a=>{
        await a.nav('catalog');await a.click('[data-act=menu-new]');a.fill('[name=name]','Synthetic menu item');a.fill('[name=category]','Synthetic category');a.fill('[name=price]','100.00');a.fill('[name=wing_pieces]','');const detail=a.q('[name=wing_pieces]').closest('details');detail.open=false;await a.submit('#dialog-form');assert(detail.open);assert.equal(a.document.activeElement,a.q('[name=wing_pieces]'));assert.equal(a.q('[name=wing_pieces]').getAttribute('aria-invalid'),'true');assert.equal(a.calls.filter(x=>x.path==='/api/catalog/menu-save').length,0);
    }));
    const sources=['app.js','app.css','service-v064.js','service-v064.css','flavor-picker-v072.js'];
    const result={release:'0.7.2',generated_at:new Date().toISOString(),passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,scope:'Actual JavaScript module and app DOM interactions with disposable PHP-generated responses; no rendered browser or external account effects.',sources:Object.fromEntries(sources.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(base,'public/assets',file))).digest('hex')])),checks};
    fs.writeFileSync(path.join(base,'tests/workspace-ux-v072-results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
