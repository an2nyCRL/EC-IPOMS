"""Isolated real Caddy -> PHP HTTPS boundary test. No Docker or physical device claim."""
import os, json, socket, subprocess, tempfile, time, shutil
from pathlib import Path
import requests
ROOT=Path(__file__).resolve().parents[2];TMP=Path(tempfile.mkdtemp(prefix='ec-ipoms-https-'));PHP=os.environ.get('PHP_BINARY','php');CADDY=os.environ['CADDY_BINARY'];results=[];processes=[]
def require(value,msg='Assertion failed'):
 if not value:raise AssertionError(msg)
def check(name,fn):
 try:fn();results.append({'name':name,'pass':True});print('PASS',name,flush=True)
 except Exception as e:results.append({'name':name,'pass':False,'error':str(e)});print('FAIL',name,str(e),flush=True);raise
with socket.socket()as s:s.bind(('127.0.0.1',0));phpport=s.getsockname()[1]
origin='https://127.0.0.1:8443';backend='http://127.0.0.1:'+str(phpport)
env={**os.environ,'ECIPOMS_HTTP_FIXTURE':str(TMP),'ECIPOMS_HTTP_ORIGIN':origin,'ECIPOMS_LAN_HOST':'127.0.0.1','XDG_DATA_HOME':str(TMP/'data'),'XDG_CONFIG_HOME':str(TMP/'config')}
try:
 subprocess.run([PHP,str(ROOT/'tests/http/init.php')],env=env,check=True,stdout=subprocess.DEVNULL)
 cfg=json.loads((TMP/'config.json').read_text());cfg.update(REQUIRE_HTTPS='1',TRUSTED_PROXY_IPS='172.30.85.2');(TMP/'config.json').write_text(json.dumps(cfg))
 wrapper="<?php if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/__proxy_qa'){header('Content-Type: application/json');echo json_encode(['ip'=>$_SERVER['HTTP_X_ECIPOMS_CLIENT_IP']??'', 'proto'=>$_SERVER['HTTP_X_FORWARDED_PROTO']??'', 'host'=>$_SERVER['HTTP_HOST']??'']);return;}require "+repr(str(ROOT/'tests/http/router.php'))+";"
 (TMP/'router.php').write_text(wrapper)
 log=(TMP/'php.log').open('w');processes.append(subprocess.Popen([PHP,'-S','127.0.0.1:'+str(phpport),str(TMP/'router.php')],cwd=ROOT,env=env,stdout=log,stderr=log))
 session=requests.Session();session.trust_env=False
 for _ in range(80):
  try:session.get(backend+'/api/state',timeout=.3);break
  except requests.RequestException:time.sleep(.1)
 check('HTTPS-required kernel refuses direct plaintext requests',lambda:require(session.get(backend+'/api/state',headers={'Host':'127.0.0.1:8443'}).status_code==403))
 check('Untrusted client cannot forge TLS with a forwarded header',lambda:require(session.get(backend+'/api/state',headers={'Host':'127.0.0.1:8443','X-Forwarded-Proto':'https'}).status_code==403))
 cfg['TRUSTED_PROXY_IPS']='127.0.0.1';(TMP/'config.json').write_text(json.dumps(cfg))
 check('Configured host is checked even for a trusted proxy',lambda:require(session.get(backend+'/api/state',headers={'Host':'wrong.internal:8443','X-Forwarded-Proto':'https'}).status_code==403))
 text=(ROOT/'deploy/lan/Caddyfile').read_text().replace('admin off','admin off\n    skip_install_trust').replace('app:8080','127.0.0.1:'+str(phpport));(TMP/'Caddyfile').write_text(text)
 log=(TMP/'caddy.log').open('w');processes.append(subprocess.Popen([CADDY,'run','--config',str(TMP/'Caddyfile'),'--adapter','caddyfile'],env=env,stdout=log,stderr=log))
 cert=TMP/'data/caddy/pki/authorities/local/root.crt'
 last_status='not reached'
 for _ in range(150):
  if cert.is_file():
   try:
    response=session.get(origin+'/api/state',verify=str(cert),timeout=.5);last_status=str(response.status_code)+' '+response.text[:160]
    if response.status_code==200:break
   except requests.RequestException:pass
  time.sleep(.1)
 else:raise RuntimeError('HTTPS proxy did not become ready ('+last_status+'); '+(TMP/'caddy.log').read_text()[-1500:])
 def no_trust():
  try:session.get(origin+'/api/state',verify=True,timeout=3)
  except requests.exceptions.SSLError:return
  raise AssertionError('Untrusted local CA was accepted')
 check('Fresh local CA is not trusted implicitly by an ordinary client',no_trust)
 state=session.get(origin+'/api/state',verify=str(cert)).json()['data']
 check('Explicit CA trust yields a real HTTPS application response',lambda:require(bool(state['csrf'])))
 check('HTTPS session cookie is Secure, HttpOnly and SameSite Strict',lambda:require(any(c.name=='__Host-ecipoms' and c.secure and 'HttpOnly' in c._rest and c._rest.get('SameSite')=='Strict' for c in session.cookies)))
 echo=session.get(origin+'/__proxy_qa',headers={'X-ECIPOMS-Client-IP':'198.51.100.7','X-Forwarded-Proto':'http'},verify=str(cert)).json()
 check('Caddy overwrites caller-supplied TLS and client-IP headers',lambda:require(echo=={'ip':'127.0.0.1','proto':'https','host':'127.0.0.1:8443'},str(echo)))
 r=session.post(origin+'/api/auth/login',json={'username':'lead','password':'A reliable test passphrase 456!'},headers={'Origin':origin,'X-CSRF-Token':state['csrf']},verify=str(cert)).json()
 check('Authenticated application request succeeds through trusted HTTPS proxy',lambda:require(r['ok'] and r['data']['scope']=='normal'))
 check('Authenticated HTTPS response retains the personal Lead profile',lambda:require(session.get(origin+'/api/state',verify=str(cert)).json()['data']['user']['role']=='lead'))
except Exception:
 if not results or results[-1]['pass']:
  import traceback
  results.append({'name':'HTTPS fixture setup','pass':False,'error':traceback.format_exc()})
finally:
 for p in reversed(processes):
  p.terminate()
  try:p.wait(timeout=5)
  except subprocess.TimeoutExpired:p.kill();p.wait()
 output={'generated_at':__import__('datetime').datetime.now(__import__('datetime').timezone.utc).isoformat(),'passed':sum(x['pass']for x in results),'failed':sum(not x['pass']for x in results),'scope':'Actual downloaded Caddy reverse proxy and PHP kernel with synthetic SQLite data, a temporary local CA and explicit client certificate trust. Same Caddy directives with loopback upstream and skipped OS trust installation. Not Docker image execution, router configuration or a physical Android test.','tests':results}
 (ROOT/'tests/https-results.json').write_text(json.dumps(output,indent=2));print(str(output['passed'])+'/'+str(len(results))+' passed')
 shutil.rmtree(TMP)
raise SystemExit(1 if output['failed'] else 0)
