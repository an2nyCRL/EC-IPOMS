/* Current DOM control inventory, not a rendered-browser or end-to-end mutation test.
 * Uses the real app and modules with fresh disposable PHP fixtures through openApp.
 * No save, payment, approval, kitchen, inventory or account mutation is submitted.
 * Reports are generated against mocked read/report responses only.
 */
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {openApp,fixture,settle}=require('./frontend-contracts-v070.cjs');
const base=path.resolve(__dirname,'../..'),assetRoot=path.join(base,'public/assets');
const assets=fs.readdirSync(assetRoot).filter(file=>/\.(js|css)$/.test(file));
const hashSources=()=>Object.fromEntries(assets.map(file=>[file,crypto.createHash('sha256').update(fs.readFileSync(path.join(assetRoot,file))).digest('hex')]));
const sourcesBefore=hashSources(),sourceText=assets.filter(file=>file.endsWith('.js')).map(file=>fs.readFileSync(path.join(assetRoot,file),'utf8')).join('\n');
const screens=[],issues=[],interactions=[],limitations=[],roleNavigation={},failures=[],requests=[];
const clean=value=>String(value||'').replace(/\s+/g,' ').trim();
const knownPages=new Set(['dashboard','pos','orders','tables','sessions','kitchen','inventory','catalog','penalties','approvals','reports','adjustments','users','billing','paymentSettings','account']);
const knownInventoryActions=new Set(['tab','refresh','next','prev','clear-search','new-item','edit-item','supplier-new','supplier-edit','receive','use','lot-waste','count','count-review','count-view','edit-lot','classify','po-new','po-edit','po-item','po-view','po-receive','po-submit','po-approve','po-reject','po-order','po-cancel']);
const knownReportActions=new Set(['csv','print','open-day','previous-days','next-days','retry-days']);
const nameOf=(element,document)=>{
    const ids=(element.getAttribute('aria-labelledby')||'').split(/\s+/).filter(Boolean);
    if(ids.length)return clean(ids.map(id=>document.getElementById(id)?.textContent||'').join(' '));
    if(element.hasAttribute('aria-label'))return clean(element.getAttribute('aria-label'));
    if(element.labels?.length)return clean([...element.labels].map(label=>label.textContent).join(' '));
    if(element.tagName==='INPUT'&&['button','submit','reset'].includes(element.type))return clean(element.value);
    if(['BUTTON','SUMMARY','A','OPTION'].includes(element.tagName))return clean(element.textContent);
    return '';
};
const visibility=element=>{
    if(element.closest('[hidden],.hidden,[aria-hidden=true]'))return 'hidden_by_markup';
    if(element.closest('dialog:not([open])'))return 'closed_dialog';
    for(let parent=element.parentElement;parent;parent=parent.parentElement)if(parent.tagName==='DETAILS'&&!parent.open&&!parent.querySelector(':scope > summary')?.contains(element))return 'closed_disclosure';
    return 'not_hidden_by_markup_layout_not_measured';
};
function binding(element,app){
    if(element.dataset.act)return {kind:'application_action',key:element.dataset.act,known:typeof app.actions[element.dataset.act]==='function',evidence:'runtime_action_registry'};
    if(element.dataset.page)return {kind:'navigation',key:element.dataset.page,known:knownPages.has(element.dataset.page),evidence:'current_navigation_destinations'};
    if(element.dataset.inv)return {kind:'inventory_action',key:element.dataset.inv,known:knownInventoryActions.has(element.dataset.inv),evidence:'source_reviewed_handler_branches'};
    if(element.dataset.reportAction)return {kind:'report_action',key:element.dataset.reportAction,known:knownReportActions.has(element.dataset.reportAction),evidence:'source_reviewed_handler_branches'};
    if(element.type==='submit'&&element.form)return {kind:'form_submit',key:element.form.id||element.form.dataset.form||element.form.className,known:true,evidence:'rendered_form_and_source_reviewed_submit_handler'};
    if(element.tagName==='SUMMARY')return {kind:'native_disclosure',known:true,evidence:'native_html_control'};
    if(element.tagName==='A')return {kind:'link',key:element.getAttribute('href'),known:Boolean(element.getAttribute('href')),evidence:'rendered_link_target_not_opened'};
    const attrs=[...element.attributes].filter(attribute=>attribute.name.startsWith('data-')&&!['data-id','data-version','data-submission-key'].includes(attribute.name));
    const found=attrs.find(attribute=>sourceText.includes(attribute.name));
    if(found)return {kind:'module_control',key:found.name+':'+found.value,known:true,evidence:'source_selector_present_not_necessarily_invoked'};
    if(element.id&&sourceText.includes(element.id))return {kind:'id_bound_control',key:element.id,known:true,evidence:'source_selector_present_not_necessarily_invoked'};
    return {kind:'unresolved',known:false,evidence:'no_registry_or_selector_match'};
}
function capture(a,role,view,entry){
    const document=a.document,screen={role,view,entry,coverage:'actual_app_dom_mounted',heading:clean(document.querySelector('#content h1,.auth-box h1')?.textContent),buttons:[],fields:[],enumerations:[],lists:[],disclosures:[],table_headers:[],inactive_aria_references:[],issues:[]};
    const flag=(code,detail,severity='error')=>{const issue={role,view,code,detail,severity};issues.push(issue);screen.issues.push(issue);};
    const idCounts=new Map();for(const element of document.querySelectorAll('[id]'))idCounts.set(element.id,(idCounts.get(element.id)||0)+1);
    for(const [id,count]of idCounts)if(count>1)flag('DUPLICATE_ID',{id,count});
    for(const element of document.querySelectorAll('[aria-labelledby],[aria-describedby],[aria-controls]'))for(const attribute of ['aria-labelledby','aria-describedby','aria-controls']){
        for(const id of (element.getAttribute(attribute)||'').split(/\s+/).filter(Boolean))if(!document.getElementById(id)){
            const detail={tag:element.tagName,id:element.id||null,attribute,reference:id};
            if(visibility(element)==='closed_dialog')screen.inactive_aria_references.push({...detail,reason:'Closed native dialog is not exposed; its dynamic title is recreated before showModal.'});
            else flag('MISSING_ARIA_REFERENCE',detail);
        }
    }
    for(const element of document.querySelectorAll('button,input[type=button],input[type=submit],input[type=reset]')){
        const name=nameOf(element,document),action=binding(element,a.app),row={name,type:element.type,explicit_type:element.getAttribute('type'),disabled:element.disabled,visibility:visibility(element),form:element.form?.id||element.form?.dataset.form||null,...action,interaction_coverage:'rendered_and_binding_inspected'};
        screen.buttons.push(row);if(!name)flag('UNNAMED_BUTTON',{id:element.id||null,binding:action});
        if(!action.known)flag('UNRESOLVED_BUTTON_BINDING',{name,id:element.id||null},'review');
        if(['application_action','navigation','inventory_action','report_action'].includes(action.kind)&&!action.known)flag('UNKNOWN_ACTION',{name,...action});
        if(element.form&&element.type==='submit'&&!element.hasAttribute('type')&&(element.dataset.act||element.dataset.page||element.dataset.inv||element.dataset.reportAction))flag('IMPLICIT_ACTION_SUBMIT',{name,binding:action});
        if(/^[×+−–-]+$/.test(name)&&!element.getAttribute('aria-label')&&!element.getAttribute('aria-labelledby'))flag('SYMBOL_ONLY_BUTTON_NAME',{name,binding:action},'review');
    }
    for(const element of document.querySelectorAll('input:not([type=hidden]):not([type=button]):not([type=submit]):not([type=reset]),select,textarea')){
        const name=nameOf(element,document),row={name,tag:element.tagName.toLowerCase(),type:element.type||null,field:element.name||null,id:element.id||null,disabled:element.disabled,required:element.required,visibility:visibility(element)};
        screen.fields.push(row);if(!name)flag('UNNAMED_FIELD',row);
    }
    for(const element of document.querySelectorAll('select,datalist')){
        const options=[...element.options].map(option=>({value:option.value,label:clean(option.label||option.textContent||option.value),disabled:option.disabled,selected:option.selected}));
        const row={kind:element.tagName.toLowerCase(),name:nameOf(element,document)||element.id||element.name,visibility:visibility(element),disabled:Boolean(element.disabled),options};screen.enumerations.push(row);
        if(element.tagName==='SELECT'&&!element.disabled&&!options.length&&visibility(element)==='not_hidden_by_markup_layout_not_measured')flag('EMPTY_ENABLED_SELECT',{name:row.name,field:element.name});
        const values=new Set();for(const option of options){if(!option.label)flag('EMPTY_OPTION_LABEL',{select:row.name,value:option.value});if(values.has(option.value))flag('DUPLICATE_OPTION_VALUE',{select:row.name,value:option.value});values.add(option.value);}
    }
    for(const element of document.querySelectorAll('ul,ol,[role=tablist]'))screen.lists.push({kind:element.tagName.toLowerCase(),role:element.getAttribute('role'),name:nameOf(element,document),visibility:visibility(element),items:[...element.children].map(child=>clean(child.textContent))});
    for(const element of document.querySelectorAll('summary')){const name=nameOf(element,document);screen.disclosures.push({name,open:element.parentElement.open,visibility:visibility(element)});if(!name)flag('UNNAMED_DISCLOSURE',{});}
    for(const element of document.querySelectorAll('table'))screen.table_headers.push([...element.querySelectorAll('thead th')].map(header=>clean(header.textContent)));
    if(a.errors.length)flag('RUNTIME_ERROR',{errors:[...a.errors]});
    screens.push(screen);console.log((screen.issues.some(issue=>issue.severity==='error')?'FAIL ':'PASS ')+role+' / '+view+' ('+screen.buttons.length+' buttons, '+screen.enumerations.length+' option lists)');
    return screen;
}
async function runStep(role,view,fn){try{await fn();}catch(error){failures.push({role,view,error:error.message});console.log('FAIL '+role+' / '+view+': '+error.message);}}
async function click(a,role,selector){await a.click(selector);interactions.push({role,kind:'button_click',selector,coverage:'executed_in_actual_dom_with_mocked_http'});}
async function change(a,role,selector,value){const element=a.q(selector);element.value=value;element.dispatchEvent(new a.w.Event('change',{bubbles:true}));await settle();interactions.push({role,kind:'select_change',selector,value,coverage:'executed_in_actual_dom_with_mocked_http'});}
async function close(a,role){const button=a.document.querySelector('#modal[open] [data-act=close-modal]');if(button){button.click();await settle();interactions.push({role,kind:'dialog_cancel',coverage:'executed_in_actual_dom_no_save'});}}
function finish(a,role){
    for(const call of a.calls)if(call.path){
        requests.push({role,path:call.path,method:call.method});
        if(call.method==='POST'&&!['/api/reports','/api/auth/link-info'].includes(call.path))issues.push({role,code:'UNEXPECTED_MUTATION_REQUEST',severity:'error',detail:{path:call.path}});
    }
    a.close();
}
async function dialogStep(a,role,name,selector){
    const button=a.document.querySelector(selector);if(!button||button.disabled){limitations.push({role,view:name,reason:'Control is absent or disabled for the current fixture state.'});return;}
    await runStep(role,name,async()=>{await click(a,role,selector);assert(a.document.querySelector('#modal[open]'),'Expected dialog did not open; '+clean(a.document.querySelector('#toast')?.textContent));capture(a,role,name,{kind:'dialog_open',selector,mutation_submitted:false});await close(a,role);});
}

(async()=>{
    for(const role of ['owner','lead','cashier','kitchen','inventory','inventory_viewer']){
        const a=await openApp(role);
        try{
            const pages=[...a.document.querySelectorAll('.nav [data-page]')].map(button=>({id:button.dataset.page,label:clean(button.textContent)}));roleNavigation[role]=pages;
            for(const page of pages)await runStep(role,page.id,async()=>{await click(a,role,'.nav [data-page="'+page.id+'"]');assert.notEqual(a.document.querySelector('#content h1')?.textContent,'Unable to load this view');capture(a,role,page.id,{kind:'navigation_button',page:page.id});});
            if(role!=='owner')continue;
            await a.nav('tables');
            for(const filter of ['occupied','available','all'])await runStep(role,'tables:'+filter,async()=>{await click(a,role,'[data-table-filter="'+filter+'"]');capture(a,role,'tables:'+filter,{kind:'table_filter',value:filter});});
            await click(a,role,'[data-unli-all]');capture(a,role,'sessions:active',{kind:'reachable_unli_subview'});
            for(const view of ['history','active'])await runStep(role,'sessions:'+view,async()=>{await click(a,role,'[data-act=queue-view][data-id="sessions:'+view+'"]');capture(a,role,'sessions:'+view,{kind:'queue_filter',value:view});});
            await dialogStep(a,role,'sessions:refill-choice','[data-act=refill-add]');
            await dialogStep(a,role,'sessions:diner-name','[data-act=diner-rename]');
            await dialogStep(a,role,'sessions:ending-confirmation','[data-act=session-end]');
            await a.nav('kitchen');
            for(const view of ['history','active'])await runStep(role,'kitchen:refills:'+view,async()=>{await click(a,role,'[data-act=queue-view][data-id="refills:'+view+'"]');capture(a,role,'kitchen:refills:'+view,{kind:'queue_filter',value:view});});
            await a.nav('catalog');
            for(const tab of ['items','flavors','portions','tables']){
                await click(a,role,'[data-act=catalog-tab][data-id="'+tab+'"]');capture(a,role,'catalog:'+tab,{kind:'catalog_tab',value:tab});
                if(tab==='items'){
                    await dialogStep(a,role,'catalog:edit-item','[data-act=menu-edit]');
                    await dialogStep(a,role,'catalog:add-item-food','[data-act=menu-new]');
                    await click(a,role,'[data-act=menu-new]');await change(a,role,'#modal [name=section]','Drinks');capture(a,role,'catalog:add-item-drinks',{kind:'menu_section_select',value:'Drinks',mutation_submitted:false});await close(a,role);
                }
                if(tab==='flavors')await dialogStep(a,role,'catalog:add-flavor','[data-act=flavor-new]');
                if(tab==='portions')await dialogStep(a,role,'catalog:edit-refill-portion','[data-act=portion-edit]');
                if(tab==='tables')await dialogStep(a,role,'catalog:add-table','[data-act=table-new]');
            }
            await a.nav('inventory');
            for(const tab of ['stock','lots','orders','suppliers','history']){
                await click(a,role,'[data-inv=tab][data-id="'+tab+'"]');capture(a,role,'inventory:'+tab,{kind:'inventory_tab',value:tab});
                if(tab==='stock')for(const [name,selector]of [['add-item','[data-inv=new-item]'],['edit-item','[data-inv=edit-item]'],['receive-stock','[data-inv=receive]'],['use-or-waste','[data-inv=use]'],['physical-count','[data-inv=count]']])await dialogStep(a,role,'inventory:'+name,selector);
                if(tab==='lots')await dialogStep(a,role,'inventory:edit-batch','[data-inv=edit-lot]');
                if(tab==='orders')await dialogStep(a,role,'inventory:new-purchase-request','[data-inv=po-new]');
                if(tab==='suppliers'){await dialogStep(a,role,'inventory:add-supplier','[data-inv=supplier-new]');await dialogStep(a,role,'inventory:edit-supplier','[data-inv=supplier-edit]');}
                if(tab==='history')for(const history of ['receipts','usage','counts','movements'])await runStep(role,'inventory:history:'+history,async()=>{await change(a,role,'[data-inv-filter=history]',history);capture(a,role,'inventory:history:'+history,{kind:'history_select',value:history});});
            }
            await a.nav('reports');
            const types=[...a.q('#reports-filter-form [name=type]').options].map(option=>option.value);
            for(const type of types)await runStep(role,'reports:'+type,async()=>{await change(a,role,'#reports-filter-form [name=type]',type);await a.submit('#reports-filter-form');interactions.push({role,kind:'generate_report',type,coverage:'executed_against_mocked_report_response'});assert(a.document.querySelector('#report-output'));capture(a,role,'reports:'+type,{kind:'report_type_and_generate',type});});
            await dialogStep(a,role,'reports:closing-preview','[data-report-day]');
            await a.nav('users');for(const filter of [...a.document.querySelectorAll('[data-aa-filter]')].map(button=>button.dataset.aaFilter))await runStep(role,'staff:'+filter,async()=>{await click(a,role,'[data-aa-filter="'+filter+'"]');capture(a,role,'staff:'+filter,{kind:'staff_status_filter',value:filter});});
            await a.nav('account');for(const section of a.document.querySelectorAll('.aa-security-section'))section.open=true;await settle();capture(a,role,'account:security-sections-open',{kind:'native_disclosures_opened',mutation_submitted:false});
            await a.nav('orders');await a.app.orderDetail(fixture.meta.pending_order_id);capture(a,role,'orders:pending-detail',{kind:'actual_order_detail_function',mutation_submitted:false});
            await dialogStep(a,role,'orders:edit-proposal','[data-act=order-edit]');
            await dialogStep(a,role,'orders:first-serving-flavors','[data-act=order-first-flavors]');
            await a.app.checkout(fixture.meta.pending_order_id);capture(a,role,'orders:checkout-cash',{kind:'checkout_open',mutation_submitted:false});
            for(const method of ['gcash','card'])await runStep(role,'orders:checkout:'+method,async()=>{await change(a,role,'#modal [name=method]',method);capture(a,role,'orders:checkout:'+method,{kind:'payment_method_select',value:method,mutation_submitted:false});});await close(a,role);
            await a.nav('penalties');await dialogStep(a,role,'penalties:assessment','[data-act=penalty-new]');
            limitations.push({role,area:'Approvals and payment-correction decisions',reason:'Fresh fixture has no decision-ready approval or adjustment records. Page controls were mounted; decision and settlement state branches remain source-reviewed, not executed here.'});
        }finally{finish(a,role);}
    }
    const guest=await openApp(null,{authOptions:{owner_setup_allowed:true,employee_registration_allowed:true}});
    try{capture(guest,'public','sign-in',{kind:'app_boot',fixture_variant:'setup_and_employee_options_enabled'});for(const view of ['register','owner','forgot']){await click(guest,'public','[data-aa-action="'+view+'"]');capture(guest,'public',view,{kind:'auth_navigation_button'});await click(guest,'public','[data-aa-action=login]');}}finally{finish(guest,'public');}
    const reset=await openApp(null,{query:'?account_link=synthetic-inventory-token'});try{capture(reset,'public','reset-link',{kind:'mock_password_reset_link_inspection',mutation_submitted:false});}finally{finish(reset,'public');}
    const sourcesAfter=hashSources(),changed=assets.filter(file=>sourcesBefore[file]!==sourcesAfter[file]);
    const result={generated_at:new Date().toISOString(),scope:'Actual ESM application and module DOM controls using jsdom with fresh disposable PHP fixture responses. Role navigation, selected tabs, filters, report generations and dialog openings were executed. Mutating confirmations were not submitted. No browser layout, responsive rendering, live login, mail, payment, stock, approval or external-link behavior is claimed.',roles:Object.keys(roleNavigation),role_navigation:roleNavigation,screen_count:screens.length,unique_role_view_count:new Set(screens.map(screen=>screen.role+':'+screen.view)).size,button_instances:screens.reduce((n,screen)=>n+screen.buttons.length,0),field_instances:screens.reduce((n,screen)=>n+screen.fields.length,0),enumeration_instances:screens.reduce((n,screen)=>n+screen.enumerations.length,0),executed_interaction_count:interactions.length,error_count:issues.filter(issue=>issue.severity==='error').length,review_count:issues.filter(issue=>issue.severity==='review').length,failure_count:failures.length,source_hashes_before:sourcesBefore,source_hashes_after:sourcesAfter,source_changed_during_execution:changed,issues,failures,limitations,interactions,requests,screens};
    fs.writeFileSync(path.join(base,'tests/control-inventory-v072-results.json'),JSON.stringify(result,null,2)+'\n');
    console.log(JSON.stringify({screens:result.screen_count,buttons:result.button_instances,fields:result.field_instances,enumerations:result.enumeration_instances,interactions:result.executed_interaction_count,errors:result.error_count,reviews:result.review_count,failures:result.failure_count,source_changed:changed}));
    process.exitCode=result.error_count||result.failure_count||changed.length?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
