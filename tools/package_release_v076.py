#!/usr/bin/env python3
"""Build the email-only v0.7.6 source release from current, hash-matched evidence."""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import zipfile

from package_release_v075 import files, runtime, sha, read, save, hashes, EXPECTED_CHANGED

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.6'
BASELINE_SHA = '1942a7f04517b6541248c74d61138a7e00ccd3fe7ca69b3e76366f7a246adeef'
QR_SHA = 'd626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--baseline', required=True, type=Path)
    args = parser.parse_args()
    output = args.output.resolve()
    assert output.suffix == '.zip' and ROOT not in output.parents
    assert sha(args.baseline) == BASELINE_SHA
    assert (ROOT / 'VERSION').read_text().strip() == '0.7.6'
    service = read('docs/qa/v0.7.6/service-results.json')
    frontend = read('docs/qa/v0.7.6/frontend-results.json')
    assert service['passed'] and service['checks_passed'] == 291 and service['checks_failed'] == 0
    assert len(service['suites']) == 17 and not service['source_changed_during_run']
    hashes(service['sources'])
    assert sha(QA / 'run-services.py') == service['runner_sha256']
    for row in service['suites']:
        assert row['pass'] and row['exit_code'] == 0
        assert sha(ROOT / row['test']) == row['test_sha256']
        assert sha(ROOT / row['log']) == row['log_sha256']
    assert frontend['suites_pass'] and frontend['frontend_checks_excluding_duplicate_php'] == 150 and frontend['failed'] == 0
    hashes(frontend['sources'])
    assert not frontend['source_changed_during_run']

    reports = {
        'email_only_service': ('tests/sms-retirement-service-v076-results.json', 13),
        'email_only_ui': ('tests/ui/email-only-v076-results.json', 15),
        'owner_http': ('tests/owner-http-v073-results.json', 10),
        'deployment_retirement': ('tests/sms-retirement-deployment-v076-results.json', 16),
        'upgrader': ('tests/upgrade-system-v076-results.json', 39),
        'fresh_compose': ('tests/fresh-compose-v076-results.json', 25),
        'remote_compose': ('tests/remote-compose-v076-results.json', 30),
        'syntax': ('docs/qa/v0.7.6/source-results.json', 9),
        'css': ('tests/ui/css-redesign-v074-results.json', 15),
        'assets': ('tests/ui/asset-versions-results.json', 3),
    }
    evidence = {}
    for label, (name, expected) in reports.items():
        report = read(name)
        assert report['passed'] == expected and report['failed'] == 0, name
        for key in ['source_sha256', 'sources']:
            if isinstance(report.get(key), dict):
                hashes(report[key])
        if 'stylesheet_hashes' in report:
            hashes(report['stylesheet_hashes'], 'public/assets/')
        if 'shell_sha256' in report:
            assert sha(ROOT / 'views/shell.php') == report['shell_sha256']
        evidence[label] = {'passed': expected, 'failed': 0, 'evidence': name, 'evidence_sha256': sha(ROOT / name),
                           'scope': report.get('scope', report.get('limitations', []))}
    assert read(reports['upgrader'][0])['modes_exercised'] == ['sh']
    assert 'Docker Compose version' in read(reports['fresh_compose'][0])['runtime']
    assert 'Docker Compose version' in read(reports['remote_compose'][0])['runtime']
    assert not (ROOT / 'tests/sms-retirement-v076-results.json').exists(), 'Remove the superseded ambiguous report'

    current = {p.relative_to(ROOT).as_posix(): sha(p) for p in files() if runtime(p.relative_to(ROOT).as_posix())}
    assert current == service['sources']
    with zipfile.ZipFile(args.baseline) as baseline:
        previous = {n.split('/', 1)[1]: hashlib.sha256(baseline.read(n)).hexdigest() for n in baseline.namelist()
                    if not n.endswith('/') and runtime(n.split('/', 1)[1])}
    changed = sorted(n for n in previous.keys() | current.keys() if previous.get(n) != current.get(n))
    assert set(changed) <= EXPECTED_CHANGED, ('Unreviewed runtime difference', set(changed) - EXPECTED_CHANGED)
    assert current.keys() == previous.keys(), 'Compatibility release must retain all previous runtime paths'
    for name in ['database/014_sms_verification.php', 'database/014_sms_verification.mysql.sql', 'app/Core/Migrator.php']:
        assert current[name] == previous[name], 'Migration history must remain byte-identical'
    assert current['config/payment-qr/eclissi-receive-money.webp'] == QR_SHA
    rows = [{'path': n, 'sha256': h, 'size_bytes': (ROOT / n).stat().st_size} for n, h in sorted(current.items())]
    fingerprint = hashlib.sha256(''.join(r['path'] + '\0' + r['sha256'] + '\n' for r in rows).encode()).hexdigest()
    now = datetime.datetime.now(datetime.timezone.utc).isoformat()
    save(QA / 'runtime-delta.json', {'release': '0.7.6', 'baseline_release': '0.7.5', 'baseline_archive_sha256': BASELINE_SHA,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(rows), 'changed_existing': changed,
        'unchanged_file_count': len(current) - len(changed), 'added': [], 'removed': [],
        'historical_migration_014_unchanged': True, 'supplied_qr_unchanged': True})
    save(QA / 'verification.json', {'release': '0.7.6', 'generated_at_utc': now, 'runtime_source_sha256': fingerprint,
        'current_acceptance_suites_pass': True, 'source_evidence_hashes_match': True,
        'service': {'passed': 291, 'failed': 0, 'suites': 17, 'evidence': 'docs/qa/v0.7.6/service-results.json'},
        'frontend': {'dom_passed': 150, 'failed': 0, 'duplicate_php_check_not_counted': 1, 'evidence': 'docs/qa/v0.7.6/frontend-results.json'},
        'focused_suites': evidence, 'runtime_delta': 'docs/qa/v0.7.6/runtime-delta.json',
        'counting_note': '13 retirement service checks are included in 291. 150 DOM checks exclude the repeated PHP inventory filter; the 15 retirement UI checks are separate. No cross-suite grand total is claimed.',
        'limitations': ['No native browser, handset or real SMTP delivery validation.',
            'No real Docker engine, image build, MySQL server, backup/restore, native macOS or Windows execution.',
            'No live café accounts, external GitHub publication or public deployment changes.',
            'No physical QR payment or printing checks. Previous versioned evidence is historical.',
            'Formal SDD/RTM artifacts are recovered baselines pending alignment; RDM terminology remains unconfirmed.']})

    old = read('RELEASE.json')
    stable = ['original_project_version', 'project', 'database_volume', 'remote_state_volume', 'network', 'initial_https_port',
        'requested_tailscale_hostname', 'activated_remote_url', 'inventory_tracking', 'attendance_included', 'pos_controls_enabled',
        'business_tax_status', 'tax_status_source', 'government_registration_verified_by_system', 'first_serving_rule', 'refill_rule',
        'multiple_owners_same_cafe', 'multi_business_or_branch_data_isolation', 'mandatory_owner_mfa', 'two_person_owner_change_approval',
        'isolated_owner_demo_port', 'isolated_owner_demo_project']
    meta = {k: old[k] for k in stable if k in old}
    meta.update(version='0.7.6', previous_release='0.7.5', date='2026-12-04', display_timezone='Asia/Manila',
        source_zip=output.name, archive_root='EC-IPOMS-v0.7.6', package_kind='complete email-only source with safe SMS retirement',
        source_manifest='source-manifest.json', runtime_source_sha256=fingerprint,
        setup_guide='SETUP_DOCKER_TAILSCALE.md', update_guide='UPDATING_v0.7.6.md',
        owner_account_guide='docs/OWNER_ACCOUNTS_v0.7.3.md', teacher_testing_guide='docs/TEACHER_TESTING_v0.7.6.md',
        submission_status='docs/SUBMISSION_STATUS_v0.7.6.md', academic_alignment='docs/SDD_RTM_ALIGNMENT_v0.7.6.md',
        verification_guide='docs/VERIFICATION_v0.7.6.md', verification='docs/qa/v0.7.6/verification.json',
        release_guide='docs/RELEASE_v0.7.6.md', sms_active=False, sms_delivery_removed=True,
        historical_migration_014_retained=True, new_schema_migrations=False,
        registration_verification='email_link', password_recovery='email_link', default_application_accounts_created=False,
        owner_identity_hard_deletion=False, existing_accounts_reset=False, current_acceptance_suites_pass=True,
        current_service_checks=291, frontend_dom_checks=165, owner_http_checks=10, upgrade_orchestration_shell_checks=39,
        css_contract_checks=15, native_browser_tested_here=False, physical_phone_tested_here=False,
        target_mysql_tested_here=False, real_docker_execution_tested_here=False, native_windows_tested_here=False,
        native_macos_tested_here=False, real_gmail_delivery_tested_here=False, live_payment_provider_tested_here=False,
        gcash_qr_asset_included=True, gcash_qr_sha256=QR_SHA, new_sdd_or_rtm_issued=False,
        github_repository_url=None, verified_deployed_url=None,
        supported_existing_installations=['0.6.3 completed ec-ipoms-fresh-063', '0.7.0 through 0.7.5 on the same saved installation'],
        metadata_note='Email-only application; retained SMS schema and compatibility paths are inert. Tests use synthetic fixtures. GitHub/deployed links and final academic document alignment remain separate submission tasks.')
    save(ROOT / 'RELEASE.json', meta)
    required = ['README.md', 'START_HERE.md', 'SETUP_DOCKER_TAILSCALE.md', 'UPDATING_v0.7.6.md',
        'docs/OWNER_ACCOUNTS_v0.7.3.md', 'docs/TEACHER_TESTING_v0.7.6.md', 'docs/SUBMISSION_STATUS_v0.7.6.md',
        'docs/SDD_RTM_ALIGNMENT_v0.7.6.md', 'docs/VERIFICATION_v0.7.6.md', 'docs/RELEASE_v0.7.6.md']
    for name in required:
        assert (ROOT / name).is_file(), name
        for link in re.findall(r'\]\(([^)]+)\)', (ROOT / name).read_text()):
            if '://' not in link and not link.startswith('#'):
                assert (ROOT / name).parent.joinpath(link.split('#', 1)[0]).exists(), ('Broken guide link', name, link)
    save(QA / 'packaging-checks.json', {'release': '0.7.6', 'generated_at_utc': now, 'checks_pass': True,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(current), 'current_evidence_source_hashes_match': True,
        'private_runtime_files_excluded': True, 'current_guide_links_valid': True, 'historical_migration_retained': True,
        'scope': 'Exact source, current evidence, migration continuity, guide links and private-file exclusions; archive bytes/CRC/manifest hashes checked after writing.'})
    content = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size} for p in files()
               if p.relative_to(ROOT).as_posix() not in {'source-manifest.json', 'MANIFEST.sha256'}]
    save(ROOT / 'source-manifest.json', {'release': '0.7.6', 'archive_root': 'EC-IPOMS-v0.7.6',
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(rows), 'runtime_files': rows,
        'content_file_count': len(content), 'content_files': content, 'scope': 'Complete release excluding the two root integrity manifests. Earlier versioned QA is historical.'})
    (ROOT / 'MANIFEST.sha256').write_text(''.join(sha(p) + '  ' + p.relative_to(ROOT).as_posix() + '\n' for p in files()
        if p.relative_to(ROOT).as_posix() != 'MANIFEST.sha256'))
    entries = files(); output.parent.mkdir(parents=True, exist_ok=True); prefix = 'EC-IPOMS-v0.7.6/'
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for p in entries:
            archive.write(p, prefix + p.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(output) as archive:
        assert archive.testzip() is None and len(archive.namelist()) == len(entries)
        for p in entries:
            assert archive.read(prefix + p.relative_to(ROOT).as_posix()) == p.read_bytes()
        for line in archive.read(prefix + 'MANIFEST.sha256').decode().splitlines():
            digest, name = line.split('  ', 1)
            assert hashlib.sha256(archive.read(prefix + name)).hexdigest() == digest
        for row in content:
            assert hashlib.sha256(archive.read(prefix + row['path'])).hexdigest() == row['sha256']
    receipt = {'release': '0.7.6', 'archive': str(output), 'files': len(entries), 'size_bytes': output.stat().st_size,
        'sha256': sha(output), 'runtime_source_sha256': fingerprint, 'crc_ok': True, 'exact_source_byte_match': True,
        'all_manifests_verified': True, 'current_evidence_source_hashes_match': True, 'supplied_qr_unchanged': True,
        'completed_at_utc': now}
    save(output.with_suffix('.receipt.json'), receipt); print(json.dumps(receipt, indent=2))


if __name__ == '__main__':
    main()
