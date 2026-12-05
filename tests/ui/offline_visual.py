from pathlib import Path
import json, os, sys
from playwright.sync_api import sync_playwright
R=Path(__file__).resolve().parents[2]; T=Path(os.environ['ECIPOMS_UI_DATA']); D=json.loads((T/'ui-fixtures.json').read_text())
js=(R/'public/assets/app.js').read_text(); css=(R/'public/assets/app.css').read_text(); results=[]
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE') or None,headless=True,args=['--no-sandbox'] if os.environ.get('ECIPOMS_UI_NO_SANDBOX')=='1' else [])
 for width,height in [(1440,1000),(390,844)]:
  page=b.new_page(viewport={'width':width,'height':height}); errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  page.set_content('<!doctype html><html><head><meta charset="utf-8"></head><body><div id="app"></div><div id="toast" role="status"></div><dialog id="modal"></dialog></body></html>')
  page.add_style_tag(content=css)
  page.evaluate('''data=>{for(const [k,v] of Object.entries(data)){if(k.endsWith('/state')){v.server_time=new Date().toISOString();v.session={idle_until:new Date(Date.now()+900000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};}}window.fixture=data;window.testRole='cashier';window.fetch=async(url,options)=>{let key=String(url).replace('/api','');let data=window.fixture[(window.testRole==='cashier'?'':window.testRole)+key]??window.fixture[key]??window.fixture[(window.testRole==='cashier'?'':window.testRole)+key.split('?')[0]]??window.fixture[key.split('?')[0]]; if(data===undefined){if(key==='/account')data={user:window.fixture['/state'].user,sessions:[],factors:[]};else if(key==='/days')data=[];else if(key==='/security')data={audit:[],mail:[],state:{audit_sequence:0},holds:[]};else data=[];}return {ok:true,status:200,json:async()=>({ok:true,data})};};}''',D)
  page.add_script_tag(content=js);page.wait_for_timeout(250)
  for role,screens in [('cashier',['dashboard','pos','orders','sessions','kitchen','penalties','account']),('admin',['dashboard','inventory','catalog','users','approvals','adjustments','reports'])]:
   for screen in screens:
    page.evaluate('''async ({role,screen})=>{window.testRole=role;state=window.fixture[role==='cashier'?'/state':'admin/state'];page=screen;await renderPage();}''',{'role':role,'screen':screen})
    page.wait_for_timeout(60)
    bad=page.locator('h1').all_text_contents()
    result={'viewport':width,'role':role,'screen':screen,'errors':list(errors),'title':bad,'horizontal_overflow':page.evaluate('document.documentElement.scrollWidth>window.innerWidth')};results.append(result)
    page.screenshot(path=str(T/f'{role}-{screen}-{width}.png'),full_page=True)
  page.evaluate("state={...window.fixture['/state'],user:null,scope:null};authLogin()")
  page.screenshot(path=str(T/f'login-{width}.png'),full_page=True)
  page.close()
 b.close()
(T/'visual-results.json').write_text(json.dumps({'scope':'Offline rendering of actual frontend source with HTTP-response fixtures; not a live browser/server end-to-end test','cases':results},indent=2))
print(json.dumps(results,indent=2))

sys.exit(1 if any(x["errors"] or x["horizontal_overflow"] for x in results) else 0)
