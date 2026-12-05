"""Parse actual Compose models using only disposable synthetic configuration."""
from pathlib import Path
import datetime,json,os,shutil,subprocess,tempfile
ROOT=Path(__file__).resolve().parents[1]; CLI=os.environ.get('COMPOSE_BINARY','docker-compose'); results=[]
def require(v,m='Assertion failed'):
    if not v:raise AssertionError(m)
def check(n,f):
    try:f();results.append({'name':n,'pass':True});print('PASS',n)
    except Exception as e:results.append({'name':n,'pass':False,'error':str(e)});print('FAIL',n,str(e))
with tempfile.TemporaryDirectory(prefix='ecipoms-compose-model-') as tmp:
    p=Path(tmp);(p/'storage/private').mkdir(parents=True)
    for name in ['compose.yaml','compose.lan.yaml','compose.controls.yaml']:
        shutil.copyfile(ROOT/name,p/name)
    for name in ['lan-app.env','worker.env','control-app.env','control-worker.env']:(p/'storage/private'/name).write_text('SYNTHETIC_ONLY=1\n')
    envfile=p/'storage/private/lan-compose.env';envfile.write_text('COMPOSE_PROJECT_NAME=ec-ipoms-existing-shop\nECIPOMS_LAN_HOST=192.0.2.15\n')
    env={k:v for k,v in os.environ.items() if not k.startswith(('ECIPOMS_','COMPOSE_'))}
    def parse(files,empty=False):
        args=[CLI,'--project-directory',tmp,'--env-file',str(p/'empty.env' if empty else envfile)]
        for file in files:args+=['-f',str(p/file)]
        result=subprocess.run(args+['config','--format','json'],cwd=p,env=env,capture_output=True,text=True,timeout=20)
        if empty:return result
        require(result.returncode==0,result.stderr);return json.loads(result.stdout)
    dev=parse(['compose.yaml']);lan=parse(['compose.lan.yaml']);ctl=parse(['compose.lan.yaml','compose.controls.yaml'])
    check('Development app binds loopback and database has no published port',lambda:(require(dev['services']['app']['ports'][0]['host_ip']=='127.0.0.1'),require(not dev['services']['db'].get('ports'))))
    check('LAN and optional controls expose only the HTTPS proxy',lambda:[require({k for k,v in model['services'].items() if v.get('ports')}=={'proxy'}) for model in [lan,ctl]])
    check('Both models retain the configured existing MySQL volume identity',lambda:[require(model['volumes']['ec_ipoms_mysql']['name']=='ec-ipoms-existing-shop_ec_ipoms_mysql') for model in [lan,ctl]])
    check('Optional overlay adds only independent control web and runner services',lambda:require(set(ctl['services'])=={'db','app','mail-worker','proxy','control-web','control-runner'}))
    def socket_boundary():
        holders=[]
        for name,service in ctl['services'].items():
            if any(v['target']=='/var/run/docker.sock' for v in service.get('volumes',[])):holders.append(name)
        require(holders==['control-runner']);r=ctl['services']['control-runner']
        require(r['read_only'] and r['cap_drop']==['ALL'] and 'no-new-privileges:true' in r['security_opt'])
        require(r['logging']['options']=={'max-size':'5m','max-file':'3'})
    check('Only the constrained runner mounts the privileged socket with bounded logs',socket_boundary)
    def profiles():
        s=ctl['services'];require(s['control-web']['environment']['ECIPOMS_SURFACE']=='control')
        for name in ['app','control-web']:
            mounts={v['target']:v for v in s[name]['volumes']}
            require(mounts['/run/ecipoms/app.env']['source'].endswith('/control-app.env') and mounts['/run/ecipoms/app.env']['read_only'])
            require(mounts['/app/storage']['source']=='ec_ipoms_runtime')
        require(len(s['control-runner']['volumes'])==2)
        require(any(v['target']=='/run/ecipoms/control-worker.env' and v['read_only'] for v in s['control-runner']['volumes']))
        require(any(v['target']=='/run/ecipoms/worker.env' and v['read_only'] for v in s['mail-worker']['volumes']))
    check('App/control share sessions and profile while mail/runner keep separate private profiles',profiles)
    check('App target carries opt-in label and readiness healthcheck',lambda:(require(ctl['services']['app']['labels']['ecipoms.control']=='pos-service'),require(ctl['services']['app']['healthcheck']['test']==['CMD','php','/app/bin/container-health.php'])))
    check('Proxy waits for control health and uses the separate routing file',lambda:(require(ctl['services']['proxy']['depends_on']['control-web']['condition']=='service_healthy'),require(any(v['target']=='/etc/caddy/Caddyfile' and v['source'].endswith('/deploy/controls/Caddyfile') for v in ctl['services']['proxy']['volumes']))))
    (p/'empty.env').write_text('')
    check('Missing required LAN host rejects model before daemon operations',lambda:require(parse(['compose.lan.yaml'],empty=True).returncode!=0))
version=subprocess.run([CLI,'version'],capture_output=True,text=True,timeout=10).stdout.strip()
report={'generated_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'version':version,'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'scope':'Official Compose CLI parses actual development, standalone LAN and optional control models with disposable synthetic profiles. No Docker daemon/socket, image build/start, actual credentials/volume, network or device was used.','tests':results}
(ROOT/'tests/compose-results.json').write_text(json.dumps(report,indent=2)+'\n')
raise SystemExit(1 if report['failed'] else 0)
