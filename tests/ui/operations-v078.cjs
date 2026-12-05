/* Real application modules with synthetic HTTP, disposable PHP fixtures and jsdom.
 * This checks behavior and visible text, not browser layout or a live QR payment.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const {pathToFileURL}=require('node:url');
const {openApp,settle}=require('./frontend-contracts-v070.cjs');
const root=path.resolve(__dirname,'../..'),checks=[];
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.error('FAIL '+name+': '+error.message);}}
const temporaryFailure=()=>({status:503,json:async()=>({ok:false,error:{code:'SYNTHETIC_REFRESH_FAILURE',message:'Latest settings temporarily unavailable.'}})});
async function savedQrRefresh(mode){
    const a=await openApp('owner');
    try{
        a.setQr({configured:true,recipient_name:'Synthetic original payee',version:4,image_data_url:'data:image/png;base64,SYNTHETIC'});
        await a.nav('paymentSettings');
        const fetch=a.w.fetch;let committed=false,failRefresh=true,writes=0;
        a.w.fetch=async(url,init={})=>{
            if(String(url)==='/api/payment-qr'){
                if(init.body){writes++;const result=await fetch(url,init);committed=true;return result;}
                if(committed&&failRefresh)return temporaryFailure();
            }
            return fetch(url,init);
        };
        if(mode==='save'){a.fill('#qr-recipient','Synthetic updated payee');await a.submit('#payment-qr-form');}
        else{await a.click('[data-qr-action=remove]');await a.click('[data-qr-action=confirm-remove]');}
        assert.equal(writes,1);
        assert.match(a.q('#payment-qr-form .form-error').textContent,/changes were saved/i);
        assert(a.q('#payment-qr-form [type=submit]').disabled,'Committed action leaves its stale form editable');
        assert(!a.document.querySelector('#qr-preview-image img'),'Old receiving QR remains scannable after its saved value changed');
        assert(a.q('#qr-preview-expand').hidden);
        assert(!a.q('[data-qr-action=reload]').disabled);
        await a.submit('#payment-qr-form');assert.equal(writes,1,'Submitting a committed stale form posts another mutation');
        failRefresh=false;await a.click('[data-qr-action=reload]');await settle();
        assert.equal(writes,1,'Refreshing a committed QR posts a duplicate mutation');
        assert(!a.q('#payment-qr-form [type=submit]').disabled);
        if(mode==='save'){assert.equal(a.q('#qr-recipient').value,'Synthetic updated payee');assert(a.q('#qr-preview-image img'));}
        else{assert(!a.document.querySelector('#qr-preview-image img'));assert.match(a.q('.payment-qr-placeholder').textContent,/No QR uploaded/);assert(!a.document.querySelector('[data-qr-action=remove]'));}
        assert.deepEqual(a.errors,[]);
    }finally{a.close();}
}
(async()=>{
    await test('Reports staff selector displays Business Owner and preserves the non-owner administrator label',async()=>{
        const a=await openApp('owner');try{
            await a.nav('reports');
            const options=a.routes.owner['/api/reports/options'].employees;
            const owner=options.find(s=>s.full_name==='Owner1 Test'),administrator=options.find(s=>s.full_name==='Admin Test');
            assert(owner&&administrator);
            assert.match(a.q('[name=employee_id] option[value="'+owner.id+'"]').textContent,/· Business Owner$/);
            assert.match(a.q('[name=employee_id] option[value="'+administrator.id+'"]').textContent,/· System Administrator$/);
            assert.deepEqual(a.errors,[]);
        }finally{a.close();}
    });
    await test('A committed QR save survives a failed preview refresh without stale resubmission',()=>savedQrRefresh('save'));
    await test('A committed QR removal hides the obsolete receiving image and retries only its read',()=>savedQrRefresh('remove'));
    await test('Card payment labels are consistent while report CSV preserves the stored method',async()=>{
        const {reportValue,buildReportCsv}=await import(pathToFileURL(path.join(root,'public/assets/reports-v064.js')).href);
        const ctx={money:n=>'PHP '+(Number(n)/100).toFixed(2),stock:n=>String(Number(n)/10000)};
        assert.equal(reportValue('card',{key:'method'},ctx),'Card');
        assert.equal(reportValue('card',{key:'method'},ctx,true),'card');
        const csv=buildReportCsv({type:'transactions',columns:[{key:'method',label:'Method'}],rows:[{method:'card'}],sections:[]},ctx);
        assert(csv.includes('"card"'));assert(!csv.includes('"Card"'));
    });
    const sha256={};for(const file of ['public/assets/payment-qr-v064.js','public/assets/reports-v064.js','tests/ui/operations-v078.cjs'])sha256[file]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex');
    const output=process.env.ECIPOMS_OPERATIONS_DOM_OUTPUT||path.join(root,'docs/qa/v0.7.8/operations-dom-results.json');
    const result={generated_at:new Date().toISOString(),passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,scope:'Actual application modules in jsdom with synthetic HTTP. No rendered-browser layout or live payment assertion.',sha256,checks};
    fs.mkdirSync(path.dirname(output),{recursive:true});fs.writeFileSync(output,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({passed:result.passed,failed:result.failed,output}));process.exitCode=result.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
