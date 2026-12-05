#!/usr/bin/env python3
"""Actual SMS HTTP boundary on loopback, SQLite and injected delivery; no external messages."""
from pathlib import Path
import hashlib,importlib.util,json,os,socket,sqlite3,subprocess,tempfile,time,urllib.error

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('owner_http',ROOT/'tests/owner-http-v073.py')
base=importlib.util.module_from_spec(spec);spec.loader.exec_module(base)
PHP=os.environ.get('ECIPOMS_PHP','php');CHECKS=[]
Client=base.Client;equal=base.equal;error=base.error

def check(name,fn):
    try:fn();CHECKS.append({'name':name,'pass':True});print('PASS '+name,flush=True)
    except Exception as exc:CHECKS.append({'name':name,'pass':False,'error':str(exc)});print('FAIL '+name+': '+str(exc),flush=True)

def main():
    with tempfile.TemporaryDirectory(prefix='ecipoms-sms-http-')as folder:
        directory=Path(folder);(directory/'test-only.marker').write_text('Synthetic SMS tests.\n');(directory/'sessions').mkdir(mode=0o700)
        with socket.socket()as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';env=dict(os.environ,ECIPOMS_SMS_HTTP_FIXTURE=str(directory));router=ROOT/'tests/sms-http-fixture-v075.php'
        def cli(*args):return subprocess.run([PHP,str(router),*args],cwd=ROOT,env=env,check=True,text=True,capture_output=True).stdout.strip()
        users=json.loads(cli('prepare',origin))['users']
        def query(sql,params=()):
            with sqlite3.connect(directory/'test.sqlite')as connection:
                connection.row_factory=sqlite3.Row;return [dict(row)for row in connection.execute(sql,params)]
        def count(table):return query('SELECT COUNT(*) AS n FROM '+table)[0]['n']
        with (directory/'server.log').open('w')as log:
            server=subprocess.Popen([PHP,'-S',f'127.0.0.1:{port}',str(router)],cwd=ROOT,env=env,stdout=log,stderr=log)
            try:
                visitor=Client(origin)
                for _ in range(50):
                    try:visitor.state();break
                    except (OSError,urllib.error.URLError):
                        if server.poll()is not None:raise RuntimeError('Synthetic server exited.')
                        time.sleep(.1)
                else:raise RuntimeError('Synthetic server did not start.')
                outsider=Client(origin);outsider.state();signed=Client(origin);signed.login('cashier')
                registration={'purpose':'registration','email':'smsnew@example.test','phone':'09171234567'}
                saved={}
                def options():
                    status,r=visitor.call('GET','/api/auth/options');equal(status,200);equal(r['data']['sms']['registration_required'],True)
                    assert 'synthetic-private-key'not in json.dumps(r);error(visitor.call('GET','/api/account/sms'),401,'LOGIN_REQUIRED')
                check('Public SMS options expose capability but no credentials or recovery numbers',options)
                def csrf_request():
                    before=count('sms_outbox');error(visitor.call('POST','/api/auth/sms/request',registration,csrf=False),403,'CSRF')
                    error(visitor.call('POST','/api/auth/sms/request',registration,origin='https://foreign.example.test'),403,'ORIGIN');equal(count('sms_outbox'),before)
                check('SMS requests reject missing CSRF and foreign origins before queuing',csrf_request)
                def no_bypass():
                    form={'full_name':'Synthetic SMS employee','username':'smsnew','email':registration['email'],'kind':'employee','requested_role':'cashier'}
                    error(visitor.call('POST','/api/auth/register',form),422,'SMS_PROOF_REQUIRED');equal(count('staff_signups'),0)
                    error(visitor.call('POST','/api/auth/sms/request',{**registration,'is_owner':1}),422,'INPUT')
                check('Registration cannot omit required mobile proof or inject ownership fields',no_bypass)
                def request():
                    status,r=visitor.call('POST','/api/auth/sms/request',registration);equal(status,200);saved['signup']=r['data'];equal(count('sms_outbox'),1)
                    assert 'code'not in r['data'] and 'phone'not in r['data'];assert not(directory/'delivered.json').exists()
                    equal(json.loads(cli('dispatch'))['sent'],1);saved['code']=cli('code',saved['signup']['challenge_id'])
                check('An authorized request queues encrypted delivery and the injected worker sends once',request)
                def binding():
                    data={'challenge_id':saved['signup']['challenge_id'],'code':saved['code']}
                    error(visitor.call('POST','/api/auth/sms/verify',data,csrf=False),403,'CSRF');error(outsider.call('POST','/api/auth/sms/verify',data),422,'INVALID_CODE')
                    status,r=visitor.call('POST','/api/auth/sms/verify',data);equal(status,200);saved['proof']=r['data']['proof'];error(visitor.call('POST','/api/auth/sms/verify',data),422,'INVALID_CODE')
                check('Code redemption is bound to the original browser and cannot be replayed',binding)
                def recovery_shapes():
                    responses=[]
                    for identifier in ['cashier','unknown-person','lead']:
                        status,r=visitor.call('POST','/api/auth/sms/request',{'purpose':'password_reset','identifier':identifier});equal(status,200);responses.append(r['data'])
                    equal([x['message']for x in responses],[responses[0]['message']]*3);equal([sorted(x.keys())for x in responses],[sorted(responses[0].keys())]*3)
                    equal(count('sms_outbox'),2);saved['reset']=responses[0];equal(json.loads(cli('dispatch'))['sent'],1)
                check('Eligible, unknown and unverified-phone recovery requests have the same public shape',recovery_shapes)
                def reset():
                    data={'challenge_id':saved['reset']['challenge_id'],'code':cli('code',saved['reset']['challenge_id'])}
                    status,r=visitor.call('POST','/api/auth/sms/verify',data);equal(status,200);proof=r['data']['proof']
                    password='A new HTTP recovery password 789!';form={'proof':proof,'password':password,'confirmation':password}
                    error(visitor.call('POST','/api/auth/sms/reset',form,csrf=False),403,'CSRF');error(outsider.call('POST','/api/auth/sms/reset',form),403,'INVALID_PROOF')
                    status,r=visitor.call('POST','/api/auth/sms/reset',form);equal(status,200);equal(r['data']['logout'],True);equal(visitor.state()['user'],None)
                    error(signed.call('GET','/api/account/profile'),401,'LOGIN_REQUIRED');error(visitor.call('POST','/api/auth/sms/reset',form),403,'INVALID_PROOF')
                    signed.login('cashier',password);equal(signed.state()['user']['id'],users['cashier'])
                    equal(query("SELECT COUNT(*) AS n FROM audit_events WHERE action='password_reset.sms_completed'")[0]['n'],1)
                check('SMS reset requires CSRF and session proof, signs out old sessions and permits normal login',reset)
                def account_scope():
                    before=count('sms_outbox');error(visitor.call('POST','/api/account/sms/request',{'phone':'09191234567','current_password':base.PASSWORD}),401,'LOGIN_REQUIRED')
                    equal(count('sms_outbox'),before);status,r=signed.call('GET','/api/account/profile');equal(status,200);equal(r['data']['sms']['verified'],True)
                    assert '+639181234567'not in json.dumps(r['data']['sms'])
                check('Recovery-number settings require sign-in and expose only the masked verified number',account_scope)
            finally:
                server.terminate()
                try:server.wait(timeout=10)
                except subprocess.TimeoutExpired:server.kill();server.wait(timeout=5)
    files=['app/Http/Kernel.php','app/Security/SmsVerification.php','app/Security/Onboarding.php','tests/sms-http-fixture-v075.php','tests/sms-http-v075.py']
    report={'suite':'v0.7.5 actual SMS HTTP boundary','passed':sum(x['pass']for x in CHECKS),'failed':sum(not x['pass']for x in CHECKS),'checks':CHECKS,'scope':'Native PHP8.4, loopback HTTP, disposable SQLite, injected fake SMS; no external SMS, browser, SMTP or target database.','sources':{n:hashlib.sha256((ROOT/n).read_bytes()).hexdigest()for n in files}}
    (ROOT/'tests/sms-http-v075-results.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps({k:report[k]for k in ['passed','failed']}));return int(report['failed']>0)

if __name__=='__main__':raise SystemExit(main())
