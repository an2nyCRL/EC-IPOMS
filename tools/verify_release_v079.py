#!/usr/bin/env python3
"""Focused v0.7.9 acceptance gate; never contacts the deployed cafe.

Requires PHP 8.4 with the project's extensions and PDO SQLite, Python and Node.
The launcher suite uses real PHP profile validation with simulated Docker dispatch.
Historical test-result files are restored after collecting fresh evidence.
"""
from pathlib import Path
import argparse
import datetime
import json
import os
import subprocess
import sys
import verify_release_v078 as runner
from package_release_v079 import files, runtime, sha

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.9/integration'
PHP_TESTS = [
    'tests/classroom-inventory-v079.php',
    'tests/inventory-v060.php',
    'tests/inventory-v064.php',
    'tests/owner-access-v073.php',
    'tests/owner-demo-profile-v073.php',
    'tests/password-policy-v078.php',
]


def sources():
    return {p.relative_to(ROOT).as_posix(): sha(p) for p in files() if runtime(p)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    args = parser.parse_args()
    env = dict(os.environ, ECIPOMS_PHP=args.php, PHP_BINARY=args.php)
    QA.mkdir(parents=True, exist_ok=True)
    runner.QA = QA
    before = sources()
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    checks = []
    for test in PHP_TESTS:
        checks.append(runner.execute(Path(test).stem, [args.php, test], 'php', env))
    checks.append(runner.execute('classroom-launcher', [sys.executable, 'tests/classroom-launcher-v079.py'], 'launcher', env))
    checks.append(runner.execute('source', [sys.executable, 'tools/check_source.py'], 'source', env))

    shell = subprocess.run(['sh', '-n', 'load-classroom-inventory.sh'], cwd=ROOT, capture_output=True, text=True)
    help_result = subprocess.run([args.php, 'bin/console.php', 'help'], cwd=ROOT, capture_output=True, text=True)
    try:
        commands = json.loads(help_result.stdout)['commands']
        documented = any(c.startswith('seed-classroom-inventory ') for c in commands)
    except (ValueError, KeyError, TypeError):
        documented = False
    cli_ok = shell.returncode == help_result.returncode == 0 and documented
    cli_log = QA / 'cli-contracts.log'
    cli_log.write_text(shell.stdout + shell.stderr + help_result.stdout + help_result.stderr)
    checks.append({'name': 'cli-contracts', 'category': 'cli', 'pass': cli_ok,
                   'exit_code': 0 if cli_ok else 1, 'passed': 2 if cli_ok else 0,
                   'failed': 0 if cli_ok else 1, 'log': cli_log.relative_to(ROOT).as_posix(), 'artifacts': []})
    after = sources()
    changed = sorted(n for n in before.keys() | after.keys() if before.get(n) != after.get(n))
    totals = {}
    for category in sorted({r['category'] for r in checks}):
        rows = [r for r in checks if r['category'] == category]
        totals[category] = {'suites': len(rows), 'passed': sum(r['passed'] for r in rows),
                            'failed': sum(r['failed'] for r in rows)}
    test_paths = PHP_TESTS + ['tests/classroom-launcher-v079.py', 'tools/check_source.py',
        'tests/Fixtures.php', 'tests/SqlitePdoDriver.php', 'tools/verify_release_v078.py',
        'tools/verify_release_v079.py', 'tools/package_release_v074.py', 'tools/package_release_v079.py']
    result = {'release': '0.7.9', 'started_utc': started,
        'completed_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
        'pass': all(r['pass'] for r in checks) and not changed,
        'runtime_source_sha256': before, 'source_changed_during_run': changed,
        'test_source_sha256': {n: sha(ROOT / n) for n in sorted(test_paths)},
        'checks': checks, 'totals': totals,
        'scope': 'Focused sample-loader integration with real services on isolated SQLite; existing inventory, owner setup/access and password regressions; simulated Docker launchers and source checks. No live database, real Docker/MySQL/SMTP, device browser, deployment or GitHub operation.',
        'frontend': 'All public and view source files must remain byte-identical to v0.7.8; prior interface evidence is historical, not a new live review.'}
    (QA / 'summary.json').write_text(json.dumps(result, indent=2) + '\n')
    print(json.dumps({'pass': result['pass'], 'totals': totals, 'source_changed_during_run': changed}), flush=True)
    return 0 if result['pass'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
