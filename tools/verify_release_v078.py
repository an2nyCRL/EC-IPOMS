#!/usr/bin/env python3
"""Run the current v0.7.8 service, UI and source gates in disposable fixtures.

Needs PHP 8.4 with intl, sodium, Argon2id and PDO SQLite; Node with jsdom;
Python with tinycss2. This never contacts the live POS or GitHub.
Historical JSON results are copied into current evidence and restored.
"""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import os
import re
import shlex
import subprocess

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.8/integration'
MAINTAINED_UI = [
    'frontend-contracts-v070', 'auth-ux-v071', 'inventory-reports-v071',
    'workspace-ux-v071', 'auth-ux-v072', 'inventory-reports-v072',
    'workspace-ux-v072', 'auth-ux-v073', 'email-only-v077',
]


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def source_hashes():
    from package_release_v074 import files, runtime
    return {p.relative_to(ROOT).as_posix(): sha(p) for p in files() if runtime(p)}


def output_counts(output):
    try:
        data = json.loads(output)
        if isinstance(data, dict) and isinstance(data.get('passed'), bool):
            return (int(data['passed']), int(not data['passed']))
        if isinstance(data, dict) and 'passed' in data and 'failed' in data:
            return int(data['passed']), int(data['failed'])
    except (TypeError, ValueError):
        pass
    counts = None
    for line in output.splitlines():
        try:
            data = json.loads(line)
            if isinstance(data, dict) and 'passed' in data and 'failed' in data:
                counts = int(data['passed']), int(data['failed'])
        except (TypeError, ValueError):
            pass
        match = re.search(r'\b(\d+) passed\s*[;,]\s*(\d+) failed\b', line)
        if match:
            counts = tuple(map(int, match.groups()))
    return counts or (
        sum(line.startswith('PASS ') for line in output.splitlines()),
        sum(line.startswith('FAIL ') for line in output.splitlines()),
    )


def execute(name, command, category, env):
    previous = {p.relative_to(ROOT): p.read_bytes() for p in (ROOT / 'tests').rglob('*.json')}
    result = subprocess.run(command, cwd=ROOT, env=env, text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=240)
    log = QA / (name + '.log')
    log.write_text(result.stdout)
    artifacts = []
    fresh_data = []
    for path in (ROOT / 'tests').rglob('*.json'):
        relative = path.relative_to(ROOT)
        raw = path.read_bytes()
        if previous.get(relative) == raw:
            continue
        destination = QA / 'artifacts' / relative
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_bytes(raw)
        artifacts.append(destination.relative_to(ROOT).as_posix())
        try:
            fresh_data.append(json.loads(raw))
        except ValueError:
            pass
        if relative in previous:
            path.write_bytes(previous[relative])
        else:
            path.unlink()
    passed, failed = output_counts(result.stdout)
    if category == 'control-inventory':
        inventory = next((data for data in fresh_data if 'screen_count' in data), {})
        valid = bool(inventory) and not any(inventory.get(k, 1) for k in [
            'error_count', 'review_count', 'failure_count', 'source_changed_during_execution'])
        metrics = {k: inventory.get(k) for k in ['screen_count', 'unique_role_view_count',
                    'button_instances', 'field_instances', 'enumeration_instances', 'executed_interaction_count']}
        passed, failed = int(valid), int(not valid)
    else:
        metrics = {}
    row = {'name': name, 'category': category, 'command': command,
           'exit_code': result.returncode, 'passed': passed, 'failed': failed,
           'pass': result.returncode == 0 and failed == 0 and passed > 0,
           'log': log.relative_to(ROOT).as_posix(), 'artifacts': artifacts, **metrics}
    print(json.dumps({k: row[k] for k in ['name', 'category', 'passed', 'failed', 'pass']}), flush=True)
    if not row['pass']:
        print(result.stdout[-4000:], flush=True)
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    parser.add_argument('--dom-modules', required=True)
    parser.add_argument('--css-pythonpath', default='')
    parser.add_argument('--suite', choices=['all', 'php', 'ui'], default='all')
    args = parser.parse_args()
    env = dict(os.environ, ECIPOMS_PHP=args.php, PHP_BINARY=args.php,
               ECIPOMS_DOM_MODULES=args.dom_modules)
    if args.css_pythonpath:
        env['ECIPOMS_CSS_PYTHONPATH'] = args.css_pythonpath
    QA.mkdir(parents=True, exist_ok=True)
    before = source_hashes()
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    checks = []
    test_paths = set()
    if args.suite in ['all', 'php']:
        commands = json.loads((ROOT / 'composer.json').read_text())['scripts']['test']
        for command in commands:
            parts = shlex.split(command)
            assert parts[0] == '@php', 'Unexpected Composer command: ' + command
            test = next(part for part in parts if part.endswith('.php'))
            test_paths.add(test)
            checks.append(execute('php-' + Path(test).stem, [args.php, *parts[1:]], 'php', env))
    if args.suite in ['all', 'ui']:
        for name in MAINTAINED_UI:
            test = 'tests/ui/' + name + '.cjs'
            test_paths.add(test)
            checks.append(execute(name, ['node', '--experimental-vm-modules', test], 'maintained-dom', env))
        for path in sorted((ROOT / 'tests/ui').glob('*-v078.cjs')):
            test = path.relative_to(ROOT).as_posix()
            test_paths.add(test)
            checks.append(execute(path.stem, ['node', '--experimental-vm-modules', test], 'new-dom', env))
        for name, category in [('css-redesign-v074', 'css'), ('asset-versions', 'assets'),
                               ('control-inventory-v072', 'control-inventory')]:
            test = 'tests/ui/' + name + '.cjs'
            test_paths.add(test)
            checks.append(execute(name, ['node', '--experimental-vm-modules', test], category, env))
        import sys
        test_paths.add('tools/check_source.py')
        checks.append(execute('source', [sys.executable, 'tools/check_source.py'], 'syntax', env))
    after = source_hashes()
    changed = sorted(name for name in before.keys() | after.keys() if before.get(name) != after.get(name))
    totals = {}
    for category in sorted({row['category'] for row in checks}):
        subset = [row for row in checks if row['category'] == category]
        totals[category] = {'suites': len(subset), 'passed': sum(row['passed'] for row in subset),
                            'failed': sum(row['failed'] for row in subset)}
    report = {'release': '0.7.8', 'started_utc': started,
              'completed_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
              'pass': all(row['pass'] for row in checks) and not changed,
              'scope': 'Isolated actual PHP services and actual JavaScript modules with synthetic APIs. DOM/CSS contracts do not establish browser geometry. No live records, real funds, email delivery, MySQL server or host deployment is changed or certified.',
              'duplicate_count_note': 'Maintained DOM totals include one PHP inventory filter case also present in the Composer gate; subtract one when presenting a combined distinct-check total.',
              'runtime_source_sha256': before, 'source_changed_during_run': changed,
              'test_source_sha256': {name: sha(ROOT / name) for name in sorted(test_paths)},
              'totals': totals, 'checks': checks}
    (QA / ('summary-' + args.suite + '.json')).write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps({'pass': report['pass'], 'totals': totals, 'source_changed_during_run': changed}), flush=True)
    return 0 if report['pass'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
