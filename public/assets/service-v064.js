const time = value => value ? new Date(value.replace(' ','T')+'Z').toLocaleTimeString('en-PH',{hour:'numeric',minute:'2-digit',timeZone:'Asia/Manila'}) : '';

const serviceStatus = value => ({pending:'Waiting for preparation',preparing:'Preparing',ready:'Ready to serve',served:'Served',cancelled:'Cancelled',paid:'Paid'})[value] || String(value || '').replaceAll('_',' ');

export async function mountTables(ctx) {
    const {api,esc,money,dialog,toast,root,addOrder,showUnli,openOrder}=ctx;
    const data=await api('/service/tables');
    if(!root.isConnected)return;
    const view=ctx.tableView ||= {filter:'all',search:''};
    let pendingAction=false,refreshError='';
    const syncBusy=()=>{
        if(!root.isConnected)return;
        root.setAttribute('aria-busy',String(pendingAction));
        if(pendingAction)root.querySelectorAll('button,input').forEach(control=>{if(!control.disabled){control.dataset.tableBusy='true';control.disabled=true;}});
        else root.querySelectorAll('[data-table-busy]').forEach(control=>{control.disabled=false;delete control.dataset.tableBusy;});
    };
    const all=[...data.tables].sort((a,b)=>String(a.table_number).localeCompare(String(b.table_number),'en',{numeric:true}));
    const orderRow=o=>`<div class="table-order-row"><span>${data.can_order?`<button class="quiet" type="button" data-table-order-open="${o.id}" aria-label="Open order ${o.id}">Order #${o.id}</button>`:`Order #${o.id}`}<small>${o.status==='pending'?'Unpaid':esc(serviceStatus(o.status))}${o.kitchen_status?' · '+esc(serviceStatus(o.kitchen_status)):''}</small></span>${o.total_amount!==undefined?`<strong>${money(o.total_amount)}</strong>`:''}${o.kitchen_status==='ready'&&!Number(o.service_hold)?`<button class="small" type="button" data-ticket-serve="${o.ticket_id}" data-version="${o.ticket_version}" aria-label="Confirm order ${o.id} was served">Confirm served</button>`:''}${Number(o.service_hold)?'<small class="notice error">Service on hold</small>':''}</div>`;
    const render=()=>{
        const tables=all.filter(t=>(view.filter==='all'||t.needs_refresh||(view.filter==='occupied'?!!t.visit_id:!t.visit_id))&&String(t.table_number).toLowerCase().includes(view.search.trim().toLowerCase()));
        root.innerHTML=`<div class="page-title"><div><div class="eyebrow">DINING ROOM</div><h1>Tables & dining</h1><p>Keep each table together, from the first order to the last serving.</p></div><button type="button" data-table-refresh>Refresh</button></div>
        ${refreshError?`<p class="notice error table-refresh-error" role="alert">${esc(refreshError)}</p>`:''}<div class="tabs" aria-label="Dining views"><span class="tab-current" aria-current="page">Tables</span><button type="button" data-unli-all>Unli diners</button></div>
        <div class="table-overview"><span><i class="status-dot available"></i>${all.filter(t=>!t.visit_id&&!t.needs_refresh).length} available</span><span><i class="status-dot occupied"></i>${all.filter(t=>t.visit_id&&!t.needs_refresh).length} occupied</span>${all.some(t=>t.needs_refresh)?`<span>${all.filter(t=>t.needs_refresh).length} awaiting refresh</span>`:''}</div>
        <div class="table-controls"><div class="field"><label for="table-search">Find a table</label><input id="table-search" type="search" value="${esc(view.search)}" placeholder="Table number" autocomplete="off"></div><div class="table-filters" role="group" aria-label="Table availability">${[['all','All tables'],['occupied','Occupied'],['available','Available']].map(([value,label])=>`<button type="button" data-table-filter="${value}" aria-pressed="${view.filter===value}">${label}</button>`).join('')}</div></div>
        <div class="dining-grid">${tables.map(t=>{
            if(t.needs_refresh)return `<article class="card dining-table"><div class="card-header"><h2>Table ${esc(t.table_number)}</h2><span class="badge">Refresh needed</span></div><p>This visit was already released. Refresh to check whether the table has new guests.</p><div class="actions"><button type="button" data-table-refresh>Refresh table status</button></div></article>`;
            const orders=[...t.orders].sort((a,b)=>(b.status==='pending')-(a.status==='pending')||(b.kitchen_status==='ready')-(a.kitchen_status==='ready')||Number(b.id)-Number(a.id));
            const diners=t.unli_groups.reduce((sum,g)=>sum+Number(g.participants),0);
            return `<article class="card dining-table ${t.visit_id?'occupied':''}"><div class="card-header"><div><span class="eyebrow">${t.unli_groups.length?'UNLI DINING':t.visit_id?'REGULAR DINING':'READY FOR GUESTS'}</span><h2>Table ${esc(t.table_number)}</h2></div><span class="badge ${t.visit_id?'active':'available'}">${t.visit_id?'Occupied':'Available'}</span></div>${t.visit_id?`<dl class="table-visit-meta"><div><dt>Opened</dt><dd>${esc(time(t.opened_at))}</dd></div><div><dt>Visit</dt><dd>#${t.visit_id}</dd></div><div class="table-visit-employee"><dt>Opened by</dt><dd>${esc(t.opened_by_name)}</dd></div></dl><div class="table-totals"><span>${t.order_count} order${t.order_count===1?'':'s'}</span>${t.paid_total!==undefined?`<strong>${money(t.paid_total)} paid</strong>`:''}</div>${t.pending_orders?`<p class="notice">${t.pending_orders} unpaid order${t.pending_orders===1?'':'s'}</p>`:''}<div class="table-order-list">${orders.slice(0,3).map(orderRow).join('')}${orders.length>3?`<details><summary>Show ${orders.length-3} more orders</summary>${orders.slice(3).map(orderRow).join('')}</details>`:''}</div>${diners?`<p class="hint">${diners} Unli diner${diners===1?'':'s'} · Each diner keeps their own timer.</p>`:''}`:`<p class="muted table-empty">${data.can_order?'Start an order for guests at this table.':'No guests currently seated.'}</p>`}<div class="actions">${data.can_order?`<button type="button" class="primary" data-table-add="${t.id}">${t.visit_id?'Add order':'Start order'}</button>`:''}${t.unli_groups.length?`<button type="button" data-table-unli="${t.id}">Unli service</button>`:''}${t.visit_id&&data.can_order?`<button type="button" class="quiet" data-table-release="${t.id}">Release table</button>`:''}</div></article>`;
        }).join('')||`<section class="card empty"><p>${all.length?'No tables match these filters.':'No tables configured. The owner can add tables in Menu.'}</p>${all.length?'<button type="button" data-table-reset>Clear filters</button>':''}</section>`}</div>`;
        syncBusy();
    };
    const refreshCommitted=async message=>{
        // Render the acknowledged result before refreshing unrelated table data.
        // A failed read must not offer the same serving/release a second time.
        refreshError='';render();toast(message);
        try{await mountTables(ctx);}
        catch(error){if(!root.isConnected||error.code==='STALE_RESPONSE')return;refreshError=message+' The latest table list could not be loaded. Refresh to check for other changes.';render();}
    };
    render();
    root.oninput=e=>{if(pendingAction||e.target.id!=='table-search')return;const start=e.target.selectionStart;view.search=e.target.value;render();const input=root.querySelector('#table-search');input.focus();input.setSelectionRange(start,start);};
    root.onclick=async e=>{
        const b=e.target.closest('button');if(!b||b.disabled||pendingAction)return;
        if(b.dataset.tableFilter){view.filter=b.dataset.tableFilter;render();root.querySelector(`[data-table-filter="${view.filter}"]`)?.focus();return;}
        if(b.hasAttribute('data-table-reset')){view.filter='all';view.search='';render();root.querySelector('#table-search')?.focus();return;}
        const id=Number(b.dataset.tableAdd||b.dataset.tableRelease||b.dataset.tableUnli),t=data.tables.find(x=>Number(x.id)===id);
        b.disabled=true;
        try{
            if(b.hasAttribute('data-table-refresh'))return await mountTables(ctx);
            if(b.hasAttribute('data-unli-all'))return await showUnli();
            if(b.dataset.tableAdd)return await addOrder(t);
            if(b.dataset.tableUnli)return await showUnli(t.id);
            if(b.dataset.tableOrderOpen)return await openOrder(Number(b.dataset.tableOrderOpen));
            if(b.dataset.ticketServe){
                pendingAction=true;syncBusy();const ticket=Number(b.dataset.ticketServe);
                await api('/service/kitchen/status',{id:ticket,version:Number(b.dataset.version),status:'served'});
                for(const table of data.tables)for(const order of table.orders)if(Number(order.ticket_id)===ticket)order.kitchen_status='served';
                return await refreshCommitted('Order served.');
            }
            if(b.dataset.tableRelease)dialog('Release Table '+t.table_number,`<p>Confirm all guests have left and the table is ready for the next group.</p><p class="hint">Settle or cancel orders, finish kitchen work, and release each Unli group first.</p><label class="check"><input type="checkbox" name="confirmed" required><span>The table is ready to release.</span></label>`,async d=>{
                pendingAction=true;syncBusy();
                try{
                    const result=await api('/service/tables/close',{id:Number(t.visit_id),version:Number(t.visit_version),confirmed:!!d.confirmed});
                    // A replay acknowledges an old closed visit; the table may
                    // already have another visit and must be read again.
                    if(result.replayed)t.needs_refresh=true;
                    else Object.assign(t,{status:'available',visit_id:null,visit_version:null,orders:[],unli_groups:[],pending_orders:0,order_count:0,paid_total:0,service_type:'available'});
                    await refreshCommitted(result.replayed?'This table visit was already released.':'Table released.');
                }finally{pendingAction=false;syncBusy();}
            },'Release table');
        }catch(error){if(error.code!=='STALE_RESPONSE')toast(error.message,true);}finally{pendingAction=false;syncBusy();if(b.isConnected)b.disabled=false;}
    };
}

export {flavorPickerMarkup,bindFlavorPicker,readFlavorChoices,validFlavorChoices} from './flavor-picker-v072.js?v=0.7.4';

export function regularKitchenMarkup(data,esc,can) {
    const prepare=can('owner','lead','kitchen'),serve=can('owner','lead','kitchen','cashier');
    return `<section class="card regular-kitchen"><div class="card-header"><h2>Food & drinks</h2><span class="badge">${data.items.length} ticket${data.items.length===1?'':'s'}</span></div><div class="kitchen-ticket-grid">${data.items.map(t=>{
        const next=!Number(t.service_hold)?({pending:prepare?'preparing':null,preparing:prepare?'ready':null,ready:serve?'served':null})[t.status]:null;
        return `<article class="kitchen-ticket ${esc(t.status)}"><div class="card-header"><strong>${t.table_number?'Table '+esc(t.table_number):'Takeaway'} · Order #${t.order_id}</strong><span class="badge ${esc(t.status)}">${esc(serviceStatus(t.status))}</span></div><dl class="kitchen-ticket-meta"><div><dt>Ordered at</dt><dd>${esc(time(t.created_at))}</dd></div><div><dt>Ordered by</dt><dd>${esc(t.ordered_by)}</dd></div></dl><ul>${t.items.map(i=>`<li><span class="kitchen-ticket-quantity">${i.quantity} × </span><div><strong>${esc(i.name)}</strong>${i.option_label?'<small>'+esc(i.option_label)+'</small>':''}</div></li>`).join('')}</ul>${t.service_note?`<p class="notice">${esc(t.service_note)}</p>`:''}${Number(t.service_hold)?'<p class="notice error">Service on hold. Resolve the order hold before preparation or handoff.</p>':''}<div class="kitchen-ticket-updated"><span>Last updated by</span><strong>${esc(t.updated_by_name)}</strong></div><div class="actions">${next?`<button type="button" class="small primary" data-act="food-ticket-status" data-id="${t.id}:${t.record_version}:${next}">${({preparing:'Start preparation',ready:'Mark ready',served:'Confirm served'})[next]}</button>`:''}${prepare?`<button type="button" class="small quiet" data-act="food-ticket-cancel" data-id="${t.id}:${t.record_version}">Cancel ticket</button>`:''}</div></article>`;
    }).join('')||'<p class="empty">No food or drink tickets waiting. Paid orders appear here automatically.</p>'}</div></section>`;
}
