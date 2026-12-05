#!/usr/bin/env python3
"""Package v0.7.7 after checking current UI evidence and preserved backend bytes.

This does not deploy the app, contact GitHub, or claim native-browser acceptance.
Run from any directory with --output pointing outside the source tree.
"""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import subprocess
import sys
import zipfile

from package_release_v074 import files, runtime, sha

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.7'
VERSION = '0.7.7'
SDD = 'docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx'
SDD_SHA = '61427cec77f19e91a6b4617a93f86fc89b8c128ca0d1ea62dcf562ef137e56d6'
QR_SHA = 'd626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'


def read(name):
    return json.loads((ROOT / name).read_text())


def save(path, data):
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n')


def assert_hashes(mapping, prefix=''):
    for name, digest in mapping.items():
        assert sha(ROOT / prefix / name) == digest, ('Source changed after checks', prefix, name)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, type=Path)
    output = parser.parse_args().output.resolve()
    assert output.suffix == '.zip' and ROOT not in output.parents
    assert (ROOT / 'VERSION').read_text().strip() == VERSION
    subprocess.run([sys.executable, str(ROOT / 'tools/check_presentation_delta_v077.py'), '--verify-recorded'], check=True, cwd=ROOT)

    frontend = read('docs/qa/v0.7.7/frontend-results.json')
    css = read('docs/qa/v0.7.7/css-contract-results.json')
    email = read('docs/qa/v0.7.7/email-only-results.json')
    controls = read('docs/qa/v0.7.7/control-inventory-results.json')
    assets = read('docs/qa/v0.7.7/asset-versions-results.json')
    syntax = read('docs/qa/v0.7.7/source-results.json')
    delta = read('docs/qa/v0.7.7/runtime-delta.json')
    snapshots = read('docs/qa/v0.7.7/snapshots/manifest.json')
    previews = read('docs/qa/v0.7.7/static-visuals/manifest.json')
    browser = read('docs/qa/v0.7.7/browser-layout/manifest.json')
    assert frontend['suites_pass'] and frontend['frontend_checks_excluding_duplicate_php'] == 150
    assert not frontend['source_changed_during_run']
    assert css['passed'] == 15 and css['failed'] == 0
    assert email['passed'] == 14 and email['failed'] == 0
    assert assets['passed'] == 3 and assets['failed'] == 0
    assert syntax['passed'] == 9 and syntax['failed'] == 0
    assert controls['screen_count'] == 104
    assert controls['error_count'] == controls['review_count'] == controls['failure_count'] == 0
    assert not controls['source_changed_during_execution']
    assert delta['checks_pass'] and delta['runtime_file_count'] == 201 and delta['changed_file_count'] == 14
    assert snapshots['snapshot_count'] == 37 and not snapshots['source_changed_during_capture']
    assert len(previews['renders']) == 111 and not previews['blocked_resources']
    assert browser['status'] == 'NOT_RUN', 'Revise the release evidence if native browser execution becomes available.'
    assert_hashes(frontend['sources'])
    assert_hashes(email['source_sha256'])
    assert_hashes(css['stylesheet_hashes'], 'public/assets')
    assert_hashes(controls['source_hashes_after'], 'public/assets')
    assert_hashes(snapshots['source_sha256'], 'public/assets')
    assert_hashes(previews['source_sha256'], 'public/assets')
    assert sha(ROOT / 'views/shell.php') == assets['shell_sha256']
    assert sha(QA / 'snapshots/manifest.json') == previews['snapshot_manifest_sha256']
    for row in snapshots['snapshots']:
        assert sha(QA / 'snapshots' / row['file']) == row['sha256']
    for row in previews['renders']:
        assert sha(QA / 'static-visuals' / row['pdf']) == row['pdf_sha256']
        assert sha(QA / 'snapshots' / (row['name'] + '.html')) == row['snapshot_sha256']
        assert (QA / 'static-visuals' / row['png_first_page']).is_file()
    assert sha(ROOT / SDD) == SDD_SHA
    assert sha(ROOT / 'config/payment-qr/eclissi-receive-money.webp') == QR_SHA
    for name in ['.env', 'storage', 'vendor', '.git']:
        assert not (ROOT / name).exists() and not (ROOT / name).is_symlink(), ('Unexpected private/runtime path', name)

    required = ['README.md', 'START_HERE.md', 'SETUP_DOCKER_TAILSCALE.md', 'UPDATING_v0.7.7.md',
                'docs/GITHUB_UPLOAD_v0.7.7.md', 'docs/OWNER_ACCOUNTS_v0.7.7.md', 'docs/OWNER_DEMO_v0.7.7.md',
                'docs/RELEASE_v0.7.7.md', 'docs/VERIFICATION_v0.7.7.md', 'docs/qa/v0.7.7/README.md',
                SDD, 'composer.lock']
    for name in required:
        path = ROOT / name
        assert path.is_file(), ('Missing deliverable', name)
        if path.suffix != '.md':
            continue
        for link in re.findall(r'\]\(([^)]+)\)', path.read_text()):
            if '://' in link or link.startswith('#'):
                continue
            assert path.parent.joinpath(link.split('#', 1)[0]).exists(), ('Broken local guide link', name, link)
    for name in ['UPDATING_v0.7.7.md', 'docs/GITHUB_UPLOAD_v0.7.7.md', 'docs/OWNER_DEMO_v0.7.7.md']:
        for block in re.findall(r'```sh\n(.*?)\n```', (ROOT / name).read_text(), re.S):
            subprocess.run(['sh', '-n'], input=block, text=True, check=True)

    rows = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
            for p in files() if runtime(p)]
    fingerprint = hashlib.sha256(''.join(x['path'] + '\0' + x['sha256'] + '\n' for x in rows).encode()).hexdigest()
    assert fingerprint == delta['runtime_source_sha256']
    now = datetime.datetime.now(datetime.timezone.utc).isoformat()
    verification = {
        'release': VERSION, 'generated_at_utc': now, 'runtime_source_sha256': fingerprint,
        'current_ui_checks_pass': True,
        'scope': 'Actual-module DOM checks with synthetic HTTP, CSS parsing/cascade contracts, source syntax, byte-preservation checks, and static document previews. No native browser or live deployment acceptance.',
        'frontend': {'dom_checks': 150, 'runner_checks': 151, 'failed': 0, 'report': 'frontend-results.json'},
        'email_only': {'checks': 14, 'failed': 0, 'report': 'email-only-results.json'},
        'css': {'stylesheets': 6, 'checks': 15, 'failed': 0, 'report': 'css-contract-results.json'},
        'asset_versions': {'checks': 3, 'failed': 0, 'report': 'asset-versions-results.json'},
        'source': {'checks': 9, 'php_files': syntax['php_files'], 'failed': 0, 'report': 'source-results.json'},
        'control_inventory': {k: controls[k] for k in ['screen_count', 'button_instances', 'field_instances', 'enumeration_instances', 'executed_interaction_count', 'error_count', 'review_count', 'failure_count']},
        'static_previews': {'states': 37, 'widths': [1440, 900, 390], 'renders': 111,
                            'renderer': previews['renderer'], 'native_browser_equivalent': False,
                            'report': 'static-visuals/manifest.json'},
        'native_browser': {'status': 'NOT_RUN', 'report': 'browser-layout/manifest.json'},
        'runtime_preservation': {'files': 201, 'changed': 14, 'identical': 187, 'report': 'runtime-delta.json'},
        'backend_and_migrations_byte_identical_to_v076': True,
        'supplied_qr_sha256': QR_SHA, 'corrected_sdd_sha256': SDD_SHA,
        'historical_service_evidence': '../v0.7.6/service-results.json',
        'historical_service_suites_rerun_for_v077': False,
        'counting_note': 'The maintained runner includes one repeated PHP filter case, excluded from 150 DOM checks. Control inventory overlaps other scenarios. No combined grand total is asserted. The v076-specific restoration-to-v074 hash gate is obsolete for this redesign; its observed mismatch is recorded separately and the 14 unchanged behavior tests pass in the v077 runner.',
        'limitations': ['No native browser, physical phone/tablet, browser autofill or assistive-technology verification.',
                       'Document previews approximate layout; warnings and known differences are retained in the QA guide.',
                       'No live SMTP inbox, receiving payment, physical printer, Docker engine, MySQL server, backup restore, macOS or Windows execution.',
                       'The existing café installation and GitHub repository were not accessed or changed.']}
    save(QA / 'verification.json', verification)

    old = read('RELEASE.json')
    stable = ['original_project_version', 'project', 'database_volume', 'remote_state_volume', 'network',
              'initial_https_port', 'requested_tailscale_hostname', 'activated_remote_url', 'inventory_tracking',
              'attendance_included', 'pos_controls_enabled', 'business_tax_status', 'tax_status_source',
              'government_registration_verified_by_system', 'first_serving_rule', 'refill_rule',
              'multiple_owners_same_cafe', 'multi_business_or_branch_data_isolation', 'mandatory_owner_mfa',
              'two_person_owner_change_approval', 'isolated_owner_demo_port', 'isolated_owner_demo_project',
              'github_repository_url', 'verified_deployed_url']
    meta = {k: old[k] for k in stable if k in old}
    meta.update({k: v for k, v in old.items() if k.startswith('academic_sdd')})
    meta.update(version=VERSION, previous_release='0.7.6', date='2026-12-05', display_timezone='Asia/Manila',
                source_zip=output.name, archive_root='EC-IPOMS-v0.7.7',
                package_kind='complete source with revised staff and operational layouts',
                source_manifest='source-manifest.json', runtime_source_sha256=fingerprint,
                setup_guide='SETUP_DOCKER_TAILSCALE.md', update_guide='UPDATING_v0.7.7.md',
                owner_account_guide='docs/OWNER_ACCOUNTS_v0.7.7.md', owner_demo_guide='docs/OWNER_DEMO_v0.7.7.md',
                manual_github_guide='docs/GITHUB_UPLOAD_v0.7.7.md',
                teacher_testing_guide='docs/TEACHER_TESTING_v0.7.6.md',
                submission_status='docs/SUBMISSION_STATUS_v0.7.6.md', academic_alignment='docs/SDD_RTM_ALIGNMENT_v0.7.6.md',
                verification_guide='docs/VERIFICATION_v0.7.7.md', verification='docs/qa/v0.7.7/verification.json',
                release_guide='docs/RELEASE_v0.7.7.md',
                sms_active=False, sms_delivery_removed=True, historical_migration_014_retained=True,
                new_schema_migrations=False, registration_verification='email_link', password_recovery='email_link',
                default_application_accounts_created=False, owner_identity_hard_deletion=False, existing_accounts_reset=False,
                current_ui_checks_pass=True, frontend_dom_checks=164, css_contract_checks=15,
                control_review_states=104, offline_design_renders=111,
                backend_service_checks_rerun=False, historical_service_verification='docs/qa/v0.7.6/service-results.json',
                native_browser_tested_here=False, physical_phone_tested_here=False,
                target_mysql_tested_here=False, real_docker_execution_tested_here=False,
                native_windows_tested_here=False, native_macos_tested_here=False,
                real_gmail_delivery_tested_here=False, live_payment_provider_tested_here=False,
                gcash_qr_asset_included=True, gcash_qr_sha256=QR_SHA,
                academic_sdd=SDD, academic_sdd_sha256=SDD_SHA, new_sdd_or_rtm_issued=False,
                new_sdd_issued=False, new_external_rtm_issued=False, corrected_sdd_preserved_unchanged=True,
                github_upload_performed_by_this_handoff=False,
                supported_existing_installations=['0.6.3 completed ec-ipoms-fresh-063', '0.7.0 through 0.7.6 on the same saved installation'],
                metadata_note='Presentation maintenance release. Current UI evidence is separate from historical service/deployment evidence. The corrected v076 SDD is preserved; no live update, native-browser acceptance or remote publication is claimed.')
    save(ROOT / 'RELEASE.json', meta)
    save(QA / 'packaging-checks.json', {'release': VERSION, 'generated_at_utc': now, 'checks_pass': True,
            'runtime_source_sha256': fingerprint, 'current_evidence_hashes_match': True,
            'backend_and_migrations_preserved': True, 'supplied_qr_preserved': True, 'corrected_sdd_preserved': True,
            'private_runtime_paths_excluded': True, 'current_guide_links_valid': True, 'guide_shell_syntax_valid': True})
    content = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
               for p in files() if p.relative_to(ROOT).as_posix() not in {'source-manifest.json', 'MANIFEST.sha256'}]
    save(ROOT / 'source-manifest.json', {'release': VERSION, 'archive_root': 'EC-IPOMS-v0.7.7',
            'runtime_source_sha256': fingerprint, 'runtime_file_count': len(rows), 'runtime_files': rows,
            'content_file_count': len(content), 'content_files': content,
            'scope': 'Complete release excluding the two root integrity manifests. Earlier versioned evidence is historical.'})
    (ROOT / 'MANIFEST.sha256').write_text(''.join(sha(p) + '  ' + p.relative_to(ROOT).as_posix() + '\n'
            for p in files() if p.relative_to(ROOT).as_posix() != 'MANIFEST.sha256'))
    entries = files()
    prefix = 'EC-IPOMS-v0.7.7/'
    output.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for path in entries:
            archive.write(path, prefix + path.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(output) as archive:
        assert archive.testzip() is None and len(archive.namelist()) == len(entries)
        for path in entries:
            assert archive.read(prefix + path.relative_to(ROOT).as_posix()) == path.read_bytes()
        for line in archive.read(prefix + 'MANIFEST.sha256').decode().splitlines():
            digest, name = line.split('  ', 1)
            assert hashlib.sha256(archive.read(prefix + name)).hexdigest() == digest
        for row in content:
            assert hashlib.sha256(archive.read(prefix + row['path'])).hexdigest() == row['sha256']
    receipt = {'release': VERSION, 'archive': str(output), 'files': len(entries),
               'size_bytes': output.stat().st_size, 'sha256': sha(output),
               'runtime_source_sha256': fingerprint, 'crc_ok': True, 'exact_source_byte_match': True,
               'all_manifests_verified': True, 'current_evidence_hashes_match': True,
               'supplied_qr_and_corrected_sdd_unchanged': True, 'completed_at_utc': now}
    save(output.with_suffix('.receipt.json'), receipt)
    print(json.dumps(receipt, indent=2))


if __name__ == '__main__':
    main()
