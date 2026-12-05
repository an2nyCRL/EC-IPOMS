"""Actual v0.3 frontend with controlled route responses; not vendor/database integration."""
from pathlib import Path
import json, os, sys
from playwright.sync_api import sync_playwright
R=Path(__file__).resolve().parents[2]; T=Path(os.environ['ECIPOMS_UI_DATA']); D=json.loads((T/'ui-fixtures.json').read_text()); OUT=T/'terminal-ui';OUT.mkdir(exist_ok=True)
js=(R/'public/assets/app.js').read_text();css=(R/'public/assets/app.css').read_text(); results=[]
with sync_playwright() as pw:
 b=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE') or None,headless=True,args=['--no-sandbox'] if os.environ.get('ECIPOMS_UI_NO_SANDBOX')=='1' else [])
 def create(width=1440,height=1000,scope='locked'):
  pg=b.new_page(viewport={'width':width,'height':height});err=[];pg.on('pageerror',lambda e:err.append(str(e)))
  pg.set_content('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="app"></div><div id="toast"></div><dialog id="modal"></dialog></body></html>');pg.add_style_tag(content=css)
  pg.evaluate('''v=>{
    window.fixture=v.data;window.calls=[];window.handler=null;
    window.reply=(data,status=200,code='')=>({status,json:async()=>status<400?{ok:true,data}:{ok:false,error:{code,message:'Test '+code}}});
    window.current=structuredClone(fixture['terminal/state']);
    current.server_time=new Date().toISOString();current.session={idle_until:new Date(Date.now()+120000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};
    if(v.scope==='locked'){current.user=null;current.scope=null;}else if(v.scope==='normal'){current=structuredClone(fixture['admin/state']);current.terminal=fixture['terminal/state'].terminal;current.server_time=new Date().toISOString();current.session={idle_until:new Date(Date.now()+900000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};}
    window.fetch=async(url,options={})=>{
      const path=String(url).replace('/api',''),body=options.body?JSON.parse(options.body):undefined;
      calls.push({path,body});if(handler){const r=await handler(path,body);if(r)return r;}
      if(path==='/state')return reply(current);
      if(path==='/terminal/staff')return reply(fixture['terminal/staff']);
      if(path==='/terminal/unlock'){current.user=fixture['terminal/state'].user;current.scope='pos';return reply({user:current.user,scope:'pos',csrf:current.csrf});}
      if(path==='/auth/logout'){current.user=null;current.scope=null;return reply({csrf:current.csrf});}
      if(path==='/terminals')return reply([{...current.terminal,label:'Front counter',created_at:new Date().toISOString(),expires_at:new Date(Date.now()+86400000).toISOString(),revoked_at:null}]);
      if(path.split('?')[0]==='/account')return reply({user:current.user,sessions:[],factors:[]});
      return reply(fixture[path]??fixture[path.split('?')[0]]??[]);
    }
  }''',{'data':D,'scope':scope})
  pg.add_script_tag(content=js);pg.wait_for_timeout(100);return pg,err
 def test(name,fn,width=1440,height=1000,scope='locked',shot=None):
  pg,err=create(width,height,scope)
  try:
   fn(pg);assert not err,err
   if shot:pg.screenshot(path=str(OUT/(shot+'.png')),full_page=True)
   results.append({'name':name,'pass':True})
  except Exception as e:results.append({'name':name,'pass':False,'error':str(e)});pg.screenshot(path=str(OUT/('failure-'+str(len(results))+'.png')),full_page=True)
  finally:pg.close()
 def login_view(pg):
  assert 'Unlock the register' in pg.get_by_role('heading',name='Unlock the register.').inner_text();assert pg.locator('[name=staff_id]').count()==1
  assert pg.locator('[name=password]').count()==0 and pg.locator('[name=code]').count()==0
  assert pg.locator('.pin-pad button').count()==12
  assert not pg.evaluate('document.documentElement.scrollWidth>innerWidth')
 for w,h in [(1440,1000),(1366,600),(768,1024),(390,844)]:
  test('PIN layout '+str(w)+'x'+str(h),login_view,w,h,shot='pin-'+str(w))
 def digits(pg):
  for n in '482915':pg.locator('[data-act=pin-digit][data-id="'+n+'"]').click()
  assert pg.locator('[name=pin]').input_value()=='482915'
  pg.locator('[data-id=back]').click();assert pg.locator('[name=pin]').input_value()=='48291'
  pg.locator('[data-id=clear]').click();assert pg.locator('[name=pin]').input_value()==''
 test('PIN keypad supports touch, backspace and clear',digits)
 def unlock(pg):
  pg.locator('[name=staff_id]').select_option('3');pg.locator('[name=pin]').fill('482915');pg.locator('[data-form=pin-login] button[type=submit]').click()
  pg.wait_for_selector('.shell');assert pg.evaluate("state.scope==='pos'")
  sent=pg.evaluate("calls.find(c=>c.path==='/terminal/unlock').body");assert sent=={'staff_id':3,'pin':'482915'},sent
  assert not pg.evaluate("calls.some(c=>c.path==='/auth/mfa')")
  assert pg.locator('[data-act=logout]').count()>=1
 test('PIN submits only personal identity/code and opens role-scoped workspace',unlock,shot='pos-after-pin')
 def limited(pg):
  for name in ['users','security','inventory','catalog','account','reports','adjustments','terminals']:
   assert pg.locator('[data-page="'+name+'"]').count()==0,name
  assert pg.locator('[data-act=reauth]').count()==0
 test('PIN navigation excludes management, reports and credential controls',limited,scope='pos')
 def paid_actions(pg):
  pg.evaluate('async()=>{page="orders";await renderPage();await orderDetail(1)}')
  assert pg.locator('[data-act=refund]').count()==0 and pg.locator('[data-act=payment-edit]').count()==0
  assert pg.locator('[data-act=invoice-retry]').count()==1
 test('PIN invoice access remains while sensitive financial buttons are hidden',paid_actions,scope='pos')
 def lock(pg):
  pg.on('dialog',lambda d:d.accept());pg.evaluate("cart=[{id:2,quantity:1}];cache.secret='private';flow.secret='proof';")
  pg.locator('[data-act=logout]').first.click();pg.wait_for_selector('[data-form=pin-login]')
  assert pg.evaluate('state.user===null&&state.terminal!==null&&cart.length===0&&Object.keys(cache).length===0&&Object.keys(flow).length===0')
  assert pg.evaluate("calls.some(c=>c.path==='/auth/logout')")
 test('Lock clears staff data without forgetting terminal',lock,scope='pos')
 def backoffice(pg):
  pg.locator('[data-act=backoffice]').first.click();pg.wait_for_selector('[data-form=login]');assert pg.locator('[name=password]').count()==1
  assert pg.locator('[data-form=pin-login]').count()==0
 test('Back Office always opens full password login, not an elevation of PIN',backoffice,scope='pos',shot='backoffice-login')
 def invalid(pg):
  pg.evaluate("handler=async path=>path==='/terminal/unlock'?reply(null,401,'INVALID_PIN'):null")
  pg.locator('[name=pin]').fill('482916');pg.locator('[data-form=pin-login] button[type=submit]').click();pg.wait_for_function("document.querySelector('[name=pin]').value===''")
  assert pg.locator('[data-form=pin-login] .form-error').inner_text()
 test('Wrong PIN clears secret input and keeps controlled retry screen',invalid)
 def idle(pg):
  pg.evaluate("async()=>{state.session.idle_until=new Date(Date.now()+serverOffset-1).toISOString();await sessionWatch()}")
  pg.wait_for_selector('[data-form=pin-login]');assert pg.evaluate('state.user===null')
 test('Two-minute idle expiry returns to terminal PIN lock screen',idle,scope='pos')
 def mgmt(pg):
  pg.evaluate("async()=>{page='terminals';await renderPage()}");assert pg.locator('[data-act=terminal-enroll]').count()==1
  pg.locator('[data-act=terminal-enroll]').click();assert pg.locator('#modal').get_attribute('aria-labelledby')=='dialog-title'
  assert pg.locator('[name=label]').count()==1 and pg.locator('[name=confirm]').count()==1
 test('Management terminal enrollment has named dialog and explicit consent',mgmt,scope='normal',shot='terminal-enrollment')
 def selfservice(pg):
  pg.evaluate("async()=>{current=structuredClone(fixture['/state']);current.server_time=new Date().toISOString();current.session={idle_until:new Date(Date.now()+900000).toISOString(),expires_at:new Date(Date.now()+28800000).toISOString()};state=current;page='account';await renderPage()}")
  assert pg.locator('[data-act=pin-change]').count()==1
  pg.locator('[data-act=pin-change]').click();assert pg.locator('[name=current_password]').count()==1
  assert pg.locator('[name=staff_id]').count()==0
 test('Own PIN setup has no other-person selector or admin setter',selfservice,scope='normal',shot='pin-setup')
 def slow(pg):
  pg.evaluate("()=>{window.releaseRoster=null;handler=async path=>path==='/terminal/staff'?new Promise(r=>releaseRoster=()=>r(reply(fixture['terminal/staff']))):null;terminalLogin();}")
  pg.wait_for_function('releaseRoster!==null');pg.evaluate('authLogin();releaseRoster()');pg.wait_for_timeout(100)
  assert pg.locator('[data-form=login]').count()==1 and pg.locator('[data-form=pin-login]').count()==0
 test('Delayed roster cannot replace a newer full login screen',slow)
 def cross(pg):
  pg.evaluate("async()=>{cache.private='hidden';await accessChannel.onmessage({data:{kind:'operator-changed'}})}")
  pg.wait_for_selector('[data-form=pin-login]');assert pg.evaluate('state.user===null&&Object.keys(cache).length===0')
 test('Other-tab account change clears local operator state',cross,scope='pos')
 def pos_poll(pg):
  pg.evaluate("async()=>{page='kitchen';await renderPage();calls=[];await refreshOperationalQueue()}")
  assert pg.evaluate("calls.some(c=>c.path.startsWith('/sessions?')&&c.path.includes('poll=1'))")
  assert pg.evaluate("calls.some(c=>c.path.startsWith('/refills?')&&c.path.includes('poll=1'))")
  assert not pg.evaluate("calls.some(c=>c.path==='/auth/activity')")
 test('PIN kitchen polls current queues without sending human activity',pos_poll,scope='pos')
 def admin_no_pin(pg):
  pg.evaluate("async()=>{page='account';await renderPage()}")
  assert pg.locator('[data-act=pin-change]').count()==0
 test('Administrator account has no operational PIN setup shortcut',admin_no_pin,scope='normal')
 b.close()
(OUT/'results.json').write_text(json.dumps({'scope':__doc__,'tests':results},indent=2))
print(json.dumps(results,indent=2));print(sum(r['pass'] for r in results),'/',len(results));sys.exit(0 if all(r['pass'] for r in results) else 1)
