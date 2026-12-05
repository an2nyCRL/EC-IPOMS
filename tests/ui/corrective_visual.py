"""Corrective client regressions: actual JS/CSS, controlled HTTP responses.
Not a live-browser-to-MySQL or real cryptographic-factor test.
Run after tests/http/run.py with ECIPOMS_UI_DATA pointing at its captured fixtures.
"""
from pathlib import Path
import json, os, sys
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[2]
DATA=Path(os.environ['ECIPOMS_UI_DATA'])
OUT=Path(os.environ.get('ECIPOMS_UI_OUTPUT',str(DATA/'corrective-ui')));OUT.mkdir(parents=True,exist_ok=True)
FIX=json.loads((DATA/'ui-fixtures.json').read_text())
JS=(ROOT/'public/assets/app.js').read_text();CSS=(ROOT/'public/assets/app.css').read_text()
RESULTS=[]
HARNESS=r'''data=>{
  for(const [k,v] of Object.entries(data))if(k.endsWith('/state')){v.server_time=new Date().toISOString();v.session={idle_until:new Date(Date.now()+900000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};}
  window.fixture=data;window.testRole='cashier';window.calls=[];window.handler=null;
  window.respond=(data,status=200,error=null)=>({status,ok:status<400,json:async()=>error?{ok:false,error}:{ok:true,data}});
  window.baseData=path=>{
    const prefix=testRole==='cashier'?'':testRole,base=path.split('?')[0];
    let value=fixture[prefix+path]??fixture[path]??fixture[prefix+base]??fixture[base];
    if(value!==undefined)return structuredClone(value);
    if(base==='/account')return {user:structuredClone(fixture['/state'].user),sessions:{items:[],page:0,page_size:50,total:0,has_more:false},factors:[]};
    if(base==='/days')return {items:[],page:0,page_size:50,total:0,has_more:false,active_day:null};
    if(base==='/security')return {audit:[],mail:[],state:{audit_sequence:0},holds:[]};
    if(base==='/flavors')return structuredClone(fixture['admin/flavors']);
    if(base==='/invoices/qr-render')return {data_uri:'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="20" height="20"%3E%3C/svg%3E'};
    return [];
  };
  window.fetch=async(url,options={})=>{
    const path=String(url).replace('/api','');calls.push({path,method:options.method||'GET',body:options.body?JSON.parse(options.body):null});
    if(window.handler){const result=await handler(path,options);if(result)return result;}
    return respond(baseData(path));
  };
}'''
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE'),headless=True,args=['--no-sandbox'] if os.environ.get('ECIPOMS_UI_NO_SANDBOX')=='1' else [])
 def setup(w=1366,h=900):
  pg=browser.new_page(viewport={'width':w,'height':h});pg.set_default_timeout(5000)
  errors=[];pg.on('pageerror',lambda e:errors.append(str(e)))
  pg.set_content('<!doctype html><html><head><meta charset="utf-8"></head><body><div id="app"></div><div id="toast" role="status"></div><dialog id="modal"></dialog></body></html>')
  pg.add_style_tag(content=CSS);pg.evaluate(HARNESS,FIX);pg.add_script_tag(content=JS);pg.wait_for_function("document.querySelector('h1')?.textContent.includes('Overview') || document.querySelector('.shell')!==null")
  return pg,errors
 def run(name,fn,w=1366,h=900,shot=None):
  pg,errors=setup(w,h)
  try:
   fn(pg)
   assert not errors,errors
   RESULTS.append({'name':name,'pass':True,'viewport':[w,h]});print('PASS',name)
  except Exception as e:
   RESULTS.append({'name':name,'pass':False,'error':str(e),'uncaught_errors':errors,'viewport':[w,h]});print('FAIL',name,str(e)[:500])
   shot='FAIL-'+str(len(RESULTS))
  finally:
   if shot:pg.screenshot(path=str(OUT/(shot+'.png')),full_page=True)
   pg.close()
 def view(pg,screen,role='cashier'):
  pg.evaluate("""async v=>{testRole=v.role;state=structuredClone(fixture[v.role==='cashier'?'/state':'admin/state']);if(v.role==='lead'){state.user.role='lead';state.user.role_id=3;state.user.id=4;state.user.is_owner=0;}page=v.screen;await renderPage();}""",{'screen':screen,'role':role})
 def checkout(pg):
  view(pg,'orders');pg.evaluate('async()=>{await checkout(1)}')
 def contrast(hex1,hex2):
  def lum(h):
   c=[int(h[i:i+2],16)/255 for i in (1,3,5)];c=[v/12.92 if v<=0.04045 else ((v+0.055)/1.055)**2.4 for v in c];return sum(a*b for a,b in zip(c,[.2126,.7152,.0722]))
  a,b=sorted([lum(hex1),lum(hex2)]);return (b+.05)/(a+.05)
 def cash_preview(pg):
  checkout(pg);pg.locator('#f-amount').fill('300.00');assert '76.00' in pg.locator('#change-preview').inner_text();assert 'Change' in pg.locator('#change-preview').inner_text()
  pg.locator('#f-amount').fill('200.00');assert '24.00' in pg.locator('#change-preview').inner_text();assert 'Still needed' in pg.locator('#change-preview').inner_text()
  assert pg.locator('#modal').get_attribute('aria-labelledby')=='dialog-title';assert 'Collect payment' in pg.locator('#modal').aria_snapshot()
 run('R09/R16: change and shortfall preview; accessible dialog name',cash_preview,shot='cash-checkout')
 def noncash(pg):
  checkout(pg);pg.locator('#f-method').select_option('gcash');assert pg.locator('#noncash-proof').is_visible();assert pg.locator('#f-merchant_reference').get_attribute('required') is not None;assert pg.locator('[name=merchant_verified]').get_attribute('required') is not None
  pg.locator('#f-method').select_option('cash');assert not pg.locator('#noncash-proof').is_visible()
 run('R09: noncash selection exposes and requires merchant evidence',noncash)
 for status,code in [(401,'LOGIN_REQUIRED'),(401,'ACCESS_REVOKED'),(403,'ACCESS_REVOKED')]:
  def access(pg,status=status,code=code):
   checkout(pg);pg.evaluate("v=>{handler=async path=>path==='/payments'?respond(null,v.status,{code:v.code,message:'Sign in again.'}):null;}",{'status':status,'code':code})
   pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('state.user===null');assert not pg.locator('#modal').evaluate('e=>e.open');assert pg.locator('#modal').inner_text()=='';assert pg.evaluate('cart.length===0 && Object.keys(cache).length===0 && Object.keys(flow).length===0')
  run('R02: access failure '+str(status)+' '+code+' clears dialogs and state',access)
 def idle(pg):
  checkout(pg);pg.evaluate("async()=>{state.session.idle_until=new Date(Date.now()+serverOffset-1).toISOString();await sessionWatch();}")
  assert pg.evaluate('state.user===null');assert not pg.locator('#modal').evaluate('e=>e.open');assert 'Welcome back' in pg.locator('.auth-main h1').inner_text()
 run('R02: quiet-page idle lock clears a payment form',idle)
 def reauth(pg):
  checkout(pg);pg.locator('#f-amount').fill('300.00')
  pg.evaluate("""()=>{window.payCalls=0;handler=async path=>{if(path==='/payments'){payCalls++;if(payCalls===1)return respond(null,428,{code:'REAUTH_REQUIRED',message:'Fresh factor required.'});return respond({payment_id:1,change:7600,invoice:{invoice_id:1}});}if(path==='/auth/reauth')return respond({});return null;};}""")
  pg.locator('#dialog-form button[type=submit]').click();pg.locator('#reauth-modal').wait_for(state='visible');assert pg.locator('#f-amount').input_value()=='300.00'
  pg.locator('#reauth-code').fill('123456');pg.locator('#reauth-modal button[type=submit]').click();pg.wait_for_function("!document.querySelector('#reauth-modal')")
  assert pg.evaluate('payCalls')==1;assert pg.locator('#f-amount').input_value()=='300.00'
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('payCalls===2');pg.wait_for_function("!!document.querySelector('article.receipt')")
 run('R03: fresh factor preserves draft and never automatically replays payment',reauth)
 def reauth_cancel(pg):
  checkout(pg);pg.evaluate("()=>{handler=async path=>path==='/payments'?respond(null,428,{code:'REAUTH_REQUIRED',message:'Verify'}):null;}")
  pg.locator('#dialog-form button[type=submit]').click();pg.locator('#reauth-modal').wait_for(state='visible');pg.locator('#reauth-modal .reauth-cancel').first.click();pg.wait_for_function("!document.querySelector('#reauth-modal')")
  assert pg.locator('#modal').evaluate('e=>e.open');assert pg.evaluate("calls.filter(c=>c.path==='/payments').length")==1
 run('R03: cancelling reauthentication retains the original form',reauth_cancel)
 def race(pg):
  pg.evaluate("""async()=>{window.releaseOrders=null;handler=async path=>path.startsWith('/orders?')?await new Promise(resolve=>{releaseOrders=()=>resolve(respond(baseData(path)));}):null;page='orders';window.oldRender=renderPage();page='pos';await renderPage();}""")
  assert 'Point of sale' in pg.locator('h1').inner_text();pg.evaluate('async()=>{releaseOrders();await oldRender;}');assert 'Point of sale' in pg.locator('h1').inner_text();assert pg.locator('.nav .active').inner_text()=='Point of sale'
 run('R04: older navigation response cannot overwrite the current page',race,shot='navigation-correct')
 def race_error(pg):
  pg.evaluate("""async()=>{handler=async path=>path.startsWith('/orders?')?await new Promise(resolve=>{window.releaseError=()=>resolve(respond(null,500,{code:'INTERNAL',message:'Old failure'}));}):null;page='orders';window.oldRender=renderPage();page='pos';await renderPage();}""")
  pg.evaluate('async()=>{releaseError();await oldRender;}');assert 'Point of sale' in pg.locator('h1').inner_text();assert pg.locator('#toast').inner_text()!='Old failure'
 run('R04: obsolete error does not overwrite or alarm a new screen',race_error)
 def cart_race(pg):
  view(pg,'pos');pg.locator('[data-act=cart-add]').first.click()
  pg.evaluate("()=>{handler=async path=>path==='/orders'?await new Promise(resolve=>{window.releaseSave=()=>resolve(respond({id:1}));}):null;}")
  pg.locator('[data-act=cart-save]').click();pg.wait_for_function('cartSaving')
  assert pg.locator('.menu-item').first.is_disabled();before=pg.evaluate('cart[0].quantity');pg.evaluate("actions['cart-add'](cache.menu.items[0].id)");assert pg.evaluate('cart[0].quantity')==before
  pg.evaluate('releaseSave()');pg.wait_for_function('!cartSaving && cart.length===0');assert pg.evaluate("calls.filter(x=>x.path==='/orders').length")==1
 run('R05: in-flight cart commit blocks edits instead of dropping new lines',cart_race)
 def uncertain_cart(pg):
  view(pg,'pos');pg.locator('[data-act=cart-add]').first.click()
  pg.evaluate("()=>{handler=async path=>{if(path==='/orders')throw new TypeError('Interrupted');if(path==='/orders/status')return respond({found:true,id:1});return null;};}")
  pg.locator('[data-act=cart-save]').click();pg.wait_for_function('cartAttempt?.uncertain===true');assert pg.locator('.menu-item').first.is_disabled()
  pg.locator('[data-act=cart-save]').click();pg.wait_for_function('cartAttempt===null');assert pg.evaluate("calls.filter(x=>x.path==='/orders').length")==1
 run('R05: uncertain save reconciles existing order without a second create',uncertain_cart)
 def uncertain_payment(pg):
  checkout(pg);pg.evaluate("()=>{handler=async path=>{if(path==='/payments')throw new TypeError('Interrupted');if(path==='/payments/status')return respond({found:true,payment_id:1,change:0,invoice:{invoice_id:1}});return null;};}")
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("document.querySelector('#modal').dataset.uncertain==='true'");assert pg.locator('#f-method').is_disabled()
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("!!document.querySelector('article.receipt')");assert pg.evaluate("calls.filter(x=>x.path==='/payments').length")==1
 run('R09: ambiguous payment resolves its original key before retry',uncertain_payment)
 def short(pg):
  view(pg,'users','admin');box=pg.locator('[data-act=logout]').bounding_box();assert box and box['y']>=0 and box['y']+box['height']<=600
  assert pg.locator('.nav').evaluate('e=>getComputedStyle(e).overflowY')=='auto'
 run('R06: sign out stays reachable on a 600px-high laptop',short,1366,600,'short-laptop')
 def nav_mobile(pg):
  view(pg,'pos');pg.locator('.mobile-nav').click();assert pg.locator('.nav-close').is_visible();assert pg.locator('.mobile-nav').get_attribute('aria-expanded')=='true'
  pg.keyboard.press('Escape');assert not pg.locator('.sidebar').is_visible();assert pg.locator('.mobile-nav').evaluate('e=>e===document.activeElement')
  pg.locator('.mobile-nav').click();pg.locator('#nav-backdrop').click(position={'x':370,'y':350});assert not pg.locator('.sidebar').is_visible()
 run('R07: phone drawer closes with Escape or backdrop and restores focus',nav_mobile,390,844)
 def phone_cart(pg):
  view(pg,'pos');pg.evaluate("()=>{const base=cache.menu.items;cache.menu.items=Array.from({length:36},(_,i)=>({...base[i%base.length],id:100+i,name:'Synthetic menu item '+(i+1)}));cart=[{...cache.menu.items[0],quantity:2}];renderPos();}")
  bar=pg.locator('.mobile-cart-bar').bounding_box();assert bar and bar['y']+bar['height']<=845
  pg.locator('[data-act=cart-open]').click();save=pg.locator('[data-act=cart-save]').bounding_box();assert save and save['y']+save['height']<=845
  b=pg.locator('[data-act=cart-minus]').bounding_box();assert b['width']>=44 and b['height']>=44
  assert 'Synthetic menu item' in pg.locator('[data-act=cart-minus]').get_attribute('aria-label')
 run('R08/R16: 36-item phone menu has reachable cart and 44px contextual controls',phone_cart,390,844,'phone-cart')
 def paging(pg):
  pg.evaluate("()=>{handler=async path=>{if(path.startsWith('/orders?')){const p=Number(new URLSearchParams(path.split('?')[1]).get('page')||0);const v=baseData('/orders');return respond({...v,page:p,total:101,page_size:50,has_more:p<2});}return null;};}")
  view(pg,'orders');pg.locator('[data-act=page-next]').click();pg.wait_for_function("calls.some(c=>c.path.includes('page=1'))")
  pg.locator('#f-order_from').fill('2026-10-01');pg.locator('#f-order_to').fill('2026-10-21');pg.locator('[data-act=order-search]').click();pg.wait_for_function("calls.some(c=>c.path.includes('from=2026-10-01')&&c.path.includes('to=2026-10-21')&&c.path.includes('page=0'))")
 run('R10: history next-page and date search send explicit filters',paging,shot='order-filters')
 def lead_actions(pg):
  view(pg,'orders','lead');pg.evaluate('async()=>{await orderDetail(1)}');assert pg.locator('[data-act=refund],[data-act=tender-correction],[data-act=invoice-retry],[data-act=payment-edit]').count()==0
 run('R11: Lead Operator is not offered cashier financial actions',lead_actions)
 def approval_actions(pg):
  view(pg,'approvals','admin');pg.evaluate("()=>{cache.approvals=[{id:77,action:'catalog.discount',target_id:0,payload:'{\"value\":2000}',payload_hash:'test',requester:'Owner',status:'pending',can_decide:false,can_execute:false,decisions:[]}];reviewApproval(77)}")
  assert pg.locator('[name=decision]').count()==0
 run('R11: approval review respects server-provided signer eligibility',approval_actions)
 def add_line(pg):
  view(pg,'orders');pg.evaluate("()=>{const x=structuredClone(fixture['/order?id=1']);x.order.status='pending';x.payment=null;x.invoice=null;fixture['/order?id=1']=x;}")
  pg.evaluate('async()=>{await orderDetail(1);await orderEditDialog(1)}')
  assert pg.locator('#dialog-form input[name^=qty_]').count()>=3
 run('R12: pending edit offers additional available menu lines',add_line)
 def pre_invoice(pg):
  view(pg,'orders');pg.evaluate("()=>{fixture['/order?id=1'].invoice=null;}");pg.evaluate('async()=>{await orderDetail(1)}');pg.locator('[data-act=payment-edit]').click();assert 'pre-invoice' in pg.locator('#dialog-title').inner_text()
 run('R12: pre-invoice correction has an operator proposal form',pre_invoice)
 def penalty_refund(pg):
  view(pg,'penalties');pg.evaluate("()=>{handler=async path=>path==='/penalty?id=7'?respond({penalty:{id:7,status:'paid'},payment:{id:17,method:'cash',settled_amount:5000,amount_paid:10000,record_version:1}}):null;}")
  pg.evaluate("async()=>{await actions['penalty-refund'](7)}");assert '50.00' in pg.locator('#modal').inner_text();assert 'Request a full refund' in pg.locator('#dialog-title').inner_text()
 run('R12: penalty payment can initiate its own net-amount refund',penalty_refund)
 def categories(pg):
  view(pg,'inventory','admin');pg.locator('[data-act=category-list]').click();pg.locator('#dialog-title').wait_for(state='visible');pg.locator('[data-act=category-edit]').first.click();assert pg.locator('#f-status').count()==1;assert 'Edit inventory category' in pg.locator('#dialog-title').inner_text()
 run('R12: category list and edit form are reachable',categories)
 def receipt_manual(pg):
  pg.evaluate('()=>{state.user=null;state.scope=null;authLogin()}');pg.locator('[data-act=receipt-copy]').click();assert pg.locator('#f-token').is_visible();assert 'Receipt copy' in pg.locator('#dialog-title').inner_text()
 run('R12: manual receipt-code entry exists on sign-in screen',receipt_manual)
 def factor_retry(pg):
  view(pg,'account');pg.evaluate("""()=>{window.verifies=0;window.enrolls=0;handler=async path=>{if(path==='/account/factor-request')return respond({challenge_id:'test-challenge'});if(path==='/auth/verify-email'){verifies++;return respond({proof:'one-time-grant'});}if(path==='/account/factor-enroll'){enrolls++;return respond(null,503,{code:'TEMPORARY',message:'Operation not committed'});}return null;};factorChange();}""")
  pg.locator('#f-current_password').fill('A reliable test passphrase 456!');pg.locator('#f-factor_code').fill('123456');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_selector('#f-code');pg.locator('#f-code').fill('12345678')
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('enrolls===1');pg.wait_for_function("document.querySelector('#modal').dataset.busy==='false'")
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('enrolls===2');assert pg.evaluate('verifies')==1
 run('R13: transient factor-enrollment failure retains its verified grant',factor_retry)
 def resume_retry(pg):
  pg.evaluate("""()=>{window.verifies=0;window.resumes=0;handler=async path=>{if(path==='/auth/enrollment-resume-request')return respond({challenge_id:'test-challenge'});if(path==='/auth/verify-email'){verifies++;return respond({proof:'one-time-grant'});}if(path==='/auth/enrollment-resume'){resumes++;return respond(null,503,{code:'TEMPORARY',message:'Not committed'});}return null;};resumeEnrollment();}""")
  pg.locator('#f-username').fill('cashier');pg.locator('#f-password').fill('A reliable test passphrase 456!');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_selector('#f-code');pg.locator('#f-code').fill('12345678');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('resumes===1');pg.wait_for_function("document.querySelector('#modal').dataset.busy==='false'");pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function('resumes===2');assert pg.evaluate('verifies')==1
 run('R13: enrollment-resume failure also retains the proof',resume_retry)
 def contrast_check(pg):
  tokens=pg.evaluate("({muted:getComputedStyle(document.documentElement).getPropertyValue('--muted').trim(),gold:getComputedStyle(document.documentElement).getPropertyValue('--gold').trim()})")
  for fg,bg in [(tokens['muted'],'#f5f3ed'),(tokens['muted'],'#ffffff'),(tokens['gold'],'#f5f3ed'),('#74501c','#fbf0dc')]:assert contrast(fg,bg)>=4.5,(fg,bg,contrast(fg,bg))
 run('R15: corrected small-text colors exceed 4.5:1',contrast_check)
 def inactive(pg):
  view(pg,'inventory','admin');pg.evaluate("()=>{fixture['admin/inventory'].items[0].status='inactive';fixture['admin/inventory'].items[0].current_stock=0;}");pg.evaluate('async()=>{await inventory()}');row=pg.locator('table tbody tr').first;assert 'inactive' in row.inner_text().lower();assert 'low stock' not in row.inner_text().lower()
 run('R17: inactive stock keeps lifecycle label without reorder alert',inactive)
 def names(pg):
  view(pg,'catalog','admin');pg.evaluate('async()=>{await mappingForm()}');assert pg.locator('select[name=source_id]').count()==1
  pg.evaluate('()=>{modal.close();discountDefinition()}');pg.locator('#f-value').fill('20');assert 'percentage' in pg.locator('#discount-unit').inner_text();assert 'basis points' not in pg.locator('#modal').inner_text()
 run('R18: ingredient names and normal percentage units replace raw IDs/basis points',names)

 def posted_edit(pg):
  view(pg,'orders');pg.evaluate("()=>{const x=fixture['/order?id=1'];x.order.status='pending';x.payment=null;x.invoice=null;handler=async path=>path==='/approvals'?respond({id:77}):null;}")
  pg.evaluate('async()=>{await orderDetail(1);await orderEditDialog(1)}')
    # Select a genuinely absent item, not merely another field on the screen.
  target=pg.locator('#dialog-form input[name^=qty_][value="0"]').first
  item_id=int(target.get_attribute('name').split('_')[1]);target.fill('2');pg.locator('#f-reason').fill('Customer added another menu item')
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("calls.some(x=>x.path==='/approvals')")
  payload=pg.evaluate("calls.find(x=>x.path==='/approvals').body")
  assert payload['action']=='order.edit' and payload['target_id']==1
  assert {'menu_item_id':item_id,'quantity':2} in payload['payload']['items']
 run('R12: new pending-order line reaches the version-bound approval payload',posted_edit)
 def posted_correction(pg):
  view(pg,'orders');pg.evaluate("()=>{fixture['/order?id=1'].invoice=null;handler=async path=>path==='/approvals'?respond({id:78}):null;}")
  pg.evaluate('async()=>{await orderDetail(1)}');pg.locator('[data-act=payment-edit]').click();pg.locator('#f-amount').fill('300.00');pg.locator('#f-reason').fill('Correct original tender count')
  pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("calls.some(x=>x.path==='/approvals')");d=pg.evaluate("calls.find(x=>x.path==='/approvals').body")
  assert d['action']=='payment.edit' and d['payload']['amount']=='300.00' and d['target_version']>=1
 run('R12: pre-invoice correction submits precise payment/version/tender',posted_correction)
 def posted_penalty_refund(pg):
  view(pg,'penalties');pg.evaluate("()=>{handler=async path=>path==='/penalty?id=7'?respond({penalty:{id:7,status:'paid'},payment:{id:17,method:'cash',settled_amount:5000,amount_paid:10000,record_version:3}}):path==='/approvals'?respond({id:79}):null;}")
  pg.evaluate("async()=>{await actions['penalty-refund'](7)}");pg.locator('#f-reason').fill('Verified penalty reversal');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("calls.some(x=>x.path==='/approvals')")
  d=pg.evaluate("calls.find(x=>x.path==='/approvals').body");assert d['action']=='payment.refund' and d['target_id']==17 and d['target_version']==3 and d['payload']['amount']=='50.00'
 run('R12: penalty refund targets its own net settlement, not the food payment',posted_penalty_refund)
 def posted_category(pg):
  view(pg,'inventory','admin');pg.locator('[data-act=category-list]').click();pg.locator('[data-act=category-edit]').first.click();pg.locator('#f-name').fill('Revised ingredients');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("calls.some(x=>x.path==='/categories'&&x.method==='POST')")
  d=pg.evaluate("calls.find(x=>x.path==='/categories'&&x.method==='POST').body");assert d['id']>0 and d['version']>=1 and d['name']=='Revised ingredients'
 run('R12: category edit sends its original record version and changed values',posted_category)
 def posted_percent(pg):
  view(pg,'catalog','admin');pg.evaluate("()=>{handler=async path=>path==='/approvals'?respond({id:80}):null;discountDefinition();}")
  pg.locator('#f-name').fill('Test discount');pg.locator('#f-value').fill('20');pg.locator('#f-reason').fill('Independent test');pg.locator('#dialog-form button[type=submit]').click();pg.wait_for_function("calls.some(x=>x.path==='/approvals')");d=pg.evaluate("calls.find(x=>x.path==='/approvals').body");assert d['payload']['value']==2000 and d['payload']['kind']=='percentage'
 run('R18: normal 20 percent entry becomes 2000 basis points for the server',posted_percent)
 def logout_failure(pg):
  checkout(pg);pg.on('dialog',lambda d:d.accept());pg.evaluate("()=>{handler=async path=>{if(path==='/auth/logout')throw new TypeError('Network interrupted');return null;};}")
  pg.evaluate("async()=>{await actions.logout()}");assert pg.evaluate('state.user===null&&cart.length===0&&Object.keys(cache).length===0');assert not pg.locator('#modal').evaluate('e=>e.open');assert 'did not confirm logout' in pg.locator('#toast').inner_text()
 run('R02: failed network logout still clears the shared display, with honest warning',logout_failure)
 def quiet_revoked(pg):
  checkout(pg);pg.evaluate("async()=>{handler=async path=>path==='/state'?respond(null,401,{code:'ACCESS_REVOKED',message:'Revoked'}):null;sessionCheckAt=0;await sessionWatch();}");assert pg.evaluate('state.user===null');assert not pg.locator('#modal').evaluate('e=>e.open')
 run('R02: revocation poll clears an otherwise quiet open payment dialog',quiet_revoked)
 def passive_poll(pg):
  pg.evaluate("async()=>{lastHumanAt=lastHeartbeatAt=Date.now()-120000;sessionCheckAt=0;await sessionWatch();}")
  assert pg.evaluate("calls.filter(x=>x.path==='/auth/activity').length")==0
 run('R02: passive session polling does not send activity heartbeats',passive_poll)
 def cart_keyboard(pg):
  view(pg,'pos');pg.locator('[data-act=cart-open]').click();aside=pg.locator('.cart');assert aside.get_attribute('role')=='dialog';assert aside.get_attribute('aria-modal')=='true'
  pg.keyboard.press('Escape');assert not pg.evaluate('cartOpen');assert pg.locator('[data-act=cart-open]').evaluate('e=>e===document.activeElement')
 run('R08/R16: mobile cart exposes a dialog and Escape restores cart-button focus',cart_keyboard,390,844)
 # Additional layout measurements on concrete app views, including short/zoom-equivalent windows.
 for w,h in [(320,740),(768,1024),(1024,768),(1366,600)]:
  def layouts(pg):
   for role,screens in [('cashier',['pos','orders','sessions','kitchen','account']),('admin',['inventory','catalog','users','approvals','adjustments','reports'])]:
    for s in screens:
     view(pg,s,role);assert not pg.evaluate('document.documentElement.scrollWidth>innerWidth'),(role,s)
     assert not pg.evaluate("[...document.querySelectorAll('[data-act]')].filter(e=>typeof actions[e.dataset.act]!=='function').map(e=>e.dataset.act)"),(role,s,'missing action handler')
  run('Responsive layout sweep '+str(w)+'x'+str(h),layouts,w,h)
 browser.close()
out={'scope':'Actual frontend JS/CSS in Chromium, captured/synthetic HTTP responses and deliberate failure injection. Not live MySQL/browser or real-factor integration.','passed':sum(x['pass'] for x in RESULTS),'failed':sum(not x['pass'] for x in RESULTS),'tests':RESULTS}
(OUT/'corrective-visual-results.json').write_text(json.dumps(out,indent=2));print(json.dumps({'passed':out['passed'],'failed':out['failed'],'output':str(OUT)}));sys.exit(1 if out['failed'] else 0)
