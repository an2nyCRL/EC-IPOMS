#!/usr/bin/env python3
"""Package complete v0.7.10 source after exact-source focused acceptance checks."""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import zipfile
from package_release_v079 import files, runtime, sha

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.10'
VERSION = '0.7.10'
QR = 'config/payment-qr/eclissi-receive-money.webp'
QR_SHA = 'd626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'
SDD = 'docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx'
SDD_SHA = '61427cec77f19e91a6b4617a93f86fc89b8c128ca0d1ea62dcf562ef137e56d6'
EXPECTED_CHANGED = sorted([
    'VERSION', 'app/Application.php', 'app/Http/Kernel.php',
    'app/Tools/ClassroomInventory.php', 'bin/console.php', 'composer.json',
    'public/assets/app.js', 'public/assets/auth-v064.js',
    'public/assets/inventory-v064.js', 'upgrade-system.ps1', 'upgrade-system.sh',
])


def save(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    output = parser.parse_args().output.resolve()
    assert output.suffix == '.zip' and ROOT not in output.parents
    assert (ROOT / 'VERSION').read_text().strip() == VERSION
    evidence = json.loads((QA / 'integration/summary.json').read_text())
    assert evidence['pass'] and not evidence['source_changed_during_run']
    assert not evidence['test_source_changed_during_run']
    for key in ['runtime_source_sha256', 'test_source_sha256', 'evidence_sha256']:
        for name, digest in evidence[key].items():
            assert sha(ROOT / name) == digest, ('Changed after acceptance checks', name)
    assert evidence['totals']['php']['suites'] == 7
    assert evidence['totals']['dom']['suites'] == 6
    assert evidence['totals']['assets']['suites'] == 1
    assert evidence['totals']['source']['suites'] == 1
    assert evidence['totals']['cli']['passed'] == 2
    for row in evidence['checks']:
        assert row['pass'] and row['exit_code'] == row['failed'] == 0
        assert (ROOT / row['log']).is_file()
        for artifact in row['artifacts']:
            assert (ROOT / artifact).is_file()
    for path in ['.env', 'storage', 'vendor', '.git']:
        assert not (ROOT / path).exists() and not (ROOT / path).is_symlink(), path
    assert sha(ROOT / QR) == QR_SHA and sha(ROOT / SDD) == SDD_SHA
    required = ['README.md', 'START_HERE.md', 'UPDATING_v0.7.10.md',
        'docs/TEACHER_WALKTHROUGH_v0.7.10.md', 'docs/USER_GUIDE_v0.7.10.md',
        'docs/OWNER_ACCOUNTS_v0.7.10.md', 'docs/OWNER_DEMO_v0.7.10.md',
        'docs/GITHUB_UPLOAD_v0.7.10.md', 'docs/RELEASE_v0.7.10.md',
        'docs/VERIFICATION_v0.7.10.md', 'docs/SDD_CHANGE_NOTE_v0.7.10.md',
        'load-classroom-inventory.sh', 'app/Tools/ClassroomInventory.php',
        'database/classroom_inventory.json', 'tests/classroom-automatic-v0710.php',
        'tests/ui/inventory-search-v0710.cjs', QR, SDD]
    for name in required:
        assert (ROOT / name).is_file(), name

    rows = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
            for p in files() if runtime(p)]
    current = {r['path']: r['sha256'] for r in rows}
    assert current == evidence['runtime_source_sha256']
    baseline = json.loads((QA / 'runtime-baseline-v079.json').read_text())
    old = {r['path']: r['sha256'] for r in baseline['runtime_files']}
    added = sorted(current.keys() - old.keys())
    removed = sorted(old.keys() - current.keys())
    changed = sorted(n for n in current.keys() & old.keys() if current[n] != old[n])
    unchanged = sorted(n for n in current.keys() & old.keys() if current[n] == old[n])
    assert changed == EXPECTED_CHANGED, changed
    assert not added and not removed, (added, removed)
    assert len(rows) == 205 and len(unchanged) == 194
    assert not any(n.startswith('database/') or n.endswith('.css') for n in changed)
    fingerprint = hashlib.sha256(''.join(r['path'] + '\0' + r['sha256'] + '\n' for r in rows).encode()).hexdigest()
    now = datetime.datetime.now(datetime.timezone.utc).isoformat()
    save(QA / 'runtime-delta.json', {
        'release': VERSION, 'baseline_release': '0.7.9', 'generated_at_utc': now,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(rows),
        'changed': changed, 'added': added, 'removed': removed,
        'unchanged_file_count': len(unchanged),
        'schema_migrations_unchanged': True, 'sample_dataset_unchanged': True,
        'stylesheets_unchanged': True, 'supplied_qr_unchanged': True,
        'corrected_sdd_unchanged': True,
        'updater_change': 'Message-only references to the current release update guide; no updater sequencing or command change.'})
    save(QA / 'verification.json', {
        'release': VERSION, 'generated_at_utc': now, 'runtime_source_sha256': fingerprint,
        'focused_acceptance_checks_pass': True, 'automated_totals': evidence['totals'],
        'evidence': 'integration/summary.json', 'runtime_delta': 'runtime-delta.json',
        'live_data_modified': False, 'deployed_by_this_work': False,
        'limitations': [
            'PHP services, actual CLI and POST-login dispatch use disposable SQLite, not a running MySQL server.',
            'Search tests verify connected input identity, selection/composition and delayed focus using jsdom; no native mobile keyboard or browser geometry claim.',
            'The hosting Mac, Docker containers, email inbox delivery and external deployment were not operated.',
            'No GitHub connector, commit or push was performed.',
            'Samples affect reports in supported development/demo databases; existing loaded samples and later edits are retained.'
        ]})
    save(ROOT / 'RELEASE.json', {
        'release': VERSION, 'runtime_source_sha256': fingerprint,
        'purpose': 'Stable inventory search, automatic classroom inventory and teacher-facing Terminal workflow guides',
        'new_password_length': {'minimum': 6, 'maximum': 15},
        'existing_long_passwords_retained': True,
        'focused_acceptance_checks_pass': True, 'deployed_by_this_review': False,
        'samples_loaded_automatically': True,
        'automatic_samples_scope': 'development/demo with saved demo billing; usable owner required',
        'existing_v079_samples_preserved': True, 'schema_migrations_added': False,
        'sdd': SDD, 'sdd_reformatted': False,
        'verification': 'docs/qa/v0.7.10/verification.json', 'generated_at_utc': now})
    save(QA / 'packaging-checks.json', {
        'release': VERSION, 'checks_pass': True, 'runtime_source_sha256': fingerprint,
        'required_deliverables_present': required, 'current_guide_links_valid': True,
        'private_runtime_paths_excluded': True, 'source_matches_executed_checks': True,
        'generated_at_utc': now})
    # Generated evidence must exist before resolving the verification guide's links.
    for name in required:
        path = ROOT / name
        if path.suffix == '.md':
            text = path.read_text()
            assert text.count('```') % 2 == 0, ('Unbalanced code fences', name)
            for link in re.findall(r'\]\(([^)]+)\)', text):
                if '://' not in link and not link.startswith('#'):
                    assert (path.parent / link.split('#', 1)[0]).exists(), ('Broken current guide link', name, link)
    content = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
        for p in files() if p.relative_to(ROOT).as_posix() not in ['source-manifest.json', 'MANIFEST.sha256']]
    save(ROOT / 'source-manifest.json', {
        'release': VERSION, 'archive_root': 'EC-IPOMS-v' + VERSION,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(rows), 'runtime_files': rows,
        'content_file_count': len(content), 'content_files': content,
        'scope': 'Complete source. Prior versioned evidence retains its original scope.'})
    (ROOT / 'MANIFEST.sha256').write_text(''.join(sha(p) + '  ' + p.relative_to(ROOT).as_posix() + '\n'
        for p in files() if p.relative_to(ROOT).as_posix() != 'MANIFEST.sha256'))
    all_files = files()
    prefix = 'EC-IPOMS-v' + VERSION + '/'
    output.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for path in all_files:
            archive.write(path, prefix + path.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(output) as archive:
        assert archive.testzip() is None and len(archive.namelist()) == len(all_files)
        for path in all_files:
            assert archive.read(prefix + path.relative_to(ROOT).as_posix()) == path.read_bytes()
        for line in archive.read(prefix + 'MANIFEST.sha256').decode().splitlines():
            digest, name = line.split('  ', 1)
            assert hashlib.sha256(archive.read(prefix + name)).hexdigest() == digest, name
        for row in content:
            assert hashlib.sha256(archive.read(prefix + row['path'])).hexdigest() == row['sha256']
    receipt = {'release': VERSION, 'archive': str(output), 'files': len(all_files),
        'size_bytes': output.stat().st_size, 'sha256': sha(output),
        'runtime_source_sha256': fingerprint, 'crc_ok': True,
        'exact_source_byte_match': True, 'all_manifests_verified': True,
        'focused_evidence_hashes_match': True, 'completed_at_utc': now}
    save(output.with_suffix('.receipt.json'), receipt)
    print(json.dumps(receipt, indent=2))


if __name__ == '__main__':
    main()
