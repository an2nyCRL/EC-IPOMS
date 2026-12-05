"""Start-helper guard checks with a fake Docker executable and disposable files.

No Docker daemon, image build, real volume, private profile or device is touched.
PowerShell checks are explicitly static when pwsh is unavailable.
"""
from pathlib import Path
import datetime
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
RESULTS = []


def check(name, fn, scope='executed shell with mock Docker'):
    try:
        fn()
        RESULTS.append({'name': name, 'pass': True, 'scope': scope})
        print('PASS ' + name)
    except Exception as error:
        RESULTS.append({'name': name, 'pass': False, 'scope': scope, 'error': str(error)})
        print('FAIL ' + name + ': ' + str(error))


def expect(value, detail='Assertion failed'):
    if not value:
        raise AssertionError(detail)


def scenario(args=(), docker=True, daemon=0, volume=0, up=0, ps=0,
             project='ec-ipoms-existing-shop', missing=(), controls=False):
    with tempfile.TemporaryDirectory(prefix='ecipoms-lan-helper-') as temporary:
        folder = Path(temporary)
        shutil.copy2(ROOT / 'start-lan.sh', folder / 'start-lan.sh')
        (folder / 'compose.lan.yaml').write_text('# Mock only: no Compose parser or daemon is used.\n')
        private = folder / 'storage/private'
        private.mkdir(parents=True)
        if 'compose' not in missing:
            (private / 'lan-compose.env').write_text('COMPOSE_PROJECT_NAME=' + project + '\n')
        if 'app' not in missing:
            (private / 'lan-app.env').write_text('APP_ORIGIN=https://192.0.2.15\n')
        if controls:
            (private / 'control.enabled').write_text('{"synthetic":true}\n')
            for name in ['control-app.env','control-worker.env']:
                if name not in missing:(private / name).write_text('SYNTHETIC_ONLY=1\n')
            if 'overlay' not in missing:(folder / 'compose.controls.yaml').write_text('# Mock overlay only\n')
        snapshot = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in private.iterdir()}
        binaries = folder / 'bin'
        binaries.mkdir()
        for name in ['dirname', 'sed']:
            source = shutil.which(name)
            expect(source is not None, name + ' is needed to run the actual shell helper')
            (binaries / name).symlink_to(source)
        if docker:
            executable = binaries / 'docker'
            executable.write_text('#!' + sys.executable + '\n' + '''import json, os, sys
from pathlib import Path
args=sys.argv[1:]
with open(os.environ['MOCK_LOG'],'a') as stream: stream.write(json.dumps(args)+'\\n')
if args==['info']: sys.exit(int(os.environ['MOCK_DAEMON']))
if args[:2]==['volume','inspect']: sys.exit(int(os.environ['MOCK_VOLUME']))
if args and args[0]=='compose':
    if 'up' in args: sys.exit(int(os.environ['MOCK_UP']))
    if args[-1]=='ps':
        print('SYNTHETIC MOCK STATUS ONLY')
        sys.exit(int(os.environ['MOCK_PS']))
sys.exit(91)
''')
            executable.chmod(0o700)
        env = dict(os.environ, PATH=str(binaries), MOCK_LOG=str(folder / 'docker.jsonl'),
                   COMPOSE_PROJECT_NAME='wrong-inherited-project', MOCK_DAEMON=str(daemon), MOCK_VOLUME=str(volume), MOCK_UP=str(up), MOCK_PS=str(ps))
        process = subprocess.run(['/bin/sh', str(folder / 'start-lan.sh'), *args],
                                 cwd=folder.parent, env=env, text=True, capture_output=True, timeout=15)
        log = folder / 'docker.jsonl'
        calls = [json.loads(line) for line in log.read_text().splitlines()] if log.exists() else []
        expect(snapshot == {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in private.iterdir()},
               'The helper modified private profile contents')
        return {'code': process.returncode, 'output': process.stdout + process.stderr, 'calls': calls}


def stopped(result, fragment=None):
    expect(result['code'] != 0, 'Unsafe scenario unexpectedly succeeded')
    expect(not any(call and call[0] == 'compose' for call in result['calls']), 'Compose ran despite the guard')
    if fragment:
        expect(fragment in result['output'], 'Expected explanatory message was absent')


def invalid_option():
    r = scenario(['--reset'])
    expect(r['code'] == 2 and not r['calls'] and 'Usage:' in r['output'])


check('Unsupported option stops before Docker calls', invalid_option)

def extra_options():
    r = scenario(['--status', '--build'])
    expect(r['code'] == 2 and not r['calls'] and 'Usage:' in r['output'])


check('Extra options are rejected before Docker calls', extra_options)
check('Missing Docker reports installation requirement', lambda: stopped(scenario(docker=False), 'Install Docker'))
check('Stopped daemon prevents volume and Compose actions', lambda: stopped(scenario(daemon=1), 'Start Docker'))
check('Missing LAN app profile blocks startup', lambda: stopped(scenario(missing=['app']), 'configure-lan'))
check('Missing LAN Compose profile blocks startup', lambda: stopped(scenario(missing=['compose']), 'configure-lan'))
check('Invalid uppercase project identity is rejected', lambda: stopped(scenario(project='WrongProject'), 'project identity'))
check('Duplicated project keys are rejected', lambda: stopped(scenario(project='first\nCOMPOSE_PROJECT_NAME=second'), 'project identity'))
check('Project identity cannot start with a hyphen', lambda: stopped(scenario(project='-bad'), 'project name'))
check('Project identity length is bounded to 63 characters', lambda: stopped(scenario(project='a' * 64), 'project name'))
check('Missing existing MySQL volume blocks replacement database startup',
      lambda: stopped(scenario(volume=1), 'empty replacement database'))


def status_only():
    r = scenario(['--status'])
    expect(r['code'] == 0)
    expect(r['calls'] == [['info'], ['volume', 'inspect', 'ec-ipoms-existing-shop_ec_ipoms_mysql'],
                         ['compose', '-p', 'ec-ipoms-existing-shop', '--env-file', 'storage/private/lan-compose.env', '-f', 'compose.lan.yaml', 'ps']])
    expect('https://192.0.2.15' in r['output'])


check('Status validates the existing volume and inspects without starting containers', status_only)


def start(build=False):
    r = scenario(['--build'] if build else [])
    expect(r['code'] == 0)
    calls = [call for call in r['calls'] if call and call[0] == 'compose']
    expect(calls == [
        ['compose', '-p', 'ec-ipoms-existing-shop', '--env-file', 'storage/private/lan-compose.env', '-f', 'compose.lan.yaml',
         'up', '-d', '--build' if build else '--no-build'],
        ['compose', '-p', 'ec-ipoms-existing-shop', '--env-file', 'storage/private/lan-compose.env', '-f', 'compose.lan.yaml', 'ps']])
    expect('does not turn on a powered-off computer' in r['output'])
    return r


check('Ordinary start uses existing images with explicit no-build', lambda: start(False))
check('Explicit build option is the only path enabling an image build', lambda: start(True))


def failed_start():
    r = scenario(up=17)
    expect(r['code'] == 17)
    expect(not any(call[-1] == 'ps' for call in r['calls']))
    expect('Open the configured address' not in r['output'])


check('Startup failure is propagated without a success URL or status claim', failed_start)


def failed_status():
    r = scenario(['--status'], ps=18)
    expect(r['code'] == 18 and 'Open the configured address' not in r['output'])


check('Status failure is propagated without a success URL', failed_status)


def non_destructive():
    for args in [[], ['--build'], ['--status']]:
        r = scenario(args, project='preserved-cafe-2026')
        expect(['volume', 'inspect', 'preserved-cafe-2026_ec_ipoms_mysql'] in r['calls'])
        for call in r['calls']:
            if call and call[0]=='compose': expect(call[call.index('-p')+1]=='preserved-cafe-2026', 'Saved project was not pinned')
            expect(not any(word in call for word in ['down', 'rm', 'prune', 'create', 'init', 'migrate']),
                   'Unexpected destructive, provisioning or migration action: ' + repr(call))


check('Existing project identity and private files are retained; no destructive/provisioning command runs', non_destructive)

def retired_marker_start(args=(), missing=()):
    r=scenario(args,controls=True,missing=missing);expect(r['code']==0)
    calls=[call for call in r['calls'] if call and call[0]=='compose']
    prefix=['compose','-p','ec-ipoms-existing-shop','--env-file','storage/private/lan-compose.env','-f','compose.lan.yaml']
    expect(calls==([prefix+['ps']] if args==['--status'] else [prefix+['up','-d','--build' if args==['--build'] else '--no-build'],prefix+['ps']]))
    expect('/control' not in r['output'])

check('Historical control marker does not enable services during normal startup',lambda:retired_marker_start())
check('Historical control marker does not enable services during rebuild',lambda:retired_marker_start(['--build']))
check('Historical control marker does not enable services during status',lambda:retired_marker_start(['--status']))
for retired in ['control-app.env','control-worker.env','overlay']:
    check('Retired control file is no longer a startup dependency: '+retired,lambda name=retired:retired_marker_start(missing=[name]))


def powershell_guards():
    text = (ROOT / 'start-lan.ps1').read_text()
    for required in ["Get-Command docker", "docker info", "Test-Path -LiteralPath", "@($ProjectLine).Count -ne 1",
                     "^[a-z0-9][a-z0-9_-]{0,62}$", 'docker volume inspect', 'empty replacement database',
                     "if (-not $Status)", 'up -d --build', 'up -d --no-build', '$LASTEXITCODE -ne 0',
                     'Could not inspect the running stack.', 'does not power on the computer']:
        expect(required in text, 'Missing PowerShell guard: ' + required)
    expect(text.index('docker volume inspect') < text.index('up -d --build'))
    for required in ['@EcipomsComposeArgs','if ($Build -and $Status)']:
        expect(required in text,'Missing PowerShell guard: '+required)
    for retired in ['control.enabled','control-app.env','control-worker.env','compose.controls.yaml']:
        expect(retired not in text,'Retired control dependency remains: '+retired)


check('PowerShell source contains matching daemon/config/volume/build/status/failure guards',
      powershell_guards, 'static source inspection; PowerShell runtime not executed')

report = {'generated_at': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'passed': sum(result['pass'] for result in RESULTS), 'failed': sum(not result['pass'] for result in RESULTS),
          'executed_shell_cases': sum(result['scope'] == 'executed shell with mock Docker' for result in RESULTS),
          'static_powershell_cases': sum(result['scope'].startswith('static') for result in RESULTS),
          'pwsh_available': shutil.which('pwsh') is not None,
          'scope': 'Actual POSIX shell helper executed against a fake Docker executable and disposable synthetic profiles. '
                   'No real Docker daemon, Compose parsing, build, volume, restart, private configuration, LAN, SSH, Wake-on-LAN '
                   'or Android/browser/device tested. PowerShell guard checks are source inspection only.',
          'tests': RESULTS}
(ROOT / 'tests/start-lan-results.json').write_text(json.dumps(report, indent=2) + '\n')
print(str(report['passed']) + '/' + str(len(RESULTS)) + ' passed')
sys.exit(1 if report['failed'] else 0)
