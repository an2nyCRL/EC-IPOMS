#!/usr/bin/env python3
"""Verify the v0.7.11 classroom accounts with isolated services and launcher fixtures.

Requires PHP 8.4 with project extensions and PDO SQLite, Python 3 and Node.
Does not contact a live host, mail recipient, payment service or GitHub.
Historical JSON evidence is retained when maintained suites create fresh results.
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
CURRENT_QA = ROOT / 'docs/qa/v0.7.11'
QA = CURRENT_QA / 'integration'
PHP_TESTS = [
    'tests/teacher-accounts-v0711.php',
    'tests/staff-access-v064.php',
    'tests/roles-v070.php',
    'tests/owner-access-v073.php',
    'tests/owner-report-v073.php',
    'tests/owner-demo-profile-v073.php',
    'tests/password-policy-v078.php',
    'tests/classroom-automatic-v0710.php',
    'tests/inventory-v064.php',
]
LAUNCHER_TEST = 'tests/teacher-accounts-launcher-v0711.py'
FOCUSED = {
    PHP_TESTS[0]: ('teacher-accounts-results.json', 25),
    LAUNCHER_TEST: ('teacher-launcher-results.json', 22),
}
HELPERS = [
    'tests/Fixtures.php', 'tests/SqlitePdoDriver.php', 'tools/check_source.py',
    'tools/verify_release_v078.py', 'tools/verify_release_v0711.py',
    'tools/package_release_v074.py', 'tools/package_release_v079.py',
    'tools/package_release_v0711.py',
]


def sources():
    return {p.relative_to(ROOT).as_posix(): sha(p) for p in files() if runtime(p)}


def execute(name, command, category, env):
    previous = {p.relative_to(ROOT): p.read_bytes()
                for p in (ROOT / 'docs/qa').rglob('*.json')
                if CURRENT_QA not in p.parents}
    artifacts = []
    try:
        row = runner.execute(name, command, category, env)
    finally:
        for path in (ROOT / 'docs/qa').rglob('*.json'):
            if CURRENT_QA in path.parents:
                continue
            relative, raw = path.relative_to(ROOT), path.read_bytes()
            if previous.get(relative) == raw:
                continue
            destination = QA / 'artifacts' / relative
            destination.parent.mkdir(parents=True, exist_ok=True)
            destination.write_bytes(raw)
            artifacts.append(destination.relative_to(ROOT).as_posix())
            if relative in previous:
                path.write_bytes(previous[relative])
            else:
                path.unlink()
    row['artifacts'].extend(artifacts)
    return row


def completed_focused(test, category):
    filename, minimum = FOCUSED[test]
    path = CURRENT_QA / filename
    data = json.loads(path.read_text())
    assert data['passed'] >= minimum and data['failed'] == 0, filename
    assert len(data['checks']) == data['passed'] and all(r['pass'] for r in data['checks']), filename
    assert test in data['source_sha256'], ('Missing tested source identity', filename)
    for name, digest in data['source_sha256'].items():
        assert sha(ROOT / name) == digest, ('Focused evidence is stale; rerun without reuse', name)
    log = QA / (Path(test).stem + '.log')
    log.write_text('Accepted completed focused run with matching final source hashes.\n'
                   + json.dumps(data, indent=2) + '\n')
    row = {'name': Path(test).stem, 'category': category,
           'execution': 'reused completed focused run; all recorded source hashes match',
           'exit_code': 0, 'passed': data['passed'], 'failed': 0, 'pass': True,
           'log': log.relative_to(ROOT).as_posix(),
           'artifacts': [path.relative_to(ROOT).as_posix()]}
    print(json.dumps({k: row[k] for k in ['name', 'category', 'passed', 'failed', 'pass']}), flush=True)
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    parser.add_argument('--reuse-focused', action='store_true',
                        help='Accept completed new account/launcher suites only if all their recorded source hashes match.')
    args = parser.parse_args()
    env = dict(os.environ, ECIPOMS_PHP=args.php, PHP_BINARY=args.php,
               ECIPOMS_TEACHER_ACCOUNTS_QA_OUTPUT=str(CURRENT_QA / 'teacher-accounts-results.json'),
               ECIPOMS_TEACHER_LAUNCHER_QA_OUTPUT=str(CURRENT_QA / 'teacher-launcher-results.json'),
               ECIPOMS_AUTOMATIC_QA_OUTPUT=str(CURRENT_QA / 'classroom-automatic-regression-results.json'))
    QA.mkdir(parents=True, exist_ok=True)
    runner.QA = QA
    before = sources()
    test_paths = sorted(set(PHP_TESTS + [LAUNCHER_TEST] + HELPERS))
    test_before = {name: sha(ROOT / name) for name in test_paths}
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    checks = []
    for test in PHP_TESTS:
        row = completed_focused(test, 'php') if args.reuse_focused and test in FOCUSED else execute(
            Path(test).stem, [args.php, test], 'php', env)
        if test == 'tests/classroom-automatic-v0710.php':
            row['artifacts'].append((CURRENT_QA / 'classroom-automatic-regression-results.json').relative_to(ROOT).as_posix())
        elif test in FOCUSED and not args.reuse_focused:
            row['artifacts'].append((CURRENT_QA / FOCUSED[test][0]).relative_to(ROOT).as_posix())
        checks.append(row)
    row = completed_focused(LAUNCHER_TEST, 'launcher') if args.reuse_focused else execute(
        Path(LAUNCHER_TEST).stem, [sys.executable, LAUNCHER_TEST], 'launcher', env)
    if not args.reuse_focused:
        row['artifacts'].append((CURRENT_QA / FOCUSED[LAUNCHER_TEST][0]).relative_to(ROOT).as_posix())
    checks.append(row)
    checks.append(execute('source', [sys.executable, 'tools/check_source.py'], 'source', env))
    shell = subprocess.run(['sh', '-n', 'setup-teacher-accounts.sh'], cwd=ROOT, capture_output=True, text=True)
    help_result = subprocess.run([args.php, 'bin/console.php', 'help'], cwd=ROOT, capture_output=True, text=True)
    try:
        commands = json.loads(help_result.stdout)['commands']
        documented = all(any(c.startswith(name + ' ') for c in commands)
                         for name in ['prepare-teacher-accounts', 'disable-teacher-accounts'])
    except (ValueError, KeyError, TypeError):
        documented = False
    cli_ok = shell.returncode == help_result.returncode == 0 and documented
    cli_log = QA / 'cli-contracts.log'
    cli_log.write_text(shell.stdout + shell.stderr + help_result.stdout + help_result.stderr)
    checks.append({'name': 'cli-contracts', 'category': 'cli', 'pass': cli_ok,
                   'exit_code': 0 if cli_ok else 1, 'passed': 2 if cli_ok else 0,
                   'failed': 0 if cli_ok else 1,
                   'log': cli_log.relative_to(ROOT).as_posix(), 'artifacts': []})
    after = sources()
    changed = sorted(n for n in before.keys() | after.keys() if before.get(n) != after.get(n))
    changed_tests = sorted(n for n, digest in test_before.items() if sha(ROOT / n) != digest)
    totals = {}
    for category in sorted({r['category'] for r in checks}):
        rows = [r for r in checks if r['category'] == category]
        totals[category] = {'suites': len(rows), 'passed': sum(r['passed'] for r in rows),
                            'failed': sum(r['failed'] for r in rows)}
    evidence_files = {name for row in checks for name in [row['log'], *row['artifacts']]}
    result = {'release': '0.7.11', 'started_utc': started,
        'completed_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
        'pass': all(r['pass'] for r in checks) and not changed and not changed_tests,
        'runtime_source_sha256': before, 'source_changed_during_run': changed,
        'test_source_sha256': test_before, 'test_source_changed_during_run': changed_tests,
        'evidence_sha256': {n: sha(ROOT / n) for n in sorted(evidence_files)},
        'checks': checks, 'totals': totals,
        'count_note': 'Totals count grouped scenario/check results, not individual assertions. New suite results are included in PHP/launcher totals.',
        'scope': 'Explicit public classroom accounts and ID-based runtime guard; actual PHP login/POST dispatch and role services on disposable SQLite, normal registration/owner/password/inventory regressions, shell launcher against simulated Docker discovery with real PHP profile validation. No live host, native browser, real Docker/MySQL/SMTP, deployment or GitHub operation.',
        'frontend': 'All public and view files must remain byte-identical to v0.7.10. Earlier browser/DOM evidence is historical; no new visual review is claimed.'}
    (QA / 'summary.json').write_text(json.dumps(result, indent=2) + '\n')
    print(json.dumps({'pass': result['pass'], 'totals': totals,
                      'source_changed_during_run': changed,
                      'test_source_changed_during_run': changed_tests}), flush=True)
    return 0 if result['pass'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
