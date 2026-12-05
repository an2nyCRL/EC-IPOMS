#!/usr/bin/env python3
"""Execute the real fresh shell scripts against a disposable fake Docker CLI.

No Docker daemon, image build, PHP service, database, SMTP, device or certificate
trust is exercised. Native PHP helper and Compose model checks are separate.
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
FILES = ['setup-fresh.sh', 'start-fresh.sh', 'compose.fresh.yaml',
         'compose.controls.yaml', 'deploy/fresh/bootstrap.yaml',
         'deploy/fresh/configure.php', 'deploy/fresh/controls-ready.yaml']
FAKE_DOCKER = r'''#!/usr/bin/env python3
import json, os, pathlib, sys
a=sys.argv[1:]; root=pathlib.Path.cwd(); state=pathlib.Path(os.environ['FAKE_STATE']); state.mkdir(exist_ok=True)
with (state/'calls.jsonl').open('a') as f: f.write(json.dumps({'args':a,'host':os.getenv('ECIPOMS_LAN_HOST'),'port':os.getenv('ECIPOMS_HTTPS_PORT')})+'\n')
joined=' '.join(a)
def out(s=''): print(s) if s else None
def write(p,s):
 p=root/p; p.parent.mkdir(parents=True,exist_ok=True); p.write_text(s)
if os.getenv('FAIL_CONTAINS') and os.environ['FAIL_CONTAINS'] in joined: sys.exit(13)
if a==['info']: sys.exit(1 if os.getenv('DOCKER_DOWN')=='1' else 0)
if a[:2]==['ps','-aq']:
 selected='label=com.docker.compose.project='+os.getenv('EXISTING_PROJECT_NAME','ec-ipoms-fresh-063')
 out(os.getenv('EXISTING_PROJECT','') if selected in a else ''); sys.exit(0)
if a[:2]==['volume','ls']: out(os.getenv('EXISTING_VOLUMES','')); sys.exit(0)
if a[:2]==['volume','inspect']: sys.exit(0 if (state/'volume').exists() else 1)
if a[:2]==['network','ls']:
 out('abcdef' if '-q' in a else os.getenv('EXISTING_NETWORKS','bridge')); sys.exit(0)
if a[:2]==['network','inspect']: out(os.getenv('SUBNETS','172.17.0.0/16\n172.30.85.0/24')); sys.exit(0)
if a[:2]==['ps','--format']: out(os.getenv('PORTS','')); sys.exit(0)
if a and a[0]=='compose':
 if 'up' in a:
  if a[-1]=='db': (state/'volume').touch()
  sys.exit(0)
 if 'cp' in a:
  if os.getenv('CERT_FAIL')=='1': sys.exit(1)
  write(pathlib.Path(a[-1]),'SYNTHETIC PUBLIC CERTIFICATE FIXTURE\n'); sys.exit(0)
 if 'run' in a:
  if 'keys' in a:
   write(pathlib.Path('.env'),'APP_ENV=development\nAPP_ORIGIN=http://localhost:8088\n')
   write(pathlib.Path('storage/private/worker.env'),'MAIL_TRANSPORT=file\n')
  if 'seed-demo' in a: write(pathlib.Path('storage/private/demo-access.json'),'[]\n')
  if 'seed-demo-owner' in a: write(pathlib.Path('storage/private/demo-owner-access.json'),'{}\n')
  if 'configure-lan' in a:
   host=next(x.split('=',1)[1] for x in a if x.startswith('--host=')); port=next(x.split('=',1)[1] for x in a if x.startswith('--port='))
   write(pathlib.Path('storage/private/lan-app.env'),f'APP_ORIGIN=https://{host}:{port}\nTRUSTED_PROXY_IPS=172.30.85.2\n')
   write(pathlib.Path('storage/private/lan-compose.env'),f'COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_LAN_HOST={host}\nECIPOMS_HTTPS_PORT={port}\n')
  if 'deploy/fresh/configure.php' in a and a[-1]=='network':
   p=root/'storage/private/lan-app.env'; p.write_text(p.read_text().replace('172.30.85.2','172.30.91.2'))
  if 'configure-controls' in a:
   for name in ['control-app.env','control-worker.env','control-install.mysql.sql']: write(pathlib.Path('storage/private')/name,'private fixture\n')
  if 'enable-controls' in a: write(pathlib.Path('storage/private/control.enabled'),'1\n')
  sys.exit(0)
 sys.exit(0)
sys.exit(0)
'''

results = []
def check(name, fn):
    try:
        fn()
        results.append({'name': name, 'pass': True})
    except Exception as error:
        results.append({'name': name, 'pass': False, 'error': str(error)})

class Fixture:
    def __init__(self, **overrides):
        self.tmp=tempfile.TemporaryDirectory(prefix='ecipoms-fresh-test-')
        self.path=Path(self.tmp.name)/'project'; self.path.mkdir()
        self.bin=Path(self.tmp.name)/'bin'; self.bin.mkdir()
        self.state=Path(self.tmp.name)/'state'; self.state.mkdir()
        for name in FILES:
            target=self.path/name; target.parent.mkdir(parents=True,exist_ok=True); shutil.copyfile(ROOT/name,target)
        (self.bin/'docker').write_text(FAKE_DOCKER); (self.bin/'docker').chmod(0o755)
        (self.bin/'sleep').write_text('#!/bin/sh\nexit 0\n'); (self.bin/'sleep').chmod(0o755)
        (self.bin/'lsof').write_text('#!/bin/sh\n[ "${HOST_PORT_BUSY:-0}" = 1 ]\n'); (self.bin/'lsof').chmod(0o755)
        self.env=dict(os.environ,PATH=str(self.bin)+os.pathsep+os.environ['PATH'],FAKE_STATE=str(self.state),**overrides)
    def run(self, script='setup-fresh.sh', args=None):
        return subprocess.run(['sh',str(self.path/script)]+(args if args is not None else ['--host=192.168.1.50']),cwd=self.path,env=self.env,text=True,capture_output=True,timeout=30)
    def calls(self):
        p=self.state/'calls.jsonl'
        return [json.loads(x) for x in p.read_text().splitlines()] if p.exists() else []
    def write(self,name,value='x'):
        p=self.path/name; p.parent.mkdir(parents=True,exist_ok=True); p.write_text(value)
    def __enter__(self): return self
    def __exit__(self,*_): self.tmp.cleanup()

def refused(**env):
    with Fixture(**env) as f:
        r=f.run(); assert r.returncode!=0,r.stdout
        assert not any('up' in x['args'] or 'build' in x['args'] or 'run' in x['args'] for x in f.calls())
        assert not (f.path/'storage/private').exists()

def first_run():
    with Fixture() as f:
        r=f.run(); assert r.returncode==0,r.stderr
        calls=f.calls(); commands=[' '.join(x['args']) for x in calls]
        assert (f.path/'storage/private/fresh-install.complete').is_file()
        assert (f.path/'ecipoms-local-ca.crt').is_file()
        for cmd in commands:
            if cmd.startswith('compose ') and cmd!='compose version': assert '-p ec-ipoms-fresh-063 ' in cmd
        stages=[' keys','configure.php prepare',' migrate ',' seed-demo ',' seed-demo-owner ',' configure-lan ','configure.php network']
        positions=[next(i for i,c in enumerate(commands) if s in c+' ') for s in stages]
        assert positions==sorted(positions),positions
        ups=[c for c in commands if ' up ' in c]
        assert len(ups)==2 and all('--wait' in c for c in ups)
        assert 'compose.controls.yaml' not in ups[-1] and 'controls-ready.yaml' not in ups[-1]
        assert not any('configure-controls' in c or 'enable-controls' in c or 'exec -T db' in c for c in commands)
        assert 'seed-demo-owner' not in r.stdout and 'private/demo-owner-access.json' in r.stdout
        assert not any(' down ' in c or ' prune' in c or 'volume rm' in c or ' --service-ports' in c for c in commands)
        # Repeating completed setup has no Docker effects or credential writes.
        before=len(calls); app=(f.path/'.env').read_bytes(); second=f.run()
        assert second.returncode==0 and len(f.calls())==before and (f.path/'.env').read_bytes()==app
        assert 'already completed' in second.stdout

check('isolated default setup without controls, readiness and harmless completed repeat',first_run)

def previous_failed_project_is_preserved():
    with Fixture(EXISTING_PROJECT='old-failed-app-container',
                 EXISTING_PROJECT_NAME='ec-ipoms-clean-demo',
                 EXISTING_VOLUMES='ec-ipoms-clean-demo_ec_ipoms_mysql\nec-ipoms-clean-demo_ec_ipoms_runtime',
                 EXISTING_NETWORKS='ec-ipoms-clean-demo_backend',
                 SUBNETS='172.17.0.0/16\n172.30.87.0/24',
                 PORTS='0.0.0.0:8445->8443/tcp') as f:
        result=f.run(); assert result.returncode==0,result.stderr
        commands=[' '.join(call['args']) for call in f.calls()]
        assert any('label=com.docker.compose.project=ec-ipoms-fresh-063' in command for command in commands)
        assert all('ec-ipoms-clean-demo' not in command for command in commands)
        assert all('-p ec-ipoms-fresh-063 ' in command for command in commands
                   if command.startswith('compose ') and command!='compose version')
        assert not any(' down ' in command or ' prune' in command or 'volume rm' in command for command in commands)
        assert (f.path/'storage/private/fresh-install.complete').read_text()=='ec-ipoms-fresh-063\n'
        assert 'https://192.168.1.50:8447' in result.stdout
        assert 'TRUSTED_PROXY_IPS=172.30.91.2' in (f.path/'storage/private/lan-app.env').read_text()
check('v0.6.3 setup coexists with the retained v0.6.2 project, volume, network and port without targeting them',previous_failed_project_is_preserved)

def without_controls():
    with Fixture() as f:
        r=f.run(args=['--host=10.0.0.22','--port=9444','--controls=0']); assert r.returncode==0,r.stderr
        commands=[' '.join(x['args']) for x in f.calls()]
        assert not any('configure-controls' in c or 'enable-controls' in c or 'exec -T db' in c for c in commands)
        assert not (f.path/'storage/private/control.enabled').exists()
        assert 'https://10.0.0.22:9444' in r.stdout
check('legacy legacy no-controls option and custom port',without_controls)

for name,env in [
    ('existing labeled project',{'EXISTING_PROJECT':'container-id'}),
    ('existing unlabeled expected volume',{'EXISTING_VOLUMES':'ec-ipoms-fresh-063_ec_ipoms_mysql'}),
    ('existing other project volume suffix',{'EXISTING_VOLUMES':'ec-ipoms-fresh-063_custom'}),
    ('existing fresh network',{'EXISTING_NETWORKS':'ec-ipoms-fresh-063_backend'}),
    ('exact subnet collision',{'SUBNETS':'172.30.91.0/24'}),
    ('enclosing subnet collision',{'SUBNETS':'172.16.0.0/12'}),
    ('contained subnet collision',{'SUBNETS':'172.30.91.128/25'}),
    ('Docker published port collision',{'PORTS':'0.0.0.0:8447->443/tcp'}),
    ('host listener collision',{'HOST_PORT_BUSY':'1'}),
    ('Docker unavailable',{'DOCKER_DOWN':'1'}),
]: check('refuses '+name,lambda e=env:refused(**e))

for args in [[],['--host=8.8.8.8'],['--host=127.0.0.1'],['--host=https://192.168.1.50'],['--host=192.168.01.2'],['--host=192.168.1.500'],['--host=192.168.1.5','--port=08447'],['--host=192.168.1.5','--port=65536'],['--host=192.168.1.5','--port=abc'],['--host=192.168.1.5','--controls=2'],['--host=192.168.1.5','--reset']]:
    def invalid(a=args):
        with Fixture() as f:
            assert f.run(args=a).returncode!=0
            assert not f.calls()
    check('rejects options '+repr(args),invalid)

for name in ['.env','storage/private/worker.env']:
    def existing(n=name):
        with Fixture() as f:
            f.write(n,'preserve me'); assert f.run().returncode!=0
            assert (f.path/n).read_text()=='preserve me' and not f.calls()
    check('preserves preexisting '+name,existing)

def symlink_guard():
    with Fixture() as f:
        (f.path/'storage').symlink_to(f.state,target_is_directory=True)
        assert f.run().returncode!=0 and not f.calls()
check('refuses linked storage',symlink_guard)

def forged_complete():
    with Fixture() as f:
        f.write('storage/private/fresh-install.complete','wrong-project')
        assert f.run().returncode!=0 and not f.calls()
check('invalid completion marker does not claim completed setup',forged_complete)

for fail,forbidden in [('composer install','bin/console.php keys'),('bin/console.php migrate','bin/console.php seed-demo'),('bin/console.php doctor','audit-check'),('up -d --build',' cp ')]:
    def interrupted(fail=fail,forbidden=forbidden):
        with Fixture(FAIL_CONTAINS=fail) as f:
            r=f.run(); assert r.returncode!=0
            commands=[' '.join(x['args']) for x in f.calls()]
            assert not any(forbidden in c for c in commands)
            assert not (f.path/'storage/private/fresh-install.complete').exists()
            assert (f.path/'storage/private/fresh-install.started').exists()
            old=list(commands); assert f.run().returncode!=0
            assert [' '.join(x['args']) for x in f.calls()]==old
    check('halts without reset after '+fail,interrupted)

def cert_failure():
    with Fixture(CERT_FAIL='1') as f:
        assert f.run().returncode!=0
        assert not (f.path/'storage/private/fresh-install.complete').exists()
        assert sum('cp' in c['args'] for c in f.calls())==15
        assert (f.path/'storage/private/demo-owner-access.json').exists()
check('bounded CA retry preserves completed data on failure',cert_failure)

def later_launch():
    with Fixture() as f:
        assert f.run().returncode==0
        (f.state/'calls.jsonl').unlink()
        f.env.update(ECIPOMS_LAN_HOST='wrong.example',ECIPOMS_HTTPS_PORT='1234')
        r=f.run(script='start-fresh.sh',args=[]); assert r.returncode==0,r.stderr
        ups=[x for x in f.calls() if 'up' in x['args']]
        assert len(ups)==1 and '--no-build' in ups[0]['args'] and '--wait' in ups[0]['args']
        assert ups[0]['host']=='192.168.1.50' and ups[0]['port']=='8447'
        (f.state/'calls.jsonl').unlink()
        assert f.run(script='start-fresh.sh',args=['--status']).returncode==0
        assert not any('up' in x['args'] for x in f.calls())
check('daily launcher preserves profile values and status is read-only',later_launch)

def legacy_control_marker():
    with Fixture() as f:
        assert f.run().returncode==0
        f.write('storage/private/control.enabled','retained historical marker\n')
        (f.state/'calls.jsonl').unlink()
        r=f.run(script='start-fresh.sh',args=[]); assert r.returncode==0,r.stderr
        assert not any('controls.yaml' in x['args'] or 'control-web' in x['args'] or 'control-runner' in x['args'] for x in f.calls())
        assert (f.path/'storage/private/control.enabled').read_text()=='retained historical marker\n'
check('daily start ignores a retained control marker without modifying it',legacy_control_marker)

for fault in ['volume','proxy','project']:
    def start_fault(fault=fault):
        with Fixture() as f:
            assert f.run().returncode==0
            (f.state/'calls.jsonl').unlink()
            if fault=='volume': (f.state/'volume').unlink()
            if fault=='proxy': f.write('storage/private/lan-app.env','TRUSTED_PROXY_IPS=172.30.85.2\n')
            if fault=='project': f.write('storage/private/lan-compose.env','COMPOSE_PROJECT_NAME=ec-ipoms-development\n')
            assert f.run(script='start-fresh.sh',args=[]).returncode!=0
            assert not any('up' in x['args'] for x in f.calls())
    check('daily launcher refuses invalid '+fault,start_fault)

report={'suite':'Fresh shell orchestration and guards','scope':__doc__.strip(),
        'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'cases':results}
print(json.dumps(report,indent=2))
raise SystemExit(1 if report['failed'] else 0)
