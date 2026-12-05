#!/usr/bin/env python3
"""Run the maintained PHP service suites against one unchanged source snapshot."""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import subprocess

ROOT = Path(__file__).resolve().parents[3]
QA = Path(__file__).resolve().parent
EXPECTED = [32, 9, 13, 15, 12, 15, 24, 58, 13, 19, 11, 6, 1, 34, 8, 8, 32, 34, 12]


def sources():
    paths = []
    for folder in ['app', 'bin', 'config', 'database', 'deploy', 'public', 'views', 'deployment']:
        paths += [p for p in (ROOT / folder).rglob('*') if p.is_file()]
    for p in ROOT.iterdir():
        if p.is_file() and (p.name in {'.dockerignore', '.env.example', 'Dockerfile', 'Dockerfile.lan', 'VERSION', 'bootstrap.php', 'composer.json', 'composer.lock'}
                           or re.fullmatch(r'compose.*\.yaml', p.name)
                           or re.fullmatch(r'(setup|start|stop|upgrade).*\.(sh|ps1)', p.name)):
            paths.append(p)
    return {p.relative_to(ROOT).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(set(paths))}


def counts(output):
    for text in [output.strip(), *reversed(output.splitlines())]:
        try:
            data = json.loads(text)
            if isinstance(data, dict) and 'passed' in data:
                if isinstance(data['passed'], bool):
                    return int(data['passed']), int(not data['passed'])
                if 'failed' in data:
                    return int(data['passed']), int(data['failed'])
        except (ValueError, TypeError):
            pass
    match = re.search(r'(\d+) passed;\s*(\d+) failed', output)
    if match:
        return int(match[1]), int(match[2])
    passed = len(re.findall(r'^PASS\s', output, re.MULTILINE))
    failed = len(re.findall(r'^FAIL\s', output, re.MULTILINE))
    if passed or failed:
        return passed, failed
    return None, None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    parser.add_argument('--summarize-recorded-run', action='store_true', help='Recount the saved raw logs without claiming a new test execution')
    args = parser.parse_args()
    if args.summarize_recorded_run:
        report = json.loads((QA / 'service-results.json').read_text())
        assert report['sources'] == sources() and not report['source_changed_during_run']
        for row in report['suites']:
            assert hashlib.sha256((ROOT / row['test']).read_bytes()).hexdigest() == row['test_sha256']
            row['passed'], row['failed'] = counts((ROOT / row['log']).read_text())
            row['pass'] = row['exit_code'] == 0 and row['passed'] == row['expected'] and row['failed'] == 0
            row['log_sha256'] = hashlib.sha256((ROOT / row['log']).read_bytes()).hexdigest()
        report['passed'] = all(row['pass'] for row in report['suites'])
        report['checks_passed'] = sum(row['passed'] or 0 for row in report['suites'])
        report['checks_failed'] = sum(row['failed'] or 0 for row in report['suites'])
        report['runner_sha256'] = hashlib.sha256(Path(__file__).read_bytes()).hexdigest()
        report['logs_recounted_at_utc'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
        (QA / 'service-results.json').write_text(json.dumps(report, indent=2) + '\n')
        print(json.dumps({k: report[k] for k in ['passed', 'checks_passed', 'checks_failed', 'executed_at_utc', 'logs_recounted_at_utc']}))
        return 0 if report['passed'] else 1
    commands = json.loads((ROOT / 'composer.json').read_text())['scripts']['test']
    assert len(commands) == len(EXPECTED)
    before = sources()
    logs = QA / 'service-logs'
    logs.mkdir(exist_ok=True)
    results = []
    for command, expected in zip(commands, EXPECTED):
        assert command.startswith('@php tests/') and ' ' not in command[5:]
        test = command[5:]
        run = subprocess.run([args.php, test], cwd=ROOT, text=True, capture_output=True, timeout=240)
        log = logs / (Path(test).stem + '.log')
        log.write_text(run.stdout + run.stderr)
        passed, failed = counts(run.stdout)
        row = {'test': test, 'exit_code': run.returncode, 'passed': passed, 'failed': failed,
               'expected': expected, 'log': log.relative_to(ROOT).as_posix(),
               'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest(),
               'test_sha256': hashlib.sha256((ROOT / test).read_bytes()).hexdigest()}
        row['pass'] = run.returncode == 0 and passed == expected and failed == 0
        results.append(row)
        print(json.dumps(row), flush=True)
        if not row['pass']:
            print((run.stdout + run.stderr)[-3000:], flush=True)
    after = sources()
    changed = sorted(p for p in before.keys() | after.keys() if before.get(p) != after.get(p))
    report = {'release': '0.7.5', 'executed_at_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
              'runtime': subprocess.check_output([args.php, '-r', 'echo PHP_VERSION;'], text=True),
              'scope': 'Native PHP, sodium, Argon2id and disposable SQLite or temporary configuration files; synthetic records and injected offline providers only. No external messages, real MySQL server, live deployment or device checks.',
              'passed': all(r['pass'] for r in results) and not changed,
              'checks_passed': sum(r['passed'] or 0 for r in results),
              'checks_failed': sum(r['failed'] or 0 for r in results),
              'suites': results, 'sources': before, 'source_changed_during_run': changed,
              'runner_sha256': hashlib.sha256(Path(__file__).read_bytes()).hexdigest()}
    (QA / 'service-results.json').write_text(json.dumps(report, indent=2) + '\n')
    return 0 if report['passed'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
