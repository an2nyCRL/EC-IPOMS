/* Execute the shipped connection-dialog action and escape helper in a Node VM.
 * API/dialog are test adapters; this is not a browser rendering or network test. */
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=path.resolve(__dirname,'..'),source=fs.readFileSync(path.join(root,'public/assets/app.js'),'utf8');
const escapeCode=source.slice(source.indexOf('const esc ='),source.indexOf('const money ='));
const start=source.indexOf("actions['deployment-access']=async()=>{");
const end=source.indexOf('\n};',start)+3;
if(start<0||end<3||!escapeCode.trim())throw new Error('Shipped action could not be found.');
const actionCode=source.slice(start,end),results=[];
async function run(data){
    const calls=[],dialogs=[];
    const context=vm.createContext({actions:{},api:async(...args)=>{calls.push(args);return data;},dialog:(...args)=>dialogs.push(args)});
    new vm.Script(escapeCode+'\n'+actionCode).runInContext(context);
    await context.actions['deployment-access']();
    if(dialogs.length!==1)throw new Error('Expected one connection dialog.');
    return {calls,title:dialogs[0][0],html:dialogs[0][1],label:dialogs[0][3]};
}
function need(x){if(!x)throw new Error('Assertion failed.');}
async function check(name,fn){try{await fn();results.push({name,pass:true});}catch(e){results.push({name,pass:false,error:e.message});}}
const base={lan_configured:true,remote_configured:true,url:'https://fixture.test-tailnet.ts.net',steps:['Keep the shared host running.','Use an individual account.'],startup:'Open /control for POS service controls.',qr_data_uri:null};
(async()=>{
    await check('remote dialog shows shared internet access without LAN certificate instructions',async()=>{const r=await run(base);need(r.title==='Open Eclissi POS on another device'&&r.html.includes('from another home, phone or laptop')&&!r.html.includes('same café network')&&!r.html.includes('certificate first'));});
    await check('LAN dialog retains network and local certificate instructions',async()=>{const r=await run({...base,remote_configured:false});need(r.html.includes('same café network')&&r.html.includes('certificate first')&&!r.html.includes('from another home'));});
    await check('local-only dialog explains host configuration',async()=>{const r=await run({...base,remote_configured:false,lan_configured:false});need(r.html.includes('still local-only')&&r.html.includes('configure-lan'));});
    await check('dialog fetches settings read-only and does not claim a connection test',async()=>{const r=await run(base);need(r.calls.length===1&&r.calls[0].length===1&&r.calls[0][0]==='/deployment/access'&&r.label==='Close'&&r.html.includes('does not prove that another device can reach'));});
    await check('configured URL, steps and startup content are escaped by the real source helper',async()=>{const r=await run({...base,url:'https://example.test/<script>',steps:['<img src=x onerror=alert(1)>'],startup:'<script>alert(1)</script>'});need(!r.html.includes('<script>')&&!r.html.includes('<img src=x')&&r.html.includes('&lt;script&gt;')&&r.html.includes('&lt;img src=x'));});
    await check('configured QR remains available with its accessible label',async()=>{const r=await run({...base,qr_data_uri:'data:image/svg+xml;base64,fixture'});need(r.html.includes('alt="QR code for the configured café POS address"')&&r.html.includes('data:image/svg+xml;base64,fixture'));});
    const report={suite:'Remote connection dialog action',runtime:process.version,scope:'Actual shipped action and escape helper in Node VM with synthetic API and captured dialog adapters. No browser layout, live endpoint, QR camera or device.',passed:results.filter(x=>x.pass).length,failed:results.filter(x=>!x.pass).length,cases:results};
    process.stdout.write(JSON.stringify(report,null,2)+'\n');process.exitCode=report.failed?1:0;
})().catch(error=>{process.stderr.write(error.stack+'\n');process.exitCode=1;});
