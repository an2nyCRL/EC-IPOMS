/* Real Chromium layout audit of the captured synthetic application DOM.
 *
 * This is deliberately separate from jsdom and document-renderer evidence.
 * It requires a normal Playwright installation and installed Chromium:
 *   npm install --no-save playwright
 *   npx playwright install chromium
 *   node tests/ui/browser-design-v077.cjs <snapshot-directory> <output-directory>
 *
 * Optional: ECIPOMS_BROWSER_MODULES=/path/to/node_modules,
 * ECIPOMS_BROWSER_EXECUTABLE=/path/to/chromium, ECIPOMS_QA_VIEWS=name,name.
 * No live app, account, mail service, payment service or public URL is used.
 * Captured application scripts are absent: this checks CSS layout and native
 * disclosure semantics only, not application event handling or server flows.
 */
const fs=require('node:fs');
const path=require('node:path');
const http=require('node:http');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');

const base=path.resolve(__dirname,'../..');
const snapshots=path.resolve(process.argv[2]||path.join(base,'docs/qa/v0.7.7/snapshots'));
const output=path.resolve(process.argv[3]||path.join(base,'docs/qa/v0.7.7/browser-layout'));
const selected=new Set((process.env.ECIPOMS_QA_VIEWS||'').split(',').filter(Boolean));
const hash=value=>crypto.createHash('sha256').update(value).digest('hex');
fs.mkdirSync(output,{recursive:true});
const result={status:'NOT_RUN',generated_at:new Date().toISOString(),scope:'Native Chromium CSS layout of synthetic static DOM; not live application interaction, mail, authentication or payment verification.',source_sha256:{},checks:[],limitations:['Snapshot controls do not contain application event handlers.','An open dialog attribute does not reproduce showModal top-layer or backdrop behavior.','Keyboard/focus restoration, scrolling while dialogs are modal, live validation, and authorized server actions need a live local application test.']};
const save=()=>fs.writeFileSync(path.join(output,'manifest.json'),JSON.stringify(result,null,2)+'\n');

let browser,server;
(async()=>{
    const manifest=JSON.parse(fs.readFileSync(path.join(snapshots,'manifest.json'),'utf8'));
    result.source_sha256=manifest.source_sha256;
    const entries=manifest.snapshots.filter(item=>!selected.size||selected.has(path.basename(item.file,'.html')));
    const bodies=new Map(entries.map(item=>{
        assert.equal(path.basename(item.file),item.file,'Snapshot filename must be local');
        const bytes=fs.readFileSync(path.join(snapshots,item.file));
        assert.equal(hash(bytes),item.sha256,'Snapshot hash changed: '+item.file);
        return ['/'+item.file,bytes];
    }));
    const {chromium}=require(process.env.ECIPOMS_BROWSER_MODULES?path.join(process.env.ECIPOMS_BROWSER_MODULES,'playwright'):'playwright');
    browser=await chromium.launch({headless:true,...(process.env.ECIPOMS_BROWSER_EXECUTABLE?{executablePath:process.env.ECIPOMS_BROWSER_EXECUTABLE}:{})});
    server=http.createServer((request,response)=>{
        const bytes=bodies.get(new URL(request.url,'http://localhost').pathname);
        response.writeHead(bytes?200:404,{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'});
        response.end(bytes||'Not found');
    });
    await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(0,'127.0.0.1',resolve);});
    const origin='http://127.0.0.1:'+server.address().port;
    for(const width of [1440,900,390]){
        const context=await browser.newContext({viewport:{width,height:width===1440?900:844},deviceScaleFactor:1,hasTouch:width<=900});
        await context.route('**/*',route=>{
            const url=new URL(route.request().url());
            return url.origin===origin||url.protocol==='data:'?route.continue():route.abort('blockedbyclient');
        });
        const page=await context.newPage();
        for(const entry of entries){
            const name=path.basename(entry.file,'.html'),errors=[];
            const onError=error=>errors.push(error.message);page.on('pageerror',onError);
            await page.goto(origin+'/'+entry.file,{waitUntil:'load'});
            await page.evaluate(()=>document.fonts.ready);
            const audit=await page.evaluate(()=>{
                const visible=el=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);return r.width>0&&r.height>0&&s.visibility!=='hidden'&&s.display!=='none'&&!el.closest('[hidden]');};
                const describe=el=>({tag:el.tagName.toLowerCase(),id:el.id||undefined,class:typeof el.className==='string'?el.className:undefined,label:(el.getAttribute('aria-label')||el.textContent||el.getAttribute('name')||'').trim().slice(0,120)});
                const rect=el=>{const r=el.getBoundingClientRect();return {x:Math.round(r.x),y:Math.round(r.y),width:Math.round(r.width),height:Math.round(r.height)};};
                const scrollContainer=el=>{for(let p=el.parentElement;p&&p!==document.body;p=p.parentElement){const s=getComputedStyle(p);if(['auto','scroll'].includes(s.overflowX)&&p.scrollWidth>p.clientWidth+1)return p;}return null;};
                const controls=[...document.querySelectorAll('button,input:not([type=hidden]),select,textarea,a[href],summary')].filter(visible);
                const clipped=controls.filter(el=>{const r=el.getBoundingClientRect();return !scrollContainer(el)&&(r.left < -1||r.right > innerWidth+1);}).map(el=>({...describe(el),...rect(el)}));
                const unlabeled=controls.filter(el=>{
                    if(el.matches('input,select,textarea'))return !el.labels?.length&&!el.getAttribute('aria-label')&&!el.getAttribute('aria-labelledby');
                    return !(el.getAttribute('aria-label')||el.getAttribute('title')||el.textContent||'').trim();
                }).map(describe);
                const shortTargets=controls.filter(el=>el.matches('button,summary')&&el.getBoundingClientRect().height<32).map(el=>({...describe(el),...rect(el)}));
                const ids=new Map();document.querySelectorAll('[id]').forEach(el=>ids.set(el.id,(ids.get(el.id)||0)+1));
                return {viewport:{width:innerWidth,height:innerHeight},document_width:document.documentElement.scrollWidth,horizontal_page_overflow:document.documentElement.scrollWidth>innerWidth+1,clipped_controls:clipped,unlabeled_controls:unlabeled,small_target_warnings:shortTargets,duplicate_ids:[...ids].filter(([,n])=>n>1).map(([id,count])=>({id,count})),visible_controls:controls.length};
            });
            let disclosure=null;
            const details=page.locator('details.aa-contact-details').first();
            if(await details.count()&&await details.locator('summary').isVisible()){
                const previous=await details.evaluate(el=>el.open);
                await details.locator('summary').click();
                disclosure={toggled:await details.evaluate(el=>el.open)!==previous};
                await details.evaluate((el,value)=>{el.open=value;},previous);
            }
            const png=name+'-'+width+'.png';await page.screenshot({path:path.join(output,png),fullPage:true});
            const failed=audit.horizontal_page_overflow||audit.clipped_controls.length||audit.unlabeled_controls.length||audit.duplicate_ids.length||errors.length||disclosure?.toggled===false;
            result.checks.push({name,width,status:failed?'REVIEW_REQUIRED':'PASS',screenshot:png,snapshot_sha256:entry.sha256,...audit,private_contact_disclosure:disclosure,page_errors:errors});
            page.off('pageerror',onError);
            console.log((failed?'REVIEW ':'PASS ')+name+' '+width);
        }
        await context.close();
    }
    result.status=result.checks.some(item=>item.status!=='PASS')?'REVIEW_REQUIRED':'PASS';
    result.browser_version=browser.version();save();
    if(result.status!=='PASS')process.exitCode=1;
})().catch(error=>{result.status=result.checks.length?'INCOMPLETE':'NOT_RUN';result.error=error.message;save();console.error(error.message);process.exitCode=1;}).finally(async()=>{await browser?.close();if(server)await new Promise(resolve=>server.close(resolve));});
