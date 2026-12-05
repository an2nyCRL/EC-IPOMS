#!/usr/bin/env python3
"""Run real launchers against disposable mocked Docker state and native PHP profiles.

No Docker daemon, container build, MySQL service, SMTP connection, real email or
browser is exercised. Existing café state is a synthetic fixture and is hashed.
"""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('ECIPOMS_PHP', 'php')
FILES = ['setup-owner-demo.sh', 'start-owner-demo.sh', 'stop-owner-demo.sh',
         'compose.owner-demo.yaml', 'deploy/owner-demo/common.sh',
         'deploy/owner-demo/Dockerfile', 'deploy/owner-demo/Dockerfile.dockerignore']
VARIABLES = ['COMPOSE_FILE', 'COMPOSE_PROJECT_NAME', 'COMPOSE_PROFILES', 'COMPOSE_ENV_FILES',
             'ECIPOMS_OWNER_DEMO_PROJECT', 'ECIPOMS_OWNER_DEMO_PORT', 'ECIPOMS_OWNER_DEMO_PROFILE',
             'ECIPOMS_OWNER_DEMO_IMAGE', 'ECIPOMS_OWNER_DEMO_DB_PASSWORD', 'ECIPOMS_OWNER_DEMO_ROOT_PASSWORD']
FAKE_DOCKER = r'''#!/usr/bin/env python3
import json, os, pathlib, subprocess, sys
a=sys.argv[1:]; root=pathlib.Path.cwd(); statepath=pathlib.Path(os.environ['FAKE_STATE'])
s=json.loads(statepath.read_text()); log=statepath.with_suffix('.jsonl')
with log.open('a') as f:f.write(json.dumps({'args':a,'env':{k:os.environ.get(k) for k in json.loads(os.environ['FAKE_VARIABLES'])}})+'\n')
def save():statepath.write_text(json.dumps(s))
def out(value):print(value)
def fail(message):print(message,file=sys.stderr);sys.exit(17)
def config(path):return dict(line.split('=',1) for line in pathlib.Path(path).read_text().splitlines() if line and not line.startswith('#'))
if os.getenv('FAIL_CONTAINS') and os.environ['FAIL_CONTAINS'] in ' '.join(a):fail('Synthetic command failure')
if a==['info']:sys.exit(0)
if a==['compose','version']:out('Docker Compose version v2.mock');sys.exit(0)
if a[:2]==['ps','-aq']:
 p=next(x.split('project=',1)[1] for x in a if x.startswith('label=com.docker.compose.project='));out('\n'.join(k for k,v in s['containers'].items() if v['project']==p));sys.exit(0)
if a[:2]==['ps','--format']:
 out('\n'.join('127.0.0.1:'+str(v['port'])+'->8080/tcp' for v in s['containers'].values() if v.get('running') and v.get('port')));sys.exit(0)
if len(a)>1 and a[0] in ['volume','network','image']:
 key={'volume':'volumes','network':'networks','image':'images'}[a[0]]
 if a[1]=='ls':out('\n'.join(s[key]));sys.exit(0)
 if a[1]=='inspect':
  name=a[-1]
  if name not in s[key]:sys.exit(1)
  out(s[key][name] if '--format' in a else json.dumps({'name':name}));sys.exit(0)
if a and a[0]=='build':
 label=a[a.index('--label')+1].split('=',1)[1];image=a[a.index('-t')+1]
 if image in s['images']:fail('Image overwritten')
 s['images'][image]=label;save();sys.exit(0)
if a and a[0]=='run':
 if '--network' not in a or a[a.index('--network')+1]!='none':fail('Profile generation was not network-isolated')
 mounts={}
 for i,arg in enumerate(a):
  if arg=='--mount':
   parts=dict(p.split('=',1) for p in a[i+1].split(',') if '=' in p);mounts[parts['target']]=parts['source']
 command=a[a.index('deploy/owner-demo/profile-cli.php')+1:]
 mapped=[]
 for arg in command:
  for target,source in mounts.items():
   if '=' in arg and arg.split('=',1)[1]==target:arg=arg.split('=',1)[0]+'='+source
  mapped.append(arg)
 result=subprocess.run([os.environ['ECIPOMS_PHP'],str(pathlib.Path(os.environ['ECIPOMS_SOURCE_ROOT'])/'deploy/owner-demo/profile-cli.php'),*mapped])
 sys.exit(result.returncode)
if a and a[0]=='compose':
 p=a[a.index('-p')+1];envfile=a[a.index('--env-file')+1];f=a[a.index('-f')+1];cmd=a[a.index('-f')+2:];cfg=config(envfile)
 if not (p=='ec-ipoms-owner-demo' or p.startswith('ec-ipoms-owner-demo-')):fail('Protected project targeted')
 if pathlib.Path(f).name!='compose.owner-demo.yaml' or a.count('-f')!=1:fail('Unexpected Compose file')
 if cfg['ECIPOMS_OWNER_DEMO_PROJECT']!=p:fail('Mismatched project')
 if any(os.getenv(k) for k in json.loads(os.environ['FAKE_VARIABLES'])):fail('Inherited Compose override not cleared')
 profile=pathlib.Path(envfile).parent
 if cmd[0]=='config':sys.exit(0)
 if cmd[0]=='up':
  s['volumes'].setdefault(p+'-db',p);s['networks'].setdefault(p+'-network',p)
  s['containers'][p+'-db']={'project':p,'running':True}
  if 'app' in cmd:
   s['volumes'].setdefault(p+'-runtime',p);s['volumes'].setdefault(p+'-mail',p)
   s['containers'][p+'-app']={'project':p,'running':True,'port':int(cfg['ECIPOMS_OWNER_DEMO_PORT'])}
   s['containers'][p+'-worker']={'project':p,'running':True}
  save();sys.exit(0)
 if cmd[0]=='run':
  tool=cmd[cmd.index('tools')+1:]
  if p+'-db' not in s['volumes']:fail('Tools started without demo database')
  if tool[:2]==['deploy/owner-demo/profile-cli.php','initialize']:
   marker=profile/'initialized'
   with marker.open('x') as handle:handle.write(p+'\n')
   marker.chmod(0o600)
  out(json.dumps({'mocked':True,'command':tool[:2]}));sys.exit(0)
 if cmd[0]=='ps':out(p+' mocked status');sys.exit(0)
 if cmd[0]=='stop':
  for service in ['app','worker','db']:
   key=p+'-'+service
   if key in s['containers']:s['containers'][key]['running']=False
  save();sys.exit(0)
 fail('Unexpected Compose command')
fail('Unexpected Docker command: '+' '.join(a))
'''

results = []
def check(name, fn):
    try:
        fn()
        results.append({'name': name, 'pass': True})
        print('PASS', name)
    except Exception as error:
        results.append({'name': name, 'pass': False, 'error': str(error)})
        print('FAIL', name, str(error))

def require(value, message='Assertion failed'):
    if not value:
        raise AssertionError(message)

class Fixture:
    def __init__(self, **env):
        self.temp = tempfile.TemporaryDirectory(prefix='ecipoms-owner-demo-launcher-')
        self.base = Path(self.temp.name)
        self.path = self.base/'EC IPOMS class folder'
        self.path.mkdir()
        self.bin = self.base/'bin'
        self.bin.mkdir()
        for name in FILES:
            target = self.path/name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT/name, target)
        private = self.path/'storage/private'
        private.mkdir(parents=True)
        (self.path/'.env').write_text('PRESERVED=existing-cafe-keys\n')
        (private/'lan-app.env').write_text('PRESERVED=existing-app-and-owner\n')
        (private/'worker.env').write_text('APP_ENV=production\nDB_DSN=mysql:host=live;dbname=existing\nDEPLOYMENT_EPOCH=existing-epoch\nOUTBOX_PRIVATE_KEY=existing-private-key\nMAIL_TRANSPORT=smtp\nMAIL_HOST=smtp.school.edu.ph\nMAIL_PORT=587\nMAIL_ENCRYPTION=starttls\nMAIL_USERNAME=sender@school.edu.ph\nMAIL_PASSWORD=synthetic-only-password\nMAIL_FROM=sender@school.edu.ph\nMAIL_FROM_NAME=Classroom sender\n')
        (private/'worker.env').chmod(0o600)
        (private/'existing-database.fixture').write_bytes(b'Existing owners and business history must remain identical.')
        self.preserved = [self.path/'.env', *private.iterdir()]
        self.hashes = {str(p):hashlib.sha256(p.read_bytes()).hexdigest() for p in self.preserved}
        (self.bin/'docker').write_text(FAKE_DOCKER)
        (self.bin/'docker').chmod(0o755)
        (self.bin/'lsof').write_text('#!/bin/sh\n[ "${FAKE_LISTENER:-0}" = 1 ]\n')
        (self.bin/'lsof').chmod(0o755)
        self.statepath = self.base/'state.json'
        self.main = 'ec-ipoms-fresh-063'
        self.initial = {'containers': {self.main+'-app': {'project':self.main,'running':True,'port':8447}},
                        'volumes': {self.main+'_ec_ipoms_mysql': self.main},
                        'networks': {self.main+'_default': self.main}, 'images': {}}
        self.statepath.write_text(json.dumps(self.initial))
        self.env = {**os.environ, **env, 'PATH':str(self.bin)+os.pathsep+os.environ.get('PATH',''),
                    'FAKE_STATE':str(self.statepath), 'FAKE_VARIABLES':json.dumps(VARIABLES),
                    'ECIPOMS_PHP':PHP, 'ECIPOMS_SOURCE_ROOT':str(ROOT)}
    def state(self):
        return json.loads(self.statepath.read_text())
    def setstate(self, value):
        self.statepath.write_text(json.dumps(value))
    def calls(self):
        path = self.statepath.with_suffix('.jsonl')
        return [json.loads(line) for line in path.read_text().splitlines()] if path.exists() else []
    def run(self, script, *args, good=True, **env):
        result = subprocess.run(['sh', str(self.path/script), *args], cwd=self.path,
                                env={**self.env, **env}, text=True, capture_output=True)
        require((result.returncode==0)==good, result.stdout+result.stderr)
        return result
    def setup(self, *args, **kwargs):
        return self.run('setup-owner-demo.sh', '--owner-email=owner@school.edu.ph',
                        '--smtp-from='+str(self.path/'storage/private/worker.env'), *args, **kwargs)
    def unchanged(self):
        require(self.hashes=={str(p):hashlib.sha256(p.read_bytes()).hexdigest() for p in self.preserved}, 'Existing café files changed')
        state = self.state()
        for kind in ['containers','volumes','networks']:
            for name, value in self.initial[kind].items():
                require(state[kind].get(name)==value, 'Existing café Docker resource changed: '+name)
        for call in self.calls():
            args = call['args']
            require(not any(x in args for x in ['down','prune','rm']), 'Destructive Docker command')
            if args and args[0]=='compose' and '-p' in args:
                require(args[args.index('-p')+1]!=self.main, 'Existing project targeted')
    def close(self):
        self.temp.cleanup()

def setup_preserves_main():
    f=Fixture()
    try:
        result=f.setup();f.unchanged();state=f.state();project='ec-ipoms-owner-demo'
        require('No staff or default owner account was created' in result.stdout)
        require(all(state['volumes'].get(project+'-'+suffix)==project for suffix in ['db','runtime','mail']))
        require(state['networks'][project+'-network']==project)
        tool_commands=[c['args'] for c in f.calls() if 'tools' in c['args']]
        require(any('migrate' in c and '--config=/run/ecipoms/demo/app.env' in c for c in tool_commands))
        require(any('prepare-cafe' in c and '--fresh=1' in c for c in tool_commands))
        require(any('mail-check' in c for c in tool_commands))
        require(not any('seed-demo' in c or 'seed-demo-owner' in c for c in tool_commands))
        require((f.path/'storage/owner-demo/default/initialized').is_file())
    finally:f.close()
check('Setup scopes all mutations to a new demo and preserves existing café files and resources', setup_preserves_main)

def repeat_and_new_name():
    f=Fixture()
    try:
        f.setup();old=(f.path/'storage/owner-demo/default/app.env').read_bytes();count=len(f.calls())
        f.setup(good=False);require(len(f.calls())==count, 'Repeat setup reached Docker');require((f.path/'storage/owner-demo/default/app.env').read_bytes()==old)
        f.setup('--name=class2','--port=8093');require((f.path/'storage/owner-demo/class2/app.env').read_bytes()!=old)
        require(f.state()['containers']['ec-ipoms-owner-demo-app']['running']);f.unchanged()
    finally:f.close()
check('Repeat setup refuses overwrite while a new name and port create independent state', repeat_and_new_name)

def split_arguments():
    f=Fixture()
    try:
        f.run('setup-owner-demo.sh','--owner-email','owner@school.edu.ph','--smtp-from',str(f.path/'storage/private/worker.env'),'--name','class2','--port','8093')
        require(f.state()['containers']['ec-ipoms-owner-demo-class2-app']['port']==8093)
        f.run('stop-owner-demo.sh','--name','class2');f.run('start-owner-demo.sh','--name','class2','--status');f.unchanged()
    finally:f.close()
check('Quoted separate argument values work for the documented Mac setup, stop and status commands', split_arguments)

def stop_resume_status():
    f=Fixture()
    try:
        f.setup();before=dict(f.state()['volumes']);f.run('stop-owner-demo.sh')
        require(not f.state()['containers']['ec-ipoms-owner-demo-app']['running']);require(f.state()['volumes']==before);f.unchanged()
        f.run('start-owner-demo.sh');require(f.state()['containers']['ec-ipoms-owner-demo-app']['running']);f.unchanged()
        calls=len(f.calls());f.run('start-owner-demo.sh','--status');f.run('start-owner-demo.sh','--mail-status')
        require(not any('up' in c['args'] or 'mail-worker' in c['args'] for c in f.calls()[calls:]), 'Status triggered startup or delivery')
    finally:f.close()
check('Stop and resume preserve demo volumes; status never starts services or sends email', stop_resume_status)

def missing_database():
    f=Fixture()
    try:
        f.setup();state=f.state();state['volumes'].pop('ec-ipoms-owner-demo-db');f.setstate(state);calls=len(f.calls())
        result=f.run('start-owner-demo.sh',good=False);require('database volume is missing' in result.stderr)
        require(not any('up' in c['args'] for c in f.calls()[calls:]));require('ec-ipoms-owner-demo-db' not in f.state()['volumes']);f.unchanged()
    finally:f.close()
check('Startup refuses a missing database instead of creating a replacement', missing_database)

def resource_collisions():
    for kind,name,value in [('volumes','ec-ipoms-owner-demo-db','unrelated'),('volumes','ec-ipoms-owner-demo-mail','unrelated'),('networks','ec-ipoms-owner-demo-network','unrelated'),('images','ec-ipoms-owner-demo:local','unrelated'),('containers','old-demo',{'project':'ec-ipoms-owner-demo','running':False})]:
        f=Fixture()
        try:
            state=f.state();state[kind][name]=value;f.setstate(state);f.setup(good=False)
            require(not any(c['args'][0]=='build' for c in f.calls()));require(not (f.path/'storage/owner-demo/default').exists());f.unchanged()
        finally:f.close()
check('Existing demo containers, volume names, network names and image names block setup', resource_collisions)

def names_paths_and_ports():
    for args,env in [(('--name=../ec-ipoms-fresh-063',),{}),(('--name=Fresh',),{}),(('--port=08092',),{}),(('--port=8447',),{}),((),{'FAKE_LISTENER':'1'})]:
        f=Fixture(**env)
        try:
            f.setup(*args,good=False);require(not any(c['args'][0]=='build' for c in f.calls()));require(not (f.path/'storage/owner-demo/default').exists());f.unchanged()
        finally:f.close()
    f=Fixture()
    try:
        (f.path/'storage/owner-demo').symlink_to(f.path/'storage/private',target_is_directory=True);f.setup(good=False);require(not f.calls());f.unchanged()
    finally:f.close()
check('Unsafe names, symlink destinations and occupied ports are rejected before building', names_paths_and_ports)

def tampering_and_inherited_environment():
    f=Fixture(**{key:'do-not-use-existing-project' for key in VARIABLES})
    try:
        f.setup();compose=[c for c in f.calls() if c['args'][0]=='compose' and '-p' in c['args']]
        require(all(all(c['env'][key] is None for key in VARIABLES) for c in compose))
        path=f.path/'storage/owner-demo/default/compose.env';path.write_text(path.read_text().replace('ECIPOMS_OWNER_DEMO_PROJECT=ec-ipoms-owner-demo','ECIPOMS_OWNER_DEMO_PROJECT=ec-ipoms-fresh-063'))
        count=len(f.calls());f.run('start-owner-demo.sh',good=False);f.run('stop-owner-demo.sh',good=False);require(len(f.calls())==count,'Tampered project reached Docker');f.unchanged()
    finally:f.close()
check('Host Compose overrides and tampered target configuration cannot select the main project', tampering_and_inherited_environment)

def interrupted_setup():
    f=Fixture()
    try:
        f.setup(good=False,FAIL_CONTAINS='bin/console.php migrate');require(not (f.path/'storage/owner-demo/default/initialized').exists())
        require('ec-ipoms-owner-demo-app' not in f.state()['containers']);f.run('start-owner-demo.sh',good=False)
        f.run('stop-owner-demo.sh');require(not f.state()['containers']['ec-ipoms-owner-demo-db']['running']);f.unchanged()
    finally:f.close()
check('An interrupted setup cannot start the app and can stop only its partial demo', interrupted_setup)

def wrong_volume_label():
    f=Fixture()
    try:
        f.setup();state=f.state();state['volumes']['ec-ipoms-owner-demo-db']='ec-ipoms-fresh-063';f.setstate(state);calls=len(f.calls())
        f.run('start-owner-demo.sh',good=False);require(not any('up' in c['args'] for c in f.calls()[calls:]));f.unchanged()
    finally:f.close()
check('Startup refuses volumes labeled as another installation', wrong_volume_label)

def compose_isolation_contract():
    import yaml
    model=yaml.safe_load((ROOT/'compose.owner-demo.yaml').read_text());services=model['services']
    require(set(services)=={'db','app','worker','tools'})
    require(services['app']['ports']==['127.0.0.1:${ECIPOMS_OWNER_DEMO_PORT:?Missing demo port}:8080'])
    require(all('ports' not in services[name] for name in ['db','worker','tools']))
    require(services['db']['environment']['MYSQL_DATABASE']=='ec_ipoms_owner_demo')
    require(set(model['volumes'])=={'owner_demo_mysql','owner_demo_runtime','owner_demo_mail'})
    require(all('${ECIPOMS_OWNER_DEMO_PROJECT' in v['name'] and not v.get('external') for v in model['volumes'].values()))
    require('${ECIPOMS_OWNER_DEMO_PROJECT' in model['networks']['owner_demo']['name'])
    require('ipam' not in model['networks']['owner_demo']);require(services['tools']['profiles']==['setup'])
    require(all(v['read_only'] and v['bind']['create_host_path'] is False for name in ['app','worker'] for v in services[name]['volumes'] if isinstance(v,dict)))
    dockerfile=(ROOT/'deploy/owner-demo/Dockerfile').read_text();require('COPY . ' not in dockerfile);require('COPY config/ ' not in dockerfile)
    ignore=(ROOT/'deploy/owner-demo/Dockerfile.dockerignore').read_text().splitlines();require('*' in ignore);require('!storage/' not in ignore);require('!config/mail-worker.env' not in ignore)
check('Compose exposes only localhost app and keeps database, mail, runtime and build inputs separate', compose_isolation_contract)

failed=sum(not row['pass'] for row in results)
report={'suite':'Owner demo launchers v0.7.3','passed':len(results)-failed,'failed':failed,
        'validation':'Real POSIX shell launchers, mocked Docker CLI, native PHP private profile generation, and static YAML/source contracts. No Docker daemon, container build, MySQL, SMTP, real email, Mac device or browser was used.',
        'tests':results}
(ROOT/'tests/owner-demo-launchers-v073-results.json').write_text(json.dumps(report,indent=2)+'\n')
print(f'\n{len(results)-failed} passed; {failed} failed. No real email was sent.')
raise SystemExit(bool(failed))
