#!/usr/bin/env python3
"""Actual Compose parser checks; no daemon, account, image or internet deployment."""
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import tempfile
from copy import deepcopy

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = [os.environ['ECIPOMS_COMPOSE_BIN']] if os.getenv('ECIPOMS_COMPOSE_BIN') else ['docker', 'compose']
results = []
def check(name, condition): results.append({'name': name, 'pass': bool(condition)})
def mount(service, target): return next((v for v in service.get('volumes', []) if v['target'] == target), None)
with tempfile.TemporaryDirectory(prefix='ecipoms-remote-compose-') as temp:
    params=Path(temp)/'compose.env'
    params.write_text('COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_REMOTE_HOST=fixture.test-tailnet.ts.net\nECIPOMS_LAN_HOST=192.168.1.50\nECIPOMS_HTTPS_PORT=8447\n')
    env={**os.environ,'ECIPOMS_REMOTE_HOST':'fixture.test-tailnet.ts.net','ECIPOMS_LAN_HOST':'192.168.1.50','ECIPOMS_HTTPS_PORT':'8447'}
    def model(*files):
        args=COMPOSE+['-p','ec-ipoms-fresh-063','--env-file',str(params)]
        for file in files: args+=['-f',str(ROOT/file)]
        return json.loads(subprocess.run(args+['config','--format','json'],cwd=ROOT,env=env,text=True,capture_output=True,check=True).stdout)
    version=subprocess.run(COMPOSE+['version'],text=True,capture_output=True,check=True).stdout.strip()
    old=model('compose.fresh.yaml')
    bootstrap=model('deploy/remote/tunnel-bootstrap.yaml')
    basic=model('compose.remote.yaml')
    controls=model('compose.remote.yaml','deploy/remote/controls.yaml')
    check('all modes retain the existing fresh project', all(m['name']=='ec-ipoms-fresh-063' for m in [old,bootstrap,basic,controls]))
    check('bootstrap and final tunnel service definitions are identical', bootstrap['services']['remote-tunnel']==basic['services']['remote-tunnel']==controls['services']['remote-tunnel'])
    check('bootstrap and final networks match the existing fresh network', all(m['networks']['backend']==old['networks']['backend'] for m in [bootstrap,basic,controls]))
    check('remote conversion retains the existing database service', old['services']['db']==basic['services']['db']==controls['services']['db'])
    # v0.7.4 already uses a LAN origin for fresh installs and the private HTTPS
    # hostname for remote email links. Preserve every other worker field exactly,
    # including its command, credentials mount, volumes, build and network settings.
    fresh_worker=old['services']['mail-worker']
    expected_remote_worker=deepcopy(fresh_worker)
    expected_remote_worker['environment']['ECIPOMS_MAIL_ORIGIN']='https://fixture.test-tailnet.ts.net'
    check('fresh mail links use the configured LAN HTTPS host and port', fresh_worker.get('environment',{}).get('ECIPOMS_MAIL_ORIGIN')=='https://192.168.1.50:8447')
    check('remote mail links use the private HTTPS hostname without the LAN port', all(m['services']['mail-worker'].get('environment',{}).get('ECIPOMS_MAIL_ORIGIN')=='https://fixture.test-tailnet.ts.net' for m in [basic,controls]))
    check('remote conversion preserves the complete mail worker and credentials apart from its required origin', expected_remote_worker==basic['services']['mail-worker']==controls['services']['mail-worker'])
    check('remote conversion retains the database and runtime volume identities', all(m['volumes'][v]['name']==old['volumes'][v]['name'] for m in [basic,controls] for v in ['ec_ipoms_mysql','ec_ipoms_runtime','ec_ipoms_mail_sink']))
    check('fresh and remote modes use only new clean-project volumes, never the previous failed project', all(v['name'].startswith('ec-ipoms-fresh-063_') and not v.get('external',False) for m in [old,bootstrap,basic,controls] for v in m['volumes'].values()))
    check('fresh and remote MySQL storage is the same new isolated volume', all(m['volumes']['ec_ipoms_mysql']['name']=='ec-ipoms-fresh-063_ec_ipoms_mysql' for m in [old,basic,controls]))
    check('tunnel state volume retains one identity across bootstrap and final', all(m['volumes']['ec_ipoms_remote_tailscale']['name']=='ec-ipoms-fresh-063_ec_ipoms_remote_tailscale' for m in [bootstrap,basic,controls]))
    tunnel=basic['services']['remote-tunnel']
    check('tunnel uses the reviewed explicit multiarchitecture image digest', tunnel['image']=='tailscale/tailscale:v1.104.7@sha256:72c1e19e0aedca96b8533bbb0b4368564410ff20b17e53b804eb6c1f04a31be4')
    check('tunnel uses userspace daemon without an automatic login or serving command', '--tun=userspace-networking' in ' '.join(tunnel['entrypoint']) and not any(x in ' '.join(tunnel['entrypoint']) for x in ['tailscale up','funnel','--authkey']))
    check('tunnel needs no TUN device, extra capability or Docker socket', not tunnel.get('devices') and not tunnel.get('cap_add') and not mount(tunnel,'/var/run/docker.sock') and tunnel.get('cap_drop')==['ALL'])
    check('tunnel health checks only socket readiness before authentication', tunnel['healthcheck']['test']==['CMD-SHELL','test -S /var/run/tailscale/tailscaled.sock'])
    tunnel_ip=ipaddress.ip_address(tunnel['networks']['backend']['ipv4_address'])
    pool=ipaddress.ip_network(basic['networks']['backend']['ipam']['config'][0]['ip_range'])
    check('tunnel static address is separate from old proxy and automatic allocation', str(tunnel_ip)=='172.30.91.3' and tunnel_ip not in pool and str(tunnel_ip)!=old['services']['proxy']['networks']['backend']['ipv4_address'])
    for name,m in [('bootstrap',bootstrap),('basic',basic),('retired overlay',controls)]:
        check(name+' publishes no host ports', all(not s.get('ports') for s in m['services'].values()))
    for name,m in [('basic',basic),('retired overlay',controls)]:
        check(name+' proxy shares tunnel namespace and no additional network', m['services']['proxy']['network_mode']=='service:remote-tunnel' and not m['services']['proxy'].get('networks'))
        check(name+' proxy requires tunnel daemon readiness', m['services']['proxy']['depends_on']['remote-tunnel']['condition']=='service_healthy')
    check('base app mounts derived remote profile read-only', mount(basic['services']['app'],'/run/ecipoms/app.env')['source'].endswith('/storage/private/remote-app.env') and mount(basic['services']['app'],'/run/ecipoms/app.env')['read_only'])
    check('retired overlay leaves the normal remote stack unchanged', controls == basic)
    check('app profile mount has no duplicate target after compatibility merge', sum(x['target']=='/run/ecipoms/app.env' for x in controls['services']['app']['volumes'])==1)
    check('no control service exists in the remote stack', not any(name.startswith('control-') for name in controls['services']))
    check('no remote service receives Docker socket access', not any(mount(s,'/var/run/docker.sock') for s in controls['services'].values()))
    check('no app retains a lifecycle target label', not any(s.get('labels',{}).get('ecipoms.control') for s in controls['services'].values()))
    check('compatibility overlay retains normal remote proxy routing', mount(controls['services']['proxy'],'/etc/caddy/Caddyfile')['source'].endswith('/deploy/remote/Caddyfile'))

report={'suite':'Remote Compose models','runtime':version,'scope':__doc__,'passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'cases':results}
print(json.dumps(report,indent=2))
raise SystemExit(1 if report['failed'] else 0)
