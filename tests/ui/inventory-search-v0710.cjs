/* Actual inventory/auth modules with disposable PHP fixtures and jsdom.
 * These contracts preserve connected input nodes; native mobile keyboards are not simulated.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {openApp,settle}=require('./frontend-contracts-v070.cjs');
const root=path.resolve(__dirname,'../..'),checks=[];
const copy=value=>JSON.parse(JSON.stringify(value));
const searchSelector='[data-inv-filter="search"]';
async function test(name,run){try{await run();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.error('FAIL '+name+': '+error.message);}}
async function withInventory(role,run){
    const a=await openApp(role);
    try{
        const data=a.routes[role]['/api/inventory'],base=copy(data.items[0]);
        data.items=[
            {...base,id:501,name:'Sample — Raw chicken wings',unit:'gram'},
            {...base,id:502,name:'Sample — Fresh milk',unit:'millilitre'},
            {...base,id:503,name:'Sample — Plastic cups 16 oz',unit:'piece'},
            {...base,id:504,name:'奶茶 powder',unit:'gram'},
            ...Array.from({length:39},(_,i)=>({...base,id:510+i,name:'Cafe ingredient '+String(i+1).padStart(2,'0'),unit:'gram'})),
            {...base,id:600,name:'Sample — Archived syrup',status:'inactive',unit:'millilitre'}
        ];
        await a.nav('inventory');await run(a);
        assert.deepEqual(a.errors,[]);
    }finally{a.close();}
}
function type(a,input,value,start=value.length,end=start,options={}){
    input.value=value;input.setSelectionRange(start,end,options.direction||'none');
    input.dispatchEvent(new a.w.InputEvent('input',{bubbles:true,inputType:options.inputType||'insertText',data:options.data??null,isComposing:!!options.composing}));
}
function retained(a,input,start=input.selectionStart,end=input.selectionEnd){
    assert(input.isConnected,'Search input was detached from the document');
    assert(a.q(searchSelector)===input,'Search input was replaced instead of preserving the typing control');
    assert(a.document.activeElement===input,'Search lost focus');
    assert.equal(input.selectionStart,start);assert.equal(input.selectionEnd,end);
}
function rows(a){return [...a.document.querySelectorAll('#inv-panel tbody tr')].map(row=>row.textContent);}

(async()=>{
    for(const role of ['owner','inventory','inventory_viewer']){
        await test(role+': continuous typing keeps the same connected search input and filters on every letter',()=>withInventory(role,async a=>{
            const input=a.q(searchSelector);input.focus();const calls=a.calls.length;
            for(const value of ['S','Sa','Sam','Samp','Sampl','Sample']){type(a,input,value);retained(a,input,value.length);}
            assert.equal(rows(a).length,3);assert(rows(a).every(row=>row.includes('Sample —')));
            assert.equal(a.calls.length,calls,'Local stock search sent network requests');
            if(role==='inventory_viewer')assert(!a.document.querySelector('[data-inv=receive],[data-inv=use],[data-inv=count]'));
        }));
    }
    await test('Editing, backward selection, pasting and deletion keep caret/selection and immediate results',()=>withInventory('owner',async a=>{
        const input=a.q(searchSelector);input.focus();type(a,input,'Sample milk',7,11,{direction:'backward'});retained(a,input,7,11);assert.equal(input.selectionDirection,'backward');
        type(a,input,'Fresh milk',5,5,{inputType:'insertFromPaste'});retained(a,input,5);assert.equal(rows(a).length,1);assert.match(rows(a)[0],/Fresh milk/);
        type(a,input,'Fresh mil',9,9,{inputType:'deleteContentBackward'});retained(a,input,9);assert.equal(rows(a).length,1);
        type(a,input,'no matching item');retained(a,input);assert.match(a.q('#inv-panel').textContent,/No items match your search/);
        type(a,input,'');retained(a,input,0);assert.equal(rows(a).length,20);assert(!a.document.querySelector('[data-inv=clear-search]'));
    }));
    await test('Search returns stock pagination to page one without replacing its toolbar',()=>withInventory('owner',async a=>{
        await a.click('[data-inv=next][data-id=stock]');assert.match(a.q('.inv-pager').textContent,/21–40 of 43/);
        const input=a.q(searchSelector),toolbar=input.closest('.inv-toolbar');input.focus();type(a,input,'Sample');retained(a,input);
        assert(input.closest('.inv-toolbar')===toolbar);assert.match(a.q('.inv-pager').textContent,/1–3 of 3/);assert(a.q('[data-inv=prev][data-id=stock]').disabled);
    }));
    await test('Native search clear and explicit Clear search keep a usable focused input',()=>withInventory('owner',async a=>{
        const input=a.q(searchSelector);input.focus();type(a,input,'Sample');
        input.value='';input.dispatchEvent(new a.w.Event('search',{bubbles:true}));retained(a,input,0);assert.equal(rows(a).length,20);
        const archived=a.q('[data-inv-filter=archived]');archived.checked=true;archived.dispatchEvent(new a.w.Event('change',{bubbles:true}));
        input.focus();type(a,input,'Sample');retained(a,input);assert.equal(rows(a).length,4);
        const clear=a.q('[data-inv=clear-search]');clear.focus();clear.click();await settle();
        retained(a,input,0);assert.equal(input.value,'');assert.equal(a.q('[data-inv-filter=archived]').checked,false);assert.equal(rows(a).length,20);
    }));
    await test('IME composition and final composition text retain the actual editable control',()=>withInventory('owner',async a=>{
        const input=a.q(searchSelector);input.focus();input.dispatchEvent(new a.w.CompositionEvent('compositionstart',{bubbles:true,data:''}));
        type(a,input,'奶',1,1,{inputType:'insertCompositionText',composing:true});retained(a,input,1);
        type(a,input,'奶茶',2,2,{inputType:'insertCompositionText',composing:true});retained(a,input,2);
        input.dispatchEvent(new a.w.CompositionEvent('compositionend',{bubbles:true,data:'奶茶'}));retained(a,input,2);assert.equal(rows(a).length,1);assert.match(rows(a)[0],/奶茶 powder/);
    }));
    await test('Completing an inventory refresh preserves typing and does not restore focus to the old Refresh action',()=>withInventory('owner',async a=>{
        const input=a.q(searchSelector),fetch=a.w.fetch;let release;
        a.w.fetch=async(url,init={})=>new URL(url,'https://fixture.test').pathname==='/api/inventory'?new Promise(resolve=>{release=async()=>resolve(await fetch(url,init));}):fetch(url,init);
        const refresh=a.q('.inv-toolbar [data-inv=refresh]');refresh.focus();refresh.click();await settle();assert(release,'Refresh did not request inventory');
        input.focus();type(a,input,'Sample');retained(a,input);type(a,input,'milk',2,2);retained(a,input,2);
        await release();await settle();retained(a,input,2);assert.equal(input.value,'milk');assert.equal(rows(a).length,1);assert.match(rows(a)[0],/Fresh milk/);
    }));
    await test('Failed refresh preserves current search and focus chosen outside the inventory controls',()=>withInventory('owner',async a=>{
        const input=a.q(searchSelector);input.focus();type(a,input,'Sample');
        const fetch=a.w.fetch;let release;
        a.w.fetch=async(url,init={})=>new URL(url,'https://fixture.test').pathname==='/api/inventory'?new Promise(resolve=>{release=()=>resolve({status:503,json:async()=>({ok:false,error:{code:'SYNTHETIC_FAILURE',message:'Temporary fixture outage.'}})});}):fetch(url,init);
        const refresh=a.q('.inv-toolbar [data-inv=refresh]');refresh.focus();refresh.click();await settle();
        const external=a.document.createElement('input');external.id='external-focus';a.document.body.append(external);external.focus();
        release();await settle();assert(a.document.activeElement===external,'Refresh stole the newer user focus choice');assert(a.q(searchSelector)===input);assert.equal(input.value,'Sample');assert.match(a.q('.inv-load-error').textContent,/Temporary fixture outage/);assert.equal(rows(a).length,3);
    }));
    await test('Foreign input events cannot change the inventory query after navigation, and remount has one active listener',()=>withInventory('owner',async a=>{
        let input=a.q(searchSelector);input.focus();type(a,input,'Sample');await a.nav('account');
        const foreign=a.document.createElement('input');foreign.dataset.invFilter='search';a.document.body.append(foreign);foreign.value='foreign';foreign.dispatchEvent(new a.w.Event('input',{bubbles:true}));
        await a.nav('inventory');input=a.q(searchSelector);assert.equal(input.value,'Sample','An unrelated page changed the saved inventory search');
        await a.nav('account');await a.nav('inventory');input=a.q(searchSelector);input.focus();
        const result=a.q('[data-inv-stock-results]'),changes=[];const observer=new a.w.MutationObserver(records=>changes.push(...records));observer.observe(result,{childList:true});
        type(a,input,'milk');await settle();retained(a,input);assert.equal(changes.length,1,'Duplicate listeners rendered one search more than once');observer.disconnect();
    }));
    await test('An owner automatic-sample warning is shown after successful login without blocking the workspace',async()=>{
        const a=await openApp(null,{loginRole:'owner'});try{
            const fetch=a.w.fetch;a.w.fetch=async(url,init={})=>{const response=await fetch(url,init);if(String(url)!=='/api/auth/login')return response;const body=await response.json();body.data.classroom_inventory={status:'pending',message:'Signed in. Classroom inventory could not be prepared. Sign out and sign in again to retry.'};return {status:response.status,json:async()=>body};};
            a.fill('[name=username]','owner1');a.fill('[name=password]','Synthetic-42');await a.submit('form.aa-form');assert.equal(a.q('#content h1').textContent,'Overview');assert.match(a.q('#toast').textContent,/Classroom inventory could not be prepared/);assert.deepEqual(a.errors,[]);
        }finally{a.close();}
    });
    await test('Successful automatic sample readiness does not add a login notification',async()=>{
        const a=await openApp(null,{loginRole:'owner'});try{
            const fetch=a.w.fetch;a.w.fetch=async(url,init={})=>{const response=await fetch(url,init);if(String(url)!=='/api/auth/login')return response;const body=await response.json();body.data.classroom_inventory={status:'ready',message:'Samples already ready.'};return {status:response.status,json:async()=>body};};
            a.fill('[name=username]','owner1');a.fill('[name=password]','Synthetic-42');await a.submit('form.aa-form');assert.equal(a.q('#content h1').textContent,'Overview');assert(!a.q('#toast').textContent.includes('Samples already ready'));assert.deepEqual(a.errors,[]);
        }finally{a.close();}
    });
    await test('A non-owner login never displays the owner automatic-setup warning',async()=>{
        const a=await openApp(null,{loginRole:'cashier'});try{
            const fetch=a.w.fetch;a.w.fetch=async(url,init={})=>{const response=await fetch(url,init);if(String(url)!=='/api/auth/login')return response;const body=await response.json();body.data.classroom_inventory={status:'pending',message:'Owner-only classroom fixture warning.'};return {status:response.status,json:async()=>body};};
            a.fill('[name=username]','cashier');a.fill('[name=password]','Synthetic-42');await a.submit('form.aa-form');assert.equal(a.q('#content h1').textContent,'Overview');assert(!a.q('#toast').textContent.includes('Owner-only'));assert.deepEqual(a.errors,[]);
        }finally{a.close();}
    });
    const sources={};for(const file of ['public/assets/inventory-v064.js','public/assets/auth-v064.js','public/assets/app.js','tests/ui/inventory-search-v0710.cjs'])sources[file]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex');
    const output=process.env.ECIPOMS_SEARCH_DOM_OUTPUT||path.join(root,'docs/qa/v0.7.10/inventory-search-results.json');
    const result={generated_at:new Date().toISOString(),passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,scope:'Actual frontend modules with jsdom and synthetic HTTP. Checks connected search control identity, selection, composition, async focus and login result handling. No native browser keyboard/device layout or real login assertion.',sources,checks};
    fs.mkdirSync(path.dirname(output),{recursive:true});fs.writeFileSync(output,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed,output}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
