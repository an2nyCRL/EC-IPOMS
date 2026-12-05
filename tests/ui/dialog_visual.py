from pathlib import Path
import json, os, sys
from playwright.sync_api import sync_playwright
R=Path(__file__).resolve().parents[2];T=Path(os.environ['ECIPOMS_UI_DATA']);D=json.loads((T/'ui-fixtures.json').read_text())
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE') or None,headless=True,args=['--no-sandbox'] if os.environ.get('ECIPOMS_UI_NO_SANDBOX')=='1' else []);page=b.new_page(viewport={'width':1366,'height':950});err=[];page.on('pageerror',lambda e:err.append(str(e)))
 page.set_content('<!doctype html><div id="app"></div><div id="toast"></div><dialog id="modal"></dialog>');page.add_style_tag(content=(R/'public/assets/app.css').read_text())
 page.evaluate('''data=>{for(const [k,v] of Object.entries(data)){if(k.endsWith('/state')){v.server_time=new Date().toISOString();v.session={idle_until:new Date(Date.now()+900000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};}}window.fixture=data;window.testRole='cashier';window.fetch=async(url)=>{let key=String(url).replace('/api','');const d=window.fixture[(window.testRole==='cashier'?'':window.testRole)+key]??window.fixture[key]??window.fixture[(window.testRole==='cashier'?'':window.testRole)+key.split('?')[0]]??window.fixture[key.split('?')[0]]??[];return {status:200,json:async()=>({ok:true,data:d})};};}''',D)
 page.add_script_tag(content=(R/'public/assets/app.js').read_text());page.wait_for_timeout(200);res=[]
 tasks=[('receipt',"await receipt(1)"),('order-detail',"await orderDetail(1)"),('cash-checkout',"await checkout(1)"),('discount',"await discountDialog(1)"),('registration',"authRegister()"),('forgot',"authForgot()"),('mfa',"authMfa()"),('enrollment',"await enrollment()"),('email',"flow.challenge_id='Example';emailStep()"),('password',"flow.kind='password_reset';passwordStep()"),('password-change',"passwordChange()"),('email-change',"emailChange()")]
 for name,expr in tasks:
  try:
   page.evaluate("if(modal.open)modal.close();state=window.fixture['/state'];page='orders';shell();")
   page.evaluate('async()=>{'+expr+'}')
   page.wait_for_timeout(30);page.screenshot(path=str(T/f'view-{name}.png'),full_page=True);res.append({'screen':name,'pass':True})
  except Exception as e:res.append({'screen':name,'pass':False,'error':str(e)})
 b.close();out={'scope':'Offline actual JS/CSS using captured server responses; no live browser navigation','screens':res,'uncaught_errors':err};(T/'dialog-results.json').write_text(json.dumps(out,indent=2));print(json.dumps(out,indent=2))

sys.exit(1 if err or any(not x["pass"] for x in res) else 0)
