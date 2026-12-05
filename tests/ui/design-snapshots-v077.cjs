/* Static design inspection fixtures from the actual app DOM and current CSS.
 *
 * Run with Node --experimental-vm-modules. Set ECIPOMS_PHP and
 * ECIPOMS_DOM_MODULES as for frontend-contracts-v070.cjs, then pass an output
 * directory as the first argument. No browser, SMTP or external API is used.
 * Generated HTML is inert: it has the captured DOM/CSS but no app scripts.
 */
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const base=path.resolve(process.env.ECIPOMS_QA_SOURCE||path.resolve(__dirname,'../..'));
const {openApp,fixture,settle}=require(path.join(base,'tests/ui/frontend-contracts-v070.cjs'));
const selected=new Set((process.env.ECIPOMS_QA_VIEWS||'').split(',').filter(Boolean));
const output=path.resolve(process.argv[2]||path.join(base,'tests/ui/design-snapshots-v077'));
const styles=['app.css','auth-v064.css','inventory-v064.css','reports-v064.css','payment-qr-v064.css','service-v064.css'];
const modules=['app.js','auth-v064.js','inventory-v064.js','reports-v064.js','payment-qr-v064.js','service-v064.js','flavor-picker-v072.js'];
const copy=value=>JSON.parse(JSON.stringify(value));
const digest=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
const sourceBytes=Object.fromEntries([...styles,...modules].map(name=>[name,fs.readFileSync(path.join(base,'public/assets',name))]));
const sourceHashes=Object.fromEntries(Object.entries(sourceBytes).map(([name,bytes])=>[name,digest(bytes)]));
const captures=[];
fs.mkdirSync(output,{recursive:true});

function change(a,selector,value){
    const field=a.q(selector);field.value=String(value);
    field.dispatchEvent(new a.w.Event('change',{bubbles:true}));
}

function addFlavorFixtures(a,role){
    const list=a.routes[role]['/api/flavors'];
    for(const [index,name] of ['Honey garlic','Garlic parmesan','Smoky barbecue','Salted egg','Buffalo','Spicy Korean'].entries()){
        list.push({...copy(list[0]),id:101+index,name:'Synthetic '+name,family:index>3?'heat':'wing',spice_level:index>3?2:0});
    }
}

function addMenuFixtures(a,role){
    const menu=a.routes[role]['/api/menu'],tea=menu.items.find(item=>!Number(item.is_unli));
    const drinks=[['Iced latte','Espresso and milk, served over ice.',12000,'12 oz'],['Matcha latte','Creamy green tea with milk.',14000,'16 oz'],['Strawberry cooler','A chilled strawberry drink.',9500,'16 oz']];
    const food=[['Fries','Golden fries with a light salt seasoning.',9900],['Chicken rice bowl','Chicken and steamed rice with a savory sauce.',14900],['Club sandwich','Toasted sandwich with chicken and vegetables.',16900]];
    drinks.forEach(([name,description,price,size_label],index)=>menu.items.push({...copy(tea),id:101+index,name:'Synthetic '+name,description,price,regular_price:price,size_label}));
    food.forEach(([name,description,price],index)=>menu.items.push({...copy(tea),id:201+index,name:'Synthetic '+name,description,price,regular_price:price,size_label:'',category:'Food',section:'Food',category_path:['Food']}));
}

function addStockFixtures(a){
    const data=a.routes.inventory['/api/inventory'],stock=data.items[0];
    data.items.push({...copy(stock),id:102,name:'Synthetic milk',unit:'liter',current_stock:20000,usable_stock:20000,allocated_stock:20000,expiring_stock:20000,reorder_level:50000,target_stock:100000,incoming_stock:40000,suggested_order:40000,known_value:18000});
    data.items.push({...copy(stock),id:103,name:'Synthetic rice',unit:'kilogram',expiry_mode:'optional',current_stock:250000,usable_stock:250000,allocated_stock:250000,expiring_stock:0,reorder_level:100000,target_stock:400000,next_expiry:null,known_value:150000});
    data.items.push({...copy(stock),id:104,name:'Synthetic iced-tea mix',unit:'gram',current_stock:0,usable_stock:0,allocated_stock:0,expiring_stock:0,reorder_level:1000000,target_stock:3000000,next_expiry:null,known_value:0,suggested_order:3000000});
}

function addInventoryDetailFixtures(a){
    const data=a.routes.inventory['/api/inventory'],item=data.items[0];
    data.counts=[{id:91,inventory_id:item.id,inventory_version:item.record_version,item_name:item.name,unit:item.unit,recorded_by:fixture.users.inventory.id,recorded_by_name:'Synthetic inventory employee with a long display name',counted_at:fixture.meta.server_time,expected_stock:item.current_stock,counted_stock:110000,variance:-10000,notes:'Synthetic count note: checked the kitchen chiller and the receiving shelf.',reviewed_at:null}];
    data.counts_page={page:0,page_size:50,total:1,has_more:false};
    const order={id:91,reference:'PO-SYNTHETIC-000091',status:'ordered',supplier_id:data.suppliers[0].id,supplier_name_snapshot:'Synthetic supplier and cold-chain distribution company',requested_by:fixture.users.inventory.id,requested_by_name:'Synthetic inventory employee with a long display name',reviewed_by_name:'Synthetic Business Owner',expected_on:data.business_date,estimated_total:60000,notes:'Synthetic purchasing note: confirm delivery time and item temperature before receiving.',record_version:1,lines:[{id:91,inventory_id:item.id,item_name_snapshot:item.name,unit:item.unit,quantity_ordered:300000,quantity_received:100000,remaining_quantity:200000,unit_cost:2000,line_total:60000}],events:[{created_at:fixture.meta.server_time,action:'draft_saved',recorded_by_name:'Synthetic inventory employee',notes:'Restock for weekend service.'},{created_at:fixture.meta.server_time,action:'approve',recorded_by_name:'Synthetic Business Owner',notes:'Quantities and costs checked.'}],receipts:[]};
    a.routes.inventory['/api/inventory/purchase-orders']={orders:[order],page:{page:0,page_size:50,total:1,has_more:false}};
}

function addStaffFixtures(a){
    const staff=a.routes.owner['/api/staff/access'];
    const model=staff.users.find(u=>!Number(u.is_owner)&&u.role==='cashier')||staff.users[0];
    staff.users.push({...copy(model),id:991,full_name:'Maria Alexandra Villanueva de la Cruz',username:'maria.alexandra',email:'maria.alexandra.villanueva.registering.employee@example.invalid',status:'pending',is_owner:0,role:'unassigned',profile_label:'Unassigned',requested_role:'kitchen',record_version:1,contacts:{phone:'+63 917 000 0123',emergency_name:'Juan Miguel Villanueva de la Cruz',emergency_relationship:'Brother / emergency contact',emergency_phone:'+63 918 000 0456'}});
    staff.users.push({...copy(model),id:992,full_name:'Synthetic inactive inventory employee',username:'inactive.inventory',email:'inactive.inventory.employee@example.invalid',status:'inactive',is_owner:0,role:'inventory',profile_label:'Inventory Staff',requested_role:'inventory',record_version:1,contacts:{phone:'',emergency_name:'',emergency_relationship:'',emergency_phone:''}});
    staff.users.push({...copy(model),id:993,full_name:'Synthetic registration not approved',username:'rejected.employee',email:'unapproved.employee@example.invalid',status:'rejected',is_owner:0,role:'unassigned',profile_label:'Unassigned',requested_role:'cashier',record_version:1,contacts:{phone:'',emergency_name:'',emergency_relationship:'',emergency_phone:''}});
}

function addOwnerFixtures(a){
    const staff=a.routes.owner['/api/staff/access'];
    const owners=staff.users.filter(user=>Number(user.is_owner)===1).map(user=>({...copy(user),usable:true,is_current_staff:Number(user.id)===Number(fixture.users.owner.id),can_demote:true,can_deactivate:true}));
    const now=Date.now(),stamp=offset=>new Date(now+offset).toISOString().slice(0,19).replace('T',' ');
    const invitations=[
        {id:91,email:'new-owner@example.invalid',status:'pending',expires_at:stamp(300000),created_at:stamp(0),record_version:1,invited_by_name:owners[0].full_name,can_revoke:true},
        {id:90,email:'previous-invite@example.invalid',status:'expired',expires_at:stamp(-86400000),created_at:stamp(-86700000),record_version:1,invited_by_name:owners[0].full_name,can_revoke:false}
    ];
    a.routes.owner['/api/owners']={items:owners,invitations,active_owner_count:owners.length,current_staff_id:fixture.users.owner.id,roles:copy(staff.roles),limits:{items:100,invitations:100,items_total:owners.length,invitations_total:invitations.length,items_truncated:false,invitations_truncated:false}};
}

function capture(a,name,title,{notes=[],widths=[1440,900,390]}={}){
    if(selected.size&&!selected.has(name))return;
    assert.deepEqual(a.errors,[],'Unexpected app DOM/runtime errors in '+name);
    const original=a.document.documentElement,html=original.cloneNode(true),head=html.querySelector('head');
    html.lang='en';
    head.replaceChildren();
    const meta=(name,content)=>{const element=a.document.createElement('meta');element.name=name;element.content=content;head.append(element);};
    const charset=a.document.createElement('meta');charset.setAttribute('charset','utf-8');head.append(charset);
    meta('viewport','width=device-width, initial-scale=1');
    meta('color-scheme','light');
    meta('ecipoms-fixture','Synthetic static DOM snapshot; no app scripts, live accounts, payments or external requests.');
    const heading=a.document.createElement('title');heading.textContent=title+' — EC-IPOMS synthetic design snapshot';head.append(heading);
    for(const name of styles){const element=a.document.createElement('style');element.dataset.source=name;element.dataset.sha256=sourceHashes[name];element.textContent=sourceBytes[name].toString('utf8');head.append(element);}
    for(const element of html.querySelectorAll('script,link[rel=stylesheet]'))element.remove();
    const inputs=[...original.querySelectorAll('input')],savedInputs=[...html.querySelectorAll('input')];
    inputs.forEach((element,index)=>{
        const saved=savedInputs[index];
        if(!['file','password'].includes(element.type))saved.setAttribute('value',element.value);
        else saved.removeAttribute('value');
        saved.toggleAttribute('checked',element.checked);saved.toggleAttribute('disabled',element.disabled);
    });
    const textareas=[...original.querySelectorAll('textarea')],savedTextareas=[...html.querySelectorAll('textarea')];
    textareas.forEach((element,index)=>{savedTextareas[index].textContent=element.value;});
    const options=[...original.querySelectorAll('option')],savedOptions=[...html.querySelectorAll('option')];
    options.forEach((element,index)=>{savedOptions[index].toggleAttribute('selected',element.selected);});
    const externalImages=[...html.querySelectorAll('img[src]')].map(image=>image.getAttribute('src')).filter(src=>!src.startsWith('data:'));
    assert.equal(externalImages.length,0,'Snapshot must not need external image files: '+name);
    const text='<!doctype html>\n'+html.outerHTML+'\n';
    fs.writeFileSync(path.join(output,name+'.html'),text);
    captures.push({file:name+'.html',title,bytes:Buffer.byteLength(text),sha256:digest(text),suggested_widths:widths,open_dialogs:[...original.querySelectorAll('dialog[open]')].map(dialog=>dialog.querySelector('h2,h1')?.textContent||dialog.id),notes});
    console.log('SNAPSHOT '+name+'.html');
}

async function withApp(role,work,options={}){
    const a=await openApp(role,options);
    try{await work(a);}finally{a.close();}
}

(async()=>{
    await withApp(null,async a=>{
        capture(a,'01-login','Sign in');
        await a.submit('form.aa-form');
        capture(a,'02-login-errors','Sign in — both fields empty');
        await a.click('[data-aa-action=register]');
        capture(a,'13-register-employee','Create employee account');
        await a.click('[data-aa-action=login]');
        await a.click('[data-aa-action=owner]');
        capture(a,'14-first-owner','First Business Owner setup');
        await a.click('[data-aa-action=login]');
        await a.click('[data-aa-action=forgot]');
        capture(a,'15-forgot-password','Password recovery email link');
    },{authOptions:{owner_setup_allowed:true,employee_registration_allowed:true}});

    await withApp('cashier',async a=>{
        addFlavorFixtures(a,'cashier');addMenuFixtures(a,'cashier');
        await a.nav('pos');
        const items=a.routes.cashier['/api/menu'].items,unli=items.find(item=>Number(item.is_unli)),tea=items.find(item=>!Number(item.is_unli));
        await a.app.actions['cart-add'](String(unli.id));
        await a.app.actions['cart-add'](String(tea.id));
        change(a,'[name=cart_table_id]',fixture.meta.table_id);
        a.fill('[name=cart_service_note]','Synthetic note: serve drinks first.');
        await a.click('[data-act=cart-first-flavors]');
        await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');
        await a.click('[data-flavor-toggle="'+fixture.meta.second_flavor_id+'"]');
        capture(a,'05-first-serving-flavors','First serving — two selected flavors',{notes:['Actual cart flavor dialog; synthetic menu adds six extra available flavors. No order or payment is submitted.']});
        await a.submit('#dialog-form');
        capture(a,'03-pos-cart','Point of sale — a populated cart',{notes:['Additional synthetic menu rows populate the real menu grid. First flavors are saved only in the local cart draft.']});
        await a.nav('tables');
        capture(a,'04-tables','Tables and dining');

        const session=a.routes.cashier['/api/sessions'].items[0];
        Object.assign(session,{status:'active',effective_status:'active',batch_status:'served',roster_required:true,roster_registered:true,active_diners:1,waiting_diners:0,naming_mode:'individual',start_time:fixture.meta.server_time,deadline:new Date(Date.now()+3600000).toISOString().slice(0,19).replace('T',' '),remaining_seconds:3600});
        session.diners=[{id:81,session_id:session.id,display_name:'Synthetic diner',package_name:'Synthetic Unli wings',status:'active',effective_status:'active',started_at:fixture.meta.server_time,deadline:session.deadline,remaining_seconds:3600,includes_rice:0,includes_drinks:0,includes_fries:0,record_version:1}];
        await a.nav('sessions');
        await a.click('[data-act=refill-add]');
        await a.submit('#dialog-form');
        await a.click('[data-flavor-toggle="'+fixture.meta.flavor_id+'"]');
        capture(a,'06-refill-flavors','Refill — one three-piece portion',{notes:['Active diner/session state is synthetic because the base fixture starts before first serving. Actual refill chooser and flavor module are used; no refill request is submitted.']});
        a.q('#modal').close();
        await a.nav('account');
        a.q('.aa-security-section').open=true;
        capture(a,'10-my-account','My account — personal details and password settings');
    });

    await withApp('kitchen',async a=>{
        await a.nav('kitchen');capture(a,'07-kitchen','Kitchen queue');
    });

    await withApp('inventory',async a=>{
        addStockFixtures(a);addInventoryDetailFixtures(a);await a.nav('inventory');
        capture(a,'08-inventory-stock','Inventory — stock levels',{notes:['Three additional synthetic stock rows show low stock, different units, and an empty item. No inventory mutations are submitted.']});
        await a.click('[data-inv=tab][data-id=lots]');capture(a,'27-inventory-batches','Inventory — batches and expiry');
        await a.click('[data-inv=tab][data-id=orders]');capture(a,'28-inventory-purchasing','Inventory — purchase orders');
        await a.click('[data-inv=po-view]');capture(a,'29-inventory-order-detail','Inventory — purchase order details');a.q('#modal').close();
        await a.click('[data-inv=po-receive]');await a.click('#inv-receive-all');capture(a,'30-inventory-receive','Inventory — delivery receiving and batch expiry');a.q('#modal').close();
        await a.click('[data-inv=po-new]');capture(a,'31-inventory-request','Inventory — new purchase request');a.q('#modal').close();
        await a.click('[data-inv=tab][data-id=history]');change(a,'[data-inv-filter=history]','counts');await settle();
        await a.click('[data-inv=count-view]');capture(a,'32-inventory-count-detail','Inventory — physical stock count details');a.q('#modal').close();
    });

    await withApp('owner',async a=>{
        addOwnerFixtures(a);addStaffFixtures(a);
        await a.nav('dashboard');capture(a,'33-overview','Overview — shortcuts and operations');
        await a.app.orderDetail(fixture.meta.pending_order_id);await settle();capture(a,'34-order-pending','Order detail — pending payment');
        const order=a.routes.owner['/api/order'];order.order.status='paid';order.order.created_by_name='Synthetic employee with a long display name';
        order.payment={id:91,settled_amount:order.order.total_amount,method:'gcash',created_at:fixture.meta.server_time,collected_by_name:'Synthetic cashier with a long display name',refund_guard:0};
        await a.app.orderDetail(fixture.meta.pending_order_id);await settle();capture(a,'35-order-paid','Order detail — paid with employee attribution',{notes:['Payment status and attribution are synthetic presentation data. No payment is submitted.']});
        order.order.status='cancelled';order.payment=null;
        await a.app.orderDetail(fixture.meta.pending_order_id);await settle();capture(a,'36-order-cancelled','Order detail — cancelled');
        a.routes.owner['/api/approvals']={items:[{id:91,action:'order.edit',target_id:fixture.meta.pending_order_id,target_version:1,requester:'Synthetic cashier',reason:'Synthetic correction: customer requested a different combination before payment.',payload:JSON.stringify({items:[{name:'Synthetic chicken rice bowl',quantity:2,options:{serving:'regular',note:'Serve drinks first.'}}],service_note:'Keep the existing table session.'}),payload_hash:'synthetic-payload-digest',decisions:[{full_name:'Synthetic independent reviewer',decision:'approve'}],quorum:2,owner_only:true,status:'pending',effective_status:'pending',expires_at:fixture.meta.server_time,can_decide:false,can_execute:false}],page:0,page_size:50,total:1,has_more:false};
        await a.nav('approvals');await a.click('[data-act=approval-review]');capture(a,'37-proposal-detail','Approval — grouped proposed values');a.q('#modal').close();
        await a.nav('reports');capture(a,'16-reports-initial','Reports — before generating a report');change(a,'#reports-filter-form [name=type]','sales');await a.submit('#reports-filter-form');
        assert(a.document.querySelector('#report-output'));
        capture(a,'09-sales-report','Reports — generated sales summary');
        await a.nav('users');
        assert(a.document.querySelector('[data-aa-staff="991"]'),'Synthetic pending registration must be visible');
        capture(a,'17-staff-pending','Staff access — pending registration with a long name and email');
        const privateContacts=a.q('[data-aa-staff="991"] .aa-contact-details');privateContacts.open=true;
        capture(a,'18-staff-private-contacts','Staff access — private contacts expanded');
        await a.click('[data-aa-filter=active]');capture(a,'19-staff-active','Staff access — active employees');
        await a.click('[data-aa-filter=inactive]');capture(a,'20-staff-inactive','Staff access — inactive employee');
        await a.click('[data-aa-filter=rejected]');capture(a,'21-staff-rejected','Staff access — unapproved registration');
        a.fill('#aa-staff-search','NoSuchSyntheticEmployee');await settle();
        capture(a,'22-staff-empty-search','Staff access — no search matches');
        await a.click('[data-aa-clear]');await a.click('[data-aa-filter=all]');
        capture(a,'11-staff-access','Staff access — all employees');
        await a.click('[data-aa-access-view=owners]');
        await a.click('[data-aa-owner-open-invite]');
        capture(a,'12-owners','Business Owners — list and invitation form',{notes:['The existing PHP fixture supplies two synthetic owners; invitation statuses and owner permission flags are synthetic additions through mocked /api/owners. No invite, access change, or email is sent.']});
        a.q('[data-aa-owner-invite]').open=false;
        await a.click('[data-aa-owner-change][data-aa-owner-operation=demote]');
        capture(a,'23-owner-change','Business Owners — change access editor');
        await a.nav('paymentSettings');
        capture(a,'24-payment-empty','Payment QR — no image uploaded');
        const svg='<svg xmlns="http://www.w3.org/2000/svg" width="320" height="320" viewBox="0 0 320 320"><rect width="320" height="320" fill="white"/><rect x="22" y="22" width="276" height="276" fill="none" stroke="#333" stroke-width="6"/><text x="160" y="146" text-anchor="middle" font-family="Arial" font-size="24">SYNTHETIC</text><text x="160" y="180" text-anchor="middle" font-family="Arial" font-size="16">NOT A PAYMENT QR</text></svg>';
        a.setQr({configured:true,recipient_name:'Synthetic Café Receiving Account',version:1,image_data_url:'data:image/svg+xml;base64,'+Buffer.from(svg).toString('base64'),updated_at:fixture.meta.server_time});
        await a.nav('paymentSettings');
        capture(a,'25-payment-configured','Payment QR — configured synthetic preview',{notes:['The illustration is explicitly not a real or scannable payment QR. No real owner image, payee or bank information is used.']});
        await a.click('#qr-preview-expand');
        capture(a,'26-payment-expanded','Payment QR — enlarged synthetic preview');
    });

    const changed=[...styles,...modules].filter(name=>digest(fs.readFileSync(path.join(base,'public/assets',name)))!==sourceHashes[name]);
    const manifest={release:'0.7.7',generated_at:new Date().toISOString(),scope:'Actual application DOM generated in jsdom with synthetic mocked HTTP and fresh disposable PHP fixtures. All six current stylesheets are embedded in shell order. No browser layout, native UI, live accounts, SMTP or payment claim.',styles_in_order:styles,source_sha256:sourceHashes,source_changed_during_capture:changed,snapshot_count:captures.length,snapshots:captures.sort((a,b)=>a.file.localeCompare(b.file)),limitations:['Static HTML contains no application scripts; controls are captured visual states, not interactive demos.','jsdom does not measure layout, mobile overflow, native dialog top-layer placement, or backdrop rendering. Offline document rendering may differ from browsers.','Suggested widths are inspection targets only. No width-specific rendering is performed by this helper.','Sparse synthetic fixture data does not represent production scale; per-view additions are listed with each snapshot.','Payment settings use an explicitly marked synthetic illustration, not a real QR. Payment scanning and receipt verification are not tested.']};
    fs.writeFileSync(path.join(output,'manifest.json'),JSON.stringify(manifest,null,2)+'\n');
    const links=captures.map(item=>'<li><a href="'+item.file+'">'+item.title+'</a></li>').join('\n');
    fs.writeFileSync(path.join(output,'index.html'),'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>EC-IPOMS design snapshots</title><body><h1>EC-IPOMS v0.7.7 design snapshots</h1><p>Synthetic static HTML from the actual application modules. No browser-rendering claim. See manifest.json for hashes, capture details and limitations.</p><ol>'+links+'</ol></body></html>\n');
    console.log(JSON.stringify({snapshots:captures.length,output,source_changed_during_capture:changed}));
    if(changed.length)process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
