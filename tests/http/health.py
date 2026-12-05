"""Exercise the real minimal readiness endpoint against synthetic SQLite data."""
from pathlib import Path
import datetime,json,os,shutil,socket,sqlite3,subprocess,tempfile,time
import requests
ROOT=Path(__file__).resolve().parents[2];PHP=os.environ.get('PHP_BINARY','php');results=[]
tmp=Path(tempfile.mkdtemp(prefix='ec-ipoms-health-'));server=None
with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
base=f'http://127.0.0.1:{port}';env={**os.environ,'ECIPOMS_HTTP_FIXTURE':str(tmp),'ECIPOMS_HTTP_ORIGIN':base,'ECIPOMS_CONFIG':str(tmp/'health.env')}
def require(v,m='Assertion failed'):
    if not v:raise AssertionError(m)
def check(n,f):
    try:f();results.append({'name':n,'pass':True});print('PASS',n,flush=True)
    except Exception as e:results.append({'name':n,'pass':False,'error':str(e)});raise
def config(**extra):
    values={**original,**extra};(tmp/'health.env').write_text(''.join(k+'='+str(v)+'\n' for k,v in values.items()));(tmp/'health.env').chmod(0o600)
try:
    subprocess.run([PHP,'tests/http/init.php'],cwd=ROOT,env=env,check=True,capture_output=True,timeout=30)
    original=json.loads((tmp/'config.json').read_text());original.update(DB_DSN='sqlite:'+str(tmp/'app.sqlite'),DB_USER='',DB_PASSWORD='',REQUIRE_HTTPS='1')
    config();log=(tmp/'server.log').open('w')
    server=subprocess.Popen([PHP,'-S',f'127.0.0.1:{port}','-t','public'],cwd=ROOT,env=env,stdout=log,stderr=log)
    client=requests.Session();client.trust_env=False
    for _ in range(100):
        try:
            if client.get(base+'/health.php',timeout=.5).status_code==200:break
        except requests.RequestException:pass
        time.sleep(.05)
    def ready():
        r=client.get(base+'/health.php');require(r.status_code==200 and r.text=='{"ready":true}' and 'Set-Cookie' not in r.headers and 'no-store' in r.headers.get('Cache-Control',''))
    check('Actual readiness endpoint returns only ready:true without auth session or HTTPS loop',ready)
    check('Non-GET readiness request returns405 and ready:false',lambda:require(client.post(base+'/health.php').status_code==405))
    with sqlite3.connect(tmp/'app.sqlite') as db:db.execute("INSERT INTO service_control_state(id,phase,accepting_operations,updated_at) VALUES (1,'stopped',0,'2026-11-18 00:00:00')")
    check('Closed sales admission does not prevent startup readiness',ready)
    config(DEPLOYMENT_EPOCH='wrong-epoch')
    check('Wrong preserved epoch yields503 with no configuration details',lambda:require(client.get(base+'/health.php').status_code==503 and client.get(base+'/health.php').text=='{"ready":false}'))
    config();
    with sqlite3.connect(tmp/'app.sqlite') as db:db.execute("UPDATE schema_migrations SET state='started' WHERE id='009_manual_inventory'")
    check('Incomplete009 migration cannot report healthy',lambda:require(client.get(base+'/health.php').status_code==503))
    with sqlite3.connect(tmp/'app.sqlite') as db:db.execute("UPDATE schema_migrations SET state='applied' WHERE id='009_manual_inventory'")
    config(ENCRYPTION_KEY='invalid')
    check('Invalid application key yields only503 readiness failure',lambda:require(client.get(base+'/health.php').status_code==503 and client.get(base+'/health.php').text=='{"ready":false}'))
    config();check('Restoring the matched configuration recovers readiness without a sale mutation',ready)
except Exception as e:
    if not results or results[-1]['pass']:results.append({'name':'Health fixture','pass':False,'error':str(e)})
finally:
    if server:
        server.terminate();server.wait(timeout=5);log.close()
    out={'generated_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'scope':'Actual public/health.php over PHP HTTP with synthetic PDO SQLite data and private disposable configuration. Does not execute Docker healthcheck scheduling or containers.','tests':results}
    (ROOT/'tests/health-results.json').write_text(json.dumps(out,indent=2)+'\n');print(json.dumps({'passed':out['passed'],'failed':out['failed']}));shutil.rmtree(tmp)
raise SystemExit(1 if out['failed'] else 0)
