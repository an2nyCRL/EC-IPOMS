"""Reproducible syntax/structure gate; not a type checker or penetration test.
Needs Python 3, PHP CLI and Node.js. No production configuration/database is read.
"""
from pathlib import Path
import json
import os
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
results = []

def record(name, ok, detail=''):
    results.append({'name': name, 'pass': bool(ok), 'detail': detail})
    print(('PASS ' if ok else 'FAIL ') + name + (': ' + detail if detail else ''))

def run(command):
    try:
        completed = subprocess.run(command, cwd=ROOT, text=True, capture_output=True, timeout=30)
        return completed.returncode == 0, completed.stdout + completed.stderr
    except (OSError, subprocess.SubprocessError) as error:
        return False, str(error)

php_files = [p for p in ROOT.rglob('*.php') if not any(x in p.relative_to(ROOT).parts for x in ('vendor', 'storage', '.git'))]
failures = []
for path in php_files:
    ok, detail = run([os.environ.get('PHP_BINARY', 'php'), '-l', str(path)])
    if not ok:
        failures.append(str(path.relative_to(ROOT)) + ': ' + detail)
record('PHP syntax', not failures, f'{len(php_files)} files; ' + ('no syntax failures' if not failures else '\n'.join(failures)))
js_failures=[]
for script in sorted(p.name for p in (ROOT/'public/assets').glob('*.js')):
    ok, detail = run([os.environ.get('NODE_BINARY', 'node'), '--check', str(ROOT/'public/assets'/script)])
    if not ok:js_failures.append(script+': '+detail)
record('JavaScript syntax', not js_failures, '\n'.join(js_failures) or 'All public JavaScript modules')

config = json.loads((ROOT/'composer.json').read_text())
record('PSR-4 namespace mapping', config['autoload']['psr-4'].get('Eclissi\\') == 'app/')
invalid_classes = []
retired_control_paths = {
    'app/Tools/DockerAppControl.php', 'app/Tools/ServiceControlWorker.php',
    'app/Tools/ServiceControlLock.php', 'app/Tools/ControlSetup.php',
    'app/Tools/AppContainerControl.php', 'app/Modules/ServiceControl.php',
}
retired_control_stub = '''<?php
declare(strict_types=1);
/** POS Controls retired in v0.6.2. Compatibility file replaces earlier executable code. */'''
invalid_retired = []
for path in (ROOT/'app').rglob('*.php'):
    source = path.read_text()
    relative = path.relative_to(ROOT).as_posix()
    if relative in retired_control_paths:
        # Retained empty files overwrite obsolete controls during source merges.
        # Only these exact, non-executable placeholders are exempt from PSR-4.
        if source.strip() != retired_control_stub:
            invalid_retired.append(relative)
        continue
    namespace = re.search(r'namespace\s+([\w\\]+)\s*;', source)
    declared = re.search(r'\b(?:class|interface|trait|enum)\s+(\w+)', source)
    expected = 'Eclissi\\' + str(path.parent.relative_to(ROOT/'app')).replace('/', '\\')
    expected = expected.rstrip('\\.')
    if not namespace or namespace.group(1) != expected or not declared or declared.group(1) != path.stem:
        invalid_classes.append(str(path.relative_to(ROOT)))
record('Application classes match autoload paths', not invalid_classes, ', '.join(invalid_classes))
missing_retired = [name for name in retired_control_paths if not (ROOT/name).is_file()]
record('Retired control compatibility files contain only the expected placeholder',
       not invalid_retired and not missing_retired, ', '.join(sorted(invalid_retired + missing_retired)))

kernel = (ROOT/'app/Http/Kernel.php').read_text()
record('Real factory requires production dependency lock', "/composer.lock" in kernel and 'PRODUCTION_RELEASE_ENABLED' in kernel)
record('Runtime does not select the injected test-factor provider', 'TestFactors' not in kernel and 'new LibraryFactors' in (ROOT/'app/Application.php').read_text())
record('Public directory does not expose tests/configuration', not any((ROOT/'public'/name).exists() for name in ('tests', '.env', 'config', 'storage', 'vendor')))
record('Authored browser source is readable', len((ROOT/'public/assets/app.js').read_text().splitlines()) > 1000 and len((ROOT/'public/assets/app.css').read_text().splitlines()) > 300)

report = {'scope': 'Syntax and structural source checks only. Not static type analysis, dependency resolution, MySQL, real-factor or SMTP verification.', 'php_files': len(php_files), 'passed': sum(r['pass'] for r in results), 'failed': sum(not r['pass'] for r in results), 'checks': results}
out = Path(os.environ.get('ECIPOMS_SOURCE_CHECK_OUTPUT', ROOT/'tests/source-check-results.json'))
out.write_text(json.dumps(report, indent=2) + '\n')
sys.exit(1 if report['failed'] else 0)
