#!/usr/bin/env python3
"""Real PHP HTTP regression for removing control routes and the old admission latch.

Uses a disposable SQLite database, synthetic staff and the fixture factor provider.
No Docker daemon, real host shutdown, email delivery or physical tablet is tested.
"""
import json
import http.cookiejar
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import uuid
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get('PHP_BINARY', 'php')
results = []
temporary = Path(tempfile.mkdtemp(prefix='ec-ipoms-browser-retirement-'))
server = None

class Response:
    def __init__(self, status, body):
        self.status_code = status
        self.text = body.decode('utf-8')
    def json(self):
        return json.loads(self.text)

class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),
                                                 urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(self, url, body=None, headers=None, timeout=10):
        request = urllib.request.Request(url, data=body, headers=headers or {})
        try:
            with self.opener.open(request, timeout=timeout) as response:
                return Response(response.status, response.read())
        except urllib.error.HTTPError as response:
            return Response(response.code, response.read())
    def get(self, url, timeout=10):
        return self.request(url, timeout=timeout)
    def post(self, url, payload, headers, timeout=10):
        data = json.dumps(payload).encode('utf-8')
        return self.request(url, data, {**headers, 'Content-Type': 'application/json'}, timeout)

def require(condition, message='Assertion failed'):
    if not condition:
        raise AssertionError(message)

def check(name, operation):
    try:
        operation()
        results.append({'name': name, 'pass': True})
    except Exception as error:
        results.append({'name': name, 'pass': False, 'error': str(error)})
        raise

def table(name):
    with sqlite3.connect(temporary / 'app.sqlite') as db:
        return db.execute('SELECT * FROM ' + name + ' ORDER BY id').fetchall()

try:
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    origin = f'http://127.0.0.1:{port}'
    env = {**os.environ, 'ECIPOMS_HTTP_FIXTURE': str(temporary), 'ECIPOMS_HTTP_ORIGIN': origin,
           'ECIPOMS_HTTP_SURFACE': 'control', 'ECIPOMS_SURFACE': 'control'}
    subprocess.run([PHP, 'tests/http/init.php'], cwd=ROOT, env=env, check=True,
                   capture_output=True, timeout=30)
    config_path = temporary / 'config.json'
    config = json.loads(config_path.read_text())
    config.update(SERVICE_CONTROL_ENABLED='1', SERVICE_CONTROL_PROJECT='preserved-project')
    config_path.write_text(json.dumps(config))
    with sqlite3.connect(temporary / 'app.sqlite') as db:
        db.execute("INSERT INTO service_control_state(id,phase,accepting_operations,observed_state,project_name,updated_at) VALUES(1,'stopped',0,'stopped','preserved-project','2026-11-18 00:00:00')")
        db.execute("INSERT INTO service_control_events(kind,code,message,source,created_at) VALUES('historical','STOPPED','Synthetic retained event','runner','2026-11-18 00:00:00')")
    before = {name: table(name) for name in ['service_control_state', 'service_control_jobs', 'service_control_events']}
    log = (temporary / 'server.log').open('w')
    server = subprocess.Popen([PHP, '-S', f'127.0.0.1:{port}', 'tests/http/router.php'],
                              cwd=ROOT, env=env, stdout=log, stderr=log)
    client = Client()
    for _ in range(100):
        try:
            state_response = client.get(origin + '/api/state', timeout=.5)
            if state_response.status_code == 200:
                break
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(.05)
    else:
        raise RuntimeError('PHP fixture did not start: ' + (temporary / 'server.log').read_text()[-1000:])
    csrf = state_response.json()['data']['csrf']

    def post(path, payload):
        return client.post(origin + '/api' + path, payload=payload,
                           headers={'Origin': origin, 'X-CSRF-Token': csrf}, timeout=10)

    check('Legacy control surface environment cannot expose the removed page',
          lambda: require(client.get(origin + '/control', timeout=10).status_code == 404))
    check('Normal application and customer receipt pages remain reachable',
          lambda: require(all(client.get(origin + path, timeout=10).status_code == 200 for path in ['/', '/receipt'])))
    check('Anonymous menu access still requires authentication',
          lambda: require(client.get(origin + '/api/menu', timeout=10).status_code == 401))
    login = post('/auth/login', {'username': 'lead', 'password': 'A reliable test passphrase 456!'})
    require(login.status_code == 200 and login.json()['data']['scope'] == 'normal', login.text)
    csrf = login.json()['data'].get('csrf', csrf)
    check('Authenticated staff cannot read retired control status',
          lambda: require(client.get(origin + '/api/control/status', timeout=10).status_code == 404))
    check('Authenticated staff cannot queue a retired service command',
          lambda: require(post('/control/command', {'action': 'start', 'confirmed': True,
                          'version': 1, 'request_key': uuid.uuid4().hex}).status_code == 404))

    def ordinary_order():
        response = post('/orders', {'items': [{'menu_item_id': 2, 'quantity': 1}],
                                   'submission_key': uuid.uuid4().hex})
        require(response.status_code == 200 and response.json().get('ok'), response.text)
        require(len(table('customer_orders')) == 1)

    check('A retained stopped flag and enabled control profile do not block actual order POST dispatch', ordinary_order)
    check('Retired state, jobs and event history remain byte-for-byte unchanged as rows',
          lambda: require({name: table(name) for name in before} == before))
except Exception as error:
    if not results or results[-1]['pass']:
        results.append({'name': 'HTTP fixture setup', 'pass': False, 'error': str(error)})
finally:
    if server:
        server.terminate()
        server.wait(timeout=5)
        log.close()
    report = {'suite': 'v0.6.2 retired control HTTP boundary', 'passed': sum(x['pass'] for x in results),
              'failed': sum(not x['pass'] for x in results), 'scope': __doc__.strip(), 'cases': results}
    (ROOT / 'tests/control-retirement-http-results.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report, indent=2))
    shutil.rmtree(temporary)
raise SystemExit(1 if report['failed'] else 0)
