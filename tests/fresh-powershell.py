#!/usr/bin/env python3
"""Execute native PowerShell scripts against disposable fake Docker fixtures.

Set ECIPOMS_PWSH to a PowerShell executable. The executed runtime/platform is
reported. This does not run Windows/NTFS when executed on Linux, build Docker
images, start MySQL, trust certificates, or send email.
"""
import ast
import json
import os
from pathlib import Path
import platform
import shutil
import socket
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PWSH = os.getenv('ECIPOMS_PWSH', 'pwsh')
FILES = ['setup-fresh.ps1', 'start-fresh.ps1', 'compose.fresh.yaml',
         'compose.controls.yaml', 'deploy/fresh/bootstrap.yaml',
         'deploy/fresh/configure.php', 'deploy/fresh/controls-ready.yaml']
# Reuse only the declared fixture string; importing would execute the shell suite.
tree = ast.parse((ROOT / 'tests/fresh-install.py').read_text())
FAKE_DOCKER = next(ast.literal_eval(n.value) for n in tree.body if isinstance(n, ast.Assign)
                   and any(isinstance(t, ast.Name) and t.id == 'FAKE_DOCKER' for t in n.targets))
FAKE_DOCKER = FAKE_DOCKER.replace("if a==['info']: sys.exit(1 if os.getenv('DOCKER_DOWN')=='1' else 0)",
    "if a and a[0]=='info':\n out(os.getenv('ENGINE_TYPE','linux')); sys.exit(1 if os.getenv('DOCKER_DOWN')=='1' else 0)")
FAKE_DOCKER = FAKE_DOCKER.replace("if a and a[0]=='compose':", "if a and a[0]=='compose':\n if 'exec' in a and 'db' in a: (state/'sql-stdin.bin').write_bytes(sys.stdin.buffer.read()); sys.exit(0)")
FAKE_DOCKER = FAKE_DOCKER.replace("joined=' '.join(a)", "joined=' '.join(a)\nif os.getenv('COMPOSE_STDERR')=='1' and a and a[0]=='compose': print('Synthetic successful Compose progress/warning',file=sys.stderr)")
FAKE_DOCKER = FAKE_DOCKER.replace("for name in ['control-app.env','control-worker.env','control-install.mysql.sql']: write(pathlib.Path('storage/private')/name,'private fixture\\n')",
    "for name in ['control-app.env','control-worker.env','control-install.mysql.sql']: write(pathlib.Path('storage/private')/name,os.environ['FAKE_SQL'] if name.endswith('.sql') else 'private fixture\\n')")
SQL = "-- Synthetic UTF-8 fixture: caf\u00e9 \u20b1\nSELECT 'literal $NOT_A_HOST_COMMAND';\n"
results = []

def check(name, fn):
    try:
        fn()
        results.append({'name': name, 'pass': True})
    except Exception as error:
        results.append({'name': name, 'pass': False, 'error': str(error)})

class Fixture:
    def __init__(self, **overrides):
        self.tmp = tempfile.TemporaryDirectory(prefix='ecipoms-fresh-ps-test-')
        self.path = Path(self.tmp.name) / 'project with spaces'; self.path.mkdir()
        self.bin = Path(self.tmp.name) / 'bin'; self.bin.mkdir()
        self.state = Path(self.tmp.name) / 'state'; self.state.mkdir()
        for name in FILES:
            target=self.path/name; target.parent.mkdir(parents=True,exist_ok=True); shutil.copyfile(ROOT/name,target)
        (self.bin/'docker').write_text(FAKE_DOCKER); (self.bin/'docker').chmod(0o755)
        self.env = dict(os.environ, PATH=str(self.bin)+os.pathsep+os.environ['PATH'],
                        FAKE_STATE=str(self.state), FAKE_SQL=SQL)
        self.env.update(overrides)
    def run(self, script='setup-fresh.ps1', args=None, command=None):
        invocation = [PWSH, '-NoLogo', '-NoProfile', '-NonInteractive']
        if command is None:
            invocation += ['-File', str(self.path/script)] + (args if args is not None else ['-Address','192.168.1.50'])
        else:
            invocation += ['-Command', command]
        return subprocess.run(invocation, cwd=self.path, env=self.env, text=True, capture_output=True, timeout=60)
    def calls(self):
        p=self.state/'calls.jsonl'
        return [json.loads(x) for x in p.read_text().splitlines()] if p.exists() else []
    def write(self, name, value='x'):
        p=self.path/name; p.parent.mkdir(parents=True,exist_ok=True); p.write_text(value)
    def __enter__(self): return self
    def __exit__(self,*_): self.tmp.cleanup()

def first_run():
    with Fixture() as f:
        r=f.run(); assert r.returncode==0,r.stderr
        calls=f.calls(); commands=[' '.join(x['args']) for x in calls]
        assert (f.path/'storage/private/fresh-install.complete').read_bytes()==b'ec-ipoms-fresh-063\n'
        assert (f.path/'ecipoms-local-ca.crt').is_file()
        for cmd in commands:
            if cmd.startswith('compose ') and cmd!='compose version': assert '-p ec-ipoms-fresh-063 ' in cmd
        stages=[' keys','configure.php prepare',' migrate ',' seed-demo ',' seed-demo-owner ',' configure-lan ','configure.php network',' doctor ',' audit-check ',' mail-check ']
        positions=[next(i for i,c in enumerate(commands) if s in c+' ') for s in stages]
        assert positions==sorted(positions)
        assert len([c for c in commands if ' up ' in c])==2
        final=next(c for c in commands if ' up -d --build' in c)
        assert 'compose.controls.yaml' not in final and 'controls-ready.yaml' not in final and '--wait' in final
        assert not any('configure-controls' in c or 'enable-controls' in c or 'exec -T db' in c for c in commands)
        assert not any(' down ' in c or ' prune' in c or 'volume rm' in c for c in commands)
        assert not (f.state/'sql-stdin.bin').exists(), 'Fresh setup must not grant a retired controller account'
        assert 'caf\u00e9' not in r.stdout and 'NOT_A_HOST_COMMAND' not in r.stdout
        assert all('caf\u00e9' not in c and 'NOT_A_HOST_COMMAND' not in c for c in commands)
        app=(f.path/'.env').read_bytes(); before=len(calls)
        repeated=f.run(); assert repeated.returncode==0,repeated.stderr
        assert len(f.calls())==before and (f.path/'.env').read_bytes()==app
        assert 'already completed' in repeated.stdout
check('complete setup ordering without controller SQL, private marker and harmless repeat',first_run)

def alongside_failed_old_project():
    with Fixture(
        EXISTING_PROJECT='old-failed-app-container',
        EXISTING_PROJECT_NAME='ec-ipoms-clean-demo',
        EXISTING_VOLUMES='ec-ipoms-clean-demo_ec_ipoms_mysql\nec-ipoms-clean-demo_ec_ipoms_runtime',
        EXISTING_NETWORKS='bridge\nec-ipoms-clean-demo_backend',
        SUBNETS='172.17.0.0/16\n172.30.87.0/24',
        PORTS='0.0.0.0:8445->8443/tcp',
    ) as f:
        old_fixture=f.state/'old-project-preserved.json'
        old_fixture.write_text('{"project":"ec-ipoms-clean-demo","database":"retained"}\n')
        before=old_fixture.read_bytes()
        r=f.run(); assert r.returncode==0,r.stderr
        assert old_fixture.read_bytes()==before
        assert (f.path/'storage/private/fresh-install.complete').read_text()=='ec-ipoms-fresh-063\n'
        assert 'https://192.168.1.50:8447' in r.stdout
        calls=f.calls()
        assert any(x['args']==['ps','-aq','--filter','label=com.docker.compose.project=ec-ipoms-fresh-063'] for x in calls)
        assert any(x['args']==['volume','inspect','ec-ipoms-fresh-063_ec_ipoms_mysql'] for x in calls)
        for x in calls:
            a=x['args']
            if a and a[0]=='compose' and a[1:]!=['version']:
                assert '-p' in a and a[a.index('-p')+1]=='ec-ipoms-fresh-063',a
            assert not any('ec-ipoms-clean-demo' in value for value in a),a
            assert not any(value in {'down','prune','rm'} for value in a),a
        assert any('--project=ec-ipoms-fresh-063' in x['args'] for x in calls)
check('retained v0.6.2 project, subnet and 8445 port coexist without old-project mutation',alongside_failed_old_project)

def successful_stderr():
    with Fixture(COMPOSE_STDERR='1') as f:
        r=f.run(); assert r.returncode==0,r.stderr
        assert 'Synthetic successful Compose progress/warning' in r.stderr
        assert (f.path/'storage/private/fresh-install.complete').is_file()
        assert not (f.state/'sql-stdin.bin').exists(), 'Fresh setup must not issue retired controller grants'
        r=f.run(script='start-fresh.ps1',args=[]); assert r.returncode==0,r.stderr
        assert 'Synthetic successful Compose progress/warning' in r.stderr
check('successful native Compose stderr does not abort setup or daily start',successful_stderr)

def without_controls():
    with Fixture() as f:
        r=f.run(args=['-Address','10.0.0.22','-Port','9444','-NoControls']); assert r.returncode==0,r.stderr
        commands=[' '.join(x['args']) for x in f.calls()]
        assert not any('configure-controls' in c or 'enable-controls' in c or 'exec -T db' in c for c in commands)
        assert 'https://10.0.0.22:9444' in r.stdout
check('legacy no-controls option and custom port',without_controls)

def refused(**env):
    with Fixture(**env) as f:
        r=f.run(); assert r.returncode!=0
        assert not any('up' in x['args'] or 'build' in x['args'] or 'run' in x['args'] for x in f.calls())
        assert not (f.path/'storage/private').exists()

for name, env in [
    ('Docker unavailable',{'DOCKER_DOWN':'1'}),
    ('Windows rather than Linux container engine',{'ENGINE_TYPE':'windows'}),
    ('existing project',{'EXISTING_PROJECT':'container-id'}),
    ('existing database volume',{'EXISTING_VOLUMES':'ec-ipoms-fresh-063_ec_ipoms_mysql'}),
    ('existing network',{'EXISTING_NETWORKS':'ec-ipoms-fresh-063_backend'}),
    ('exact overlapping subnet',{'SUBNETS':'172.30.91.0/24'}),
    ('enclosing overlapping subnet',{'SUBNETS':'172.16.0.0/12'}),
    ('contained overlapping subnet',{'SUBNETS':'172.30.91.128/25'}),
    ('occupied published Docker port',{'PORTS':'0.0.0.0:8447->443/tcp'}),
]: check('refuses '+name,lambda e=env:refused(**e))

def occupied_native_port():
    with socket.socket() as listener, Fixture() as f:
        listener.bind(('127.0.0.1',0)); listener.listen()
        port=listener.getsockname()[1]
        r=f.run(args=['-Address','192.168.1.50','-Port',str(port)])
        assert r.returncode!=0 and not (f.path/'storage/private').exists()
        assert 'host listener' in r.stderr
check('refuses real host TCP listener before mutation',occupied_native_port)

for args in [[],['-Address','8.8.8.8'],['-Address','127.0.0.1'],['-Address','https://192.168.1.50'],['-Address','192.168.01.2'],['-Address','192.168.1.500'],['-Address','192.168.1.5','-Port','08447'],['-Address','192.168.1.5','-Port','65536'],['-Address','192.168.1.5','-Reset']]:
    def invalid(a=args):
        with Fixture() as f:
            assert f.run(args=a).returncode!=0 and not f.calls()
    check('rejects invalid options '+repr(args),invalid)

for name in ['.env','storage/private/worker.env']:
    def existing(n=name):
        with Fixture() as f:
            f.write(n,'preserve me'); assert f.run().returncode!=0
            assert (f.path/n).read_text()=='preserve me' and not f.calls()
    check('preserves existing '+name,existing)

def linked_storage():
    with Fixture() as f:
        (f.path/'storage').symlink_to(f.state,target_is_directory=True)
        assert f.run().returncode!=0 and not f.calls()
check('refuses linked private storage',linked_storage)

for fail, forbidden in [('composer install','bin/console.php keys'),('bin/console.php migrate','bin/console.php seed-demo'),('bin/console.php doctor','audit-check'),('up -d --build',' cp ')]:
    def interrupted(fail=fail,forbidden=forbidden):
        with Fixture(FAIL_CONTAINS=fail) as f:
            r=f.run(); assert r.returncode!=0
            commands=[' '.join(x['args']) for x in f.calls()]
            assert not any(forbidden in c for c in commands)
            assert (f.path/'storage/private/fresh-install.started').exists()
            assert not (f.path/'storage/private/fresh-install.complete').exists()
            before=len(commands); assert f.run().returncode!=0
            assert len(f.calls())==before
    check('preserves interrupted setup after '+fail,interrupted)

def certificate_failure():
    with Fixture(CERT_FAIL='1') as f:
        # Override only the PowerShell timer in this child process; scripts remain real.
        r=f.run(command="function Start-Sleep { param($Seconds) }; & './setup-fresh.ps1' -Address '192.168.1.50'")
        assert r.returncode!=0
        assert sum('cp' in x['args'] for x in f.calls())==15
        assert (f.path/'storage/private/demo-owner-access.json').exists()
        assert not (f.path/'storage/private/fresh-install.complete').exists()
check('bounded certificate retries preserve generated installation',certificate_failure)

def later_start():
    with Fixture() as f:
        assert f.run().returncode==0
        (f.state/'calls.jsonl').unlink()
        f.env.update(ECIPOMS_LAN_HOST='wrong.example',ECIPOMS_HTTPS_PORT='1234')
        r=f.run(script='start-fresh.ps1',args=[]); assert r.returncode==0,r.stderr
        ups=[x for x in f.calls() if 'up' in x['args']]
        assert len(ups)==1 and '--no-build' in ups[0]['args'] and '--wait' in ups[0]['args']
        assert ups[0]['host']=='192.168.1.50' and ups[0]['port']=='8447'
        (f.state/'calls.jsonl').unlink()
        assert f.run(script='start-fresh.ps1',args=['-Status']).returncode==0
        assert not any('up' in x['args'] for x in f.calls())
check('daily start uses saved host/port and status is read-only',later_start)

def legacy_control_marker():
    with Fixture() as f:
        assert f.run().returncode==0
        f.write('storage/private/control.enabled','retained historical marker\n')
        (f.state/'calls.jsonl').unlink()
        r=f.run(script='start-fresh.ps1',args=[]); assert r.returncode==0,r.stderr
        assert not any('controls.yaml' in x['args'] or 'control-web' in x['args'] or 'control-runner' in x['args'] for x in f.calls())
        assert (f.path/'storage/private/control.enabled').read_text()=='retained historical marker\n'
check('daily start ignores a retained control marker without modifying it',legacy_control_marker)

for fault in ['volume','proxy','project','remote']:
    def start_fault(fault=fault):
        with Fixture() as f:
            assert f.run().returncode==0
            (f.state/'calls.jsonl').unlink()
            if fault=='volume': (f.state/'volume').unlink()
            if fault=='proxy': f.write('storage/private/lan-app.env','TRUSTED_PROXY_IPS=172.30.85.2\n')
            if fault=='project': f.write('storage/private/lan-compose.env','COMPOSE_PROJECT_NAME=ec-ipoms-development\n')
            if fault=='remote': f.write('storage/private/remote.prepared.json','{}\n')
            assert f.run(script='start-fresh.ps1',args=[]).returncode!=0
            assert not any('up' in x['args'] for x in f.calls())
            if fault=='remote':
                assert not f.calls()
                repeated=f.run(); assert repeated.returncode==0 and 'start-remote.ps1' in repeated.stdout
    check('daily start refuses invalid '+fault,start_fault)

runtime=subprocess.run([PWSH,'-NoLogo','-NoProfile','-NonInteractive','-Command','$PSVersionTable.PSVersion.ToString()'],capture_output=True,text=True,check=True).stdout.strip()
report={'suite':'Fresh PowerShell orchestration and guards','runtime':runtime,'platform':platform.system(),
        'scope':__doc__.strip(),'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'cases':results,
        'not_exercised':['Native Windows PowerShell5.1 runtime','Windows NTFS ACL branch','Docker daemon/images/containers','Actual MySQL SQL execution','Physical certificates/devices','SMTP']}
print(json.dumps(report,indent=2))
raise SystemExit(1 if report['failed'] else 0)
