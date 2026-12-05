"""Isolated HTTP fixture runner. No .env or business database is used."""
from pathlib import Path
import json, os, shutil, socket, subprocess, sys, tempfile, time
import requests
ROOT = Path(__file__).resolve().parents[2]
TEST = Path(tempfile.mkdtemp(prefix='ec-ipoms-http-'))
PHP = os.environ.get('PHP_BINARY', 'php')
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0)); port = probe.getsockname()[1]
origin = f'http://127.0.0.1:{port}'
env = {**os.environ, 'ECIPOMS_HTTP_FIXTURE': str(TEST), 'ECIPOMS_HTTP_ORIGIN': origin}
server = None
try:
    subprocess.run([PHP, '-d', 'ffi.enable=true', str(Path(__file__).with_name('init.php'))], env=env, check=True)
    with (TEST/'server.log').open('w') as log:
        server = subprocess.Popen([PHP, '-d', 'ffi.enable=true', '-S', f'127.0.0.1:{port}', str(Path(__file__).with_name('router.php'))], env=env, cwd=ROOT, stdout=log, stderr=log)
        for _ in range(50):
            if server.poll() is not None: raise RuntimeError('Test server exited; inspect server.log.')
            try:
                if requests.get(origin+'/api/state', timeout=1).status_code == 200: break
            except requests.RequestException: pass
            time.sleep(0.1)
        else: raise RuntimeError('Test server did not become ready.')
        result = subprocess.run([sys.executable, str(Path(__file__).with_name('checks.py'))], env=env)
        code = result.returncode
    (TEST/'scope.json').write_text(json.dumps({'scope':'Actual HTTP kernel and module routes; isolated SQLite SQL adapter and test factor provider. Not MySQL or real-factor integration.','created_at':time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime())},indent=2))
    print('\nCaptured response / QA directory:', TEST)
finally:
    if server:
        server.terminate()
        try: server.wait(timeout=5)
        except subprocess.TimeoutExpired: server.kill(); server.wait()
    # Discard generated private keys and fixture database after stopping the test server.
    for name in ['config.json', 'worker.json', 'app.sqlite', 'app.sqlite-wal', 'app.sqlite-shm', 'time']:
        (TEST/name).unlink(missing_ok=True)
sys.exit(code)
