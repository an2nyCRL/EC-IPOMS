#!/usr/bin/env python3
"""Validate the real Compose merged models without contacting a Docker daemon.

Requires Docker Compose v2+ (docker compose), or ECIPOMS_COMPOSE_BIN pointing to
the official standalone binary. Does not build images or start containers.
"""
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = [os.environ['ECIPOMS_COMPOSE_BIN']] if os.getenv('ECIPOMS_COMPOSE_BIN') else ['docker', 'compose']
results = []

def check(name, condition):
    results.append({'name': name, 'pass': bool(condition)})

def mounted(service, target):
    return next((v for v in service.get('volumes', []) if v.get('target') == target), None)

with tempfile.TemporaryDirectory(prefix='ecipoms-compose-check-') as temp:
    params = Path(temp) / 'compose.env'
    params.write_text('COMPOSE_PROJECT_NAME=ec-ipoms-fresh-063\nECIPOMS_LAN_HOST=192.168.1.50\nECIPOMS_HTTPS_PORT=8447\n')
    clean_env = dict(os.environ)
    # Profile values are explicitly controlled, as in start-fresh.sh.
    clean_env.update(ECIPOMS_LAN_HOST='192.168.1.50', ECIPOMS_HTTPS_PORT='8447')
    version = subprocess.run(COMPOSE + ['version'], text=True, capture_output=True, check=True).stdout.strip()

    def model(*files):
        args = COMPOSE + ['-p', 'ec-ipoms-fresh-063', '--env-file', str(params)]
        for file in files:
            args.extend(['-f', str(ROOT / file)])
        result = subprocess.run(args + ['config', '--format', 'json'], cwd=ROOT,
                                env=clean_env, capture_output=True, text=True, check=True)
        return json.loads(result.stdout)

    bootstrap = model('deploy/fresh/bootstrap.yaml')
    basic = model('compose.fresh.yaml')
    controls = model('compose.fresh.yaml', 'compose.controls.yaml', 'deploy/fresh/controls-ready.yaml')
    models = [bootstrap, basic, controls]
    check('all resolved models retain the separate fresh project', all(m['name'] == 'ec-ipoms-fresh-063' for m in models))
    check('bootstrap exposes no host ports', all(not s.get('ports') for s in bootstrap['services'].values()))
    check('bootstrap setup build resolves existing source root', Path(bootstrap['services']['setup']['build']['context']) == ROOT)
    check('bootstrap setup mounts this source root', Path(mounted(bootstrap['services']['setup'], '/app')['source']) == ROOT)
    check('all models retain the same named MySQL volume', all(m['volumes']['ec_ipoms_mysql']['name'] == 'ec-ipoms-fresh-063_ec_ipoms_mysql' for m in models))
    check('all resolved named volumes are isolated from the previous failed project', all(v['name'].startswith('ec-ipoms-fresh-063_') and not v.get('external', False) for m in models for v in m['volumes'].values()))
    check('bootstrap and runtime retain identical database service definitions', bootstrap['services']['db'] == basic['services']['db'] == controls['services']['db'])
    check('bootstrap and runtime retain identical backend network definitions', bootstrap['networks']['backend'] == basic['networks']['backend'] == controls['networks']['backend'])
    cfg = basic['networks']['backend']['ipam']['config'][0]
    proxy = ipaddress.ip_address(basic['services']['proxy']['networks']['backend']['ipv4_address'])
    check('fresh proxy belongs to the separate subnet', proxy == ipaddress.ip_address('172.30.91.2') and proxy in ipaddress.ip_network(cfg['subnet']))
    check('bootstrap dynamic allocations cannot consume the future proxy address', proxy not in ipaddress.ip_network(cfg['ip_range']) and cfg['ip_range'] == '172.30.91.128/25')
    check('fresh network does not overlap original LAN subnet', not ipaddress.ip_network(cfg['subnet']).overlaps(ipaddress.ip_network('172.30.85.0/24')))
    check('clean network does not overlap the previous failed fresh subnet', not ipaddress.ip_network(cfg['subnet']).overlaps(ipaddress.ip_network('172.30.86.0/24')))
    check('v0.6.3 network does not overlap the retained v0.6.2 subnet', not ipaddress.ip_network(cfg['subnet']).overlaps(ipaddress.ip_network('172.30.87.0/24')))
    for label, m in [('basic', basic), ('retired overlay', controls)]:
        published = [(n, p) for n, s in m['services'].items() for p in s.get('ports', [])]
        check(label + ': only HTTPS proxy publishes the chosen host port', len(published) == 1 and published[0][0] == 'proxy' and str(published[0][1]['published']) == '8447' and published[0][1]['target'] == 8443)
        check(label + ': worker profile is read-only', mounted(m['services']['mail-worker'], '/run/ecipoms/worker.env').get('read_only') is True)
    check('basic stack has no control services or Docker socket', not any(n.startswith('control-') for n in basic['services']) and not any(mounted(s, '/var/run/docker.sock') for s in basic['services'].values()))
    check('retired overlays have no effect on the base stack', controls == basic)
    check('retired overlays never add a controller or Docker socket', not any(n.startswith('control-') for n in controls['services']) and not any(mounted(s, '/var/run/docker.sock') for s in controls['services'].values()))
    check('app retains the original LAN profile with one read-only target', sum(v['target'] == '/run/ecipoms/app.env' for v in controls['services']['app']['volumes']) == 1 and mounted(controls['services']['app'], '/run/ecipoms/app.env')['source'].endswith('/storage/private/lan-app.env') and mounted(controls['services']['app'], '/run/ecipoms/app.env')['read_only'])
    check('receipt and application requests use the normal proxy configuration', mounted(controls['services']['proxy'], '/etc/caddy/Caddyfile')['source'].endswith('/deploy/lan/Caddyfile'))
    check('no service is labeled as a lifecycle control target', not any(s.get('labels', {}).get('ecipoms.control') for s in controls['services'].values()))
    check('app health check remains configured after control retirement', controls['services']['app']['healthcheck']['test'] == ['CMD', 'php', '/app/bin/container-health.php'])
    check('base and compatibility app use the existing LAN image definition', all(m['services']['app']['build']['dockerfile'] == 'Dockerfile.lan' for m in [basic, controls]))


report = {'suite': 'Fresh Compose model validation', 'runtime': version,
          'scope': 'Actual Compose parser and merged model assertions; no Docker daemon, image build, live container or network traffic.',
          'passed': sum(x['pass'] for x in results), 'failed': sum(not x['pass'] for x in results), 'cases': results}
print(json.dumps(report, indent=2))
raise SystemExit(1 if report['failed'] else 0)
