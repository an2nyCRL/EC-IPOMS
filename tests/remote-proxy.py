#!/usr/bin/env python3
"""Execute actual Caddy routes against local HTTP fixtures.

Only upstream addresses and the listener port are substituted. The supplied
Funnel headers are synthetic. No provider, Docker, public TLS, PHP or device is
exercised; application authentication is tested separately.
"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import itertools
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.request

ROOT=Path(__file__).resolve().parents[1]
CADDY=os.environ['CADDY_BINARY']
HOST='fixture.test-tailnet.ts.net'
results=[]
def check(name, fn):
    try:
        fn();results.append({'name':name,'pass':True})
    except Exception as error:
        results.append({'name':name,'pass':False,'error':str(error)})
        raise
def need(value):
    if not value:raise AssertionError('Assertion failed')
def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));return sock.getsockname()[1]
def backend(name):
    class Handler(BaseHTTPRequestHandler):
        protocol_version='HTTP/1.0'
        def log_message(self,*args):pass
        def do_GET(self):
            data=json.dumps({'surface':name,'path':self.path,'headers':dict(self.headers)}).encode()
            self.send_response(200);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(data)));self.end_headers();self.wfile.write(data)
    server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
    thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
    return server,thread
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None
opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect())
def request(port,path='/',headers=None):
    h={'Host':HOST,'X-Forwarded-Proto':'https','X-Forwarded-For':'203.0.113.47'}
    if headers:
        for k,v in headers.items():
            if v is None:h.pop(k,None)
            else:h[k]=v
    req=urllib.request.Request(f'http://127.0.0.1:{port}'+path,headers=h)
    try:
        with opener.open(req,timeout=4) as res:return res.status,dict(res.headers),res.read()
    except urllib.error.HTTPError as res:return res.code,dict(res.headers),res.read()
def decoded(port,path='/',headers=None):
    code,_,body=request(port,path,headers);need(code==200);return json.loads(body)
try:
    version=subprocess.run([CADDY,'version'],text=True,capture_output=True,check=True).stdout.strip()
    with tempfile.TemporaryDirectory(prefix='ecipoms-remote-proxy-') as temp:
        tmp=Path(temp)
        for mode,filename in [('basic','Caddyfile'),('retired-compatibility','Caddyfile.controls')]:
            app,at=backend('app');control,ct=backend('control');stopped=[]
            port=free_port()
            text=(ROOT/'deploy/remote'/filename).read_text().replace('http://:9080',f'http://:{port}').replace('control-web:8080',f'127.0.0.1:{control.server_port}').replace('app:8080',f'127.0.0.1:{app.server_port}')
            config=tmp/filename;config.write_text(text)
            env={**os.environ,'ECIPOMS_REMOTE_HOST':HOST,'XDG_CONFIG_HOME':str(tmp/'config'),'XDG_DATA_HOME':str(tmp/'data')}
            check(mode+' actual Caddy configuration validates',lambda:subprocess.run([CADDY,'validate','--config',str(config),'--adapter','caddyfile'],env=env,capture_output=True,text=True,check=True))
            log=(tmp/(mode+'.log')).open('w')
            proc=subprocess.Popen([CADDY,'run','--config',str(config),'--adapter','caddyfile'],env=env,stdout=log,stderr=log)
            try:
                for _ in range(60):
                    try:
                        if request(port)[0]==200:break
                    except (OSError,urllib.error.URLError):pass
                    time.sleep(.1)
                else:raise RuntimeError('Caddy did not become ready: '+(tmp/(mode+'.log')).read_text()[-1000:])
                check(mode+' wrong canonical host is refused',lambda:need(request(port,headers={'Host':'other.example.test'})[0]==403))
                check(mode+' request without trusted TLS marker is refused',lambda:need(request(port,headers={'X-Forwarded-Proto':None})[0]==403))
                check(mode+' HTTP marker is refused',lambda:need(request(port,headers={'X-Forwarded-Proto':'http'})[0]==403))
                def forwarded():
                    d=decoded(port);h={k.lower():v for k,v in d['headers'].items()}
                    need(h['host']==HOST and h['x-forwarded-proto']=='https' and h['x-ecipoms-client-ip']=='203.0.113.47')
                check(mode+' forwards canonical host, TLS and single source IP',forwarded)
                def spoof_aliases():
                    h={}
                    for marks in itertools.product('-_',repeat=3):h['X'+marks[0]+'ECIPOMS'+marks[1]+'Client'+marks[2]+'IP']='198.51.100.199'
                    h.update({'X_Forwarded-Proto':'http','X-Forwarded_Proto':'http','X_Forwarded_Proto':'http','X-CSRF-Token':'fixture-token-preserved'})
                    headers={k.lower():v for k,v in decoded(port,headers=h)['headers'].items()}
                    normalized=[v for k,v in headers.items() if k.replace('-','_')=='x_ecipoms_client_ip']
                    need(normalized==['203.0.113.47'] and headers['x-forwarded-proto']=='https' and headers['x-csrf-token']=='fixture-token-preserved')
                    need(not any(k in headers for k in ['x_forwarded-proto','x-forwarded_proto','x_forwarded_proto']))
                check(mode+' removes CGI header aliases without altering CSRF token',spoof_aliases)
                check(mode+' public IPv6 source remains intact',lambda:need(decoded(port,headers={'X-Forwarded-For':'2001:db8::7'})['headers']['X-Ecipoms-Client-Ip']=='2001:db8::7'))
                def app_routes():
                    for path in ['/control','/control/','/receipt','/receipt/','/api/state','/api/auth/login','/api/terminal/unlock','/api/control/status','/api/receipt/pdf','/assets/app.js','/manifest.webmanifest','/api/orders']:
                        need(decoded(port,path)['surface']=='app')
                check(mode+' all paths reach the normal application, never a retired controller',app_routes)
                app.shutdown();app.server_close();at.join(timeout=2);stopped.append('app')
                check(mode+' stopped app returns unavailable instead of a control redirect',lambda:need(request(port,'/')[0]==502 and request(port,'/')[1].get('Location') is None))
                check(mode+' receipt retrieval requires the running application',lambda:need(request(port,'/receipt')[0]==502))

            finally:
                proc.terminate()
                try:proc.wait(timeout=5)
                except subprocess.TimeoutExpired:proc.kill();proc.wait()
                log.close()
                if 'app' not in stopped:app.shutdown();app.server_close();at.join(timeout=2)
                if 'control' not in stopped:control.shutdown();control.server_close();ct.join(timeout=2)
except Exception as error:
    if not results or results[-1]['pass']:results.append({'name':'proxy fixture setup','pass':False,'error':str(error)})
report={'suite':'Remote Caddy routing and headers','runtime':locals().get('version','unknown'),'scope':__doc__.strip(),'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'cases':results}
print(json.dumps(report,indent=2))
raise SystemExit(1 if report['failed'] else 0)
