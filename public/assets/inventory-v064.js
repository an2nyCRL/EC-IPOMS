/** Inventory workspace: actual receipts, batch expiry, purchasing and a named employee history. */
let view='stock',historyView='receipts',query='',showArchived=false,poStatus='open',lotStatus='',lotItem='',page={stock:0,lots:0,orders:0,receipts:0,usage:0,counts:0,movements:0};
let ctx,inventoryData,orderData,events,host,loadSequence=0,loading=false,loadError='',lastLoaded='',lastUser='',loadedSelection='';
const rawStock=n=>(Number(n||0)/10000).toFixed(4).replace(/\.?0+$/,'')||'0';
const rawMoney=n=>(Number(n||0)/100).toFixed(2);
const newKey=()=>Array.from(crypto.getRandomValues(new Uint8Array(24)),n=>n.toString(16).padStart(2,'0')).join('');
const role=()=>Number(ctx.state.user?.is_owner)===1?'owner':ctx.state.user?.role;
const writable=()=>['owner','lead','inventory'].includes(role());
const manager=()=>['owner','lead'].includes(role());
const $=(s,root=document)=>root.querySelector(s);
const $$=(s,root=document)=>[...root.querySelectorAll(s)];
const safe=v=>ctx.esc(v);
const stamp=v=>v?new Date(String(v).replace(' ','T')+'Z').toLocaleString('en-PH',{timeZone:'Asia/Manila',year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
const statusName=s=>({submitted:'Awaiting approval',approved:'Approved',ordered:'Ordered',partially_received:'Partly received',received:'Received',draft:'Draft',rejected:'Rejected',cancelled:'Cancelled',active:'Active',inactive:'Archived'}[s]||s);
const pill=(label,type='')=>`<span class="inv-pill ${safe(type)}">${safe(label)}</span>`;
const recordHeader=(title,description='',status='')=>`<div class="inv-record-head"><div><h3>${safe(title)}</h3>${description?`<p>${safe(description)}</p>`:''}</div>${status?pill(status):''}</div>`;
const detailNote=(title,note)=>`<section class="inv-detail-note"><h3>${safe(title)}</h3><p>${safe(note)}</p></section>`;
const button=(label,action,id='',kind='small')=>{
    let subject='';
    if(id){
        if(['edit-item','count','use','classify','receive','po-item'].includes(action))subject=inventoryData?.items.find(i=>Number(i.id)===Number(id))?.name||'';
        else if(action==='supplier-edit')subject=inventoryData?.suppliers.find(s=>Number(s.id)===Number(id))?.name||'';
        else if(action.startsWith('po-'))subject=orderData?.orders.find(o=>Number(o.id)===Number(id))?.reference||'';
        else if(['edit-lot','lot-waste'].includes(action)){const lot=inventoryData?.lots.find(l=>Number(l.id)===Number(id));subject=lot?lot.item_name+' · '+(lot.lot_code||'Batch '+lot.id):'';}
        else if(['count-view','count-review'].includes(action)){const count=inventoryData?.counts.find(c=>Number(c.id)===Number(id));subject=count?count.item_name+' · '+stamp(count.counted_at):'';}
    }
    return `<button type="button" class="${kind}" data-inv="${safe(action)}" data-id="${safe(id)}" ${subject?'aria-label="'+safe(label+': '+subject)+'"':''}>${safe(label)}</button>`;
};
const selectOptions=(rows,selected='')=>rows.map(([value,label])=>`<option value="${safe(value)}" ${String(selected)===String(value)?'selected':''}>${safe(label)}</option>`).join('');
const table=(headers,rows,empty='No records yet.')=>{
    if(!rows.length)return `<div class="empty inv-empty"><p>${safe(empty)}</p></div>`;
    const columns=headers.map((header,index)=>({header,index})).filter(({header,index})=>header||rows.some(row=>row[index]));
    return `<div class="table-wrap inv-table-wrap" tabindex="0" role="region" aria-label="${safe(headers[0]||'Inventory')} details"><table class="inv-table" role="table"><thead role="rowgroup"><tr role="row">${columns.map(({header})=>`<th scope="col" role="columnheader">${safe(header||'Actions')}</th>`).join('')}</tr></thead><tbody role="rowgroup">${rows.map(row=>`<tr role="row">${columns.map(({header,index})=>`<td role="cell"><span class="inv-mobile-label" aria-hidden="true">${safe(header||'Actions')}</span><div class="inv-cell">${row[index]||'—'}</div></td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
};
const pager=(p,key)=>p&&p.total?`<nav class="inv-pager" aria-label="${safe(key)} pages"><span role="status">${p.total?Math.min(p.page*p.page_size+1,p.total):0}–${Math.min((p.page+1)*p.page_size,p.total)} of ${p.total}</span><button type="button" data-inv="prev" data-id="${key}" ${p.page===0?'disabled':''}>Previous<span class="inv-sr-only"> ${safe(key)} page</span></button><button type="button" data-inv="next" data-id="${key}" ${!p.has_more?'disabled':''}>Next<span class="inv-sr-only"> ${safe(key)} page</span></button></nav>`:'';
const activeItems=()=>inventoryData.items.filter(i=>i.status==='active');
const activeSuppliers=()=>inventoryData.suppliers.filter(s=>s.status==='active');
const itemBy=id=>inventoryData.items.find(i=>Number(i.id)===Number(id));
const supplierBy=id=>inventoryData.suppliers.find(s=>Number(s.id)===Number(id));
// Keep an archived saved selection visible until the operator deliberately replaces it.
const supplierChoices=current=>inventoryData.suppliers.filter(s=>s.status==='active'||Number(s.id)===Number(current)).map(s=>[s.id,s.name+(s.status==='active'?'':' (archived)')]);
const itemChoices=current=>inventoryData.items.filter(i=>i.status==='active'||Number(i.id)===Number(current)).map(i=>[i.id,i.name+' · '+i.unit+(i.status==='active'?'':' (archived)')]);
const requestSelection=()=>JSON.stringify([lotStatus,lotItem,poStatus,page.lots,page.orders,page.receipts,page.usage,page.counts,page.movements]);
function loadControls(busy){
    if(!host)return;
    if(busy)$$('[data-inv-filter="lot-item"],[data-inv-filter="lot-status"],[data-inv-filter="po-status"],[data-inv="refresh"],[data-inv="prev"],[data-inv="next"]',host).forEach(input=>{if(!input.disabled){input.dataset.invLoading='true';input.disabled=true;}});
    else $$('[data-inv-loading]',host).forEach(input=>{input.disabled=false;delete input.dataset.invLoading;});
}
const staleCount=(count,item)=>!item||Number(count.inventory_version)!==Number(item.record_version)||Number(count.expected_stock)!==Number(item.current_stock);

export async function mountInventory(context){
    ctx=context;events?.abort();events=new AbortController();host=$('#content');if(!host)return;
    const user=String(ctx.state.user?.id)+':'+role();
    if(lastUser!==user){view='stock';historyView='receipts';query='';showArchived=false;poStatus='open';lotStatus='';lotItem='';Object.keys(page).forEach(k=>page[k]=0);}
    lastUser=user;inventoryData=null;orderData=null;loadError='';lastLoaded='';loadedSelection='';
    host.innerHTML='<section class="card inv-workspace inv-state" data-inventory-root aria-busy="true"><h1>Inventory</h1><p role="status">Loading stock, batches and purchase orders…</p></section>';
    document.addEventListener('click',onAction,{signal:events.signal});
    document.addEventListener('change',onChange,{signal:events.signal});
    for(const type of ['input','search','compositionend'])document.addEventListener(type,onSearch,{signal:events.signal});
    document.addEventListener('keydown',event=>{
        const tab=event.target.closest('[data-inv="tab"]');if(!tab||!host.contains(tab)||!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
        event.preventDefault();const tabs=$$('[data-inv="tab"]',host),index=tabs.indexOf(tab);
        const next=event.key==='Home'?0:event.key==='End'?tabs.length-1:(index+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;
        view=tabs[next].dataset.id;render();$('[data-inv="tab"][data-id="'+view+'"]',host)?.focus();
    },{signal:events.signal});
    await load();
}

async function load(){
    const lifecycle=events,sequence=++loadSequence,selection=requestSelection();let focusAfterRender=null;loading=true;loadControls(true);
    if(host?.querySelector('[data-inventory-root]')){host.querySelector('[data-inventory-root]').setAttribute('aria-busy','true');const status=$('#inv-update-status',host);if(status)status.textContent='Updating inventory…';}
    const params=new URLSearchParams({page:page.movements,page_size:25,counts_page:page.counts,counts_page_size:25,receipts_page:page.receipts,receipts_page_size:25,usage_page:page.usage,usage_page_size:25,lots_page:page.lots,lots_page_size:25});
    if(lotStatus)params.set('lots_status',lotStatus);if(lotItem)params.set('lots_inventory_id',lotItem);
    const purchaseParams=new URLSearchParams({page:page.orders,page_size:25});if(poStatus)purchaseParams.set('status',poStatus);
    try{
        const data=await Promise.all([ctx.api('/inventory?'+params),ctx.api('/inventory/purchase-orders?'+purchaseParams)]);
        if(lifecycle.signal.aborted||sequence!==loadSequence||!host?.querySelector('[data-inventory-root]'))return false;
        [inventoryData,orderData]=data;loadedSelection=selection;loadError='';lastLoaded=new Date().toLocaleTimeString('en-PH',{timeZone:'Asia/Manila',hour:'2-digit',minute:'2-digit'});focusAfterRender=render();return true;
    }catch(error){
        if(error.code==='STALE_RESPONSE'||lifecycle.signal.aborted||sequence!==loadSequence||!host?.querySelector('[data-inventory-root]'))return false;
        loadError=error.message||'Inventory could not be loaded. Check your connection and try again.';focusAfterRender=render();return false;
    }finally{if(lifecycle===events&&sequence===loadSequence){loading=false;loadControls(false);host?.querySelector('[data-inventory-root]')?.setAttribute('aria-busy','false');restoreFocus(focusAfterRender);}}
}

function rememberFocus(){
    const input=document.activeElement;if(!input||!host?.contains(input))return null;
    let selector=input.id?'[id="'+input.id+'"]':input.dataset.invFilter?'[data-inv-filter="'+input.dataset.invFilter+'"]':input.dataset.inv?'[data-inv="'+input.dataset.inv+'"][data-id="'+(input.dataset.id||'')+'"]':null;
    return selector?{selector,element:input,start:input.selectionStart,end:input.selectionEnd,direction:input.selectionDirection}:null;
}
function restoreFocus(saved){
    if(!saved)return;const input=$(saved.selector,host);if(!input)return;
    const active=document.activeElement;
    // A delayed action must not override a newer focus choice made while it was loading.
    if(active&&active!==document.body&&active.isConnected&&active!==saved.element&&active!==input)return;
    const target=input.disabled?input.closest('.inv-pager')?.querySelector('button:not(:disabled)'):input;
    if(target===active)return;
    target?.focus({preventScroll:true});
    if(saved.start!==null&&saved.start!==undefined&&target===input)try{input.setSelectionRange(saved.start,saved.end,saved.direction||'none');}catch{}
}

function onSearch(event){
    if(event.target.dataset.invFilter!=='search'||!host?.contains(event.target)||view!=='stock'||!$('[data-inv-stock-results]',host))return;
    query=event.target.value;page.stock=0;renderStockResults();
}

function renderStockResults(){
    const results=$('[data-inv-stock-results]',host);if(!results)return;
    // Keep the search field and all its ancestors connected throughout typing,
    // selection changes and IME composition. Only the filtered results change.
    results.innerHTML=stockResults();loadControls(loading);
}
async function afterSave(message){
    // A failed refresh must never make a committed write look like a failed save.
    const refreshed=await load();ctx.toast(message||'Saved.');
    if(!refreshed&&loadError){loadError='Your change was saved. '+loadError;render();}
}

function render(){
    if(!host?.querySelector('[data-inventory-root]'))return;
    const focus=rememberFocus();
    if(!inventoryData||!orderData){host.innerHTML=`<section class="card inv-workspace inv-state" data-inventory-root><h1>Inventory</h1><p class="error-text" role="alert">${safe(loadError||'Inventory is unavailable.')}</p>${button('Try again','refresh','','primary')}</section>`;restoreFocus(focus);return;}
    const rows=activeItems(),low=rows.filter(i=>Number(i.reorder_level)>0&&Number(i.usable_stock)<=Number(i.reorder_level)),expired=rows.filter(i=>Number(i.expired_stock)>0),review=rows.filter(i=>Number(i.expiry_mode==='required'?i.undated_stock:i.unknown_expiry_stock)>0);
    const tabs=[['stock','Stock'],['lots','Batches & expiry'],['orders','Purchasing'],['suppliers','Suppliers'],['history','History']];
    const markup=`<div class="inv-workspace" data-inventory-root><div class="page-title"><div><h1>Inventory</h1><p>Keep track of supplies, deliveries and stock use.</p></div><div class="actions">${writable()?(rows.length?button('Receive stock','receive','','primary'):'')+button(rows.length?'New item':'Add first item','new-item'):pill('View only')}</div></div>${loadError?`<div class="notice error inv-load-error" role="alert"><span>${safe(loadError)}</span>${button('Try again','refresh')}</div>`:''}<p class="inv-update-status" id="inv-update-status" role="status">${lastLoaded?'Updated '+safe(lastLoaded)+' · Manila time':''}${!writable()?' · Your role can view inventory and reports. Ask inventory staff or a manager to make changes.':''}</p><div class="inv-metrics"><div><span>Active items</span><strong>${rows.length}</strong></div><div><span>Low stock</span><strong>${low.length}</strong></div><div class="${expired.length?'inv-attention':''}"><span>Items with expired stock</span><strong>${expired.length}</strong></div><div><span>Need batch review</span><strong>${review.length}</strong></div></div><nav class="tabs section-tabs" role="tablist" aria-label="Inventory sections">${tabs.map(([id,label])=>`<button type="button" role="tab" id="inv-tab-${id}" aria-controls="inv-panel" data-inv="tab" data-id="${id}" class="${view===id?'active':''}" aria-selected="${view===id}" tabindex="${view===id?'0':'-1'}">${label}</button>`).join('')}</nav><div id="inv-panel" role="tabpanel" aria-labelledby="inv-tab-${view}">${view==='stock'?stockView():view==='lots'?lotsView():view==='orders'?ordersView():view==='suppliers'?suppliersView():historyTable()}</div></div>`;
    const panel=$('#inv-panel',host),results=panel?.querySelector('[data-inv-stock-results]');
    if(view==='stock'&&results){
        // A completed refresh also keeps the live stock toolbar in place. Replacing
        // its ancestors and focusing a new field would still close mobile keyboards.
        const template=document.createElement('template');template.innerHTML=markup;
        const nextRoot=template.content.firstElementChild,nextPanel=nextRoot.querySelector('#inv-panel'),currentRoot=panel.parentElement;
        for(const node of [...currentRoot.childNodes])if(node!==panel)node.remove();
        while(nextRoot.firstChild&&nextRoot.firstChild!==nextPanel)currentRoot.insertBefore(nextRoot.firstChild,panel);
        results.replaceChildren(...nextPanel.querySelector('[data-inv-stock-results]').childNodes);
    }else host.innerHTML=markup;
    if(loadError&&loadedSelection!==requestSelection()){const note=document.createElement('p');note.className='notice inv-filter-stale';note.setAttribute('role','status');note.textContent='The selected filters or page could not be loaded. Previous records are still shown below. Try again to apply your selection.';$('#inv-panel',host).before(note);}
    loadControls(loading);restoreFocus(focus);return focus;
}

function stockView(){
    return `<section class="card"><div class="inv-toolbar"><label class="inv-search">Search items<input data-inv-filter="search" type="search" value="${safe(query)}" placeholder="Ingredients or packaging"></label><label class="inv-check"><input data-inv-filter="archived" type="checkbox" ${showArchived?'checked':''}> Include archived</label>${button('Refresh','refresh')}</div><div data-inv-stock-results>${stockResults()}</div></section>`;
}

function stockResults(){
    const all=inventoryData.items.filter(i=>(showArchived||i.status==='active')&&[i.name,i.unit].join(' ').toLowerCase().includes(query.toLowerCase()));
    page.stock=Math.min(page.stock,Math.max(0,Math.ceil(all.length/20)-1));const rows=all.slice(page.stock*20,(page.stock+1)*20);
    return `${table(['Item','Usable stock','Expiry','Incoming','Reorder',''],rows.map(i=>[
        `<strong>${safe(i.name)}</strong><span class="sub">Counted in ${safe(i.unit)}${i.status==='inactive'?' · Archived':''}</span>`,
        `<strong>${ctx.stock(i.usable_stock)} ${safe(i.unit)}</strong>${i.status==='active'&&Number(i.reorder_level)>0&&Number(i.usable_stock)<=Number(i.reorder_level)?'<br>'+pill('Low stock','warning'):''}${Number(i.usable_stock)!==Number(i.current_stock)?`<span class="sub">${ctx.stock(i.current_stock)} physically on hand</span>`:''}`,
        (Number(i.expired_stock)>0?pill(`${ctx.stock(i.expired_stock)} expired`,'danger')+'<br>':'')+(Number(i.expiry_mode==='required'?i.undated_stock:i.unknown_expiry_stock)>0?pill('Needs review','warning')+'<br>':'')+(i.next_expiry?`<span class="sub">Next: ${safe(i.next_expiry)}</span>`:i.expiry_mode==='none'?pill('No expiry'):i.expiry_mode==='unreviewed'?'<span class="sub">Tracking not set</span>':'—'),
        Number(i.incoming_stock)>0?ctx.stock(i.incoming_stock):'—',
        Number(i.suggested_order)>0?`<strong>${ctx.stock(i.suggested_order)} suggested</strong>${writable()&&i.status==='active'?'<br>'+button('Request supplies','po-item',i.id):''}`:Number(i.reorder_level)>0?`<span class="sub">Alert at ${ctx.stock(i.reorder_level)}<br>${Number(i.target_stock)>0?'Target '+ctx.stock(i.target_stock):'Target not set'}</span>`:'—',
        writable()?`<div class="inv-actions">${i.status==='active'?(Number(i.current_stock)>0?button('Record use or waste','use',i.id):button('Receive stock','receive',i.id))+button('Count','count',i.id):''}${button('Edit','edit-item',i.id)}</div>`:''
    ]),(query||showArchived)?'No items match your search.':writable()?'No inventory items yet. Add your first item, then record an actual delivery.':'No inventory items are recorded yet. Inventory staff or a manager can add them.')} ${query?button('Clear search','clear-search'):''}${pager({page:page.stock,page_size:20,total:all.length,has_more:(page.stock+1)*20<all.length},'stock')}<p class="hint">Record actual supplies used or wasted. Orders and refills do not automatically deduct ingredients.</p>`;
}

function batchLabel(l){
    if(l.expiry_status==='unknown')return pill('Needs review','warning');if(itemBy(l.inventory_id)?.expiry_mode==='required'&&l.expiry_status!=='dated')return pill('Expiry date required','warning');if(l.expiry_status==='none')return pill('No expiry');
    if(l.expires_on<inventoryData.business_date)return pill(`Expired ${l.expires_on}`,'danger');
    if(l.expires_on===inventoryData.business_date)return pill('Expires today','warning');
    const soon=new Date(inventoryData.business_date+'T00:00:00Z');soon.setUTCDate(soon.getUTCDate()+7);
    return pill(l.expires_on,l.expires_on<=soon.toISOString().slice(0,10)?'warning':'');
}

function lotsView(){
    const unallocated=inventoryData.items.filter(i=>lotStatus!=='expired'&&Number(i.unallocated_stock)>0&&(!lotItem||Number(i.id)===Number(lotItem)));
    const reviewRows=unallocated.map(i=>`<div class="inv-review"><div><strong>${safe(i.name)}</strong><span class="sub">${ctx.stock(i.unallocated_stock)} ${safe(i.unit)} from existing stock has no batch details.</span></div>${writable()?(i.status==='active'?button('Record batch details','classify',i.id):button('Restore item','edit-item',i.id)):pill('Awaiting review','warning')}</div>`).join('');
    return `<section class="card"><div class="inv-toolbar"><label>Item<select data-inv-filter="lot-item">${selectOptions([['','All items'],...inventoryData.items.map(i=>[i.id,i.name+(i.status==='active'?'':' (archived)')])],lotItem)}</select></label><label>Show<select data-inv-filter="lot-status">${selectOptions([['','All remaining batches'],['expired','Expired'],['unknown','Needs expiry review']],lotStatus)}</select></label>${button('Refresh','refresh')}</div>${reviewRows}${table(['Item / batch','Expiry','Received','Remaining','Recorded by',''],inventoryData.lots.map(l=>[
        `<strong>${safe(l.item_name)}</strong><span class="sub">${safe(l.lot_code||'Batch #'+l.id)}</span>`,batchLabel(l),l.received_on?safe(l.received_on):'<span class="sub">Not recorded</span>',ctx.stock(l.quantity_remaining)+' '+safe(l.unit),safe(l.recorded_by_name),writable()?(itemBy(l.inventory_id)?.status==='active'?`<div class="inv-actions">${button('Edit batch','edit-lot',l.id)}${button('Record waste','lot-waste',l.id)}</div>`:button('Restore item','edit-item',l.inventory_id)):''
    ]),'No remaining batches match these filters.')}${pager(inventoryData.lots_page,'lots')}<p class="hint">Use the earliest suitable expiry first. Expired stock and batches with unknown expiry cannot be recorded as used in preparation.</p></section>`;
}

function orderActions(o){
    if(!writable())return '';
    const ours=Number(o.requested_by)===Number(ctx.state.user.id),manage=manager(),canReview=manage&&(role()==='owner'||!ours);
    let actions='';
    if(['draft','rejected'].includes(o.status)&&(ours||manage))actions+=button('Edit','po-edit',o.id);
    if(o.status==='draft'&&(ours||manage))actions+=button('Submit','po-submit',o.id);
    if(o.status==='submitted'&&canReview)actions+=button('Approve','po-approve',o.id,'small primary')+button('Reject','po-reject',o.id);
    if(o.status==='approved')actions+=button('Mark ordered','po-order',o.id,'small primary');
    if(['ordered','partially_received'].includes(o.status))actions+=button('Receive delivery','po-receive',o.id,'small primary');
    if(['draft','submitted','approved','ordered','partially_received','rejected'].includes(o.status)&&(manage||(['draft','submitted','rejected'].includes(o.status)&&ours)))actions+=button(o.status==='partially_received'?'Cancel remainder':o.status==='ordered'?'Cancel order':'Cancel request','po-cancel',o.id);
    if(o.status==='submitted'&&ours&&role()==='lead')actions+='<span class="sub inv-action-note">An owner or another lead must review your request.</span>';
    return actions;
}

function ordersView(){
    return `<section class="card"><div class="card-header"><div><h2>Purchase orders</h2><p class="hint">Request supplies, review the cost, then record each delivery.</p></div>${writable()?(activeSuppliers().length&&activeItems().length?button('New request','po-new','','primary'):activeSuppliers().length?button('Add inventory item','new-item','','primary'):button('Add supplier','supplier-new','','primary')):''}</div><div class="inv-toolbar"><label>Status<select data-inv-filter="po-status">${selectOptions([['open','Open orders'],['','All orders'],['draft','Draft'],['submitted','Awaiting approval'],['approved','Approved'],['ordered','Ordered'],['partially_received','Partly received'],['received','Received'],['cancelled','Cancelled'],['rejected','Rejected']],poStatus)}</select></label>${button('Refresh','refresh')}</div>${table(['Reference / supplier','Status','Expected','Estimated cost','Requested by',''],orderData.orders.map(o=>[
        `<strong>${safe(o.reference)}</strong><span class="sub">${safe(o.supplier_name_snapshot)}</span>`,pill(statusName(o.status),o.status==='submitted'?'warning':''),safe(o.expected_on||'Not set'),ctx.money(o.estimated_total),safe(o.requested_by_name),`<div class="inv-actions">${button('Details','po-view',o.id)}${orderActions(o)}</div>`
    ]),activeSuppliers().length?'No purchase orders match this status.':writable()?'Add a supplier to start requesting supplies.':'No purchase orders are recorded yet. Inventory staff or a manager can request supplies.')}${pager(orderData.page,'orders')}</section>`;
}

function suppliersView(){
    return `<section class="card"><div class="card-header"><h2>Suppliers</h2>${writable()?button('Add supplier','supplier-new','','primary'):''}</div>${table(['Supplier','Contact','Email','Status',''],inventoryData.suppliers.map(s=>[
        `<strong>${safe(s.name)}</strong>${s.address?`<span class="sub">${safe(s.address)}</span>`:''}`,`${safe(s.contact_person||'—')}<span class="sub">${safe(s.contact||'')}</span>`,safe(s.email||'—'),pill(statusName(s.status)),writable()?button('Edit','supplier-edit',s.id):''
    ]),writable()?'Add a supplier before creating a purchase order.':'No suppliers are recorded yet. Inventory staff or a manager can add them.')}</section>`;
}

function countReviewCell(count){
    const item=itemBy(count.inventory_id);let status;
    if(count.reviewed_at)status=`Reviewed by ${safe(count.reviewed_by_name)}<span class="sub">${safe(stamp(count.reviewed_at))}</span>`;
    else if(staleCount(count,item))status=pill('New count needed','warning')+'<span class="sub">Stock or batch details changed after this count.</span>'+(writable()&&item?.status==='active'?button('Count again','count',item.id):'');
    else if(manager()&&(role()==='owner'||Number(count.recorded_by)!==Number(ctx.state.user.id)))status=button('Review count','count-review',count.id);
    else status=pill('Awaiting review','warning')+(role()==='lead'?'<span class="sub">An owner or another lead must review your count.</span>':'');
    return `<div class="inv-count-review">${status}${button('Count details','count-view',count.id)}</div>`;
}

function countDetails(id){
    const count=inventoryData.counts.find(c=>Number(c.id)===id),item=itemBy(count.inventory_id);
    showDialog('Stock count details',`${recordHeader(count.item_name,'Physical stock count',count.reviewed_at?'Reviewed':'Awaiting review')}<dl class="inv-summary"><dt>Counted by</dt><dd>${safe(count.recorded_by_name)}</dd><dt>Counted at</dt><dd>${safe(stamp(count.counted_at))}</dd><dt>Expected stock</dt><dd>${ctx.stock(count.expected_stock)} ${safe(count.unit)}</dd><dt>Counted stock</dt><dd>${ctx.stock(count.counted_stock)} ${safe(count.unit)}</dd><dt>Difference</dt><dd>${ctx.stock(count.variance)} ${safe(count.unit)}</dd></dl>${detailNote('Count notes',count.notes||'No notes recorded.')}${count.reviewed_at?`<section class="inv-detail-note"><h3>Review</h3><dl class="inv-summary"><dt>Reviewed by</dt><dd>${safe(count.reviewed_by_name)}</dd><dt>Reviewed at</dt><dd>${safe(stamp(count.reviewed_at))}</dd></dl><p>${safe(count.review_reason||'No review notes recorded.')}</p></section>`:`<p class="notice">${staleCount(count,item)?'Stock or batch details changed after this count. Record a new count before applying a correction.':'This count is awaiting review. The recorded stock balance has not changed.'}</p>`}`);
}

function fieldHint(form,name,id,message){
    const input=form.elements.namedItem(name);if(!input)return;
    let note=$('#'+id,form);if(!note){note=document.createElement('small');note.className='hint inv-field-hint';note.id=id;input.closest('.field').append(note);}
    note.textContent=message;note.hidden=!message;input.setAttribute('aria-describedby',[...(input.getAttribute('aria-describedby')||'').split(' ').filter(value=>value&&value!==id),...(message?[id]:[])].join(' '));
}

function historyTable(){
    let headers=[],rows=[],p;
    if(historyView==='receipts'){
        headers=['Received / reference','Item','Supplier','Quantity','Unit cost','Recorded by',''];p=inventoryData.receipts_page;
        rows=inventoryData.receipts.map(r=>[safe(r.purchase_date)+`<span class="sub">${safe(r.internal_reference||r.reference)}</span>`,safe(r.item_name),safe(r.supplier_name||'Not recorded'),ctx.stock(r.quantity)+' '+safe(r.unit),r.unit_cost===null?'—':ctx.money(r.unit_cost),safe(r.recorded_by_name),r.receipt_image_id?`<a class="button" href="/api/inventory/receipt-image?id=${Number(r.id)}" target="_blank" rel="noopener" aria-label="View receipt photo for ${safe(r.item_name)} (opens a new tab)">Receipt photo</a>`:'']);
    }else if(historyView==='usage'){
        headers=['Time','Item','Action','Quantity','Reason','Recorded by'];p=inventoryData.usage_page;
        rows=inventoryData.usage_entries.map(r=>[safe(stamp(r.created_at)),safe(r.item_name),r.kind==='waste'?pill('Waste','warning'):'Used in preparation',ctx.stock(r.quantity)+' '+safe(r.unit),safe(r.reason),safe(r.recorded_by_name)]);
    }else if(historyView==='counts'){
        headers=['Time / employee','Item','Expected','Counted','Difference','Review'];p=inventoryData.counts_page;
        rows=inventoryData.counts.map(c=>[safe(stamp(c.counted_at))+`<span class="sub">${safe(c.recorded_by_name)}</span>`,safe(c.item_name),ctx.stock(c.expected_stock)+' '+safe(c.unit),ctx.stock(c.counted_stock)+' '+safe(c.unit),ctx.stock(c.variance)+' '+safe(c.unit),countReviewCell(c)]);
    }else{
        headers=['Time','Item','Action','Change','Balance','Recorded by'];p=inventoryData.movements_page;
        const names={purchase:'Received',usage:'Used in preparation',waste:'Waste',adjustment:'Stock correction',opening:'Opening stock',sale:'Earlier sale usage',initial:'Earlier batch usage',refill:'Earlier refill usage'};
        rows=inventoryData.movements.map(m=>[safe(stamp(m.created_at)),safe(m.item_name),safe(names[m.type]||m.type),ctx.stock(m.quantity_delta),ctx.stock(m.balance_after),safe(m.recorded_by_name)]);
    }
    return `<section class="card"><div class="inv-toolbar"><label>History<select data-inv-filter="history">${selectOptions([['receipts','Deliveries received'],['usage','Usage & waste'],['counts','Physical counts'],['movements','All stock movements']],historyView)}</select></label>${button('Refresh','refresh')}</div>${table(headers,rows)}${pager(p,historyView)}</section>`;
}

async function onChange(e){
    const type=e.target.dataset.invFilter;if(!type||!host?.contains(e.target))return;
    try{
        if(type==='search'){onSearch(e);return;}
        if(type==='archived'){showArchived=e.target.checked;page.stock=0;renderStockResults();return;}
        if(type==='history'){historyView=e.target.value;render();return;}
        if(type==='lot-item'){lotItem=e.target.value;page.lots=0;}
        if(type==='lot-status'){lotStatus=e.target.value;page.lots=0;}
        if(type==='po-status'){poStatus=e.target.value;page.orders=0;}
        await load();
    }catch(error){ctx.toast(error.message);}
}

async function onAction(e){
    const b=e.target.closest('[data-inv]');if(!b||!host?.contains(b)||b.disabled)return;
    const action=b.dataset.inv,id=Number(b.dataset.id),focus=rememberFocus();b.disabled=true;
    try{
        if(action==='tab'){view=b.dataset.id;render();return;}
        if(action==='refresh'){await load();return;}
        if(action==='next'||action==='prev'){const key=b.dataset.id,current=key==='stock'?page.stock:key==='orders'?orderData.page.page:inventoryData[key+'_page']?.page??page[key];page[key]=Math.max(0,Number(current)+(action==='next'?1:-1));if(b.dataset.id==='stock')renderStockResults();else await load();return;}
        if(action==='clear-search'){query='';showArchived=false;page.stock=0;const input=$('[data-inv-filter="search"]',host);if(input)input.value='';const archived=$('[data-inv-filter="archived"]',host);if(archived)archived.checked=false;renderStockResults();input?.focus({preventScroll:true});return;}
        if(['new-item','edit-item'].includes(action)){itemForm(action==='edit-item'?id:0);return;}
        if(['supplier-new','supplier-edit'].includes(action)){supplierForm(action==='supplier-edit'?id:0);return;}
        if(action==='receive'){await receiveForm(id);return;}
        if(action==='use'){await usageForm(id);return;}
        if(action==='lot-waste'){const lot=inventoryData.lots.find(l=>Number(l.id)===id);await usageForm(lot.inventory_id,lot);return;}
        if(action==='count'){countForm(id);return;}
        if(action==='count-review'){reviewCount(id);return;}
        if(action==='count-view'){countDetails(id);return;}
        if(action==='edit-lot'){lotForm(inventoryData.lots.find(l=>Number(l.id)===id));return;}
        if(action==='classify'){lotForm(null,itemBy(id));return;}
        if(['po-new','po-edit','po-item'].includes(action)){await poForm(action==='po-edit'?id:0,action==='po-item'?id:0);return;}
        if(action==='po-view'){await poDetails(id);return;}
        if(action==='po-receive'){await poReceive(id);return;}
        if(['po-submit','po-approve','po-reject','po-order','po-cancel'].includes(action)){await poTransition(id,action.slice(3));return;}
    }catch(error){if(error.code!=='STALE_RESPONSE')ctx.toast(error.message,true);}finally{if(b.isConnected)b.disabled=false;if(!$('#modal')?.open)restoreFocus(focus);}
}

function showDialog(title,body,onSubmit=null,label='Save'){
    const focus=rememberFocus();
    ctx.dialog(title,body,onSubmit?async(data,form)=>{
        try{return await onSubmit(data,form);}
        catch(error){
            for(const [name,message] of Object.entries(error.fields||{}))markField(form,name,message);
            form.querySelector('[aria-invalid="true"]')?.focus();
            throw error;
        }
    }:null,label);
    const form=$('#dialog-form');form?.classList.add('inv-form');
    $('#modal')?.addEventListener('close',()=>restoreFocus(focus),{once:true});
    const target=form?.querySelector('input:not([type="hidden"]):not(:disabled),select:not(:disabled),textarea');
    if(target)target.focus({preventScroll:true});
    const clearError=event=>{const input=event.target;if(!input.matches('input,select,textarea'))return;input.removeAttribute('aria-invalid');const note=input.closest('.field')?.querySelector('.inv-field-error');if(note){input.setAttribute('aria-describedby',(input.getAttribute('aria-describedby')||'').split(' ').filter(id=>id&&id!==note.id).join(' '));note.remove();}};
    form?.addEventListener('input',clearError);form?.addEventListener('change',clearError);
    return form;
}
function markField(form,name,message){
    const input=form.elements.namedItem(name);if(!input)return;
    const parent=input.closest('.field')||input.parentElement;let note=parent.querySelector('.field-error');
    if(!note){note=document.createElement('small');parent.append(note);}
    note.className='field-error inv-field-error';note.id='inv-error-'+name;note.hidden=false;note.textContent=message;
    input.setAttribute('aria-invalid','true');input.setAttribute('aria-describedby',[...(input.getAttribute('aria-describedby')||'').split(' ').filter(id=>id&&id!==note.id),note.id].join(' '));
}
function fieldIssue(form,name,message){markField(form,name,message);form.elements.namedItem(name)?.focus();throw new Error(message);}
const countedUnit=item=>['piece','unit','portion','bottle'].includes(item?.unit);
function quantityValue(form,name,item,{zero=false,max=null}={}){
    const value=String(form.elements.namedItem(name)?.value||'').trim();
    if(!/^\d+(?:\.\d{1,4})?$/.test(value))fieldIssue(form,name,'Enter a quantity using up to 4 decimal places.');
    const amount=Number(value),scaled=Math.round(amount*10000);
    if(!Number.isSafeInteger(scaled)||scaled>1000000000000)fieldIssue(form,name,'This quantity is too large. Check the counting unit and amount.');
    if(zero?amount<0:amount<=0)fieldIssue(form,name,zero?'Enter zero or a positive quantity.':'Enter a quantity greater than zero.');
    if(countedUnit(item)&&!Number.isInteger(amount))fieldIssue(form,name,'Use a whole number for '+item.unit+' stock.');
    if(max!==null&&scaled>Number(max))fieldIssue(form,name,'Enter no more than '+ctx.stock(max)+' '+item.unit+'.');
    return value;
}
function moneyValue(form,name,optional=false){
    const value=String(form.elements.namedItem(name)?.value||'').trim();if(optional&&value==='')return '';
    if(!/^\d+(?:\.\d{1,2})?$/.test(value)||!Number.isSafeInteger(Math.round(Number(value)*100)))fieldIssue(form,name,'Enter an amount in pesos using up to 2 decimal places.');
    return value;
}
function quantityControl(form,name,item,zero=false){
    const input=form.elements.namedItem(name);if(!input||!item)return;
    input.inputMode=countedUnit(item)?'numeric':'decimal';input.placeholder=countedUnit(item)?'e.g. 10':'e.g. 250.5';
    const parent=input.closest('.field');if(!parent)return;let note=parent.querySelector('.inv-unit-hint');
    if(!note){note=document.createElement('small');note.className='hint inv-unit-hint';parent.append(note);}
    note.id='inv-unit-'+name;note.textContent=item.unit+' · '+(countedUnit(item)?'whole numbers':"up to 4 decimal places")+(zero?' · zero is allowed':'');input.setAttribute('aria-describedby',[...(input.getAttribute('aria-describedby')||'').split(' ').filter(id=>id&&id!==note.id),note.id].join(' '));
}
function expiryFields(prefix='',item={},date='',none=false,{receiving=false,codeRequired=false}={}){
    const noDate=item.expiry_mode==='none',required=item.expiry_mode==='required';
    return `<div class="inv-expiry-fields" data-expiry-prefix="${prefix}"><div class="form-grid inv-batch-fields">${ctx.field(prefix+'lot_code',codeRequired?'Batch / lot label':'Batch / lot label (optional)','text','',`${codeRequired?'required ':''}maxlength="100" placeholder="e.g. Supplier batch or shelf label"`)}${noDate?'':ctx.field(prefix+'expires_on',required?'Expiry date':'Expiry date, if printed','date',date,`${required?'required ':''}${receiving?'min="'+inventoryData.business_date+'"':''}`)}</div>${noDate?'<p class="hint">This item is set to no expiry, such as packaging. Change the item’s tracking policy if it needs dated batches.</p>':required?'<p class="hint">Use the expiry date shown on this batch.</p>':`<label class="inv-check"><input type="checkbox" name="${prefix}no_expiry" value="1" ${none?'checked':''}> <span>This batch has no expiry date, such as packaging</span></label><p class="hint">Choose a date or confirm that no expiry applies.</p>`}</div>`;
}
function bindExpiry(form,prefix,item){
    const date=form.elements.namedItem(prefix+'expires_on'),none=form.elements.namedItem(prefix+'no_expiry');
    if(date&&none){const update=()=>{date.disabled=none.checked;date.required=!none.checked;};none.addEventListener('change',update);update();}
}
function expiryData(form,prefix='',item={},receiving=false){
    const none=item.expiry_mode==='none'||form.elements.namedItem(prefix+'no_expiry')?.checked||false;
    const date=none?null:form.elements.namedItem(prefix+'expires_on')?.value||null;
    if(!date&&!none)fieldIssue(form,prefix+'expires_on','Enter an expiry date or confirm that no expiry applies.');
    if(item.expiry_mode==='required'&&!date)fieldIssue(form,prefix+'expires_on','Enter the expiry date for '+item.name+'.');
    if(receiving&&date<inventoryData.business_date&&!none)fieldIssue(form,prefix+'expires_on','This batch is expired. Check the label before receiving it.');
    return {lot_code:form.elements.namedItem(prefix+'lot_code')?.value.trim()||'',expires_on:date,no_expiry:none};
}

function controlsFields(i={}){
    return `<div class="form-grid">${ctx.select('expiry_mode','Expiry tracking',[['required','Require an expiry date for every batch'],['none','No expiry (for example, packaging)'],['unreviewed','Not yet reviewed']],i.expiry_mode||'required')}${ctx.select('preferred_supplier_id','Preferred supplier',[['','Not set'],...supplierChoices(i.preferred_supplier_id)],i.preferred_supplier_id||'')}</div><div class="form-grid">${ctx.field('reorder_level','Low-stock alert level','text',rawStock(i.reorder_level),'required inputmode="decimal"')}${ctx.field('target_stock','Target stock after reordering','text',rawStock(i.target_stock),'required inputmode="decimal"')}${ctx.field('lead_time_days','Usual delivery time (days)','number',i.lead_time_days||0,'min="0" max="365" required')}</div><p class="hint">A zero alert level turns off low-stock alerts. Recommendations subtract usable stock and approved incoming quantities from the target.</p>`;
}

function itemForm(id=0){
    const i=id?itemBy(id):{};
    const form=showDialog(id?'Edit inventory item':'New inventory item',ctx.field('name','Item name','text',i.name||'','required maxlength="100"')+(id?`<p>Counting unit: <strong>${safe(i.unit)}</strong></p>`:ctx.select('unit','Counting unit',[['piece','Pieces'],['gram','Grams'],['millilitre','Millilitres'],['unit','Units'],['bottle','Bottles'],['portion','Portions']]))+controlsFields(i)+(id?ctx.select('status','Status',[['active','Active'],['inactive','Archived']],i.status):'')+'<p class="hint">New items start with zero stock. Receiving adds actual quantities; archived items keep their history.</p>',async(d,f)=>{
        const unit={unit:i.unit||d.unit},level=quantityValue(f,'reorder_level',unit,{zero:true}),target=quantityValue(f,'target_stock',unit,{zero:true});
        if(Number(target)>0&&Number(target)<Number(level))fieldIssue(f,'target_stock','Set the target at or above the low-stock alert level, or use zero to leave suggestions off.');
        if(d.preferred_supplier_id&&supplierBy(d.preferred_supplier_id)?.status!=='active')fieldIssue(f,'preferred_supplier_id','Choose an active supplier or select Not set. The saved supplier is archived.');
        if(d.status==='inactive'&&Number(i.current_stock)!==0)fieldIssue(f,'status','Record the remaining stock as used, wasted or a reviewed correction before archiving.');
        const data={...d,reorder_level:level,target_stock:target,lead_time_days:Number(d.lead_time_days),preferred_supplier_id:d.preferred_supplier_id?Number(d.preferred_supplier_id):null};
        await ctx.api(id?'/inventory/edit':'/inventory',id?{...data,id,version:Number(i.record_version)}:data);await afterSave('Inventory item saved.');
    });
    const update=()=>{const unit={unit:i.unit||form.elements.namedItem('unit')?.value};for(const name of ['reorder_level','target_stock'])quantityControl(form,name,unit,true);};form.elements.namedItem('unit')?.addEventListener('change',update);update();
    if(!id)fieldHint(form,'unit','inv-unit-policy','Choose the unit used to count and receive this item. Create a separate item if that unit changes later.');
    else{const status=form.elements.namedItem('status');if(i.status==='active'&&Number(i.current_stock)!==0)[...status.options].find(o=>o.value==='inactive').disabled=true;fieldHint(form,'status','inv-archive-help',Number(i.current_stock)!==0?'This item still has stock. Clear the balance through actual use, waste or a reviewed count before archiving.':'Archiving hides the item from new stock operations and keeps its history. Open purchase requests must be completed or cancelled first.');}
    const supplierHint=()=>fieldHint(form,'preferred_supplier_id','inv-supplier-help',form.elements.namedItem('preferred_supplier_id').value&&supplierBy(form.elements.namedItem('preferred_supplier_id').value)?.status!=='active'?'The saved supplier is archived. Choose an active supplier or select Not set.':'');form.elements.namedItem('preferred_supplier_id').addEventListener('change',supplierHint);supplierHint();
}

function supplierForm(id=0){
    const s=inventoryData.suppliers.find(s=>Number(s.id)===id)||{};
    const form=showDialog(id?'Edit supplier':'Add supplier',ctx.field('name','Supplier name','text',s.name||'','required maxlength="100"')+`<div class="form-grid">${ctx.field('contact_person','Contact person (optional)','text',s.contact_person||'','maxlength="100"')}${ctx.field('contact','Contact number (optional)','tel',s.contact||'','maxlength="50"')}</div>`+ctx.field('email','Email (optional)','email',s.email||'','maxlength="254"')+ctx.field('address','Address (optional)','text',s.address||'','maxlength="255"')+ctx.field('notes','Notes (optional)','text',s.notes||'','maxlength="500"')+(id?ctx.select('status','Status',[['active','Active'],['inactive','Archived']],s.status):''),async d=>{
        await ctx.api('/suppliers',id?{...d,id,version:Number(s.record_version)}:d);await afterSave('Supplier saved.');
    });
    if(id)fieldHint(form,'status','inv-supplier-archive-help','Archived suppliers keep their purchase and receipt history. Complete or cancel their open purchase requests before archiving.');
}

async function imagePayload(file){
    if(!file?.size)return null;if(file.size>2097152)throw new Error('Use a receipt photo of 2 MB or less.');
    if(!['image/jpeg','image/png','image/webp'].includes(file.type))throw new Error('Use a JPG, PNG or WebP photo.');
    const data_url=await new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=()=>reject(new Error('The photo could not be read.'));reader.readAsDataURL(file);});return {name:file.name,data_url};
}

async function receiveForm(id=0){
    const items=activeItems(),initial=id?items.find(i=>Number(i.id)===id):items[0];
    if(!initial)throw new Error(id?'This item is no longer active. Refresh inventory before receiving it.':'Create an inventory item first.');
    const key=newKey(),drafts=new Map();let saved=null,selectedId=Number(initial.id);
    const f=showDialog('Receive stock',ctx.select('inventory_id','Inventory item',items.map(i=>[i.id,i.name+' · '+i.unit]),initial.id)+`<div class="form-grid">${ctx.field('quantity','Quantity received','text','','required inputmode="decimal"')}${ctx.field('unit_cost','Unit cost in PHP (optional)','text','','inputmode="decimal" placeholder="e.g. 25.00"')}</div>`+ctx.select('supplier_id','Supplier',[['','Not recorded'],...activeSuppliers().map(s=>[s.id,s.name])])+ctx.field('purchase_date','Date received','date',inventoryData.business_date,'required max="'+inventoryData.business_date+'"')+'<div id="inv-receive-expiry"></div>'+`<details><summary>Receipt and supporting details</summary>${ctx.field('supplier_reference','Supplier receipt number (optional)','text','','maxlength="100"')}<label class="field">Receipt photo (optional)<input type="file" name="receipt_photo" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG or WebP · up to 2 MB</small></label></details>`,async(d,f)=>{
        if(!saved){const item=items.find(i=>Number(i.id)===Number(d.inventory_id));let receiptImage;
            try{receiptImage=await imagePayload($('[name=receipt_photo]',f).files[0]);}catch(error){$('[name=receipt_photo]',f).closest('details').open=true;fieldIssue(f,'receipt_photo',error.message);}
            saved={inventory_id:Number(d.inventory_id),quantity:quantityValue(f,'quantity',item),unit_cost:moneyValue(f,'unit_cost',true),supplier_id:d.supplier_id?Number(d.supplier_id):null,purchase_date:d.purchase_date,supplier_reference:d.supplier_reference||'',submission_key:key,...expiryData(f,'',item,true),receipt_image:receiptImage};
        }
        try{await ctx.api('/inventory/receive',saved);view='history';historyView='receipts';page.receipts=0;await afterSave('Stock received.');}catch(error){if(error.uncertain)freezeForm(f);else if(f.dataset.invUncertain!=='true')saved=null;throw error;}
    },'Save receipt');
    const capture=()=>Object.fromEntries(['quantity','unit_cost','lot_code','expires_on','no_expiry'].map(name=>{const input=f.elements.namedItem(name);return [name,input?.type==='checkbox'?input.checked:input?.value||''];}));
    const showItem=()=>{
        const item=itemBy(selectedId),draft=drafts.get(selectedId)||{};
        $('#inv-receive-expiry',f).innerHTML=expiryFields('',item,draft.expires_on||'',Boolean(draft.no_expiry),{receiving:true});f.elements.namedItem('lot_code').value=draft.lot_code||'';
        for(const name of ['quantity','unit_cost']){const input=f.elements.namedItem(name);input.value=draft[name]||'';input.dispatchEvent(new Event('input',{bubbles:true}));}
        quantityControl(f,'quantity',item);bindExpiry(f,'',item);$('label[for="f-unit_cost"]',f).textContent='Cost per '+item.unit+' in PHP (optional)';
    };
    f.elements.namedItem('inventory_id').addEventListener('change',()=>{drafts.set(selectedId,capture());selectedId=Number(f.elements.namedItem('inventory_id').value);showItem();});showItem();
}

function freezeForm(f,message=''){
    f.dataset.invUncertain='true';
    $$('input,select,textarea,[data-remove-po-line],#inv-add-po-line,#inv-receive-all',f).forEach(e=>{e.disabled=true;if(e.tagName==='BUTTON')e.dataset.preserveDisabled='true';});const submit=$('[type=submit]',f);if(submit)submit.textContent='Check saved result';
    if(!f.querySelector('.inv-uncertain')){const notice=document.createElement('p');notice.className='notice inv-uncertain';notice.setAttribute('role','status');notice.textContent=message||'The connection ended before confirmation. Keep these values unchanged. Check saved result retries this same submission without adding it twice.';f.querySelector('.form-error')?.before(notice);}
}

async function usageForm(id=0,selectedLot=null){
    if(!await load())return;const items=activeItems().filter(i=>Number(i.current_stock)>0),i=id?items.find(i=>Number(i.id)===Number(id)):items[0];
    if(!i)throw new Error('This item has no recorded stock available. Receive stock or record a new physical count first.');
    if(selectedLot){
        selectedLot=inventoryData.lots.find(l=>Number(l.id)===Number(selectedLot.id));
        if(!selectedLot)throw new Error('This batch is no longer in the current remaining stock. Refresh Batches & expiry before recording waste.');
    }
    const key=newKey(),drafts=new Map();let saved=null,selectedId=Number(i.id);
    const f=showDialog(selectedLot?'Record waste from this batch':'Record usage or waste',ctx.select('inventory_id','Inventory item',items.map(i=>[i.id,i.name+' · '+i.unit]),i.id)+`<p id="inv-use-balance" class="notice" role="status"></p>`+(selectedLot?`<input type="hidden" name="kind" value="waste"><p>Record <strong>waste</strong> from batch <strong>${safe(selectedLot.lot_code||'#'+selectedLot.id)}</strong>. Remaining: ${ctx.stock(selectedLot.quantity_remaining)} ${safe(i.unit)}.</p>`:ctx.select('kind','Action',[['usage','Used in preparation'],['waste','Wasted, expired or damaged']]))+ctx.field('quantity','Quantity','text','','required inputmode="decimal"')+ctx.field('reason','Reason / details','text','','required maxlength="255" placeholder="e.g. Prepared for lunch, spilled or past expiry"')+'<p id="inv-use-method" class="hint"></p>',async(d,f)=>{
        if(!saved){const item=itemBy(selectedLot?selectedLot.inventory_id:d.inventory_id),kind=selectedLot?'waste':d.kind;const maximum=selectedLot?selectedLot.quantity_remaining:kind==='usage'?item.usable_stock:item.current_stock;saved={inventory_id:Number(item.id),version:Number(item.record_version),kind,quantity:quantityValue(f,'quantity',item,{max:maximum}),reason:d.reason,submission_key:key,...(selectedLot?{lot_id:Number(selectedLot.id)}:{})};}
        try{const result=await ctx.api('/inventory/use',saved);view='history';historyView='usage';page.usage=0;await afterSave(result.message);}catch(error){if(error.uncertain)freezeForm(f);else if(f.dataset.invUncertain!=='true')saved=null;throw error;}
    },'Record stock use');
    if(selectedLot)f.elements.namedItem('inventory_id').disabled=true;
    const update=()=>{
        const item=itemBy(selectedId),kind=f.elements.namedItem('kind');
        if(!selectedLot){const option=[...kind.options].find(o=>o.value==='usage');option.disabled=Number(item.usable_stock)<=0;if(option.disabled&&kind.value==='usage')kind.value='waste';fieldHint(f,'kind','inv-kind-help',option.disabled?'No stock is cleared for preparation. Review batch details before use, or record actual discarded stock as waste.':'');}
        quantityControl(f,'quantity',item);$('#inv-use-balance',f).textContent=`Usable for preparation: ${ctx.stock(item.usable_stock)} ${item.unit} · Physically on hand: ${ctx.stock(item.current_stock)} ${item.unit}`;
        $('[type=submit]',f).textContent=kind.value==='waste'?'Record waste':'Record stock use';
        $('#inv-use-method',f).textContent=selectedLot?'Only the selected batch will be reduced.':kind.value==='waste'?'Record only stock actually discarded, expired or damaged. Expired and unverified stock may be included.':'Stock is deducted once, starting with the earliest suitable expiry. Orders do not automatically deduct ingredients.';
    };
    const restore=()=>{const draft=drafts.get(selectedId)||{};for(const name of ['quantity','reason']){const input=f.elements.namedItem(name);input.value=draft[name]||'';input.dispatchEvent(new Event('input',{bubbles:true}));}if(!selectedLot)f.elements.namedItem('kind').value=draft.kind||(Number(itemBy(selectedId).usable_stock)>0?'usage':'waste');update();};
    f.elements.namedItem('inventory_id').addEventListener('change',()=>{drafts.set(selectedId,{quantity:f.elements.namedItem('quantity').value,reason:f.elements.namedItem('reason').value,kind:f.elements.namedItem('kind').value});selectedId=Number(f.elements.namedItem('inventory_id').value);restore();});
    f.elements.namedItem('kind').addEventListener('change',update);restore();
}

function countForm(id){
    const i=itemBy(id),key=newKey();let saved=null;
    const form=showDialog('Count stock',recordHeader(i.name,'Counted in '+i.unit)+`<dl class="inv-summary"><dt>Expected physical balance</dt><dd>${ctx.stock(i.current_stock)} ${safe(i.unit)}</dd></dl>`+ctx.field('counted_quantity','Quantity physically counted','text','','required inputmode="decimal"')+ctx.field('notes','Count notes (optional)','text','','maxlength="255"')+'<p class="hint">Include all stock physically present, including expired stock. This saves an observation for review; it does not change the balance.</p>',async(d,f)=>{
        if(!saved)saved={inventory_id:Number(i.id),version:Number(i.record_version),counted_quantity:quantityValue(f,'counted_quantity',i,{zero:true}),notes:d.notes,submission_key:key};
        try{const result=await ctx.api('/inventory/count',saved);view='history';historyView='counts';page.counts=0;await afterSave(result.message);}catch(error){if(error.uncertain)freezeForm(f);else if(f.dataset.invUncertain!=='true')saved=null;throw error;}
    },'Save count');
    quantityControl(form,'counted_quantity',i,true);
}

function reviewCount(id){
    const count=inventoryData.counts.find(c=>Number(c.id)===id),item=itemBy(count.inventory_id),positive=Number(count.variance)>0;
    if(staleCount(count,item))throw new Error('Stock or batch details changed after this count. Record a new count before applying a correction.');
    const form=showDialog('Review stock count',recordHeader(count.item_name,'Review the count before changing stock')+`<dl class="inv-summary"><dt>Counted by</dt><dd>${safe(count.recorded_by_name)}</dd><dt>Expected</dt><dd>${ctx.stock(count.expected_stock)} ${safe(count.unit)}</dd><dt>Counted</dt><dd>${ctx.stock(count.counted_stock)} ${safe(count.unit)}</dd><dt>Correction</dt><dd>${ctx.stock(count.variance)} ${safe(count.unit)}</dd></dl>`+(count.notes?detailNote('Count notes',count.notes):'')+ctx.field('reason','Review notes','text','','required maxlength="255"')+(positive?'<p class="hint">Record batch details for the extra stock. Expired stock stays unavailable for preparation.</p>'+expiryFields('',item):'')+'<p class="hint">If stock has changed since this count, record a new count before applying it.</p>',async(d,f)=>{
        const result=await ctx.api('/inventory/count/apply',{id,version:Number(item.record_version),reason:d.reason,...(positive?expiryData(f,'',item):{})});await afterSave(result.message);
    },Number(count.variance)===0?'Confirm count':'Apply correction');
    if(positive)bindExpiry(form,'',item);
}

function lotForm(lot,item=null){
    item=item||itemBy(lot.inventory_id);const quantity=lot?lot.quantity_remaining:item.unallocated_stock;
    const form=showDialog('Review batch details',recordHeader(item.name,ctx.stock(quantity)+' '+item.unit+' remaining')+ctx.field('quantity','Quantity in this batch','text',rawStock(quantity),'required inputmode="decimal"')+expiryFields('',item,lot?.expires_on||'',lot?.expiry_status==='none',{codeRequired:true})+ctx.field('reason','Reason for this update','text','','required maxlength="255"')+'<p class="hint">Use the supplier label or your actual stock check. Entering a smaller quantity splits the remaining stock into separate batches. Total stock stays the same.</p>',async(d,f)=>{
        const amount=quantityValue(f,'quantity',item,{max:quantity}),details=expiryData(f,'',item);if(!details.lot_code)fieldIssue(f,'lot_code','Enter a batch label so this stock can be identified.');
        const result=await ctx.api('/inventory/lots/save',{inventory_id:Number(item.id),inventory_version:Number(item.record_version),...(lot?{id:Number(lot.id),version:Number(lot.record_version)}:{}),quantity:amount,reason:d.reason,...details});await afterSave(result.message);
    });
    form.elements.namedItem('lot_code').value=lot?.lot_code||'';quantityControl(form,'quantity',item);bindExpiry(form,'',item);
}

async function getOrder(id){const r=await ctx.api('/inventory/purchase-orders?id='+id);if(!r.orders[0])throw new Error('Purchase order not found.');return r.orders[0];}

async function poForm(id=0,itemId=0){
    if(!activeSuppliers().length)throw new Error('Add an active supplier before creating a purchase request.');
    if(!activeItems().length)throw new Error('Add an inventory item before creating a purchase request.');
    const o=id?await getOrder(id):null,initial=itemId?itemBy(itemId):null,key=newKey();let rowNumber=0,saved=null,needsCheck=false;
    const rows=o?o.lines:initial?[{inventory_id:initial.id,quantity_ordered:initial.suggested_order||0}]:[{}];
    const rowHtml=l=>{const n=rowNumber++;return `<div class="inv-po-line" data-po-row>${ctx.select('line_item_'+n,'Item',itemChoices(l.inventory_id),l.inventory_id||activeItems()[0].id)}${ctx.field('line_quantity_'+n,'Quantity','text',l.quantity_ordered?rawStock(l.quantity_ordered):'','required inputmode="decimal"')}${ctx.field('line_cost_'+n,'Cost per unit in PHP','text',l.unit_cost!==undefined?rawMoney(l.unit_cost):'','required inputmode="decimal" placeholder="e.g. 25.00"')}<button type="button" class="quiet" data-remove-po-line aria-label="Remove this item">Remove item</button></div>`;};
    const chosenSupplier=o?.supplier_id||initial?.preferred_supplier_id||(activeSuppliers().length===1?activeSuppliers()[0].id:'');
    const f=showDialog(o?'Edit purchase request':'New purchase request',ctx.select('supplier_id','Supplier',[['','Choose a supplier'],...supplierChoices(chosenSupplier)],chosenSupplier)+ctx.field('expected_on','Expected delivery (optional)','date',o?.expected_on||'')+`<div id="inv-po-lines">${rows.map(rowHtml).join('')}</div><div class="inv-po-footer"><button type="button" id="inv-add-po-line">Add item</button><p id="inv-po-estimate" role="status"></p></div>`+ctx.field('notes','Notes (optional)','text',o?.notes||'','maxlength="500"')+'<p class="hint">Save a draft, then submit it for review. Stock changes only when a delivery is received.</p>',async(d,f)=>{
        if(!saved){
            if(!d.supplier_id||supplierBy(d.supplier_id)?.status!=='active')fieldIssue(f,'supplier_id','Choose an active supplier for this request.');
            const selected=new Set(),lines=$$('[data-po-row]',f).map(row=>{const select=$('select',row),item=itemBy(select.value),quantity=$('input[name^=line_quantity_]',row),cost=$('input[name^=line_cost_]',row);
                if(!item||item.status!=='active')fieldIssue(f,select.name,'This saved item is archived. Choose an active item before saving.');
                if(selected.has(Number(item.id)))fieldIssue(f,select.name,'This item is already listed. Combine its quantities into one line.');selected.add(Number(item.id));
                return {inventory_id:Number(item.id),quantity:quantityValue(f,quantity.name,item),unit_cost:moneyValue(f,cost.name)};
            });
            saved={supplier_id:Number(d.supplier_id),expected_on:d.expected_on||null,notes:d.notes,lines,...(o?{id:Number(o.id),version:Number(o.record_version)}:{submission_key:key})};
        }
        try{
            if(o&&needsCheck){
                const current=await getOrder(o.id);
                const lines=current.lines.map(l=>[Number(l.inventory_id),Number(l.quantity_ordered),Number(l.unit_cost)]).sort((a,b)=>a[0]-b[0]);
                const expected=saved.lines.map(l=>[l.inventory_id,Math.round(Number(l.quantity)*10000),Math.round(Number(l.unit_cost)*100)]).sort((a,b)=>a[0]-b[0]);
                const matches=Number(current.supplier_id)===saved.supplier_id&&(current.expected_on||'')===(saved.expected_on||'')&&String(current.notes||'').trim()===String(saved.notes||'').trim()&&JSON.stringify(lines)===JSON.stringify(expected);
                if(Number(current.record_version)>Number(o.record_version)){
                    if(!matches)throw new Error('This purchase request changed. Close this form and open the latest saved request before editing again.');
                    view='orders';poStatus='open';page.orders=0;await afterSave('The saved purchase request contains your changes.');return;
                }
            }
            await ctx.api('/inventory/purchase-orders/save',saved);view='orders';poStatus='open';page.orders=0;await afterSave('Purchase request saved.');
        }catch(error){
            if(error.uncertain){needsCheck=Boolean(o);freezeForm(f,o?'The connection ended before confirmation. Keep these values unchanged. Check saved result reads the current request first and retries only if it has not changed.':'');}
            else if(f.dataset.invUncertain!=='true')saved=null;
            throw error;
        }
    },'Save draft');
    const supplierHint=()=>fieldHint(f,'supplier_id','inv-po-supplier-help',f.elements.namedItem('supplier_id').value&&supplierBy(f.elements.namedItem('supplier_id').value)?.status!=='active'?'The saved supplier is archived. Choose an active supplier before saving.':'');f.elements.namedItem('supplier_id').required=true;f.elements.namedItem('supplier_id').addEventListener('change',supplierHint);supplierHint();
    const update=()=>{
        const current=$$('[data-po-row]',f);let total=0,complete=true;
        for(const row of current){const item=itemBy($('select',row).value),quantity=$('input[name^=line_quantity_]',row),cost=$('input[name^=line_cost_]',row);quantityControl(f,quantity.name,item);fieldHint(f,$('select',row).name,'inv-availability-'+$('select',row).name,item.status==='active'?'':'This saved item is archived. Choose an active replacement before saving.');$('label[for="'+cost.id+'"]',row).textContent='Cost per '+item.unit+' in PHP';$('[data-remove-po-line]',row).disabled=current.length===1;
            if(!/^\d+(?:\.\d{1,4})?$/.test(quantity.value)||!/^\d+(?:\.\d{1,2})?$/.test(cost.value)||Number(quantity.value)<=0)complete=false;else total+=Math.round(Number(quantity.value)*Number(cost.value)*100);
        }
        $('#inv-add-po-line',f).disabled=current.length>=100;$('#inv-po-estimate',f).textContent=complete&&Number.isSafeInteger(total)?'Estimated total: '+ctx.money(total):'Enter quantities and costs to see an estimate.';
    };
    $('#inv-add-po-line',f).onclick=()=>{if($$('[data-po-row]',f).length>=100)return;$('#inv-po-lines',f).insertAdjacentHTML('beforeend',rowHtml({}));update();$$('[data-po-row]',f).at(-1).querySelector('select').focus();};
    f.addEventListener('click',e=>{const button=e.target.closest('[data-remove-po-line]');if(!button||button.disabled)return;const rows=$$('[data-po-row]',f),row=button.closest('[data-po-row]'),index=rows.indexOf(row);row.remove();update();const target=$$('[data-po-row]',f)[Math.max(0,index-1)];target?.querySelector('select').focus();});
    f.addEventListener('input',update);f.addEventListener('change',update);update();
}

async function poTransition(id,action){
    const o=await getOrder(id),cancelLabel=o.status==='partially_received'?'Cancel remainder':o.status==='ordered'?'Cancel order':'Cancel request';
    const titles={submit:'Submit purchase request',approve:'Approve purchase request',reject:'Reject purchase request',order:'Mark purchase order placed',cancel:cancelLabel};
    const explanation={submit:'Submit these items and estimated costs for approval.',approve:'Review the supplier, quantities and costs before approving this request.',reject:'Explain what needs to change. The requester can edit the rejected request and submit it again.',order:'Confirm that you have placed this order with the supplier. Record the actual delivery separately when it arrives.',cancel:'Received stock and receipts stay in history. The outstanding quantities will be cancelled.'};
    showDialog(titles[action],`${recordHeader(o.reference,o.supplier_name_snapshot,statusName(o.status))}<p class="inv-intro">${explanation[action]}</p>${['order','cancel'].includes(action)&&['approved','ordered','partially_received'].includes(o.status)?'<p class="hint">This updates the purchase record in EC-IPOMS. Contact the supplier directly to place or cancel the actual order.</p>':''}${table(['Item','Ordered','Outstanding','Unit cost'],o.lines.map(l=>[safe(l.item_name_snapshot),ctx.stock(l.quantity_ordered)+' '+safe(l.unit),ctx.stock(l.remaining_quantity)+' '+safe(l.unit),ctx.money(l.unit_cost)+' / '+safe(l.unit)]))}<p class="inv-confirm-total">Estimated order total: <strong>${ctx.money(o.estimated_total)}</strong></p>`+ctx.field('notes',['reject','cancel'].includes(action)?'Reason':'Review notes (optional)','text','',['reject','cancel'].includes(action)?'required maxlength="255"':'maxlength="255"'),async d=>{
        const result=await ctx.api('/inventory/purchase-orders/transition',{id,version:Number(o.record_version),action,notes:d.notes});await afterSave(result.message);
    },{submit:'Submit for approval',approve:'Approve request',reject:'Reject request',order:'Confirm ordered',cancel:cancelLabel}[action]);
}

async function poDetails(id){
    const o=await getOrder(id);
    showDialog('Purchase order '+o.reference,`${recordHeader(o.supplier_name_snapshot,'Supplier',statusName(o.status))}<dl class="inv-summary"><dt>Requested by</dt><dd>${safe(o.requested_by_name)}</dd><dt>Expected delivery</dt><dd>${safe(o.expected_on||'Not set')}</dd><dt>Reviewed by</dt><dd>${safe(o.reviewed_by_name||'Not yet')}</dd><dt>Estimated total</dt><dd>${ctx.money(o.estimated_total)}</dd></dl>${o.notes?detailNote('Request notes',o.notes):''}<section class="inv-detail-section"><h3>Items requested</h3>${table(['Item','Ordered','Received','Remaining','Unit cost'],o.lines.map(l=>[safe(l.item_name_snapshot),ctx.stock(l.quantity_ordered)+' '+safe(l.unit),ctx.stock(l.quantity_received),ctx.stock(l.remaining_quantity),ctx.money(l.unit_cost)]))}</section>${o.receipts?.length?'<section class="inv-detail-section"><h3>Deliveries received</h3>'+table(['Received at','Supplier receipt','Recorded by'],o.receipts.map(r=>[safe(stamp(r.received_at)),safe(r.supplier_reference||'Not recorded'),safe(r.received_by_name)]))+'</section>':''}<section class="inv-detail-section"><h3>Activity</h3>${table(['Time','Action','Employee','Notes'],(o.events||[]).map(e=>[safe(stamp(e.created_at)),safe(({draft_saved:'Draft saved',submit:'Submitted',approve:'Approved',reject:'Rejected',order:'Marked ordered',cancel:'Remainder cancelled',received:'Delivery received'})[e.action]||e.action),safe(e.recorded_by_name),safe(e.notes)]))}</section><div class="inv-detail-actions"><button type="button" id="inv-download-po">Download purchase order CSV</button></div>`);
    $('#inv-download-po').onclick=()=>downloadOrder(o);
}

function downloadOrder(o){
    const rows=[['Purchase order',o.reference],['Supplier',o.supplier_name_snapshot],['Expected delivery',o.expected_on||''],['Status',statusName(o.status)],['Requested by',o.requested_by_name],[],['Item','Unit','Ordered','Received','Remaining','Unit cost PHP','Line total PHP'],...o.lines.map(l=>[l.item_name_snapshot,l.unit,rawStock(l.quantity_ordered),rawStock(l.quantity_received),rawStock(l.remaining_quantity),rawMoney(l.unit_cost),rawMoney(l.line_total)])];
    const quote=v=>{let s=String(v??'');if(/^[\t\r\n ]*[=+\-@]/.test(s)||/^[\t\r\n]/.test(s))s="'"+s;return '"'+s.replaceAll('"','""')+'"';};
    const blob=new Blob(['\uFEFF'+rows.map(row=>row.map(quote).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'}),url=URL.createObjectURL(blob),a=document.createElement('a');a.href=url;a.download=o.reference+'.csv';a.click();ctx.toast('Purchase order CSV download started.');setTimeout(()=>URL.revokeObjectURL(url),1000);
}

async function poReceive(id){
    const o=await getOrder(id),key=newKey(),lines=o.lines.filter(l=>Number(l.remaining_quantity)>0);let saved=null;
    if(!lines.length){showDialog('Delivery complete',`<p>All quantities on <strong>${safe(o.reference)}</strong> have already been received.</p>`);return;}
    const f=showDialog('Receive purchase order',`${recordHeader(o.reference,o.supplier_name_snapshot)}<div class="form-grid">${ctx.field('purchase_date','Date received','date',inventoryData.business_date,'required max="'+inventoryData.business_date+'"')}${ctx.field('supplier_reference','Supplier receipt number (optional)','text','','maxlength="100"')}</div><p class="hint">Enter only the quantities that arrived. Leave zero for items still outstanding.</p><div class="inv-receiving-tools"><button type="button" id="inv-receive-all">Fill outstanding quantities</button><p id="inv-receiving-status" class="hint" role="status"></p></div>`+lines.map(l=>`<section class="inv-receive-line" data-receive-line="${l.id}"><h3>${safe(l.item_name_snapshot)}</h3><p class="hint">Outstanding: ${ctx.stock(l.remaining_quantity)} ${safe(l.unit)} · ${ctx.money(l.unit_cost)} per ${safe(l.unit)}</p>${ctx.field('receive_'+l.id,'Quantity received','text','0','required inputmode="decimal"')}<fieldset class="inv-receive-batch" id="inv-receive-batch-${l.id}" hidden disabled><legend>Batch details for ${safe(l.item_name_snapshot)}</legend>${expiryFields('line_'+l.id+'_',itemBy(l.inventory_id),'',false,{receiving:true})}</fieldset></section>`).join(''),async(d,f)=>{
        if(!saved){const received=[];for(const l of lines){const item=itemBy(l.inventory_id),quantity=quantityValue(f,'receive_'+l.id,item,{zero:true,max:l.remaining_quantity});if(Number(quantity)===0)continue;received.push({order_line_id:Number(l.id),quantity,...expiryData(f,'line_'+l.id+'_',item,true)});}if(!received.length)fieldIssue(f,'receive_'+lines[0].id,'Enter the quantity that arrived for at least one item.');saved={id,version:Number(o.record_version),submission_key:key,purchase_date:d.purchase_date,supplier_reference:d.supplier_reference||'',lines:received};}
        try{const result=await ctx.api('/inventory/purchase-orders/receive',saved);await afterSave(result.message);}catch(error){if(error.uncertain)freezeForm(f);else if(f.dataset.invUncertain!=='true')saved=null;throw error;}
    },'Save delivery');
    const update=()=>{let received=0;for(const l of lines){const qty=f.elements.namedItem('receive_'+l.id),section=$('#inv-receive-batch-'+l.id,f),active=Number(qty.value)>0;section.hidden=!active;section.disabled=!active;
            for(const input of $$('input',section))input.disabled=!active;
            const none=f.elements.namedItem('line_'+l.id+'_no_expiry'),date=f.elements.namedItem('line_'+l.id+'_expires_on');if(date){date.disabled=!active||Boolean(none?.checked);date.required=active&&!none?.checked;}if(active)received++;
        }$('#inv-receiving-status',f).textContent=received?received+' of '+lines.length+' items in this delivery.':'No items selected for this delivery yet.';
    };
    for(const l of lines){quantityControl(f,'receive_'+l.id,itemBy(l.inventory_id),true);f.elements.namedItem('receive_'+l.id).addEventListener('input',update);f.elements.namedItem('line_'+l.id+'_no_expiry')?.addEventListener('change',update);}
    $('#inv-receive-all',f).onclick=()=>{for(const l of lines)f.elements.namedItem('receive_'+l.id).value=rawStock(l.remaining_quantity);update();const target=f.querySelector('.inv-receive-batch:not([hidden]) input:not(:disabled)');target?.focus();};update();
}
