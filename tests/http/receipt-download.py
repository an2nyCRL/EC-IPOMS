"""Receipt QR/POST/PDF regression against the real PHP kernel and synthetic data.

Uses an isolated SQLite fixture and the real PDF/QR libraries. It does not scan a
camera QR, exercise a browser download, reach a physical phone, or send email.
"""
from pathlib import Path
import base64, hashlib, json, os, shutil, socket, sqlite3, subprocess, tempfile, time, uuid
import requests

ROOT = Path(__file__).resolve().parents[2]
OUT = Path(os.environ.get('ECIPOMS_RECEIPT_HTTP_OUTPUT', ROOT / 'tests' / 'receipt-http-output'))
OUT.mkdir(parents=True, exist_ok=True)
PHP = os.environ.get('PHP_BINARY', 'php')
results = []
server = None
log_handle = None
fixture = Path(tempfile.mkdtemp(prefix='ec-ipoms-receipt-http-'))
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
base = f'http://127.0.0.1:{port}'
env = {**os.environ, 'ECIPOMS_HTTP_FIXTURE': str(fixture), 'ECIPOMS_HTTP_ORIGIN': base}
requests_seen = []

def require(value, message='Assertion failed'):
    if not value:
        raise AssertionError(message)

def check(name, fn):
    try:
        value = fn()
        results.append({'name': name, 'pass': True})
        print('PASS', name, flush=True)
        return value
    except Exception as exc:
        results.append({'name': name, 'pass': False, 'error': str(exc)})
        print('FAIL', name, str(exc), flush=True)
        raise

class Client:
    def __init__(self):
        self.s = requests.Session()
        self.s.trust_env = False
        self.csrf = self.get('/state')['csrf']
    def raw(self, path, data=None, headers=None):
        url = base + '/api' + path
        requests_seen.append(url)
        if data is None:
            return self.s.get(url, timeout=20)
        return self.s.post(url, json=data, headers=headers if headers is not None else {'Origin': base, 'X-CSRF-Token': self.csrf}, timeout=20)
    def get(self, path):
        r = self.raw(path)
        require(r.status_code == 200, path + ' returned ' + str(r.status_code))
        body = r.json()
        require(body.get('ok'), path + ' rejected request')
        return body['data']
    def post(self, path, data):
        r = self.raw(path, data)
        require(r.status_code == 200, path + ' returned ' + str(r.status_code) + ' (' + r.json().get('error', {}).get('code', '') + ')')
        body = r.json()
        require(body.get('ok'), path + ' rejected request')
        result = body['data']
        if isinstance(result, dict) and 'csrf' in result:
            self.csrf = result['csrf']
        return result

def db_state():
    with sqlite3.connect(fixture / 'app.sqlite') as db:
        return {table: db.execute('SELECT * FROM ' + table + ' ORDER BY 1').fetchall() for table in ['customer_orders', 'order_items', 'order_discounts', 'payments', 'financial_entries', 'sales_invoices', 'invoice_snapshots', 'invoice_sequences', 'business_days', 'inventory_transactions']}

def pdf_ok(response):
    require(response.status_code == 200 and response.headers.get('Content-Type', '').startswith('application/pdf') and response.content.startswith(b'%PDF-'), 'Expected a real authorized PDF')
    require('attachment;' in response.headers.get('Content-Disposition', ''), 'PDF attachment header missing')
    require('no-store' in response.headers.get('Cache-Control', '') and response.headers.get('Referrer-Policy') == 'no-referrer', 'PDF privacy response headers missing')
    return response

def unavailable(response):
    require(response.status_code == 404 and response.json()['error']['code'] == 'RECEIPT_UNAVAILABLE', 'Token should be unavailable')

try:
    init = subprocess.run([PHP, 'tests/http/init.php'], cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
    require(init.returncode == 0, 'Synthetic fixture initialization failed: ' + init.stderr[-800:])
    log_handle = (OUT / 'receipt-http-server.log').open('w')
    server = subprocess.Popen([PHP, '-S', f'127.0.0.1:{port}', 'tests/http/router.php'], cwd=ROOT, env=env, stdout=log_handle, stderr=subprocess.STDOUT)
    probe = requests.Session(); probe.trust_env = False
    for _ in range(100):
        try:
            if probe.get(base + '/api/state', timeout=1).status_code == 200:
                break
        except requests.RequestException:
            pass
        time.sleep(.05)
    else:
        raise RuntimeError('PHP fixture did not start')
    anon, lead, owner = Client(), Client(), Client()
    owner.post('/auth/login', {'username': 'owner1', 'password': 'A reliable test passphrase 456!'})
    challenge = owner.post('/auth/webauthn-options', {'kind': 'get', 'purpose': 'login'})
    owner.post('/auth/mfa', {'challenge_id': challenge['challenge_id'], 'credential': {'rawId': base64.urlsafe_b64encode(b'owner1:0').decode().rstrip('='), 'test_verified': True}})
    owner.post('/billing/settings/defense', {'version': owner.get('/billing/settings')['version']})
    lead.post('/auth/login', {'username': 'lead', 'password': 'A reliable test passphrase 456!'})
    order = lead.post('/orders', {'items': [{'menu_item_id': 2, 'quantity': 1, 'options': {}}], 'submission_key': uuid.uuid4().hex})
    oid = order['id']
    lead.post('/orders/buyer', {'order_id': oid, 'version': 1, 'buyer': {'name': 'PRIVATE BUYER SYNTHETIC', 'tin': '123456789', 'address': 'PRIVATE ADDRESS SYNTHETIC', 'business_purchase': True}})
    detail = lead.get('/order?id=' + str(oid))
    lead.post('/orders/discount', {'order_id': oid, 'version': detail['order']['record_version'], 'discount_id': 1, 'allocations': [{'order_item_id': detail['items'][0]['id'], 'quantity': '1.0000'}], 'proof': {'checklist_version': 2, 'beneficiary_type': 'senior', 'document_type': 'osca_id', 'cardholder_name': 'PRIVATE BENEFICIARY SYNTHETIC', 'id_number': 'PRIVATE-ID-SYNTHETIC', 'issuing_office': 'Synthetic OSCA', 'physically_verified': True, 'holder_matches_document': True, 'document_details_checked': True, 'registry_check': 'not_checked', 'registry_source': 'none', 'authenticity_concern': 'none'}})
    detail = lead.get('/order?id=' + str(oid))
    paid = lead.post('/payments', {'id': oid, 'target': 'order', 'version': detail['order']['record_version'], 'method': 'cash', 'amount': '200.00', 'submission_key': uuid.uuid4().hex})
    invoice, token = paid['invoice']['invoice_id'], paid['invoice']['qr_secret']
    baseline = db_state()
    require(len(baseline['invoice_sequences']) == 1, 'Expected a real synthetic invoice series for serial preservation checks')

    def shell_check():
        r = probe.get(base + '/receipt', timeout=10)
        require(r.status_code == 200 and '/assets/app.js' in r.text, 'Customer receipt shell unavailable')
        require('no-store' in r.headers.get('Cache-Control', '') and r.headers.get('Referrer-Policy') == 'no-referrer', 'Receipt shell privacy headers missing')
    check('Customer receipt shell loads with no-store and no-referrer headers', shell_check)
    private = lead.get('/invoice?id=' + str(invoice))
    check('Fixture contains private buyer, cashier and statutory-ID evidence before redaction', lambda: require(private['buyer']['name'] == 'PRIVATE BUYER SYNTHETIC' and private['cashier'] == 'Lead Test' and private['discounts'][0]['identity']['id_number'] == 'PRIVATE-ID-SYNTHETIC'))
    public = anon.post('/receipt/token', {'token': token})
    def redaction_check():
        raw = json.dumps(public)
        require(public['privacy_reduced'] and public['invoice_id'] == invoice, 'Public snapshot boundary missing')
        require('buyer' not in public and 'cashier' not in public, 'Private receipt fields returned')
        require(all(word not in raw for word in ['PRIVATE BUYER', 'PRIVATE ADDRESS', 'PRIVATE BENEFICIARY', 'PRIVATE-ID', 'proof_ciphertext', 'buyer_ciphertext']), 'Private proof leaked')
        require(public['total_due'] == private['total_due'] and public['invoice_number'] == private['invoice_number'], 'Copy changed financial identity')
    check('Public POST preview redacts private identity and preserves saved financial values', redaction_check)
    pdf = check('Public POST downloads actual PDF bytes with attachment and privacy headers', lambda: pdf_ok(anon.raw('/receipt/pdf', {'token': token})))
    pdf_path = OUT / 'synthetic-public-receipt.pdf'; pdf_path.write_bytes(pdf.content)
    extracted = subprocess.run(['pdftotext', str(pdf_path), '-'], capture_output=True, text=True, check=True).stdout
    check('Downloaded customer PDF retains demo watermark and excludes private identity', lambda: (require('DEFENSE SAMPLE' in extracted and 'NOT VALID FOR TAX' in extracted), require(all(word not in extracted for word in ['PRIVATE BUYER', 'PRIVATE ADDRESS', 'PRIVATE BENEFICIARY', 'PRIVATE-ID', 'Lead Test'])), require(public['invoice_number'] in extracted)))
    check('Anonymous invoice-number PDF lookup remains denied', lambda: require(anon.raw('/invoice/pdf?id=' + str(invoice)).status_code == 401))
    check('Public PDF refuses a missing CSRF token', lambda: require(anon.raw('/receipt/pdf', {'token': token}, {'Origin': base}).status_code == 403))
    check('Public PDF refuses an incorrect Origin', lambda: require(anon.raw('/receipt/pdf', {'token': token}, {'Origin': 'https://untrusted.invalid', 'X-CSRF-Token': anon.csrf}).status_code == 403))
    check('A token-less GET cannot request a public receipt PDF', lambda: require(anon.raw('/receipt/pdf').status_code >= 400))
    check('A random token cannot retrieve receipt data or PDF', lambda: (unavailable(anon.raw('/receipt/token', {'token': 'synthetic_invalid_token_1234567890'})), unavailable(anon.raw('/receipt/pdf', {'token': 'synthetic_invalid_token_1234567890'}))))
    for _ in range(2):
        anon.post('/receipt/token', {'token': token})
        pdf_ok(anon.raw('/receipt/pdf', {'token': token}))
    check('Repeated receipt previews and PDF downloads preserve invoices, serials, sales and stock', lambda: require(db_state() == baseline, 'Read-only receipt copies changed transaction data'))
    qr = lead.post('/invoices/qr-render', {'token': token})
    def qr_check():
        require(qr['data_uri'].startswith('data:image/svg+xml;base64,'), 'Expected staff-authorized QR image')
        require(b'<svg' in base64.b64decode(qr['data_uri'].split(',', 1)[1]), 'QR data is not SVG')
        require(anon.raw('/invoices/qr-render', {'token': token}).status_code == 401, 'Public caller can draw staff QR')
    check('Authenticated QR image rendering works and remains unavailable anonymously', qr_check)
    replacement = lead.post('/invoices/qr', {'id': invoice})
    new_token = replacement['qr_secret']
    check('Replacing a QR invalidates its old preview and PDF capability', lambda: (unavailable(anon.raw('/receipt/token', {'token': token})), unavailable(anon.raw('/receipt/pdf', {'token': token}))))
    fresh = anon.post('/receipt/token', {'token': new_token})
    check('Replacement code retrieves the same saved receipt without issuing another invoice', lambda: (require(fresh['invoice_number'] == public['invoice_number']), pdf_ok(anon.raw('/receipt/pdf', {'token': new_token})), require(db_state() == baseline)))
    fixture.joinpath('time').write_text(str(int(fixture.joinpath('time').read_text()) + 86401))
    check('Expired receipt capability is denied by both public server routes', lambda: (unavailable(anon.raw('/receipt/token', {'token': new_token})), unavailable(anon.raw('/receipt/pdf', {'token': new_token}))))
    check('Legitimate receipt requests keep capability tokens out of request URLs', lambda: require(all(token not in url and new_token not in url for url in requests_seen)))
    log_handle.flush()
    server_log = (OUT / 'receipt-http-server.log').read_text()
    check('Server access/error log does not contain either receipt capability token', lambda: require(token not in server_log and new_token not in server_log))
    check('Expired or unauthorized requests leave immutable billing and stock records unchanged', lambda: require(db_state() == baseline))
except Exception as exc:
    if not results or results[-1]['pass']:
        results.append({'name': 'Receipt fixture setup/execution', 'pass': False, 'error': str(exc)})
    print('Receipt HTTP suite stopped:', str(exc), flush=True)
finally:
    if server is not None:
        server.terminate()
        try:
            server.wait(timeout=5)
        except subprocess.TimeoutExpired:
            server.kill(); server.wait()
    if log_handle is not None:
        log_handle.close()
    shutil.rmtree(fixture, ignore_errors=True)
    report = {'generated_at': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'scope': 'Real PHP HTTP kernel, synthetic isolated SQLite data, real PDF/QR libraries. Server token authorization, redaction, integrity, rotation, expiry and read-only behavior verified. No physical QR camera, native browser download, Android/iOS device, Docker routing or live customer data tested.', 'passed': sum(row['pass'] for row in results), 'failed': sum(not row['pass'] for row in results), 'tests': results}
    (ROOT / 'tests' / 'receipt-http-results.json').write_text(json.dumps(report, indent=2) + '\n')
    print(str(report['passed']) + '/' + str(len(results)) + ' passed', flush=True)
    raise SystemExit(1 if report['failed'] else 0)
