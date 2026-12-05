#!/usr/bin/env python3
"""Verify SMS deployment retirement with local fixtures and daemonless Compose.

Set ECIPOMS_COMPOSE_BIN to official Compose v2, or provide docker compose.
ECIPOMS_V074_ARCHIVE optionally selects the original complete v0.7.4 ZIP for
byte-preservation checks. No Docker engine, provider, Windows process or real
private installation is used. Legacy worker stop/failure scenarios are exercised
separately by tests/upgrade-system.py.
"""
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
CASES = []
COMPOSE = [os.environ['ECIPOMS_COMPOSE_BIN']] if os.getenv('ECIPOMS_COMPOSE_BIN') else ['docker', 'compose']
COMPOSE_VERSION = None
SECRET = 'SYNTHETIC-RETIRED-PROVIDER-SECRET'
RESTORED = ['compose.fresh.yaml', 'compose.remote.yaml', 'compose.lan.yaml',
            'deploy/lan/entrypoint.sh', 'setup-fresh.sh', 'setup-fresh.ps1', '.env.example']
SOURCES = RESTORED + ['setup-sms.sh', 'setup-sms.ps1', 'config/sms.example.env',
    'deployment/privileges.example.sql', 'upgrade-system.sh', 'upgrade-system.ps1',
    'start-fresh.sh', 'start-remote.sh', 'deploy/remote/launch-common.sh',
    'tests/sms-retirement-v076.py']


def require(condition, reason):
    if not condition:
        raise AssertionError(reason)


def check(name, evidence, action):
    try:
        action()
        CASES.append({'name': name, 'evidence': evidence, 'pass': True})
    except Exception as error:
        CASES.append({'name': name, 'evidence': evidence, 'pass': False,
                      'error': str(error).replace(SECRET, '[redacted]')})


def source(name):
    return (ROOT / name).read_text()


def snapshot(root):
    result = {}
    for path in root.rglob('*'):
        if path.is_symlink():
            result[str(path.relative_to(root))] = ['link', os.readlink(path)]
        elif path.is_file():
            result[str(path.relative_to(root))] = ['file', hashlib.sha256(path.read_bytes()).hexdigest(), path.stat().st_mode & 0o777]
        elif path.is_dir():
            result[str(path.relative_to(root))] = ['directory', path.stat().st_mode & 0o777]
    return result


def fixture(parent, name):
    project = parent / name
    project.mkdir(mode=0o700)
    commands = parent / (name + '-bin')
    commands.mkdir()
    trace = parent / (name + '-calls.jsonl')
    for command in ['dirname', 'cat', 'sed', 'id']:
        executable = shutil.which(command)
        require(executable is not None, 'A required local shell utility is missing.')
        (commands / command).symlink_to(executable)
    for command in ['mkdir', 'chmod', 'rm', 'curl', 'wget', 'php', 'docker', 'sendmail', 'ssh', 'nc']:
        path = commands / command
        path.write_text('#!/bin/sh\nprintf "%s\\n" "blocked command" >> "$RETIREMENT_TRACE"\nexit 97\n')
        path.chmod(0o700)
    env = dict(os.environ, PATH=str(commands), RETIREMENT_TRACE=str(trace),
               SMS_PROVIDER='semaphore', SMS_SEMAPHORE_API_KEY=SECRET,
               ECIPOMS_SMS_CONFIG=str(project / 'storage/private/sms/provider.env'))
    return project, env, trace


def inert_setup(parent, variant):
    project, env, trace = fixture(parent, 'setup-' + variant)
    shutil.copyfile(ROOT / 'setup-sms.sh', project / 'setup-sms.sh')
    target = None
    if variant in ['existing', 'linked-file', 'malformed']:
        private = project / 'storage/private/sms'
        private.mkdir(parents=True)
        for name in ['.env', 'storage/private/remote-app.env', 'storage/private/lan-app.env', 'storage/private/worker.env']:
            (project / name).write_text('saved installation bytes\n')
        profile = private / 'provider.env'
        if variant == 'linked-file':
            target = parent / 'outside-private-target'
            target.write_text(SECRET)
            profile.symlink_to(target)
        else:
            profile.write_text(SECRET if variant == 'malformed' else 'SMS_PROVIDER=semaphore\nSMS_SEMAPHORE_API_KEY=' + SECRET + '\n')
            profile.chmod(0o600)
    elif variant == 'linked-directory':
        target = parent / 'outside-private-directory'
        target.mkdir()
        (target / 'sentinel').write_text(SECRET)
        (project / 'storage').symlink_to(target, target_is_directory=True)
    before = snapshot(project)
    extra = ['--send', '--enable'] if variant == 'arguments' else []
    result = subprocess.run(['/bin/sh', str(project / 'setup-sms.sh'), *extra], cwd=parent,
                            env=env, capture_output=True, text=True, timeout=10)
    require(result.returncode == 0, 'Retired setup did not return guidance.')
    require('discontinued' in result.stdout and 'email links' in result.stdout, 'Retired setup lacks clear guidance.')
    require(snapshot(project) == before, 'Retired setup changed files, links or permissions.')
    require(not trace.exists(), 'Retired setup attempted a local mutation or external command.')
    require(SECRET not in result.stdout + result.stderr, 'Retired setup printed private settings.')
    if target is not None:
        require((target / 'sentinel').read_text() == SECRET if target.is_dir() else target.read_text() == SECRET,
                'A linked target was changed.')


def launch(parent, remote, status):
    label = 'remote' if remote else 'fresh'
    project, env, trace = fixture(parent, label + ('-status' if status else '-start'))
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
    (private / 'worker.env').write_text('retained synthetic sender profile\n')
    if remote:
        (private / 'remote-app.env').write_text('APP_ORIGIN=https://cafe-test.ts.net\n')
        (private / 'remote-compose.env').write_text('COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_REMOTE_HOST=cafe-test.ts.net\n')
        (private / 'remote.prepared.json').write_text('{}\n')
    docker = Path(env['PATH']) / 'docker'
    docker.write_text('#!' + sys.executable + '\n' + '''import json, os, sys
args=sys.argv[1:]
with open(os.environ['RETIREMENT_TRACE'],'a') as output: output.write(json.dumps(args)+'\\n')
if 'sms-worker' in args: sys.exit(97)
if args==['info'] or args==['compose','version'] or args[:2]==['volume','inspect']: pass
elif args and args[0]=='compose' and args[-1]=='ps': print('app\\nmail-worker')
elif 'run' in args and 'deploy/remote/configure.php' in args and args[-1] in ['validate','check-node','check-route','mark-active']: pass
elif 'exec' in args and 'tailscale' in args and args[-2:]==['status','--json']: print('{}')
elif 'exec' in args and 'tailscale' in args and 'funnel' in args and '--bg' in args: pass
elif args and args[0]=='compose' and 'up' in args: pass
else: sys.exit(97)
''')
    before = snapshot(project)
    result = subprocess.run(['/bin/sh', str(project / ('start-' + label + '.sh'))] + (['--status'] if status else []),
                            cwd=parent, env=env, capture_output=True, text=True, timeout=10)
    require(result.returncode == 0, 'Synthetic launcher failed: ' + result.stderr)
    require(snapshot(project) == before, 'Launcher created or changed a private setting.')
    require(not (private / 'sms').exists(), 'Launcher created retired SMS settings.')
    calls = [json.loads(line) for line in trace.read_text().splitlines()]
    require(all('sms-worker' not in call for call in calls), 'Launcher requested the retired SMS service.')
    if status:
        require(all(not set(call).intersection({'up', 'build', 'stop', 'down', 'restart', 'update', 'mark-active'}) for call in calls),
                'Status attempted to mutate the deployment.')
    else:
        require(any('up' in call for call in calls), 'Startup fixture did not reach its existing launch path.')


def mounted(service, target):
    return next(volume for volume in service.get('volumes', []) if volume.get('target') == target)


def model(parent, profile):
    global COMPOSE_VERSION
    if COMPOSE_VERSION is None:
        COMPOSE_VERSION = subprocess.run(COMPOSE + ['version'], capture_output=True, text=True, check=True, timeout=15).stdout.strip()
    directory = parent / ('compose-' + profile)
    directory.mkdir()
    project = 'ec-ipoms-synthetic-lan' if profile == 'lan' else 'ec-ipoms-fresh-063'
    values = {'COMPOSE_PROJECT_NAME': project, 'ECIPOMS_LAN_HOST': '192.168.1.50',
              'ECIPOMS_HTTPS_PORT': '8447', 'ECIPOMS_REMOTE_HOST': 'cafe-test.ts.net'}
    config = directory / 'compose.env'
    config.write_text(''.join(key + '=' + value + '\n' for key, value in values.items()))
    env = {key: value for key, value in os.environ.items() if not key.startswith(('ECIPOMS_', 'COMPOSE_', 'DOCKER_', 'SMS_'))}
    env.update(values)
    result = subprocess.run(COMPOSE + ['--project-directory', str(directory), '--env-file', str(config),
                            '-f', str(ROOT / ('compose.' + profile + '.yaml')), 'config', '--format', 'json'],
                            capture_output=True, text=True, env=env, check=True, timeout=15)
    data = json.loads(result.stdout)
    require(data['name'] == project, 'Project identity changed.')
    require(not any('sms' in name.lower() for name in data['services']), 'A new SMS service is still defined.')
    for name, service in data['services'].items():
        require(not any('SMS' in key for key in service.get('environment', {})), 'A service reads SMS environment settings.')
        require(not any('/storage/private/sms' in volume.get('source', '').lower()
                        or '/run/ecipoms/sms' in volume.get('target', '').lower()
                        or 'runtime-sms' in volume.get('target', '').lower()
                        for volume in service.get('volumes', [])), 'A service mounts retired SMS files.')
        require('sms-worker' not in str(service.get('command', '')), 'A service dispatches SMS work.')
    saved = mounted(data['services']['app'], '/run/ecipoms/app.env')
    expected = 'remote-app.env' if profile == 'remote' else 'lan-app.env'
    require(saved['source'].endswith('/storage/private/' + expected) and saved.get('read_only'), 'App profile changed or became writable.')
    mail = data['services']['mail-worker']
    worker = mounted(mail, '/run/ecipoms/worker.env')
    require(worker['source'].endswith('/storage/private/worker.env') and worker.get('read_only'), 'SMTP profile changed.')
    expected_origin = 'https://cafe-test.ts.net' if profile == 'remote' else 'https://192.168.1.50:8447'
    require(mail['environment']['ECIPOMS_MAIL_ORIGIN'] == expected_origin, 'Retained email links use the wrong origin.')
    require(data['volumes']['ec_ipoms_mysql']['name'] == project + '_ec_ipoms_mysql', 'Database volume identity changed.')
    require(not data['services']['app'].get('ports') and not mail.get('ports'), 'App or mail worker exposes new host ports.')
    if profile == 'remote':
        require(data['volumes']['ec_ipoms_remote_tailscale']['name'] == 'ec-ipoms-fresh-063_ec_ipoms_remote_tailscale', 'Tunnel volume identity changed.')
    require(not (directory / 'storage').exists(), 'Compose parsing created private host storage.')


def inactive_sources():
    for name in ['deploy/lan/entrypoint.sh', 'setup-fresh.sh', 'setup-fresh.ps1', '.env.example']:
        require('sms' not in source(name).lower(), name + ' retains an SMS runtime/configuration path.')
    active = [line for line in source('config/sms.example.env').splitlines() if line and not line.startswith('#')]
    require(active == ['SMS_PROVIDER=disabled'], 'Compatibility template accepts active provider settings.')
    grants = [line for line in source('deployment/privileges.example.sql').splitlines() if line.startswith('GRANT')]
    require(not any(re.search(r'\b(?:sms_\w+|staff_verified_phones)\b', line) for line in grants), 'New runtime grants include retired SMS writes.')
    powershell = [line.strip() for line in source('setup-sms.ps1').splitlines() if line.strip() and not line.lstrip().startswith('#')]
    require(all(line in ['[CmdletBinding()]', 'param()'] or line.startswith("Write-Output '") for line in powershell),
            'Retired Windows setup contains work beyond printing guidance.')


def retirement_sources():
    shell = source('upgrade-system.sh')
    powershell = source('upgrade-system.ps1')
    require('for ecipoms_retired in control-runner control-web sms-worker; do' in shell,
            'Shell updater does not enumerate legacy SMS containers.')
    require('label=com.docker.compose.project=ec-ipoms-fresh-063' in shell
            and '[ "$ecipoms_retired_identity" = "ec-ipoms-fresh-063|$ecipoms_retired" ]' in shell,
            'Shell retirement is not restricted and rechecked against the saved project/service.')
    require('docker update --restart=no "$ecipoms_retired_id"' in shell
            and 'docker stop --timeout 60 "$ecipoms_retired_id"' in shell,
            'Shell retirement does not disable restart and stop the existing container.')
    require("@('control-runner', 'control-web', 'sms-worker')" in powershell
            and "'com.docker.compose.project' -ne 'ec-ipoms-fresh-063'" in powershell
            and "'com.docker.compose.service' -ne $Service" in powershell,
            'Windows retirement lacks the same project/service checks.')
    require("@('update', '--restart=no', $ContainerId)" in powershell
            and "@('stop', '--timeout', '60', $ContainerId)" in powershell,
            'Windows retirement does not disable restart and stop the existing container.')
    for line in shell.splitlines():
        if 'ecipoms_compose ' in line and any(' ' + command + ' ' in line for command in ['stop', 'build', 'up']):
            require('sms-worker' not in line, 'Shell updater addresses a removed Compose service.')
    for line in powershell.splitlines():
        if '$BuildServices =' in line or '$StartServices =' in line or "Invoke-UpgradeCompose @('stop'" in line:
            require('sms-worker' not in line, 'Windows updater addresses a removed Compose service.')


def baseline_bytes():
    archive = os.getenv('ECIPOMS_V074_ARCHIVE')
    require(archive is not None, 'Supply ECIPOMS_V074_ARCHIVE for the optional baseline comparison.')
    with ZipFile(archive) as original:
        for name in RESTORED:
            require((ROOT / name).read_bytes() == original.read('EC-IPOMS-v0.7.4/' + name),
                    'No-SMS baseline changed beyond retirement: ' + name)


with tempfile.TemporaryDirectory(prefix='ecipoms-sms-retirement-') as temporary:
    parent = Path(temporary)
    for variant in ['empty', 'existing', 'malformed', 'linked-file', 'linked-directory', 'arguments']:
        check('Retired setup is inert with ' + variant + ' settings', 'executed synthetic shell', lambda item=variant: inert_setup(parent, item))
    for remote in [False, True]:
        for status in [True, False]:
            check(('Remote' if remote else 'Fresh') + (' status' if status else ' startup') + ' leaves private SMS settings absent',
                  'executed shell with Docker/provider commands mocked', lambda r=remote, s=status: launch(parent, r, s))
    for profile in ['fresh', 'remote', 'lan']:
        check(profile + ' Compose model defines no SMS service, mount or environment',
              'official daemonless Compose parser', lambda name=profile: model(parent, name))
    check('Fresh/runtime paths and examples cannot configure or grant SMS access', 'source-reviewed assertions; Windows not executed', inactive_sources)
    check('Both upgraders target only existing project-matched retired containers', 'source-reviewed assertions; dynamic failure cases in upgrade-system.py', retirement_sources)
    if os.getenv('ECIPOMS_V074_ARCHIVE'):
        check('Seven restored deployment files equal the complete v0.7.4 baseline', 'byte comparison against selected release ZIP', baseline_bytes)

report = {'suite': 'SMS deployment retirement v0.7.6', 'runtime': 'Python ' + sys.version.split()[0],
          'executed_at_utc': datetime.now(timezone.utc).isoformat(), 'compose_runtime': COMPOSE_VERSION,
          'baseline_comparison_requested': bool(os.getenv('ECIPOMS_V074_ARCHIVE')),
          'passed': sum(row['pass'] for row in CASES), 'failed': sum(not row['pass'] for row in CASES),
          'scope': 'Synthetic local files, executed shell with fake Docker/provider commands, official daemonless Compose parsing and labeled source assertions. No real Docker container, SMS/email, provider account, target installation or native Windows execution.',
          'source_sha256': {name: hashlib.sha256((ROOT / name).read_bytes()).hexdigest() for name in SOURCES}, 'cases': CASES}
encoded = json.dumps(report, indent=2) + '\n'
require(SECRET not in encoded, 'A private fixture value appeared in the report.')
(ROOT / 'tests/sms-retirement-deployment-v076-results.json').write_text(encoded)
print(encoded, end='')
raise SystemExit(1 if report['failed'] else 0)
