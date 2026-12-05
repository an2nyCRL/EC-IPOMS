#!/usr/bin/env python3
"""Build v0.7.8 only from source matching the completed integration evidence.

Writes a clean source archive, source checksums and an archive receipt.
Does not deploy the application, contact GitHub or certify native devices.
"""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import zipfile
from package_release_v074 import files, runtime, sha

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.8'
VERSION = '0.7.8'
SDD = 'docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx'
SDD_SHA = '61427cec77f19e91a6b4617a93f86fc89b8c128ca0d1ea62dcf562ef137e56d6'
QR = 'config/payment-qr/eclissi-receive-money.webp'
QR_SHA = 'd626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'


def read(path):
    return json.loads((ROOT / path).read_text())


def save(path, data):
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    output = parser.parse_args().output.resolve()
    assert output.suffix == '.zip' and ROOT not in output.parents
    assert (ROOT / 'VERSION').read_text().strip() == VERSION
    evidence = read('docs/qa/v0.7.8/integration/summary-all.json')
    assert evidence['pass'] and not evidence['source_changed_during_run']
    for mapping in ['runtime_source_sha256', 'test_source_sha256']:
        for name, digest in evidence[mapping].items():
            assert sha(ROOT / name) == digest, ('Changed since integration checks', name)
    for row in evidence['checks']:
        assert row['pass'] and row['exit_code'] == 0 and row['failed'] == 0
        assert (ROOT / row['log']).is_file()
        for artifact in row['artifacts']:
            assert (ROOT / artifact).is_file()
    current_php = json.loads((ROOT / 'composer.json').read_text())['scripts']['test']
    assert len([row for row in evidence['checks'] if row['category'] == 'php']) == len(current_php)
    assert evidence['totals']['php']['suites'] >= 20
    assert evidence['totals']['maintained-dom']['suites'] == 9
    assert evidence['totals']['new-dom']['suites'] >= 6
    for category in ['css', 'assets', 'control-inventory', 'syntax']:
        assert evidence['totals'][category]['suites'] == 1
    assert sha(ROOT / SDD) == SDD_SHA
    assert sha(ROOT / QR) == QR_SHA
    for name in ['.env', 'storage', 'vendor', '.git']:
        assert not (ROOT / name).exists() and not (ROOT / name).is_symlink(), name
    required = ['README.md', 'START_HERE.md', 'UPDATING_v0.7.8.md',
                'docs/GITHUB_UPLOAD_v0.7.8.md', 'docs/OWNER_ACCOUNTS_v0.7.8.md',
                'docs/OWNER_DEMO_v0.7.8.md', 'docs/RELEASE_v0.7.8.md',
                'docs/AUDIT_v0.7.8.md', 'docs/VERIFICATION_v0.7.8.md',
                'docs/SDD_CHANGE_NOTE_v0.7.8.md', 'docs/qa/v0.7.8/live-review.json',
                'SETUP_DOCKER_TAILSCALE.md', SDD, QR]
    for name in required:
        assert (ROOT / name).is_file(), name
        if name.endswith('.md'):
            for link in re.findall(r'\]\(([^)]+)\)', (ROOT / name).read_text()):
                if '://' in link or link.startswith('#'):
                    continue
                assert ((ROOT / name).parent / link.split('#', 1)[0]).exists(), ('Broken guide link', name, link)
    runtime_rows = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p),
                     'size_bytes': p.stat().st_size} for p in files() if runtime(p)]
    mapping = {row['path']: row['sha256'] for row in runtime_rows}
    assert mapping == evidence['runtime_source_sha256']
    fingerprint = hashlib.sha256(''.join(row['path'] + '\0' + row['sha256'] + '\n' for row in runtime_rows).encode()).hexdigest()
    baseline = read('docs/qa/v0.7.8/runtime-baseline-v077.json')
    old = {row['path']: row['sha256'] for row in baseline['runtime_files']}
    added = sorted(mapping.keys() - old.keys())
    removed = sorted(old.keys() - mapping.keys())
    changed = sorted(name for name in mapping.keys() & old.keys() if mapping[name] != old[name])
    unchanged = sorted(name for name in mapping.keys() & old.keys() if mapping[name] == old[name])
    migrations = [name for name in old if name.startswith('database/') and name.endswith(('.php', '.sql'))]
    assert all(mapping.get(name) == old[name] for name in migrations)
    assert not any(name.startswith('database/') and name.endswith(('.php', '.sql')) for name in added)
    now = datetime.datetime.now(datetime.timezone.utc).isoformat()
    delta = {'release': VERSION, 'baseline_release': '0.7.7', 'generated_at_utc': now,
             'runtime_source_sha256': fingerprint, 'runtime_file_count': len(runtime_rows),
             'changed_file_count': len(changed), 'added_file_count': len(added),
             'removed_file_count': len(removed), 'unchanged_file_count': len(unchanged),
             'changed': changed, 'added': added, 'removed': removed,
             'schema_migrations_unchanged': True, 'qr_unchanged': True, 'sdd_unchanged': True}
    save(QA / 'runtime-delta.json', delta)
    controls = next(row for row in evidence['checks'] if row['category'] == 'control-inventory')
    live = read('docs/qa/v0.7.8/live-review.json')
    verification = {'release': VERSION, 'generated_at_utc': now,
        'runtime_source_sha256': fingerprint, 'current_acceptance_suites_pass': True,
        'automated_totals': evidence['totals'],
        'counting_note': evidence['duplicate_count_note'],
        'controls': {key: controls[key] for key in ['screen_count', 'unique_role_view_count',
                     'button_instances', 'field_instances', 'enumeration_instances', 'executed_interaction_count']},
        'live_review': {'url': live['url'], 'observed_frontend_release': live['observed_frontend_release'],
                        'authenticated_role': live['authenticated_role'], 'live_business_records_modified': False,
                        'v078_deployed_by_this_review': False},
        'schema_migrations_added': False, 'supplied_qr_sha256': QR_SHA, 'preserved_sdd_sha256': SDD_SHA,
        'limitations': ['Native browser observations concern the deployed older frontend, not staged v0.7.8.',
                        'Staged UI tests use jsdom/CSS contracts; native phone/tablet geometry and assistive technology were not certified.',
                        'Service tests use isolated SQLite; MySQL concurrency and the hosting Mac update require host verification.',
                        'No live financial/stock/account mutations, real email delivery, QR payment settlement, physical printing or GitHub push were performed.']}
    save(QA / 'verification.json', verification)
    save(ROOT / 'RELEASE.json', {'release': VERSION, 'runtime_source_sha256': fingerprint,
        'purpose': 'Account password requirement and fresh interface/operations audit corrections',
        'new_password_length': {'minimum': 6, 'maximum': 15}, 'existing_long_passwords_retained': True,
        'current_acceptance_suites_pass': True, 'deployed_by_this_review': False,
        'schema_migrations_added': False, 'sdd': SDD, 'sdd_reformatted': False,
        'verification': 'docs/qa/v0.7.8/verification.json', 'generated_at_utc': now})
    save(QA / 'packaging-checks.json', {'release': VERSION, 'generated_at_utc': now,
        'checks_pass': True, 'runtime_source_sha256': fingerprint,
        'required_deliverables_present': required, 'current_guide_links_valid': True,
        'source_matches_executed_integration': True, 'private_runtime_paths_excluded': True,
        'scope': 'Archive integrity follows below; deployment and real-device behavior are not asserted.'})
    content = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
               for p in files() if p.relative_to(ROOT).as_posix() not in ['source-manifest.json', 'MANIFEST.sha256']]
    save(ROOT / 'source-manifest.json', {'release': VERSION, 'archive_root': 'EC-IPOMS-v' + VERSION,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(runtime_rows), 'runtime_files': runtime_rows,
        'content_file_count': len(content), 'content_files': content,
        'scope': 'Complete source; historical versioned evidence retains its original scope.'})
    (ROOT / 'MANIFEST.sha256').write_text(''.join(sha(p) + '  ' + p.relative_to(ROOT).as_posix() + '\n'
        for p in files() if p.relative_to(ROOT).as_posix() != 'MANIFEST.sha256'))
    all_files = files()
    prefix = 'EC-IPOMS-v' + VERSION + '/'
    output.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for path in all_files:
            archive.write(path, prefix + path.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(output) as archive:
        assert archive.testzip() is None
        assert len(archive.namelist()) == len(all_files)
        for path in all_files:
            assert archive.read(prefix + path.relative_to(ROOT).as_posix()) == path.read_bytes()
        for line in archive.read(prefix + 'MANIFEST.sha256').decode().splitlines():
            digest, name = line.split('  ', 1)
            assert hashlib.sha256(archive.read(prefix + name)).hexdigest() == digest, name
        for row in content:
            assert hashlib.sha256(archive.read(prefix + row['path'])).hexdigest() == row['sha256']
    receipt = {'release': VERSION, 'archive': str(output), 'files': len(all_files),
        'size_bytes': output.stat().st_size, 'sha256': sha(output), 'runtime_source_sha256': fingerprint,
        'crc_ok': True, 'exact_source_byte_match': True, 'all_manifests_verified': True,
        'current_evidence_hashes_match': True, 'supplied_qr_and_corrected_sdd_unchanged': True,
        'completed_at_utc': now}
    save(output.with_suffix('.receipt.json'), receipt)
    print(json.dumps(receipt, indent=2))


if __name__ == '__main__':
    main()
