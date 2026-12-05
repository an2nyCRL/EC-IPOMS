#!/usr/bin/env python3
"""Offline SMS deployment checks: temporary shell fixtures and daemonless Compose models.

Run with Python 3. Set ECIPOMS_COMPOSE_BIN to an official standalone Compose v2
binary, or provide docker compose. PyYAML is a static-only fallback. No container,
provider, account, existing private configuration, or Windows process is touched.
"""
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
RESULTS = []
SOURCES = [
    'setup-sms.sh', 'setup-sms.ps1', 'config/sms.example.env',
    'setup-fresh.sh', 'setup-fresh.ps1', 'compose.remote.yaml',
    'compose.fresh.yaml', 'compose.lan.yaml', 'deploy/lan/entrypoint.sh',
    'Dockerfile.lan', 'upgrade-system.sh', 'upgrade-system.ps1',
    'start-fresh.sh', 'start-remote.sh', 'deploy/remote/launch-common.sh',
    'tests/sms-deployment-v075.py',
]
SYNTHETIC_SECRET = 'synthetic-provider-key-never-print'
COMPOSE_VERSION = None
MODEL_MODE = 'not evaluated'
COMPOSE_PROFILES = []


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def case(name, evidence, action):
    try:
        action()
        RESULTS.append({'name': name, 'evidence': evidence, 'pass': True})
    except Exception as error:
        RESULTS.append({'name': name, 'evidence': evidence, 'pass': False,
                        'error': str(error).replace(SYNTHETIC_SECRET, '[redacted]')})


def source(path):
    return (ROOT / path).read_text()


def private_snapshot(directory):
    return {str(p.relative_to(directory)): hashlib.sha256(p.read_bytes()).hexdigest()
            for p in directory.rglob('*') if p.is_file() and not p.is_symlink()}


def fixture(parent, name):
    project = parent / name
    project.mkdir(mode=0o700)
    (project / 'config').mkdir()
    shutil.copyfile(ROOT / 'setup-sms.sh', project / 'setup-sms.sh')
    shutil.copyfile(ROOT / 'config/sms.example.env', project / 'config/sms.example.env')
    commands = project / 'test-bin'
    commands.mkdir()
    for command in ['dirname', 'mkdir', 'chmod', 'cat', 'sed', 'id']:
        executable = shutil.which(command)
        require(executable is not None, 'Missing local shell utility: ' + command)
        (commands / command).symlink_to(executable)
    trace = parent / (name + '-external-calls.jsonl')
    blocked = '#!/bin/sh\nprintf "%s\\n" "blocked external command" >> "$SMS_TEST_TRACE"\nexit 97\n'
    for command in ['docker', 'curl', 'wget', 'php', 'sendmail', 'ssh', 'nc']:
        path = commands / command
        path.write_text(blocked)
        path.chmod(0o700)
    env = dict(os.environ, PATH=str(commands), SMS_TEST_TRACE=str(trace))
    return project, env, trace


def setup(project, env, trace, expected=0, extra=()):
    result = subprocess.run(['/bin/sh', str(project / 'setup-sms.sh'), *extra],
                            cwd=project.parent, env=env, capture_output=True, text=True,
                            timeout=10)
    require((result.returncode == 0) == (expected == 0), 'Unexpected setup success/failure.')
    require(not trace.exists(), 'Setup attempted an external command.')
    require(SYNTHETIC_SECRET not in result.stdout + result.stderr, 'Setup printed a private value.')
    return result


def fresh_setup(parent):
    project, env, trace = fixture(parent, 'create')
    setup(project, env, trace)
    directory = project / 'storage/private/sms'
    profile = directory / 'provider.env'
    require(stat.S_IMODE(directory.stat().st_mode) == 0o700, 'SMS directory is not mode 700.')
    require(stat.S_IMODE(profile.stat().st_mode) == 0o600, 'SMS profile is not mode 600.')
    require(profile.read_bytes() == (ROOT / 'config/sms.example.env').read_bytes(), 'Disabled template was changed.')
    values = dict(line.split('=', 1) for line in profile.read_text().splitlines()
                  if line and not line.startswith('#'))
    require(values == {'SMS_PROVIDER': 'disabled', 'SMS_SEMAPHORE_API_KEY': '', 'SMS_SENDER_NAME': ''},
            'New SMS settings are not disabled and empty.')


def repeat_setup(parent):
    project, env, trace = fixture(parent, 'repeat')
    setup(project, env, trace)
    (project / 'storage/private/sms/provider.env').write_text(
        'SMS_PROVIDER=semaphore\nSMS_SEMAPHORE_API_KEY=' + SYNTHETIC_SECRET + '\nSMS_SENDER_NAME=Eclissi\n')
    for path in ['.env', 'storage/private/remote-app.env', 'storage/private/remote-compose.env',
                 'storage/private/remote.prepared.json', 'storage/private/lan-app.env',
                 'storage/private/worker.env']:
        (project / path).write_text('synthetic preserved installation bytes\n')
    before = private_snapshot(project)
    result = setup(project, env, trace)
    require('retained' in result.stdout, 'Repeat setup did not explain preservation.')
    require(private_snapshot(project) == before, 'Repeat setup overwrote private settings or source.')


def linked_directory(parent, relative):
    name = 'linked-' + relative.replace('/', '-')
    project, env, trace = fixture(parent, name)
    target = parent / (name + '-target')
    target.mkdir()
    (target / 'sentinel').write_text('unchanged')
    path = project / relative
    path.parent.mkdir(parents=True, exist_ok=True)
    path.symlink_to(target, target_is_directory=True)
    setup(project, env, trace, expected=1)
    require(list(target.iterdir()) == [target / 'sentinel'], 'Linked target was modified.')
    require((target / 'sentinel').read_text() == 'unchanged', 'Linked target contents changed.')


def linked_profile(parent, dangling=False):
    project, env, trace = fixture(parent, 'dangling-profile' if dangling else 'linked-profile')
    directory = project / 'storage/private/sms'
    directory.mkdir(parents=True)
    target = parent / ('absent-profile' if dangling else 'private-target')
    if not dangling:
        target.write_text(SYNTHETIC_SECRET)
    (directory / 'provider.env').symlink_to(target)
    setup(project, env, trace, expected=1)
    require(not target.exists() if dangling else target.read_text() == SYNTHETIC_SECRET,
            'Linked profile target was created or changed.')


def occupied_path(parent, profile=False):
    project, env, trace = fixture(parent, 'occupied-profile' if profile else 'occupied-directory')
    path = project / ('storage/private/sms/provider.env' if profile else 'storage/private/sms')
    path.parent.mkdir(parents=True)
    if profile:
        path.mkdir()
    else:
        path.write_text('unchanged')
    setup(project, env, trace, expected=1)
    require(path.is_dir() if profile else path.read_text() == 'unchanged', 'Occupied path changed.')


def invalid_argument(parent):
    project, env, trace = fixture(parent, 'argument')
    setup(project, env, trace, expected=1, extra=('--send',))
    require(not (project / 'storage').exists(), 'Unknown arguments created settings.')


def status_launcher(parent, remote):
    label = 'remote' if remote else 'fresh'
    project, env, trace = fixture(parent, 'status-' + label)
    files = ['start-' + label + '.sh', 'compose.' + label + '.yaml']
    if remote:
        files += ['deploy/remote/launch-common.sh', 'deploy/remote/configure.php',
                  'deploy/remote/tunnel-bootstrap.yaml', 'deploy/fresh/bootstrap.yaml']
    for name in files:
        target = project / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / name, target)
    private = project / 'storage/private'
    private.mkdir(parents=True)
    for name in ['fresh-install.started', 'fresh-install.complete']:
        (private / name).write_text('ec-ipoms-fresh-063\n')
    (private / 'lan-app.env').write_text('TRUSTED_PROXY_IPS=172.30.91.2\nAPP_ORIGIN=https://192.168.1.50:8447\n')
    (private / 'lan-compose.env').write_text('COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_LAN_HOST=192.168.1.50\nECIPOMS_HTTPS_PORT=8447\n')
    (private / 'worker.env').write_text('synthetic smtp profile\n')
    if remote:
        (private / 'remote-app.env').write_text('synthetic app profile\n')
        (private / 'remote-compose.env').write_text('COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_REMOTE_HOST=cafe-test.ts.net\n')
        (private / 'remote.prepared.json').write_text('{}\n')
    docker = project / 'test-bin/docker'
    docker.write_text('#!' + sys.executable + '\n' + '''import json, os, sys
args=sys.argv[1:]
with open(os.environ['SMS_TEST_TRACE'],'a') as output: output.write(json.dumps(args)+'\\n')
if args==['info'] or args==['compose','version'] or args[:2]==['volume','inspect']: pass
elif args and args[0]=='compose' and args[-1]=='ps': print('app\\nsms-worker')
elif 'run' in args and 'deploy/remote/configure.php' in args and args[-1] in ['validate','check-node','check-route']: pass
elif 'exec' in args and 'tailscale' in args and args[-2:]==['status','--json']: print('{}')
else: sys.exit(97)
''')
    before = private_snapshot(project)
    result = subprocess.run(['/bin/sh', str(project / ('start-' + label + '.sh')), '--status'],
                            cwd=project.parent, env=env, capture_output=True, text=True, timeout=10)
    require(result.returncode == 0, 'Synthetic status launcher failed: ' + result.stderr)
    calls = [json.loads(line) for line in trace.read_text().splitlines()]
    forbidden = {'up', 'build', 'stop', 'down', 'restart', 'rm', 'kill', 'mark-active'}
    require(all(not forbidden.intersection(call) for call in calls), 'Status attempted a Docker mutation.')
    require(private_snapshot(project) == before, 'Status changed saved files.')
    require(not (private / 'sms').exists(), 'Status created the optional SMS directory.')


def mounted(service, target):
    for volume in service.get('volumes', []):
        if isinstance(volume, str):
            parts = volume.split(':')
            volume = {'source': parts[0], 'target': parts[1], 'read_only': 'ro' in parts[2:]}
        if volume.get('target') == target:
            return volume
    raise AssertionError('Required mount is missing: ' + target)


def compose_checks(parent):
    global COMPOSE_VERSION, MODEL_MODE
    binary = os.environ.get('ECIPOMS_COMPOSE_BIN')
    command = [binary] if binary else (['docker', 'compose'] if shutil.which('docker') else None)
    if command:
        version = subprocess.run(command + ['version'], capture_output=True, text=True, check=True, timeout=15)
        COMPOSE_VERSION = version.stdout.strip()
        MODEL_MODE = 'official Docker Compose config --format json; no daemon connection'
    else:
        import yaml
        COMPOSE_VERSION = 'PyYAML ' + yaml.__version__
        MODEL_MODE = 'static YAML parse only; official Compose not executed'
    for name in ['fresh', 'remote', 'lan']:
        if command:
            directory = parent / ('compose-' + name)
            directory.mkdir()
            parameters = directory / 'compose.env'
            project_name = 'ec-ipoms-synthetic-lan' if name == 'lan' else 'ec-ipoms-fresh-063'
            values = {'COMPOSE_PROJECT_NAME': project_name, 'ECIPOMS_REMOTE_HOST': 'cafe-test.ts.net',
                      'ECIPOMS_LAN_HOST': '192.168.1.50', 'ECIPOMS_HTTPS_PORT': '8447'}
            parameters.write_text(''.join(key + '=' + value + '\n' for key, value in values.items()))
            clean_env = {key: value for key, value in os.environ.items()
                         if not key.startswith(('ECIPOMS_', 'COMPOSE_', 'DOCKER_'))}
            clean_env.update(values)
            result = subprocess.run(command + ['--project-directory', str(directory), '--env-file', str(parameters),
                                    '-f', str(ROOT / ('compose.' + name + '.yaml')), 'config', '--format', 'json'],
                                    capture_output=True, text=True, env=clean_env, check=True, timeout=15)
            model = json.loads(result.stdout)
            require(model['name'] == project_name, name + ': project identity changed.')
        else:
            model = yaml.safe_load(source('compose.' + name + '.yaml'))
        COMPOSE_PROFILES.append(name)
        services = model['services']
        profile = 'remote-app.env' if name == 'remote' else 'lan-app.env'
        for service_name in ['app', 'sms-worker']:
            service = services[service_name]
            saved = mounted(service, '/run/ecipoms/app.env')
            sms = mounted(service, '/run/ecipoms/sms')
            require(saved['source'].endswith('/storage/private/' + profile) and saved.get('read_only'),
                    name + ': application profile was replaced or writable.')
            # Compose's normalized JSON omits false-valued bind options. Short
            # syntax mounts normalize to create_host_path:true and fail here.
            require(sms['source'].endswith('/storage/private/sms') and sms.get('type') == 'bind'
                    and sms.get('read_only') and sms.get('bind', {}).get('create_host_path', False) is False,
                    name + ': SMS mount can create a host directory or is not read-only.')
            environment = service.get('environment', {})
            require(environment.get('ECIPOMS_SMS_CONFIG') == '/run/ecipoms/sms/provider.env',
                    name + ': app/worker selects another SMS profile.')
            require('APP_ORIGIN' not in environment and not any(key.startswith('MAIL_') for key in environment),
                    name + ': saved origin or SMTP settings are overridden.')
            require(not service.get('ports'), name + ': app/SMS worker exposes host ports.')
            require('backend' in service.get('networks', []), name + ': worker lost its backend network.')
            require(not any('worker.env' in (v.get('source', '') if isinstance(v, dict) else v)
                            for v in service.get('volumes', [])), name + ': SMTP private key profile is exposed.')
        worker = services['sms-worker']
        require(worker['command'] == ['sh', '-c', 'while true; do php bin/console.php sms-worker --limit=10; sleep 2; done'],
                name + ': SMS dispatcher or poll interval changed.')
        mail = mounted(services['mail-worker'], '/run/ecipoms/worker.env')
        require(mail['source'].endswith('/storage/private/worker.env') and mail.get('read_only'),
                name + ': existing SMTP worker profile changed.')
        require(not any('/run/ecipoms/sms' in (v.get('target', '') if isinstance(v, dict) else v)
                        for v in services['mail-worker'].get('volumes', [])), name + ': mail worker received SMS credentials.')


def entrypoint_check():
    text = source('deploy/lan/entrypoint.sh')
    require('install -m 600 -o www-data -g www-data /run/ecipoms/sms/provider.env' in text,
            'The Apache runtime cannot read a protected SMS copy.')
    require('mv -f "$ecipoms_sms_temp" /app/storage/runtime-sms.env' in text
            and 'export ECIPOMS_SMS_CONFIG=/app/storage/runtime-sms.env' in text,
            'The Apache runtime copy is not selected atomically.')
    require('rm -f /app/storage/runtime-sms.env' in text, 'A stale optional SMS copy can survive restart.')
    require('ENV ECIPOMS_CONFIG=/run/ecipoms/app.env' in source('Dockerfile.lan'),
            'CLI workers no longer select the saved application profile.')


def fresh_initialization_check():
    shell = source('setup-fresh.sh')
    require(shell.index('mkdir -m 700 storage/private/sms') < shell.index('sh ./start-fresh.sh --build'),
            'Fresh shell installation mounts SMS before creating its private directory.')
    powershell = source('setup-fresh.ps1')
    require(powershell.index('Protect-EcipomsPrivateDirectory $PrivateDirectory')
            < powershell.index("New-Item -ItemType Directory -Path (Join-Path $PrivateDirectory 'sms')")
            < powershell.index("& (Join-Path $PSScriptRoot 'start-fresh.ps1') -Build"),
            'Fresh Windows installation does not inherit its private ACL before SMS startup.')


def updater_check():
    shell = source('upgrade-system.sh')
    require('ecipoms_compose stop --timeout 60 app mail-worker sms-worker' in shell,
            'Shell updater does not stop the SMS writer.')
    require('app|mail-worker|sms-worker|control-web|control-runner' in shell,
            'Shell updater does not verify SMS writer shutdown.')
    begin = shell.index("ecipoms_phase='stopping writers for a coherent backup'")
    require(shell.index('\necipoms_stop\n', begin) < shell.index('ecipoms_helper snapshot', begin)
            < shell.index('dump-database.sh', begin) < shell.index('ecipoms_console migrate', begin),
            'Shell updater snapshots or migrates before stopping writers.')
    require('ecipoms_stop; then' in shell, 'Failure cleanup does not reuse writer shutdown.')
    powershell = source('upgrade-system.ps1')
    require("@('stop', '--timeout', '60', 'app', 'mail-worker', 'sms-worker')" in powershell
            and "@('app', 'mail-worker', 'sms-worker', 'control-web', 'control-runner')" in powershell,
            'Windows updater does not stop/check the SMS writer.')
    begin = powershell.index("$UpgradePhase = 'stopping writers for a coherent backup'")
    require(powershell.index('Stop-UpgradeWriters', begin) < powershell.index("@('snapshot'", begin)
            < powershell.index('dump-database.sh', begin) < powershell.index("Invoke-UpgradeConsole 'migrate'", begin),
            'Windows updater snapshots or migrates before stopping writers.')
    require("'app', 'mail-worker', 'sms-worker')" in powershell[powershell.index('$StartServices'):],
            'Windows updater omits the updated SMS worker on restart.')


def windows_setup_review():
    text = source('setup-sms.ps1')
    require('ReparsePoint' in text and '[IO.FileMode]::CreateNew' in text,
            'Windows settings helper lost link or no-overwrite safeguards.')
    require('SetAccessRuleProtection($true, $false)' in text and 'Set-Acl -LiteralPath $DirectoryPath' in text,
            'Windows settings helper does not protect the private directory.')
    require(not re.search(r'Invoke-WebRequest|Invoke-RestMethod|Start-Process|\b(?:curl|wget|docker)\b', text),
            'Windows settings helper contains an external operation.')


with tempfile.TemporaryDirectory(prefix='ecipoms-sms-deployment-') as temporary:
    parent = Path(temporary)
    case('Setup creates only disabled SMS settings with directory 700/file 600', 'executed synthetic shell', lambda: fresh_setup(parent))
    case('Repeated setup preserves enabled SMS and existing app/mail/tunnel profiles', 'executed synthetic shell', lambda: repeat_setup(parent))
    for relative in ['storage', 'storage/private', 'storage/private/sms']:
        case('Setup rejects linked ' + relative, 'executed synthetic shell', lambda value=relative: linked_directory(parent, value))
    case('Setup rejects a linked provider file without reading its secret', 'executed synthetic shell', lambda: linked_profile(parent))
    case('Setup rejects a dangling provider link', 'executed synthetic shell', lambda: linked_profile(parent, True))
    case('Setup rejects an occupied SMS directory path', 'executed synthetic shell', lambda: occupied_path(parent))
    case('Setup rejects a directory used as provider.env', 'executed synthetic shell', lambda: occupied_path(parent, True))
    case('Unsupported setup arguments cannot create settings', 'executed synthetic shell', lambda: invalid_argument(parent))
    case('Fresh status inspects without starting workers or creating SMS settings', 'executed shell with Docker mock', lambda: status_launcher(parent, False))
    case('Remote status retains read-only profile/tunnel inspection', 'executed shell with Docker mock', lambda: status_launcher(parent, True))
    case('Three Compose profiles retain private origins, read-only SMS mounts and isolated workers', 'daemonless Compose or static YAML; see model_mode', lambda: compose_checks(parent))
    case('Apache receives a private readable SMS copy; CLI retains the saved app profile', 'source-reviewed assertions', entrypoint_check)
    case('Fresh installers create the private SMS directory before first stack startup', 'source-reviewed shell and PowerShell assertions', fresh_initialization_check)
    case('Both upgraders stop/check SMS writers before snapshot, dump and migration', 'source-reviewed shell and PowerShell assertions', updater_check)
    case('Windows SMS helper retains private ACL, reparse rejection and no-overwrite setup', 'PowerShell source-reviewed only; not executed on Windows', windows_setup_review)

report = {
    'suite': 'SMS deployment v0.7.5', 'runtime': 'Python ' + sys.version.split()[0],
    'executed_at_utc': datetime.now(timezone.utc).isoformat(),
    'compose_runtime': COMPOSE_VERSION, 'model_mode': MODEL_MODE,
    'compose_profiles_parsed': COMPOSE_PROFILES,
    'passed': sum(row['pass'] for row in RESULTS), 'failed': sum(not row['pass'] for row in RESULTS),
    'scope': 'Temporary shell fixtures; mocked Docker status calls; daemonless Compose parsing or explicitly labeled static YAML fallback. No Docker daemon, real deployment, provider connection, SMS/email, existing private profile or native Windows execution.',
    'source_sha256': {path: hashlib.sha256((ROOT / path).read_bytes()).hexdigest() for path in SOURCES},
    'cases': RESULTS,
}
encoded = json.dumps(report, indent=2) + '\n'
require(SYNTHETIC_SECRET not in encoded, 'A synthetic private value was included in the report.')
(ROOT / 'tests/sms-deployment-v075-results.json').write_text(encoded)
print(encoded, end='')
raise SystemExit(1 if report['failed'] else 0)
