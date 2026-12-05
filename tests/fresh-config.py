#!/usr/bin/env python3
"""Run the fresh configuration helper with real PHP in disposable source copies.

Uses real Installer::keys and LanSetup::prepare, with no database connection.
Generated keys remain inside temporary directories and are never included in
the report. This does not test Docker, SMTP, browser access or certificate trust.
Requires PHP 8.4+ with sodium; use --php or ECIPOMS_TEST_PHP for its executable.
"""
import argparse
import base64
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--php', default=os.environ.get('ECIPOMS_TEST_PHP') or shutil.which('php'))
parser.add_argument('--output', type=Path, help='Optional report path; contains no credentials.')
ARGS = parser.parse_args()
RESULTS = []


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def php_call(args, cwd):
    env = dict(os.environ, ECIPOMS_DOCKER='1')
    return subprocess.run([ARGS.php, '-n', *args], cwd=cwd, env=env,
                          text=True, capture_output=True, timeout=20)


def env_read(path):
    values = {}
    for line in path.read_text().splitlines():
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        key, value = line.split('=', 1)
        values[key] = value.strip('"\'')
    return values


def env_write(path, values):
    path.write_text(''.join(key + '=' + value + '\n' for key, value in values.items()))
    path.chmod(0o600)


class Fixture:
    def __init__(self):
        self.temp = tempfile.TemporaryDirectory(prefix='ecipoms-native-fresh-')
        self.base = Path(self.temp.name)
        self.root = self.base / 'source'
        self.root.mkdir()
        # The helper, configuration loader and installer are copied without edits.
        shutil.copytree(ROOT / 'app', self.root / 'app')
        for name in ['bootstrap.php', '.env.example', 'config/worker.example.env',
                     'deploy/fresh/configure.php']:
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / name, target)
        self.private = self.root / 'storage/private'
        self.private.mkdir(parents=True, mode=0o700)
        self.marker = self.private / 'fresh-install.started'
        self.marker.write_text('ec-ipoms-fresh-063\n')
        self.marker.chmod(0o600)
        self.app = self.root / '.env'
        self.worker = self.private / 'worker.env'
        self.backup = self.private / 'backup-owner.env'
        self.lan = self.private / 'lan-app.env'
        self.compose = self.private / 'lan-compose.env'
        made = self.evaluate('Eclissi\\Tools\\Installer::keys($argv[1]);')
        require(made.returncode == 0, 'Real key generation failed; raw output suppressed.')

    def evaluate(self, code):
        return php_call(['-r', 'require $argv[1]."/bootstrap.php"; ' + code,
                         str(self.root)], self.root)

    def run(self, mode):
        return php_call(['deploy/fresh/configure.php', mode], self.root)

    def snapshot(self):
        return {name: path.read_bytes() for name, path in
                [('app', self.app), ('worker', self.worker), ('backup', self.backup),
                 ('lan', self.lan), ('compose', self.compose)] if path.is_file()}

    def changed(self, path, key, value):
        values = env_read(path)
        values[key] = value
        env_write(path, values)

    def prepare(self):
        result = self.run('prepare')
        require(result.returncode == 0, 'Real helper prepare failed; raw output suppressed.')
        return result

    def create_lan(self):
        self.prepare()
        result = self.evaluate(
            '$cfg=Eclissi\\Core\\Config::load($argv[1]."/.env"); '
            'Eclissi\\Tools\\LanSetup::prepare($cfg,$argv[1],'
            '["host"=>"192.168.1.50","port"=>"8447",'
            '"project"=>"ec-ipoms-fresh-063","demo"=>"1"]);')
        require(result.returncode == 0, 'Real LAN preparation failed; raw output suppressed.')

    def link(self, path):
        target = self.base / ('linked-' + path.name)
        path.rename(target)
        path.symlink_to(target, target_is_directory=target.is_dir())
        return target

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.temp.cleanup()


def check(name, function):
    try:
        function()
        RESULTS.append({'name': name, 'pass': True})
    except AssertionError as error:
        # Every assertion message is a fixed description, never a saved value.
        RESULTS.append({'name': name, 'pass': False, 'error': str(error)})
    except Exception as error:
        RESULTS.append({'name': name, 'pass': False,
                        'error': type(error).__name__ + ': diagnostic suppressed to protect fixture secrets'})


def no_secrets_in_output(result, fixture):
    output = result.stdout + result.stderr
    app, worker, backup = map(env_read, [fixture.app, fixture.worker, fixture.backup])
    secrets = [app[key] for key in ['TOKEN_PEPPER', 'ENCRYPTION_KEY', 'AUDIT_KEY',
                                    'OUTBOX_PUBLIC_KEY', 'DEPLOYMENT_EPOCH', 'BACKUP_PUBLIC_KEY']]
    secrets += [worker['OUTBOX_PRIVATE_KEY'], backup['BACKUP_PRIVATE_KEY'], app['DB_PASSWORD']]
    require(all(value not in output for value in secrets if value),
            'Helper exposed a private fixture value in its output.')


def prepared_configuration():
    with Fixture() as fixture:
        before = fixture.snapshot()
        app_before, worker_before = env_read(fixture.app), env_read(fixture.worker)
        require(app_before['DB_DSN'] == worker_before['DB_DSN'] ==
                'mysql:host=db;dbname=ec_ipoms;charset=utf8mb4', 'Fresh database DSNs do not match.')
        require(all(app_before[key] == worker_before[key] for key in
                    ['DB_USER', 'DB_PASSWORD', 'DEPLOYMENT_EPOCH', 'OUTBOX_PUBLIC_KEY']),
                'Fresh app and worker configuration do not match.')
        require(all(len(base64.b64decode(app_before[key], validate=True)) == 32 for key in
                    ['TOKEN_PEPPER', 'ENCRYPTION_KEY', 'AUDIT_KEY', 'OUTBOX_PUBLIC_KEY', 'BACKUP_PUBLIC_KEY']),
                'Real Installer did not generate correctly sized key material.')
        pair = fixture.evaluate(
            '$w=Eclissi\\Core\\Config::load($argv[1]."/storage/private/worker.env"); '
            'exit(hash_equals($w->get("OUTBOX_PUBLIC_KEY"),base64_encode('
            'sodium_crypto_box_publickey_from_secretkey(base64_decode($w->get("OUTBOX_PRIVATE_KEY"),true))))?0:1);')
        require(pair.returncode == 0, 'Real outbox keypair did not match.')
        result = fixture.prepare()
        expected_app = dict(app_before, DEMO_OWNER_SHOWCASE='1')
        expected_worker = dict(worker_before, MAIL_FROM='demo@ecipoms.example.test',
                               MAIL_FROM_NAME='Eclissi Cafe - Local demonstration',
                               MAIL_SINK_DIR='/app/storage/mail')
        require(env_read(fixture.app) == expected_app,
                'Prepare changed app settings beyond the simulated owner flag.')
        require(env_read(fixture.worker) == expected_worker,
                'Prepare changed worker settings beyond the local sender/sink.')
        require(fixture.backup.read_bytes() == before['backup'], 'Prepare changed backup custody keys.')
        require(env_read(fixture.worker)['MAIL_TRANSPORT'] == 'file', 'Prepare enabled SMTP.')
        require(all(stat.S_IMODE(path.stat().st_mode) == 0o600 for path in
                    [fixture.app, fixture.worker, fixture.backup]), 'Private file permissions are not 0600.')
        no_secrets_in_output(result, fixture)
        require(not list(fixture.root.rglob('*.fresh-*')), 'Prepare left a temporary private file.')


def network_configuration():
    with Fixture() as fixture:
        fixture.create_lan()
        before = fixture.snapshot()
        expected = dict(env_read(fixture.lan), TRUSTED_PROXY_IPS='172.30.91.2')
        result = fixture.run('network')
        require(result.returncode == 0, 'Network helper failed; raw output suppressed.')
        require(env_read(fixture.lan) == expected, 'Network helper changed fields beyond proxy address.')
        after = fixture.snapshot()
        require(all(before[key] == after[key] for key in ['app', 'worker', 'backup', 'compose']),
                'Network helper changed other existing profiles or keys.')
        require(expected['APP_ORIGIN'] == 'https://192.168.1.50:8447'
                and expected['WEBAUTHN_RP_ID'] == '192.168.1.50'
                and expected['DEMO_OWNER_LAN_SHOWCASE'] == '1', 'Fresh LAN URL/showcase is inconsistent.')
        require(stat.S_IMODE(fixture.lan.stat().st_mode) == 0o600, 'LAN app file mode is not 0600.')
        no_secrets_in_output(result, fixture)
        second = fixture.run('network')
        require(second.returncode != 0 and fixture.snapshot() == after,
                'Repeated network adjustment was not refused without changes.')


def refusal(mode, mutate, make_lan=False):
    with Fixture() as fixture:
        if make_lan:
            fixture.create_lan()
        mutate(fixture)
        before = fixture.snapshot()
        result = fixture.run(mode)
        require(result.returncode != 0, 'Invalid configuration was accepted.')
        require(fixture.snapshot() == before, 'Refused configuration changed a preexisting private file.')
        no_secrets_in_output(result, fixture)
        require(not list(fixture.root.rglob('*.fresh-*')), 'Refused operation left a private temporary file.')


if not ARGS.php:
    parser.error('Provide PHP 8.4+ with --php or ECIPOMS_TEST_PHP.')
try:
    runtime = php_call(['-r', 'echo PHP_VERSION; exit(PHP_VERSION_ID>=80400 && '
                        'function_exists("sodium_crypto_box_keypair")?0:1);'], ROOT)
except (OSError, subprocess.SubprocessError):
    parser.error('The selected PHP executable could not be run.')
if runtime.returncode:
    parser.error('The selected PHP must be 8.4+ and provide sodium with -n.')

check('real keys and prepare preserve matching database, epoch, crypto and private permissions', prepared_configuration)
check('real LAN preparation and network helper only change the fresh proxy address', network_configuration)

for name, mutate in [
    ('missing marker', lambda f: f.marker.unlink()),
    ('wrong project marker', lambda f: f.marker.write_text('ec-ipoms-development\n')),
    ('previous installation marker', lambda f: f.marker.write_text('ec-ipoms-clean-demo\n')),
    ('production app', lambda f: f.changed(f.app, 'APP_ENV', 'production')),
    ('verified billing', lambda f: f.changed(f.app, 'BILLING_MODE', 'verified')),
    ('nonloopback origin', lambda f: f.changed(f.app, 'APP_ORIGIN', 'https://cafe.example.test')),
    ('SMTP worker', lambda f: f.changed(f.worker, 'MAIL_TRANSPORT', 'smtp')),
    ('empty deployment epoch', lambda f: f.changed(f.app, 'DEPLOYMENT_EPOCH', '')),
    ('mismatched worker epoch', lambda f: f.changed(f.worker, 'DEPLOYMENT_EPOCH', 'SYNTHETIC-MISMATCH')),
    ('mismatched outbox public key', lambda f: f.changed(f.worker, 'OUTBOX_PUBLIC_KEY', base64.b64encode(bytes(32)).decode())),
    ('existing employee access', lambda f: (f.private / 'demo-access.json').write_text('[]\n')),
    ('existing owner access', lambda f: (f.private / 'demo-owner-access.json').write_text('{}\n')),
    ('linked app file', lambda f: f.link(f.app)),
    ('linked worker file before either write', lambda f: f.link(f.worker)),
    ('linked private directory', lambda f: f.link(f.private)),
    ('linked storage directory', lambda f: f.link(f.root / 'storage')),
    ('linked project marker', lambda f: f.link(f.marker)),
]:
    check('prepare refuses ' + name, lambda m=mutate: refusal('prepare', m))

for name, mutate in [
    ('old Compose project', lambda f: f.changed(f.compose, 'COMPOSE_PROJECT_NAME', 'ec-ipoms-development')),
    ('previous installation Compose project', lambda f: f.changed(f.compose, 'COMPOSE_PROJECT_NAME', 'ec-ipoms-clean-demo')),
    ('production LAN app', lambda f: f.changed(f.lan, 'APP_ENV', 'production')),
    ('verified LAN billing', lambda f: f.changed(f.lan, 'BILLING_MODE', 'verified')),
    ('disabled LAN', lambda f: f.changed(f.lan, 'LAN_ENABLED', '0')),
    ('unexpected proxy', lambda f: f.changed(f.lan, 'TRUSTED_PROXY_IPS', '172.30.99.2')),
    ('linked LAN app file', lambda f: f.link(f.lan)),
    ('linked Compose profile', lambda f: f.link(f.compose)),
]:
    check('network refuses ' + name, lambda m=mutate: refusal('network', m, make_lan=True))

check('unknown mode refuses without changes', lambda: refusal('unknown', lambda _: None))
report = {'suite': 'Native PHP fresh configuration contracts', 'scope': __doc__.strip(),
          'php_version': runtime.stdout.strip(),
          'passed': sum(case['pass'] for case in RESULTS),
          'failed': sum(not case['pass'] for case in RESULTS), 'cases': RESULTS}
text = json.dumps(report, indent=2) + '\n'
if ARGS.output:
    ARGS.output.parent.mkdir(parents=True, exist_ok=True)
    ARGS.output.write_text(text)
print(text, end='')
raise SystemExit(1 if report['failed'] else 0)
