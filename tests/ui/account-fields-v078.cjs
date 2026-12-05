/* Actual auth ES module via the shared v078 synthetic DOM harness. */
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {harness}=require('./password-policy-v078.cjs');
const base=path.resolve(__dirname,'../..'),checks=[];
const posts=(h,route)=>h.calls.filter(call=>call.route===route&&call.body!==undefined);
const problem=(message,code)=>Object.assign(new Error(message),{code});
async function test(name,fn){try{await fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message,stack:error.stack.split('\n').slice(0,5)});console.log('FAIL '+name+': '+error.message);}}
async function identity(h,flow){
    await h.mount();
    if(flow==='employee'||flow==='first_owner'){await h.click('[data-aa-action='+(flow==='employee'?'register':'owner')+']');h.fill('[name=username]','syntheticperson');h.fill('[name=email]','synthetic@example.invalid');}
    if(flow==='invited_owner')h.password('k9T!x7');
}
(async()=>{
    for(const flow of ['employee','first_owner','invited_owner'])await test(flow+': identity limits count normalized Unicode and reject overlong names before a request',async()=>{
        const h=await harness(flow==='invited_owner'?'owner_invite':'login');try{
            await identity(h,flow);const input=h.q('[name=full_name]'),route=flow==='invited_owner'?'/auth/link-complete':'/auth/register';
            assert.equal(input.dataset.aaTextMax,'100');assert(!input.hasAttribute('maxlength'),'UTF-16 maxlength must not truncate valid Unicode names.');
            h.fill('[name=full_name]','é'.repeat(101));await h.submit();assert.equal(posts(h,route).length,0);assert(h.q('[data-aa-error=full_name]').textContent.includes('100'));assert.equal(h.document.activeElement,input);
            h.fill('[name=full_name]','\u00A0'+'e\u0301'.repeat(100)+'\u3000');await h.submit();assert.equal(posts(h,route).length,1);assert.equal(posts(h,route)[0].body.full_name,'é'.repeat(100));
        }finally{h.close();}
    });
    await test('Profile optional details submit trimmed phones, Unicode names and normalized relationships',async()=>{
        const h=await harness('profile');try{
            await h.mount();const values={full_name:'🍗'.repeat(100),emergency_name:'\u00A0'+'e\u0301'.repeat(100)+'\u3000',emergency_relationship:'親'.repeat(60),phone:'\u00A009175550000\u00A0',emergency_phone:' +63 917 555 0001\u00A0'};
            for(const [name,value]of Object.entries(values))h.fill('[data-aa-profile] [name='+name+']',value);
            await h.submit('[data-aa-profile] form');assert.equal(posts(h,'/account/profile').length,1);
            const body=posts(h,'/account/profile')[0].body;assert.equal(body.full_name,'🍗'.repeat(100));assert.equal(body.emergency_name,'é'.repeat(100));assert.equal(body.emergency_relationship,'親'.repeat(60));assert.equal(body.phone,'09175550000');assert.equal(body.emergency_phone,'+63 917 555 0001');
        }finally{h.close();}
    });
    await test('Each overlong profile field reports an inline error without submitting or truncating the draft',async()=>{
        for(const [name,value,maximum]of [['full_name','é'.repeat(101),100],['emergency_name','🍗'.repeat(101),100],['emergency_relationship','親'.repeat(61),60],['phone','09175550000'+'-'.repeat(20),30],['emergency_phone','09175550000'+'-'.repeat(20),30]]){
            const h=await harness('profile');try{
                await h.mount();const field=h.fill('[data-aa-profile] [name='+name+']',value);await h.submit('[data-aa-profile] form');
                assert.equal(posts(h,'/account/profile').length,0);assert.equal(h.q('[data-aa-profile] [data-aa-error='+name+']').textContent,'Use a valid value of '+maximum+' characters or fewer.');assert.equal(field.value,value);assert.equal(h.document.activeElement,field);
            }finally{h.close();}
        }
    });
    await test('Blank optional Unicode contacts stay optional; a blank name and invalid control text remain rejected',async()=>{
        const h=await harness('profile');try{
            await h.mount();for(const name of ['phone','emergency_name','emergency_relationship','emergency_phone'])h.fill('[data-aa-profile] [name='+name+']','\u00A0\u3000\uFEFF');
            h.fill('[data-aa-profile] [name=full_name]','\u00A0\u3000');await h.submit('[data-aa-profile] form');assert.equal(posts(h,'/account/profile').length,0);assert.equal(h.q('[data-aa-error=full_name]').textContent,'Enter your full name.');
            h.fill('[data-aa-profile] [name=full_name]','Synthetic\u0001person');await h.submit('[data-aa-profile] form');assert.equal(posts(h,'/account/profile').length,0);assert(h.q('[data-aa-error=full_name]').textContent.includes('100'));
            h.fill('[data-aa-profile] [name=full_name]','Synthetic Person');await h.submit('[data-aa-profile] form');const body=posts(h,'/account/profile')[0].body;for(const name of ['phone','emergency_name','emergency_relationship','emergency_phone'])assert.equal(body[name],'');
        }finally{h.close();}
    });
    await test('Owner-action reasons accept 255 Unicode characters and block 256 without losing acknowledgment',async()=>{
        const roles=[{value:'cashier',label:'Cashier'}],owners={current_staff_id:1,active_owner_count:1,roles,items:[{id:1,full_name:'Synthetic Owner',username:'owner',email:'owner@example.invalid',role:'owner',profile_label:'Business Owner',is_owner:1,status:'active',usable:true,can_demote:false,can_deactivate:false}],invitations:[]};
        const h=await harness('login',{respond:({route})=>route==='/staff/access'?{users:[],roles}:route==='/owners'?owners:route==='/owners/invite'?{message:'Synthetic invitation saved.'}:undefined});
        try{
            await h.exports.mountStaff({root:h.root,api:h.api});await h.click('[data-aa-access-view=owners]');await h.click('[data-aa-owner-invite] > summary');
            h.fill('[data-aa-owner-invite] [name=email]','invited@example.invalid');h.check('[data-aa-owner-invite] [name=acknowledged]');h.fill('[data-aa-owner-invite] [name=reason]','親'.repeat(256));await h.submit('[data-aa-owner-invite] form');
            assert.equal(posts(h,'/owners/invite').length,0);assert(h.q('[data-aa-owner-invite] [data-aa-error=reason]').textContent.includes('255'));assert(h.q('[data-aa-owner-invite] [name=acknowledged]').checked);
            h.fill('[data-aa-owner-invite] [name=reason]','\u3000'+'親'.repeat(255)+'\u00A0');await h.submit('[data-aa-owner-invite] form');assert.equal(posts(h,'/owners/invite').length,1);assert.equal(posts(h,'/owners/invite')[0].body.reason,'親'.repeat(255));
        }finally{h.close();}
    });
    await test('An expired registration link retains escaped identity details and clears password fields before requesting another link',async()=>{
        const h=await harness('staff_signup',{respond:({route})=>route==='/auth/link-complete'?Promise.reject(problem('This link expired.','INVALID_LINK')):undefined});
        try{
            const name='Synthetic <img src=x onerror=alert(1)> é';h.data.link.full_name=name;
            await h.mount();h.password('k9T!x7');await h.submit();assert.equal(h.q('[name=full_name]').value,name);assert(!h.root.querySelector('img'));assert(!h.root.querySelector('[name=password],[name=confirmation]'));
            await h.submit();assert.equal(posts(h,'/auth/register').length,1);const body=posts(h,'/auth/register')[0].body;assert.equal(body.full_name,name);for(const secret of ['password','confirmation','token','account_link'])assert(!Object.hasOwn(body,secret));
        }finally{h.close();}
    });
    const file=path.join(base,'public/assets/auth-v064.js');const report={suite:'v0.7.8 account field UI parity',passed:checks.filter(check=>check.pass).length,failed:checks.filter(check=>!check.pass).length,scope:'Actual account module in jsdom using synthetic API responses. Tests normalized text limits, optional contacts, owner reasons and expired-link drafts. No native browser, live account, real email, stored password or production-authentication claim.',sources:{'public/assets/auth-v064.js':crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex')},checks};
    const directory=path.join(base,'docs/qa/v0.7.8');fs.mkdirSync(directory,{recursive:true});fs.writeFileSync(path.join(directory,'account-fields-ui-results.json'),JSON.stringify(report,null,2)+'\n');console.log(JSON.stringify({passed:report.passed,failed:report.failed}));process.exitCode=report.failed?1:0;
})().catch(error=>{console.error(error);process.exitCode=1;});
