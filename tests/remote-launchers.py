#!/usr/bin/env python3
"""Run the shipped remote launchers against a disposable fake Docker executable.

This checks actual SH/PowerShell orchestration and refusal/failure behavior. The
Docker, PHP helper, database, Tailscale authentication and Funnel operations are
test doubles. It does not establish a live deployment or public internet access.
Use ECIPOMS_PWSH_BIN to add actual PowerShell execution (Linux runtime is enough
for script logic, but does not prove native Windows/Docker Desktop behavior).
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PWSH = os.getenv('ECIPOMS_PWSH_BIN')
FILES = ['setup-remote.sh','start-remote.sh','stop-remote.sh','setup-remote.ps1',
         'start-remote.ps1','stop-remote.ps1','deploy/remote/launch-common.sh',
         'deploy/remote/launch-common.ps1','start-fresh.sh']
REQUIRED = ['deploy/remote/configure.php','deploy/remote/tunnel-bootstrap.yaml',
            'compose.remote.yaml','deploy/fresh/bootstrap.yaml','deploy/remote/controls.yaml']
FAKE_DOCKER = r'''#!/usr/bin/env python3
import json, os, pathlib, sys
a=sys.argv[1:]; root=pathlib.Path.cwd(); state=pathlib.Path(os.environ['FAKE_STATE'])
with (state/'calls.jsonl').open('a') as f: f.write(json.dumps({'args':a,'remote_host':os.getenv('ECIPOMS_REMOTE_HOST')})+'\n')
joined=' '.join(a)
if os.getenv('FAIL_CONTAINS') and os.environ['FAIL_CONTAINS'] in joined:
 print('Injected failure for orchestration test.',file=sys.stderr); sys.exit(13)
def write(name,text):
 p=root/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(text)
def saved_host():
 p=root/'storage/private/remote-compose.env'
 return next((x.split('=',1)[1] for x in p.read_text().splitlines() if x.startswith('ECIPOMS_REMOTE_HOST=')),'') if p.exists() else ''
def node(): return {'BackendState':'Running','Self':{'DNSName':os.getenv('NODE_HOST','ec-ipoms-fresh-host.example.ts.net.') ,'ID':'fixture-node'}}
def route():
 if os.getenv('OTHER_ROUTE')=='1': return {'TCP':{'443':{'HTTPS':True}},'Web':{'unrelated.example.ts.net:443':{'Handlers':{'/':{'Proxy':'http://127.0.0.1:9999'}}}},'AllowFunnel':{'unrelated.example.ts.net:443':True}}
 p=state/'route.json'; return json.loads(p.read_text()) if p.exists() else {}
def owned(r,active=False,inactive=False):
 if not r:return not active
 host=saved_host()+':443';expected={'TCP':{'443':{'HTTPS':True}},'Web':{host:{'Handlers':{'/':{'Proxy':'http://127.0.0.1:9080'}}}},'AllowFunnel':{host:True}}
 return r==expected and not inactive
if a==['info']:sys.exit(1 if os.getenv('DOCKER_DOWN')=='1' else 0)
if a[:2]==['volume','inspect']:
 name='db-volume' if a[-1].endswith('_ec_ipoms_mysql') else 'tunnel-volume'
 sys.exit(0 if (state/name).exists() else 1)
if a and a[0]=='compose':
 if a[1:] == ['version']:print('Docker Compose fake');sys.exit(0)
 if 'run' in a and 'deploy/remote/configure.php' in a:
  mode=a[-1]; text=sys.stdin.read() if mode in ['prepare','check-node','check-route','mark-active','mark-paused'] else ''
  payload=json.loads(text) if text.strip() else {}
  if os.getenv('HELPER_FAIL')==mode:sys.exit(2)
  if mode=='preflight':
   if os.getenv('OPEN_DAY')=='1':sys.exit(2)
  elif mode=='prepare':
   if payload.get('BackendState')!='Running':sys.exit(2)
   host=payload['Self']['DNSName'].rstrip('.')
   write('storage/private/remote-compose.env','COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_REMOTE_HOST='+host+'\n')
   write('storage/private/remote-app.env','APP_ORIGIN=https://'+host+'\nTRUSTED_PROXY_IPS=172.30.91.3\n')
   write('storage/private/remote.prepared.json','{"fixture":true}\n')
   if (root/'storage/private/control.enabled').exists():write('storage/private/remote-control-app.env','fixture\n')
  elif mode=='validate':
   if not saved_host() or os.getenv('BAD_PROFILE')=='1':sys.exit(2)
  elif mode=='check-node':
   if payload.get('Self',{}).get('DNSName','').rstrip('.')!=saved_host():sys.exit(2)
  elif mode=='check-route':
   if not owned(payload):sys.exit(2)
  elif mode=='mark-active':
   if not owned(payload,active=True):sys.exit(2)
   write('storage/private/remote.enabled','{"fixture":true}\n')
  elif mode=='mark-paused':
   if not owned(payload,inactive=True):sys.exit(2)
   write('storage/private/remote.paused','{"fixture":true}\n')
  else:sys.exit(4)
  print(json.dumps({'mode':mode,'fixture':True}));sys.exit(0)
 if 'up' in a and 'exec' not in a:
  if a[-1]=='remote-tunnel':(state/'tunnel-volume').touch()
  sys.exit(0)
 if 'tailscale' in a:
  i=a.index('tailscale'); t=a[i+1:]
  if t and t[0].startswith('--socket='):t=t[1:]
  if t and t[0]=='up':
   print('Use your own provider browser sign-in (synthetic test fixture).');sys.exit(1 if os.getenv('LOGIN_FAIL')=='1' else 0)
  if t==['status','--json']:print(json.dumps(node()));sys.exit(0)
  if t==['funnel','status','--json']:print(json.dumps(route()));sys.exit(0)
  if t and t[0]=='funnel':
   if t[-1]=='off':
    if os.getenv('OFF_LIES')!='1':(state/'route.json').write_text('{}')
   elif os.getenv('ACTIVATION_LIES')!='1':
    host=saved_host()+':443';(state/'route.json').write_text(json.dumps({'TCP':{'443':{'HTTPS':True}},'Web':{host:{'Handlers':{'/':{'Proxy':'http://127.0.0.1:9080'}}}},'AllowFunnel':{host:True}}))
   print('Synthetic route operation completed.');sys.exit(0)
  sys.exit(5)
 if 'ps' in a:print('fixture service status');sys.exit(0)
 sys.exit(0)
sys.exit(6)
'''

class Fixture:
    def __init__(self, platform, controls=True, **env):
        self.tmp=tempfile.TemporaryDirectory(prefix='ecipoms-remote-launch-')
        self.path=Path(self.tmp.name)/'project';self.path.mkdir()
        self.bin=Path(self.tmp.name)/'bin';self.bin.mkdir()
        self.state=Path(self.tmp.name)/'state';self.state.mkdir()
        self.platform=platform
        for name in FILES:
            target=self.path/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/name,target)
        # These are deliberately doubles; native helper/model verification is a
        # separate suite and does not depend on these fixture contents.
        for name in REQUIRED:self.write(name,'fixture only\n')
        for name in ['fresh-install.complete','fresh-install.started']:self.write('storage/private/'+name,'ec-ipoms-fresh-063\n')
        for name in ['.env','storage/private/worker.env','storage/private/lan-app.env','storage/private/lan-compose.env']:
            self.write(name,'PRIVATE PRESERVED FIXTURE\n')
        if controls:self.write('storage/private/control.enabled','fixture\n')
        (self.state/'db-volume').touch()
        (self.bin/'docker').write_text(FAKE_DOCKER);(self.bin/'docker').chmod(0o755)
        self.env=dict(os.environ,PATH=str(self.bin)+os.pathsep+os.environ['PATH'],FAKE_STATE=str(self.state),**env)
    def write(self,name,text):
        p=self.path/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(text)
    def run(self,script='setup-remote',options=()):
        if self.platform=='SH': command=['sh',str(self.path/(script+'.sh'))]+list(options)
        else:
            mapping={'--build':'-Build','--status':'-Status'}
            command=[PWSH,'-NoLogo','-NoProfile','-NonInteractive','-File',str(self.path/(script+'.ps1'))]+[mapping.get(x,x) for x in options]
        return subprocess.run(command,cwd=self.path,env=self.env,capture_output=True,text=True,timeout=45)
    def calls(self):
        p=self.state/'calls.jsonl';return [json.loads(s) for s in p.read_text().splitlines()] if p.exists() else []
    def reset_calls(self):
        p=self.state/'calls.jsonl'
        if p.exists():p.unlink()
    def commands(self):return [' '.join(x['args']) for x in self.calls()]
    def preserved(self):return {x:(self.path/x).read_bytes() for x in ['.env','storage/private/worker.env','storage/private/lan-app.env','storage/private/lan-compose.env']}
    def __enter__(self):return self
    def __exit__(self,*_):self.tmp.cleanup()

results=[]
def check(platform,name,fn):
    try:fn();results.append({'platform':platform,'name':name,'pass':True})
    except Exception as e:results.append({'platform':platform,'name':name,'pass':False,'error':str(e)})

for platform in ['SH']+(['PowerShell'] if PWSH else []):
    def setup(platform=platform):
        with Fixture(platform) as f:
            before=f.preserved();r=f.run();assert r.returncode==0,r.stderr
            assert f.preserved()==before
            assert (f.path/'storage/private/remote.enabled').is_file()
            cmds=f.commands()
            phases=['configure.php preflight',' up -d --wait','tailscale --socket=/var/run/tailscale/tailscaled.sock up ','configure.php prepare','configure.php check-route','-f compose.remote.yaml up ','funnel --bg --https=443 http://127.0.0.1:9080','configure.php mark-active']
            positions=[next(i for i,c in enumerate(cmds) if p in c) for p in phases]
            assert positions==sorted(positions),positions
            assert not any('controls.yaml' in c or 'control-web' in c or 'control-runner' in c for c in cmds)
            assert all('-p ec-ipoms-fresh-063 ' in c for c in cmds if c.startswith('compose ') and c!='compose version')
            assert not any(t in c for c in cmds for t in [' down ',' reset','seed-demo','bin/console.php keys','volume rm',' prune','--auth-key'])
            assert 'https://ec-ipoms-fresh-host.example.ts.net' in r.stdout
            # Completed repeated setup reports saved configuration without up,
            # login, Funnel mutation or replacing private state.
            f.reset_calls();before=f.preserved();r=f.run();assert r.returncode==0,r.stderr
            assert f.preserved()==before and not any(' up ' in c or 'funnel --bg' in c for c in f.commands())
    check(platform,'initial setup sequencing, one project, data preservation and safe repeat',setup)

    def no_controls(platform=platform):
        with Fixture(platform,controls=False) as f:
            r=f.run();assert r.returncode==0,r.stderr
            assert not any('controls.yaml' in c for c in f.commands())
    check(platform,'no-controls installation remains without controls',no_controls)

    for fault in ['missing-complete','bad-complete','no-db-volume','docker-down','linked-private']:
        def preflight(fault=fault,platform=platform):
            with Fixture(platform) as f:
                if fault=='missing-complete':(f.path/'storage/private/fresh-install.complete').unlink()
                if fault=='bad-complete':f.write('storage/private/fresh-install.complete','another-project')
                if fault=='no-db-volume':(f.state/'db-volume').unlink()
                if fault=='docker-down':f.env['DOCKER_DOWN']='1'
                if fault=='linked-private':
                    original=f.path/'storage/private'; moved=f.path/'storage/private-original';original.rename(moved);original.symlink_to(moved,target_is_directory=True)
                assert f.run().returncode!=0
                assert not any(' up ' in c or 'funnel --bg' in c or 'configure.php prepare' in c for c in f.commands())
        check(platform,'refuses before mutation: '+fault,preflight)

    for env,forbidden in [({'OPEN_DAY':'1'},' up '),({'HELPER_FAIL':'preflight'},' up '),({'LOGIN_FAIL':'1'},'configure.php prepare'),({'HELPER_FAIL':'prepare'},'-f compose.remote.yaml'),({'OTHER_ROUTE':'1'},'-f compose.remote.yaml'),({'FAIL_CONTAINS':'up -d --build'},'funnel --bg'),({'FAIL_CONTAINS':'funnel --bg'},'configure.php mark-active')]:
        def failure(env=env,forbidden=forbidden,platform=platform):
            with Fixture(platform,**env) as f:
                before=f.preserved();r=f.run();assert r.returncode!=0
                assert f.preserved()==before
                assert not (f.path/'storage/private/remote.enabled').exists()
                assert not any(forbidden in c for c in f.commands())
        check(platform,'failure preserves installation: '+repr(env),failure)

    def no_false_active(platform=platform):
        with Fixture(platform,ACTIVATION_LIES='1') as f:
            r=f.run();assert r.returncode!=0
            assert not (f.path/'storage/private/remote.enabled').exists()
            assert 'Funnel reports this route enabled' not in r.stdout
    check(platform,'successful enable command requires actual active-route status',no_false_active)

    def daily(platform=platform):
        with Fixture(platform) as f:
            assert f.run().returncode==0
            f.reset_calls();f.env['ECIPOMS_REMOTE_HOST']='hostile.example'
            r=f.run('start-remote');assert r.returncode==0,r.stderr
            ups=[x for x in f.calls() if 'up' in x['args'] and 'exec' not in x['args']]
            assert len(ups)==2 and all('--wait' in x['args'] and '--no-build' in x['args'] for x in ups)
            assert '--no-recreate' in ups[0]['args'] and '--no-recreate' not in ups[1]['args']
            assert ups[-1]['remote_host']=='ec-ipoms-fresh-host.example.ts.net'
            f.reset_calls();assert f.run('start-remote',['--status']).returncode==0
            assert not any(' up ' in c or 'funnel --bg' in c or 'mark-active' in c for c in f.commands())
    check(platform,'daily startup retains saved hostname; status does not start or publish',daily)

    for fault in ['missing-tunnel-volume','bad-profile','changed-node','unrelated-route']:
        def daily_refusal(fault=fault,platform=platform):
            with Fixture(platform) as f:
                assert f.run().returncode==0
                f.reset_calls()
                if fault=='missing-tunnel-volume':(f.state/'tunnel-volume').unlink()
                if fault=='bad-profile':f.env['BAD_PROFILE']='1'
                if fault=='changed-node':f.env['NODE_HOST']='different.example.ts.net.'
                if fault=='unrelated-route':f.env['OTHER_ROUTE']='1'
                assert f.run('start-remote').returncode!=0
                assert not any('-f compose.remote.yaml up' in c or 'funnel --bg' in c for c in f.commands())
        check(platform,'daily startup refuses '+fault,daily_refusal)

    def pause(platform=platform):
        with Fixture(platform) as f:
            assert f.run().returncode==0
            f.reset_calls();before=f.preserved();r=f.run('stop-remote');assert r.returncode==0,r.stderr
            assert (f.path/'storage/private/remote.paused').is_file()
            assert f.preserved()==before
            assert any('funnel --bg --https=443 http://127.0.0.1:9080 off' in c for c in f.commands())
            assert not any(' up ' in c or ' down ' in c or ' reset' in c for c in f.commands())
    check(platform,'pause disables only the owned public route and retains data',pause)

    def no_false_pause(platform=platform):
        with Fixture(platform) as f:
            assert f.run().returncode==0
            f.reset_calls();f.env['OFF_LIES']='1';r=f.run('stop-remote');assert r.returncode!=0
            assert not (f.path/'storage/private/remote.paused').exists()
            assert 'public route is paused' not in r.stdout
    check(platform,'pause requires confirmed inactive route status',no_false_pause)

    def bad_options(platform=platform):
        with Fixture(platform) as f:
            assert f.run('setup-remote',['--reset']).returncode!=0
            assert f.run('start-remote',['--build','--status']).returncode!=0
            assert f.run('stop-remote',['--reset']).returncode!=0
            assert not f.calls()
    check(platform,'invalid options refuse before Docker calls',bad_options)

def old_launcher_guard():
    with Fixture('SH') as f:
        f.write('storage/private/remote.prepared.json','{}')
        assert f.run('start-fresh').returncode!=0
        assert not f.calls()
check('SH','LAN launcher cannot silently revert a prepared remote origin',old_launcher_guard)

report={'suite':'Remote launcher orchestration','scope':__doc__.strip(),
        'runtimes':['POSIX sh']+([subprocess.check_output([PWSH,'-NoLogo','-NoProfile','-Command','$PSVersionTable.PSVersion.ToString()'],text=True).strip()] if PWSH else []),
        'powershell_execution':bool(PWSH),'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'cases':results}
print(json.dumps(report,indent=2))
raise SystemExit(1 if report['failed'] else 0)
