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
const {openApp,fixture,settle}=require('./frontend-contracts-v070.cjs');

const base=path.resolve(__dirname,'../..');
const output=path.resolve(process.argv[2]||path.join(base,'tests/ui/design-snapshots-v074'));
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

function capture(a,name,title,{notes=[],widths=[1440,390]}={}){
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
        addStockFixtures(a);await a.nav('inventory');
        capture(a,'08-inventory-stock','Inventory — stock levels',{notes:['Three additional synthetic stock rows show low stock, different units, and an empty item. No inventory mutations are submitted.']});
    });

    await withApp('owner',async a=>{
        addOwnerFixtures(a);
        await a.nav('reports');change(a,'#reports-filter-form [name=type]','sales');await a.submit('#reports-filter-form');
        assert(a.document.querySelector('#report-output'));
        capture(a,'09-sales-report','Reports — generated sales summary');
        await a.nav('users');await a.click('[data-aa-filter=all]');
        capture(a,'11-staff-access','Staff access — all employees');
        await a.click('[data-aa-access-view=owners]');
        await a.click('[data-aa-owner-open-invite]');
        capture(a,'12-owners','Business Owners — list and invitation form',{notes:['The existing PHP fixture supplies two synthetic owners; invitation statuses and owner permission flags are synthetic additions through mocked /api/owners. No invite, access change, or email is sent.']});
    });

    const changed=[...styles,...modules].filter(name=>digest(fs.readFileSync(path.join(base,'public/assets',name)))!==sourceHashes[name]);
    const manifest={release:'0.7.4',generated_at:new Date().toISOString(),scope:'Actual application DOM generated in jsdom with synthetic mocked HTTP and fresh disposable PHP fixtures. All six current stylesheets are embedded in shell order. No browser layout, native UI, live accounts, SMTP or payment claim.',styles_in_order:styles,source_sha256:sourceHashes,source_changed_during_capture:changed,snapshot_count:captures.length,snapshots:captures.sort((a,b)=>a.file.localeCompare(b.file)),limitations:['Static HTML contains no application scripts; controls are captured visual states, not interactive demos.','jsdom does not measure layout, mobile overflow, native dialog top-layer placement, or backdrop rendering. Offline document rendering may differ from browsers.','Suggested widths are inspection targets only. No width-specific rendering is performed by this helper.','Sparse synthetic fixture data does not represent production scale; per-view additions are listed with each snapshot.','QR checkout is intentionally omitted; the fixture fallback may contain the supplied real payment QR, and this capture uses synthetic data only.']};
    fs.writeFileSync(path.join(output,'manifest.json'),JSON.stringify(manifest,null,2)+'\n');
    const links=captures.map(item=>'<li><a href="'+item.file+'">'+item.title+'</a></li>').join('\n');
    fs.writeFileSync(path.join(output,'index.html'),'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>EC-IPOMS design snapshots</title><body><h1>EC-IPOMS v0.7.4 design snapshots</h1><p>Synthetic static HTML from the actual application modules. No browser-rendering claim. See manifest.json for hashes, capture details and limitations.</p><ol>'+links+'</ol></body></html>\n');
    console.log(JSON.stringify({snapshots:captures.length,output,source_changed_during_capture:changed}));
    if(changed.length)process.exitCode=1;
})().catch(error=>{console.error(error);process.exitCode=1;});
