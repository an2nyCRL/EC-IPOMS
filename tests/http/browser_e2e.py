"""Real browser -> actual HTTP kernel -> isolated SQLite adapter. Test factors only.
Never loads .env or production data. Run separately from the offline layout tests.
"""
from pathlib import Path
import json, os, socket, subprocess, sys, tempfile, time
import requests
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[2]
TEST=Path(tempfile.mkdtemp(prefix='ec-ipoms-e2e-'));OUT=Path(os.environ.get('ECIPOMS_E2E_OUTPUT',str(TEST)));OUT.mkdir(parents=True,exist_ok=True)
with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
origin=f'http://127.0.0.1:{port}';env={**os.environ,'ECIPOMS_HTTP_FIXTURE':str(TEST),'ECIPOMS_HTTP_ORIGIN':origin}
server=None;results=[]
def record(name,fn):
 try:fn();results.append({'name':name,'pass':True});print('PASS',name)
 except Exception as e:results.append({'name':name,'pass':False,'error':str(e)});print('FAIL',name,str(e)[:400])
try:
 subprocess.run([os.environ.get('PHP_BINARY','php'),'-d','ffi.enable=true',str(Path(__file__).with_name('init.php'))],env=env,check=True,cwd=ROOT)
 log=(TEST/'server.log').open('w');server=subprocess.Popen([os.environ.get('PHP_BINARY','php'),'-d','ffi.enable=true','-S',f'127.0.0.1:{port}',str(Path(__file__).with_name('router.php'))],env=env,cwd=ROOT,stdout=log,stderr=log)
 for _ in range(50):
  try:
   if requests.get(origin+'/api/state',timeout=1).status_code==200:break
  except requests.RequestException:pass
  time.sleep(.1)
 with sync_playwright() as p:
  browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE'),headless=True,args=['--no-sandbox'] if os.environ.get('ECIPOMS_UI_NO_SANDBOX')=='1' else [])
  page=browser.new_page(viewport={'width':1366,'height':900});page.set_default_timeout(10000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  page.goto(origin,wait_until='networkidle')
  def login():
   page.locator('#f-username').fill('cashier');page.locator('#f-password').fill('A reliable test passphrase 456!');page.locator('form[data-form=login] button[type=submit]').click();page.locator('#f-code').fill('123456');page.locator('form[data-form=login-mfa] button[type=submit]').click();page.locator('.sidebar').wait_for()
  record('Browser/HTTP: password and factor login',login)
  def sale():
   page.locator('[data-page=pos]').click();page.locator('.menu-item').filter(has_text='Chicken Rice Bowl').click();page.locator('.menu-item').filter(has_text='Iced Tea').click();page.locator('[data-act=cart-save]').click();page.locator('[data-act=checkout]').wait_for();page.locator('[data-act=checkout]').click();page.locator('#f-amount').fill('300.00');assert '76.00' in page.locator('#change-preview').inner_text();page.locator('#dialog-form button[type=submit]').click();page.locator('article.receipt').wait_for();assert '224.00' in page.locator('article.receipt').inner_text()
  record('Browser/HTTP: cart -> order -> cash/change -> immutable invoice',sale)
  def history():
   page.locator('[data-page=orders]').click();page.locator('#f-order_from').fill('2026-10-01');page.locator('#f-order_to').fill('2026-10-21');page.locator('[data-act=order-search]').click();page.locator('[data-act=order-open]').first.wait_for();page.locator('[data-act=order-open]').first.click();page.locator('[data-act=invoice-retry]').wait_for()
  record('Browser/HTTP: saved history date filtering and paid detail',history)
  def reauth():
   page.locator('[data-page=pos]').click();page.locator('.menu-item').filter(has_text='Iced Tea').click();TEST.joinpath('time').write_text(str(int(TEST.joinpath('time').read_text())+301));page.locator('[data-act=cart-save]').click();page.locator('#reauth-modal').wait_for();page.locator('#reauth-code').fill('123456');page.locator('#reauth-modal button[type=submit]').click();page.locator('#reauth-modal').wait_for(state='detached');page.locator('[data-act=cart-save]').click();page.locator('[data-act=checkout]').wait_for()
  record('Browser/HTTP: real 428 handled with factor reauth and explicit resubmission',reauth)
  page.screenshot(path=str(OUT/'e2e-order.png'),full_page=True)
  def logout():
   page.once('dialog',lambda d:d.accept());page.locator('[data-act=logout]').click();page.locator('form[data-form=login]').wait_for();assert page.locator('#modal').inner_text()==''
  record('Browser/HTTP: logout returns to cleared login form',logout)
  record('Browser/HTTP: no uncaught client errors',lambda:(_ for _ in ()).throw(AssertionError(errors)) if errors else None)
  browser.close()
except Exception as e:
 results.append({'name':'Browser/HTTP setup','pass':False,'error':str(e)});print('SETUP',str(e)[:600])
finally:
 if server:
  server.terminate()
  try:server.wait(timeout=5)
  except subprocess.TimeoutExpired:server.kill();server.wait()
 for f in ['config.json','app.sqlite','app.sqlite-wal','app.sqlite-shm','time']:(TEST/f).unlink(missing_ok=True)
out={'scope':'Real Chromium -> PHP HTTP kernel -> SQLite FFI adapter; explicit TestFactors. Not MySQL, real TOTP/WebAuthn, SMTP or hardware.','passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'tests':results}
(OUT/'browser-http-results.json').write_text(json.dumps(out,indent=2));print(json.dumps(out,indent=2));sys.exit(1 if out['failed'] else 0)
