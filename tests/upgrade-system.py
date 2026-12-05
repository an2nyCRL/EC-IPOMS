#!/usr/bin/env python3
"""Execute shell and PowerShell upgrade orchestration with mock Docker and real PHP file helpers.

This is not a Docker build, real MySQL dump/restore, Windows filesystem or device test.
Set ECIPOMS_PHP and ECIPOMS_PWSH to available native runtimes.
"""
from pathlib import Path
import hashlib
import json
import os
import platform
import shutil
import subprocess
import tempfile
import uuid

ROOT = Path(__file__).resolve().parents[1]
PHP = os.getenv('ECIPOMS_PHP', 'php')
PWSH = os.getenv('ECIPOMS_PWSH', 'pwsh')
MODES = os.getenv('ECIPOMS_UPGRADE_MODES', 'sh,ps').split(',')
if any(mode not in ('sh', 'ps') for mode in MODES):
    raise SystemExit('ECIPOMS_UPGRADE_MODES must be sh, ps, or sh,ps.')
SQL = "-- MySQL dump synthetic café ₱ UTF-8\nCREATE TABLE retained(id int);\nINSERT INTO retained VALUES (1);\n-- literal $UNCHANGED `not a host command`\n-- Dump completed on 2026-11-19 00:00:00\n".encode()
RESULTS = []
FILES = ['VERSION', 'upgrade-system.sh', 'upgrade-system.ps1', 'bootstrap.php', 'compose.fresh.yaml', 'compose.remote.yaml', 'deploy/fresh/bootstrap.yaml', 'deploy/upgrade/host-files.php', 'deploy/upgrade/dump-database.sh']
FAKE_DOCKER = r'''#!/usr/bin/env python3
import sys,os,json,hashlib,pathlib,shutil,subprocess
a=sys.argv[1:]; state=pathlib.Path(os.environ['FAKE_STATE']); fail=os.environ.get('FAIL_STAGE','')
with (state/'calls.jsonl').open('a') as f:f.write(json.dumps({'args':a,'host':os.getenv('ECIPOMS_REMOTE_HOST',os.getenv('ECIPOMS_LAN_HOST',''))})+'\n')
def error(stage):
 if fail==stage: print('Synthetic failure at '+stage,file=sys.stderr);sys.exit(9)
def running():return json.loads((state/'running.json').read_text())
def save(x):(state/'running.json').write_text(json.dumps(x))
if a and a[0]=='info': print('linux');sys.exit(0)
if a[:2]==['compose','version']:print('Docker Compose mock');sys.exit(0)
if a[:2]==['volume','inspect']:error('missing-volume');print('[]');sys.exit(0)
control_ids={'control-runner':'b'*12,'control-web':'c'*12,'sms-worker':'e'*12}
if a and a[0]=='ps':
 assert 'label=com.docker.compose.project=ec-ipoms-fresh-063'in a
 service=next(x.split('=',2)[-1]for x in a if x.startswith('label=com.docker.compose.service='))
 assert service in control_ids
 existing=json.loads((state/'existing.json').read_text())
 if service in (existing if '-a'in a else running()):print(control_ids[service])
 sys.exit(0)
if a and a[0]=='update':
 error('retire-update');assert a[1]=='--restart=no' and a[2]in control_ids.values()
 if a[2]==control_ids['sms-worker']:error('sms-retire-update')
 policies=json.loads((state/'restart.json').read_text());policies[a[2]]='no';(state/'restart.json').write_text(json.dumps(policies));sys.exit(0)
if a and a[0]=='stop':
 error('stop');assert a[-1]in control_ids.values()
 service=next(k for k,v in control_ids.items()if v==a[-1])
 if service=='sms-worker':
  error('sms-stop')
  if os.getenv('SMS_IGNORE_STOP')=='1':sys.exit(0)
 save([x for x in running()if x!=service]);sys.exit(0)
if a and a[0]=='inspect':
 fmt=a[a.index('--format')+1];target=a[-1]
 if target in control_ids.values():
  service=next(k for k,v in control_ids.items()if v==target)
  project=os.getenv('SMS_PROJECT' if service=='sms-worker' else 'CONTROL_PROJECT','ec-ipoms-fresh-063')
  if service=='sms-worker':service=os.getenv('SMS_SERVICE',service)
  if 'json .Config.Labels'in fmt:print(json.dumps({'com.docker.compose.project':project,'com.docker.compose.service':service}))
  else:print(project+'|'+service)
 elif target=='d'*64:
  volume=os.getenv('TUNNEL_VOLUME','ec-ipoms-fresh-063_ec_ipoms_remote_tailscale'); active=os.getenv('TUNNEL_RUNNING','true'); project=os.getenv('TUNNEL_PROJECT','ec-ipoms-fresh-063')
  if 'json .Mounts' in fmt:print(json.dumps([{'Destination':'/var/lib/tailscale','Name':volume}]))
  elif 'json .Config.Labels' in fmt:print(json.dumps({'com.docker.compose.project':project}))
  elif '|' in fmt:print(active+'|'+project+'|'+volume)
  else:print(active)
 elif 'json .Mounts' in fmt: print(json.dumps([{'Destination':'/var/lib/mysql','Name':os.getenv('DB_VOLUME','ec-ipoms-fresh-063_ec_ipoms_mysql')}]))
 elif 'json .Config.Labels' in fmt:print(json.dumps({'com.docker.compose.project':'ec-ipoms-fresh-063'}))
 elif '|' in fmt:print('true|ec-ipoms-fresh-063|'+os.getenv('DB_VOLUME','ec-ipoms-fresh-063_ec_ipoms_mysql'))
 else:print('true')
 sys.exit(0)
if not a or a[0]!='compose':raise RuntimeError('Unexpected fake Docker invocation '+repr(a))
i=1
while i<len(a) and a[i] in ['-p','--env-file','-f']:i+=2
cmd=a[i];args=a[i+1:]
if cmd in ['build','stop','up'] and 'sms-worker' in args:raise RuntimeError('SMS is not a service in the current Compose model')
if cmd=='config':sys.exit(0)
if cmd=='build':error('build');print('Synthetic successful build progress',file=sys.stderr);sys.exit(0)
if cmd=='ps':
 if '-aq' in args:print('d'*64 if args[-1]=='remote-tunnel' else 'a'*64)
 elif '--services' in args:print('\n'.join(x for x in running()if x not in control_ids))
 else:print('Synthetic saved Compose services')
 sys.exit(0)
if cmd=='stop':
 error('stop');names=[x for x in args if x in ['app','mail-worker','sms-worker','control-web','control-runner']];save([x for x in running() if x not in names]);sys.exit(0)
if cmd=='up':
 names=[x for x in args if x in ['app','mail-worker','sms-worker','control-web','control-runner','db','proxy','remote-tunnel']]
 assert '--no-deps' in args and not any(x in names for x in ['db','remote-tunnel','control-web','control-runner'])
 save(sorted(set(running()+names)));error('restart');sys.exit(0)
if cmd=='run':
 php=args.index('php');script=args[php+1];rest=args[php+2:]
 if script=='bin/console.php':error(rest[0]);print(json.dumps({'synthetic_command':rest[0],'ok':True}));sys.exit(0)
 if script=='deploy/upgrade/host-files.php':
  error(rest[0])
  if rest[0]=='check-database':print('Synthetic closed business state');sys.exit(0)
  if rest[0]=='verify-backup' and os.getenv('EDIT_RELEASE')=='1':pathlib.Path('VERSION').write_text('9.9.9\n')
  if rest[0]=='verify-backup' and os.getenv('EDIT_AFTER_SNAPSHOT')=='new-file':pathlib.Path('storage/private/new-setting.env').write_text('SYNTHETIC=1\n')
  if rest[0]=='verify-backup' and os.getenv('EDIT_AFTER_SNAPSHOT')=='changed-file':
   with pathlib.Path('storage/private/worker.env').open('a') as f:f.write('SYNTHETIC_CHANGED=1\n')
  r=subprocess.run([os.environ['ECIPOMS_PHP'],script]+rest);sys.exit(r.returncode)
 raise RuntimeError('Unexpected run '+repr(args))
if cmd=='cp':
 src,dst=args
 if src.startswith('db:'):
  source=state/'db'/pathlib.Path(src[3:]).name;target=pathlib.Path(dst);shutil.copyfile(source,target)
  if os.getenv('CORRUPT_COPY')=='1' and target.name=='database.sql':target.write_bytes(target.read_bytes()[:-20])
 else:shutil.copyfile(src,state/'db'/pathlib.Path(dst[3:]).name)
 sys.exit(0)
if cmd=='exec':
 if 'sh' in args:
  error('dump');out=state/'db'/pathlib.Path(args[-1]).name;data=(state/'sql.bin').read_bytes();out.write_bytes(data);(out.parent/(out.name+'.sha256')).write_text(hashlib.sha256(data).hexdigest()+'\n');sys.exit(0)
 if 'rm' in args:
  for p in args[args.index('-f')+1:]: (state/'db'/pathlib.Path(p).name).unlink(missing_ok=True)
  sys.exit(0)
raise RuntimeError('Unexpected operation '+repr(a))
'''

def check(name, fn):
    try: fn(); RESULTS.append({'name':name,'pass':True})
    except Exception as e: RESULTS.append({'name':name,'pass':False,'error':str(e)})

class Fixture:
    def __init__(self, remote=False, controls=True, retired_only=False, modern_owner=False, legacy_sms=True, sms_running=True, **env):
        self.temp=tempfile.TemporaryDirectory(prefix='ecipoms-upgrade-')
        self.path=Path(self.temp.name)/'project with spaces';self.path.mkdir()
        self.state=Path(self.temp.name)/'fake-state';self.state.mkdir();(self.state/'db').mkdir()
        self.bin=Path(self.temp.name)/'bin';self.bin.mkdir()
        for name in FILES:
            target=self.path/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/name,target)
        self.release=(self.path/'VERSION').read_text().strip()
        (self.path/'app').symlink_to(ROOT/'app',target_is_directory=True)
        r=subprocess.run([PHP,str(ROOT/'tests/upgrade-fixture.php'),str(self.path),'remote' if remote else 'lan','1' if controls else '0','retired-only' if retired_only else 'legacy','modern' if modern_owner else 'legacy'],capture_output=True,text=True)
        assert r.returncode==0,r.stderr
        (self.bin/'docker').write_text(FAKE_DOCKER);(self.bin/'docker').chmod(0o755)
        services=['db','app','mail-worker','proxy']+(['control-web','control-runner'] if controls else [])+(['remote-tunnel'] if remote else [])+(['sms-worker'] if legacy_sms else [])
        active=[service for service in services if service!='sms-worker' or sms_running]
        (self.state/'running.json').write_text(json.dumps(active));(self.state/'existing.json').write_text(json.dumps(services));(self.state/'restart.json').write_text('{}');(self.state/'sql.bin').write_bytes(SQL)
        if legacy_sms:
            old_sms=self.path/'storage/private/sms';old_sms.mkdir(mode=0o700)
            (old_sms/'provider.env').write_text('SMS_PROVIDER=semaphore\nSMS_SEMAPHORE_API_KEY=SYNTHETIC-RETIRED-SMS-SECRET\nSMS_SENDER_NAME=Eclissi\n')
        self.env=dict(os.environ,PATH=str(self.bin)+os.pathsep+os.environ['PATH'],FAKE_STATE=str(self.state),ECIPOMS_PHP=PHP,**env)
        self.before=self.private();self.controls=controls;self.remote=remote;self.legacy_sms=legacy_sms
    def private(self):
        files=[self.path/'.env']+list((self.path/'storage/private').rglob('*'))
        return {str(p.relative_to(self.path)):p.read_bytes() for p in files if p.is_file() and 'upgrade-backups' not in p.parts and 'upgrade.lock' not in p.parts}
    def run(self, mode, check_only=False):
        cmd=['sh',str(self.path/'upgrade-system.sh')]+(['--check'] if check_only else []) if mode=='sh' else [PWSH,'-NoLogo','-NoProfile','-NonInteractive','-File',str(self.path/'upgrade-system.ps1')]+(['-Check'] if check_only else [])
        return subprocess.run(cmd,cwd=self.path,env=self.env,text=True,capture_output=True,timeout=60)
    def calls(self):
        p=self.state/'calls.jsonl';return [json.loads(x)['args'] for x in p.read_text().splitlines()] if p.exists() else []
    def __enter__(self):return self
    def __exit__(self,*_):self.temp.cleanup()

def preserved(f,r):
    assert f.private()==f.before,'private profiles changed'
    assert 'SYNTHETIC-NOT-A-GOOGLE-APP-PASSWORD' not in r.stdout+r.stderr,'mail secret printed'
    assert 'SYNTHETIC-RETIRED-SMS-SECRET' not in r.stdout+r.stderr,'retired SMS secret printed'
    assert not (f.path/'storage/private/upgrade.lock').exists(),'lock leaked'
    for c in f.calls():
        assert not any(x in c for x in ['keys','seed-demo','seed-demo-owner','down','prune']),'destructive or seeding command'
        assert not ('funnel' in c or 'tailscale' in c),'remote route changed'
        if c[0]=='compose' and c[1:]!=['version']:assert ['-p','ec-ipoms-fresh-063']==c[1:3],'project namespace changed'
        if c[0]=='compose':assert 'sms-worker' not in c,'removed Compose service was addressed'

def success(mode,remote,controls,legacy_sms=True,sms_running=True):
    with Fixture(remote,controls,legacy_sms=legacy_sms,sms_running=sms_running)as f:
        old=f.path/'storage/private/upgrade-backups/older';old.mkdir(parents=True);(old/'database.sql').write_text('previous backup retained')
        r=f.run(mode);assert r.returncode==0,r.stdout+r.stderr;preserved(f,r)
        backups=[p for p in old.parent.iterdir() if p.name!='older'];assert len(backups)==1
        b=backups[0];assert (b/'database.sql').read_bytes()==SQL,'SQL byte copy altered'
        assert (b/'BACKUP_VERIFIED.json').is_file()and(b/'UPGRADE_COMPLETED.json').is_file()
        assert json.loads((b/'UPGRADE_COMPLETED.json').read_text())['release']==f.release,'completion release does not match the source VERSION'
        assert json.loads((b/'manifest.json').read_text())['target_release']==f.release
        assert not (b/'configuration/storage/private/upgrade-backups').exists(),'backups recursively copied'
        for name,data in f.before.items():assert (b/'configuration'/name).read_bytes()==data,name
        calls=f.calls();joined=[' '.join(x)for x in calls]
        stages=[' build setup',' check-files ',' build app',' upgrade-check ',' check-database ',' stop ',' snapshot ',' db sh ','db:/tmp/',' verify-backup ',' migrate ',' prepare-cafe ',' audit-check ',' up ']
        positions=[];start=0
        for stage in stages:
            pos=next(i for i in range(start,len(joined)) if stage in ' '+joined[i]+' ');positions.append(pos);start=pos+1
        assert positions==sorted(positions),'unsafe operation order'
        ups=[x for x in calls if 'up' in x];assert len(ups)==2
        assert all('--no-deps' in x for x in ups)
        assert 'app'in ups[0]and'mail-worker'in ups[0]and'sms-worker'not in ups[0]and'proxy'in ups[1]
        assert not any('control-runner'in x or 'control-web'in x for x in ups)
        policies={'e'*12:'no'}if legacy_sms else {}
        if controls:
            policies.update({'b'*12:'no','c'*12:'no'})
            assert not any(x in json.loads((f.state/'running.json').read_text())for x in ['control-runner','control-web'])
        assert json.loads((f.state/'restart.json').read_text())==policies
        assert 'sms-worker'not in json.loads((f.state/'running.json').read_text()),'retired SMS worker restarted'
        if legacy_sms:
            retired=next(i for i,call in enumerate(calls)if call[:2]==['stop','--timeout']and call[-1]=='e'*12)
            snapshot=next(i for i,call in enumerate(calls)if 'snapshot'in call)
            assert retired<snapshot,'SMS retirement occurred after the private snapshot'
            assert (b/'configuration/storage/private/sms/provider.env').read_bytes()==f.before['storage/private/sms/provider.env']
        else:assert not any('e'*12 in call for call in calls),'absent SMS container was mutated'
        assert not any('compose.controls.yaml'in c or'deploy/remote/controls.yaml'in c for c in calls)
        assert not any('compose.fresh.yaml'in x for x in ups) if remote else all('compose.fresh.yaml'in x for x in ups)
        assert (old/'database.sql').read_text()=='previous backup retained'

for mode in MODES:
    for remote in [False,True]:
        for controls in [False,True]:check(f'{mode}: preserved {"remote" if remote else "LAN"} upgrade with controls={controls}',lambda m=mode,r=remote,c=controls:success(m,r,c))

def read_only(mode):
    with Fixture(True,True)as f:
        r=f.run(mode,True);assert r.returncode==0,r.stdout+r.stderr;preserved(f,r)
        assert not any(any(x in c for x in ['stop','update','snapshot','migrate','prepare-cafe','up'])for c in f.calls())
        assert not (f.path/'storage/private/upgrade-backups').exists()
        assert 'sms-worker'in json.loads((f.state/'running.json').read_text()),'read-only preflight retired a running worker'
for mode in MODES:check(f'{mode}: check-only leaves services and saved data alone',lambda m=mode:read_only(m))

def failure(mode,stage,after_stop):
    with Fixture(True,True,FAIL_STAGE=stage)as f:
        r=f.run(mode);assert r.returncode!=0,'injected failure incorrectly succeeded';preserved(f,r)
        calls=f.calls();flat=[' '.join(x)for x in calls]
        if after_stop:
            assert not any(s in json.loads((f.state/'running.json').read_text())for s in ['app','mail-worker','sms-worker','control-web','control-runner']),'writer restarted after failure'
            assert 'rerun' in r.stdout+r.stderr
        else:assert not any('stop'in c for c in calls),'failure before downtime stopped existing services'
        if stage in ['missing-volume','build','check-files','upgrade-check','check-database','snapshot','dump','verify-backup']:
            assert not any(' migrate 'in ' '+x+' ' for x in flat),'migrated without valid preflight/backup'
        if stage in ['migrate','prepare-cafe','audit-check','restart']:
            b=list((f.path/'storage/private/upgrade-backups').iterdir())[0]
            assert (b/'database.sql').read_bytes()==SQL and (b/'BACKUP_VERIFIED.json').is_file(),'valid backup lost'
            assert not (b/'UPGRADE_COMPLETED.json').exists()
for mode in MODES:
    for stage in ['missing-volume','build','check-files','upgrade-check','check-database','snapshot','dump','verify-backup','migrate','prepare-cafe','audit-check','restart']:
        check(f'{mode}: fail safely at {stage}',lambda m=mode,s=stage:failure(m,s,s in ['snapshot','dump','verify-backup','migrate','prepare-cafe','audit-check','restart']))

def bad_copy(mode):
    with Fixture(CORRUPT_COPY='1')as f:
        r=f.run(mode);assert r.returncode!=0;preserved(f,r)
        assert not any('migrate'in c for c in f.calls())
        assert not any(s in json.loads((f.state/'running.json').read_text())for s in ['app','mail-worker','sms-worker','control-web','control-runner'])
for mode in MODES:check(f'{mode}: truncated transferred dump cannot trigger migration',lambda m=mode:bad_copy(m))

def wrong_volume(mode):
    with Fixture(DB_VOLUME='some-other-database')as f:
        r=f.run(mode);assert r.returncode!=0;preserved(f,r);assert not any('build'in c or 'stop'in c for c in f.calls())
for mode in MODES:check(f'{mode}: existing container with wrong volume is refused',lambda m=mode:wrong_volume(m))

def changed_keys(mode):
    with Fixture(False,False)as f:
        p=f.path/'storage/private/lan-app.env';p.write_text(p.read_text().replace('ENCRYPTION_KEY=','ENCRYPTION_KEY=wrong'))
        f.before=f.private();r=f.run(mode);assert r.returncode!=0;preserved(f,r);assert not any('stop'in c or 'migrate'in c for c in f.calls())
for mode in MODES:check(f'{mode}: real private-profile helper refuses changed keys',lambda m=mode:changed_keys(m))

def snapshot_link(mode):
    with Fixture()as f:
        (f.path/'storage/private/linked.txt').symlink_to(f.path/'.env');f.before=f.private()
        r=f.run(mode);assert r.returncode!=0;preserved(f,r);assert not any('migrate'in c for c in f.calls())
for mode in MODES:check(f'{mode}: linked private backup source is refused',lambda m=mode:snapshot_link(m))

def configuration_race(mode,kind):
    with Fixture(EDIT_AFTER_SNAPSHOT=kind)as f:
        r=f.run(mode);assert r.returncode!=0,'concurrent configuration edit was ignored'
        assert not any('migrate'in c or 'up'in c for c in f.calls())
        b=list((f.path/'storage/private/upgrade-backups').iterdir())[0]
        assert (b/'configuration/storage/private/worker.env').read_bytes()==f.before['storage/private/worker.env'],'saved original was replaced'
        assert not (b/'BACKUP_VERIFIED.json').exists()
        assert not any(s in json.loads((f.state/'running.json').read_text())for s in ['app','mail-worker','sms-worker','control-web','control-runner'])
        assert 'SYNTHETIC-NOT-A-GOOGLE-APP-PASSWORD' not in r.stdout+r.stderr
for mode in MODES:
    for kind in ['new-file','changed-file']:check(f'{mode}: concurrent {kind} after snapshot blocks migration',lambda m=mode,k=kind:configuration_race(m,k))

def foreign_control(mode):
    with Fixture(CONTROL_PROJECT='another-project')as f:
        r=f.run(mode);assert r.returncode!=0;preserved(f,r)
        assert not any(c[0]in ['update','stop']for c in f.calls()),'wrong container was changed'
        assert not any('snapshot'in c or'migrate'in c for c in f.calls())
for mode in MODES:check(f'{mode}: mismatched legacy container labels block retirement before changes',lambda m=mode:foreign_control(m))

def retired_local_marker(mode):
    with Fixture(True, True, retired_only=True) as f:
        manifest=json.loads((f.path/'storage/private/remote.prepared.json').read_text())
        assert manifest['controls'] is False
        assert not (f.path/'storage/private/remote-control-app.env').exists()
        r=f.run(mode);assert r.returncode==0,r.stdout+r.stderr;preserved(f,r)
        assert json.loads((f.path/'storage/private/remote.prepared.json').read_text())==manifest
        assert not (f.path/'storage/private/remote-control-app.env').exists()
for mode in MODES:check(f'{mode}: retired local marker does not require an invented remote-control profile',lambda m=mode:retired_local_marker(m))

def modern_owner_profile(mode,remote):
    with Fixture(remote,False,modern_owner=True) as f:
        assert not (f.path/'storage/private/demo-owner-access.json').exists()
        r=f.run(mode);assert r.returncode==0,r.stdout+r.stderr;preserved(f,r)
        assert not any('configure-owner' in c or 'seed-demo-owner' in c for c in f.calls())
for mode in MODES:
    for remote in [False,True]:check(f'{mode}: v0.7.0 owner profile is preserved in {"remote" if remote else "LAN"} mode',lambda m=mode,r=remote:modern_owner_profile(m,r))

def wrong_tunnel(mode,setting,value):
    with Fixture(True,False,**{setting:value}) as f:
        r=f.run(mode);assert r.returncode!=0,'unavailable or mismatched tunnel was ignored';preserved(f,r)
        assert not any('build' in c or 'stop' in c or 'migrate' in c for c in f.calls()),'unready tunnel detected only after downtime'
for mode in MODES:
    for setting,value in [('TUNNEL_RUNNING','false'),('TUNNEL_VOLUME','different-tunnel-state'),('TUNNEL_PROJECT','another-project')]:
        check(f'{mode}: {setting} mismatch fails before building or downtime',lambda m=mode,s=setting,v=value:wrong_tunnel(m,s,v))

def changed_release(mode):
    with Fixture(True,False,EDIT_RELEASE='1') as f:
        r=f.run(mode);assert r.returncode!=0,'release changed midway but upgrade continued';preserved(f,r)
        assert not any('migrate' in c or 'up' in c for c in f.calls())
        backups=list((f.path/'storage/private/upgrade-backups').iterdir());assert len(backups)==1
        assert json.loads((backups[0]/'manifest.json').read_text())['target_release']==f.release
        assert not (backups[0]/'BACKUP_VERIFIED.json').exists()
for mode in MODES:check(f'{mode}: changing source release after backup blocks migration',lambda m=mode:changed_release(m))

def failed_sms_retirement(mode, **environment):
    with Fixture(True,False,**environment)as f:
        r=f.run(mode);assert r.returncode!=0,'unsafe SMS retirement was ignored';preserved(f,r)
        calls=f.calls()
        assert not any('snapshot'in call or 'migrate'in call or 'up'in call for call in calls),'backup/migration/restart proceeded while retirement was unconfirmed'
        assert not (f.path/'storage/private/upgrade-backups').exists(),'private backup started before retirement was confirmed'
        assert 'sms-worker'in json.loads((f.state/'running.json').read_text()),'fixture failed to retain the blocked legacy worker'
        if 'SMS_PROJECT'in environment or 'SMS_SERVICE'in environment:
            assert not any(call[0]in ['update','stop']and'e'*12 in call for call in calls),'mismatched SMS container was changed'

for mode in MODES:
    check(f'{mode}: installation without an SMS worker never addresses a nonexistent Compose service',lambda m=mode:success(m,True,False,legacy_sms=False))
    check(f'{mode}: an already stopped SMS worker remains stopped with restart disabled',lambda m=mode:success(m,True,False,sms_running=False))
    check(f'{mode}: an SMS container from another project is rejected before mutation',lambda m=mode:failed_sms_retirement(m,SMS_PROJECT='another-project'))
    check(f'{mode}: an SMS container with another service label is rejected before mutation',lambda m=mode:failed_sms_retirement(m,SMS_SERVICE='app'))
    check(f'{mode}: failure disabling SMS restart blocks backup and migration',lambda m=mode:failed_sms_retirement(m,FAIL_STAGE='sms-retire-update'))
    check(f'{mode}: failure stopping the SMS worker blocks backup and migration',lambda m=mode:failed_sms_retirement(m,FAIL_STAGE='sms-stop'))
    check(f'{mode}: running orphan SMS worker is detected even when Compose ps omits it',lambda m=mode:failed_sms_retirement(m,SMS_IGNORE_STOP='1'))

def real_dump_helper():
    with tempfile.TemporaryDirectory(prefix='ecipoms-dump-test-')as d:
        d=Path(d);fake=d/'mysqldump'
        fake.write_text('#!/usr/bin/env python3\nimport sys,os,pathlib\na=sys.argv[1:];p=pathlib.Path(a[0].split("=",1)[1]);s=p.read_text();assert "[client]" in s and "user=root" in s;assert (p.stat().st_mode & 0o777)==0o600;assert all("SYNTHETIC" not in x for x in a);assert "--single-transaction" in a and "--hex-blob" in a;pathlib.Path(os.environ["DEFAULT_PATH_LOG"]).write_text(str(p));sys.stdout.buffer.write(pathlib.Path(os.environ["SQL_FILE"]).read_bytes())\n');fake.chmod(0o755)
        sql=d/'input.sql';sql.write_bytes(SQL);out=Path('/tmp/ecipoms-upgrade-test-'+uuid.uuid4().hex+'.sql')
        try:
            env=dict(os.environ,PATH=str(d)+os.pathsep+os.environ['PATH'],MYSQL_DATABASE='ec_ipoms',MYSQL_ROOT_PASSWORD='SYNTHETIC-$`"\\-PRIVATE',DEFAULT_PATH_LOG=str(d/'defaults-path'),SQL_FILE=str(sql))
            r=subprocess.run(['sh',str(ROOT/'deploy/upgrade/dump-database.sh'),str(out)],env=env,text=True,capture_output=True)
            assert r.returncode==0,r.stderr;assert out.read_bytes()==SQL;assert out.with_name(out.name+'.sha256').read_text().strip()==hashlib.sha256(SQL).hexdigest()
            assert not Path((d/'defaults-path').read_text()).exists(),'private defaults leaked'
            assert 'SYNTHETIC-' not in r.stdout+r.stderr
            assert (out.stat().st_mode & 0o777)==0o600
            repeat=subprocess.run(['sh',str(ROOT/'deploy/upgrade/dump-database.sh'),str(out)],env=env,capture_output=True);assert repeat.returncode!=0;assert out.read_bytes()==SQL
        finally:
            for p in [out,out.with_name(out.name+'.sha256'),out.with_name(out.name+'.part')]:p.unlink(missing_ok=True)
check('real shell dump wrapper uses private defaults, byte output, hash and no overwrite with mock mysqldump',real_dump_helper)

ps_version=subprocess.run([PWSH,'-NoLogo','-NoProfile','-Command','$PSVersionTable.PSVersion.ToString()'],text=True,capture_output=True).stdout.strip() if 'ps' in MODES else 'not exercised'
report={'suite':'v0.7.6 safe upgrade orchestration, retired SMS workers and saved profile preservation','modes_exercised':MODES,'platform':platform.system(),'powershell':ps_version,'passed':sum(x['pass']for x in RESULTS),'failed':sum(not x['pass']for x in RESULTS),'total':len(RESULTS),'checks':RESULTS,'scope':'Executed '+', '.join('shell' if m=='sh' else 'PowerShell' for m in MODES)+' with a fake Docker adapter, actual native PHP private-profile/snapshot/verification helper, byte-preserving copy fixtures and failure injection. Existing SMS containers are simulated outside the current Compose model. Actual mysqldump invocation is mocked; no Docker engine, real MySQL backup/restore, Windows PowerShell 5.1/NTFS, SMTP/SMS delivery or physical device was exercised.'}
output=Path(os.getenv('ECIPOMS_UPGRADE_QA_REPORT',ROOT/'tests/upgrade-system-results.json'));output.write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps(report,indent=2));raise SystemExit(1 if report['failed']else 0)
