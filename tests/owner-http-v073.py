#!/usr/bin/env python3
"""Exercise the actual owner HTTP boundary on loopback with a disposable SQLite fixture.

No browser, SMTP transport, installed cafe database or external service is used.
Run with ECIPOMS_PHP pointing to PHP with PDO SQLite and sodium.
"""
from __future__ import annotations
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT=Path(__file__).resolve().parents[1]
PHP=os.environ.get('ECIPOMS_PHP','php')
CHECKS=[]
PASSWORD='A reliable test passphrase 456!'

def check(name, action):
    try:
        action();CHECKS.append({'name':name,'pass':True});print('PASS '+name,flush=True)
    except Exception as exc:
        CHECKS.append({'name':name,'pass':False,'error':str(exc)});print('FAIL '+name+': '+str(exc),flush=True)

def equal(actual, expected):
    if actual != expected: raise AssertionError(f'Expected {expected!r}, got {actual!r}')

class Client:
    def __init__(self, origin):
        self.origin=origin;self.csrf=''
        self.opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def call(self, method, path, data=None, *, origin=None, csrf=True):
        headers={'Accept':'application/json'}
        if data is not None:
            headers['Content-Type']='application/json';headers['Origin']=self.origin if origin is None else origin
            if csrf: headers['X-CSRF-Token']=self.csrf
        request=urllib.request.Request(self.origin+path, data=None if data is None else json.dumps(data).encode(), headers=headers,method=method)
        try: response=self.opener.open(request,timeout=10)
        except urllib.error.HTTPError as error: response=error
        with response:
            status=response.status;result=json.loads(response.read())
        if result.get('ok') and isinstance(result.get('data'),dict) and 'csrf' in result['data']: self.csrf=result['data']['csrf']
        return status,result
    def state(self):
        status,result=self.call('GET','/api/state');equal(status,200);return result['data']
    def login(self, username, password=PASSWORD):
        self.state();status,result=self.call('POST','/api/auth/login',{'username':username,'password':password});equal(status,200);return result['data']

def error(result, status, code):
    equal(result[0],status);equal(result[1].get('error',{}).get('code'),code)

def main():
    with tempfile.TemporaryDirectory(prefix='ecipoms-owner-http-') as folder:
        directory=Path(folder);(directory/'test-only.marker').write_text('Disposable synthetic records only.\n');(directory/'sessions').mkdir(mode=0o700)
        with socket.socket() as sock: sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}'
        env=dict(os.environ,ECIPOMS_OWNER_HTTP_FIXTURE=str(directory))
        router=ROOT/'tests/owner-http-fixture-v073.php'
        prepared=subprocess.run([PHP,str(router),'prepare',origin],cwd=ROOT,env=env,capture_output=True,text=True,check=True)
        users=json.loads(prepared.stdout)['users']
        def query(sql, params=()):
            with sqlite3.connect(directory/'test.sqlite') as connection:
                connection.row_factory=sqlite3.Row
                return [dict(row) for row in connection.execute(sql,params)]
        def counts():
            return {table:query('SELECT COUNT(*) AS n FROM '+table)[0]['n'] for table in ('staff','owner_invitations','owner_access_history','account_links','email_outbox')}
        with (directory/'server.log').open('w') as log:
            process=subprocess.Popen([PHP,'-S',f'127.0.0.1:{port}',str(router)],cwd=ROOT,env=env,stdout=log,stderr=log)
            try:
                visitor=Client(origin)
                for attempt in range(50):
                    try: visitor.state();break
                    except (OSError,urllib.error.URLError):
                        if process.poll() is not None: raise RuntimeError('The disposable PHP server exited before readiness.')
                        time.sleep(.1)
                else: raise RuntimeError('The disposable PHP server did not become ready.')
                owner=Client(origin);owner.login('owner1')
                other=Client(origin);other.login('owner2')
                lead=Client(origin);lead.login('lead')
                invite={'email':'newowner@example.test','reason':'Synthetic second-shift management'}
                def anonymous():
                    before=counts();error(visitor.call('GET','/api/owners'),401,'LOGIN_REQUIRED');error(visitor.call('POST','/api/owners/invite',invite),401,'LOGIN_REQUIRED');equal(counts(),before)
                check('Anonymous callers cannot list or invite owners',anonymous)
                def employee():
                    before=counts();error(lead.call('GET','/api/owners'),403,'FORBIDDEN');error(lead.call('POST','/api/owners/invite',invite),403,'FORBIDDEN');equal(counts(),before)
                check('A signed-in Lead cannot obtain owner access through owner routes',employee)
                def csrf_origin():
                    before=counts();error(owner.call('POST','/api/owners/invite',invite,origin='https://untrusted.example.test'),403,'ORIGIN');error(owner.call('POST','/api/owners/invite',invite,csrf=False),403,'CSRF');equal(counts(),before)
                check('Owner mutations reject a foreign Origin and missing CSRF without creating an invitation',csrf_origin)
                def methods():
                    before=counts();error(owner.call('GET','/api/owners/invite'),404,'NOT_FOUND');error(owner.call('PUT','/api/owners/invite',invite),405,'METHOD');equal(counts(),before)
                check('GET and unsupported methods cannot create owners or invitations',methods)
                def send():
                    status,result=owner.call('POST','/api/owners/invite',invite);equal(status,200);equal(result['data']['invitation']['status'],'pending');equal(counts()['staff'],6);equal(counts()['owner_invitations'],1)
                check('A correctly authorized owner request queues an invitation without granting ownership',send)
                token=subprocess.run([PHP,str(router),'token',invite['email']],cwd=ROOT,env=env,capture_output=True,text=True,check=True).stdout.strip()
                def info():
                    before=counts();error(visitor.call('POST','/api/auth/link-info',{'token':token},csrf=False),403,'CSRF')
                    for _ in range(2):
                        status,result=visitor.call('POST','/api/auth/link-info',{'token':token});equal(status,200);equal(result['data']['purpose'],'owner_invite');equal(result['data']['existing_account'],False)
                    equal(counts(),before);equal(query('SELECT consumed_at FROM account_links')[0]['consumed_at'],None)
                check('Public invitation inspection uses CSRF and never consumes or accepts the link',info)
                form={'token':token,'full_name':'Synthetic New Owner','username':'newowner','password':'A separate owner password 567!','confirmation':'A separate owner password 567!'}
                def accept():
                    before=counts();error(visitor.call('POST','/api/auth/link-complete',form,csrf=False),403,'CSRF');equal(counts(),before)
                    status,result=visitor.call('POST','/api/auth/link-complete',form);equal(status,200);equal(result['data']['logout'],True);equal(counts()['staff'],7)
                    account=query("SELECT id,is_owner,status FROM staff WHERE username='newowner'")[0];equal(account['is_owner'],1);equal(account['status'],'active')
                    audit=query("SELECT actor_id,target FROM audit_events WHERE action='owner.accepted'")[0];equal(audit['actor_id'],account['id']);equal(audit['target'],'staff:'+str(account['id']))
                    before=counts();error(visitor.call('POST','/api/auth/link-complete',form),422,'INVALID_LINK');equal(counts(),before)
                check('Public acceptance requires CSRF, grants once, records the recipient and rejects replay',accept)
                def deactivate():
                    version=query('SELECT record_version FROM staff WHERE id=?',(users['owner2'],))[0]['record_version']
                    data={'id':users['owner2'],'version':version,'operation':'deactivate','reason':'Synthetic departing owner'}
                    error(owner.call('POST','/api/owners/access',data,csrf=False),403,'CSRF');equal(query('SELECT status FROM staff WHERE id=?',(users['owner2'],))[0]['status'],'active')
                    status,result=owner.call('POST','/api/owners/access',data);equal(status,200);equal(result['data']['logout'],False);equal(query('SELECT status FROM staff WHERE id=?',(users['owner2'],))[0]['status'],'inactive')
                    error(other.call('GET','/api/owners'),401,'LOGIN_REQUIRED');equal(counts()['staff'],7)
                check('Deactivation preserves identity and revokes the affected owner HTTP session',deactivate)
                def self_leave():
                    version=query('SELECT record_version FROM staff WHERE id=?',(users['owner1'],))[0]['record_version']
                    status,result=owner.call('POST','/api/owners/access',{'id':users['owner1'],'version':version,'operation':'demote','role':'lead','reason':'Synthetic handover to new owner'})
                    equal(status,200);equal(result['data']['logout'],True);equal(owner.state()['user'],None);error(owner.call('GET','/api/owners'),401,'LOGIN_REQUIRED')
                check('An owner stepping down is signed out immediately at the HTTP boundary',self_leave)
                def last():
                    remaining=Client(origin);remaining.login('newowner',form['password']);account=query("SELECT id,record_version FROM staff WHERE username='newowner'")[0]
                    error(remaining.call('POST','/api/owners/access',{'id':account['id'],'version':account['record_version'],'operation':'deactivate','reason':'Synthetic last-owner check'}),409,'LAST_OWNER')
                    equal(query("SELECT status FROM staff WHERE username='newowner'")[0]['status'],'active');equal(query('SELECT bootstrap_complete FROM system_state')[0]['bootstrap_complete'],1)
                    status,result=visitor.call('GET','/api/auth/options');equal(status,200);equal(result['data']['owner_setup_allowed'],False)
                check('The final usable owner is protected and public first-owner setup stays sealed',last)
            finally:
                process.terminate()
                try: process.wait(timeout=10)
                except subprocess.TimeoutExpired: process.kill();process.wait(timeout=5)
    sources=['app/Http/Kernel.php','app/Security/OwnerAccess.php','app/Security/Onboarding.php','app/Security/MailProofs.php','app/Security/Identity.php','app/Security/Gate.php','tests/owner-http-fixture-v073.php','tests/owner-http-v073.py']
    report={'suite':'v0.7.3 actual owner HTTP boundary','passed':sum(c['pass'] for c in CHECKS),'failed':sum(not c['pass'] for c in CHECKS),'checks':CHECKS,'scope':'Actual PHP Kernel and services over a loopback HTTP server, disposable PDO SQLite database, synthetic accounts and isolated PHP session storage. No browser, live SMTP, target MySQL or installed cafe data.','sources':{name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in sources}}
    (ROOT/'tests/owner-http-v073-results.json').write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps({k:report[k] for k in ('suite','passed','failed')}))
    return 1 if report['failed'] else 0

if __name__=='__main__': raise SystemExit(main())
