#!/usr/bin/env python3
"""Package v0.7.5 only after current evidence and source checksums agree."""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]
QA = ROOT / 'docs/qa/v0.7.5'
BASELINE_SHA = '242fb156663e3b92f9d2ffc05b2546f1612a33ac1ef46160e9fc73cf2125d69d'
QR_SHA = 'd626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'
EXCLUDED = {'.git', 'node_modules', 'vendor', 'storage', '__pycache__', '.pytest_cache'}
EXPECTED_CHANGED = {
    '.env.example', 'VERSION', 'app/Application.php', 'app/Core/Migrator.php',
    'app/Http/Kernel.php', 'app/Security/Onboarding.php', 'app/Security/OwnerAccess.php',
    'app/Security/SemaphoreSmsProvider.php', 'app/Security/SmsProvider.php',
    'app/Security/SmsSettings.php', 'app/Security/SmsVerification.php', 'bin/console.php',
    'compose.fresh.yaml', 'compose.lan.yaml', 'compose.remote.yaml', 'composer.json',
    'config/sms.example.env', 'database/014_sms_verification.mysql.sql',
    'database/014_sms_verification.php', 'deploy/lan/entrypoint.sh',
    'deployment/privileges.example.sql', 'public/assets/app.js',
    'public/assets/auth-v064.css', 'public/assets/auth-v064.js',
    'setup-fresh.ps1', 'setup-fresh.sh', 'setup-sms.ps1', 'setup-sms.sh',
    'upgrade-system.ps1', 'upgrade-system.sh', 'views/shell.php',
}


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def read(name):
    return json.loads((ROOT / name).read_text())


def save(path, value):
    path.write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n')


def files():
    paths = []
    for p in ROOT.rglob('*'):
        rel = p.relative_to(ROOT)
        if any(part in EXCLUDED for part in rel.parts):
            continue
        if p.name in {'.env', '.DS_Store'} or p.suffix == '.pyc':
            continue
        if p.name.endswith('.env') and not p.name.endswith('.example.env'):
            continue
        assert not p.is_symlink(), 'Unexpected source symlink: ' + str(rel)
        if p.is_file():
            paths.append(p)
    return sorted(paths, key=lambda p: p.relative_to(ROOT).as_posix())


def runtime(name):
    path = Path(name)
    if path.parts[0] in {'app', 'bin', 'config', 'database', 'deploy', 'public', 'views', 'deployment'}:
        return True
    return len(path.parts) == 1 and (name in {'.dockerignore', '.env.example', 'Dockerfile', 'Dockerfile.lan', 'VERSION', 'bootstrap.php', 'composer.json', 'composer.lock'}
        or bool(re.fullmatch(r'compose.*\.yaml', name)) or bool(re.fullmatch(r'(setup|start|stop|upgrade).*\.(sh|ps1)', name)))


def hashes(values, prefix=''):
    for name, digest in values.items():
        assert sha(ROOT / (prefix + name)) == digest, 'Source changed after verification: ' + prefix + name


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--baseline', type=Path, required=True)
    args = parser.parse_args()
    output = args.output.resolve()
    assert output.suffix == '.zip' and ROOT not in output.parents
    assert (ROOT / 'VERSION').read_text().strip() == '0.7.5'
    assert sha(args.baseline) == BASELINE_SHA, 'Use the delivered v0.7.4 complete source archive'

    service = read('docs/qa/v0.7.5/service-results.json')
    frontend = read('docs/qa/v0.7.5/frontend-results.json')
    assert service['passed'] and service['checks_passed'] == 356 and service['checks_failed'] == 0
    assert len(service['suites']) == 19 and not service['source_changed_during_run']
    hashes(service['sources'])
    assert sha(QA / 'run-services.py') == service['runner_sha256']
    for row in service['suites']:
        assert row['pass'] and row['exit_code'] == 0
        assert sha(ROOT / row['test']) == row['test_sha256']
        assert sha(ROOT / row['log']) == row['log_sha256']
    assert frontend['suites_pass'] and frontend['frontend_checks_excluding_duplicate_php'] == 150 and frontend['failed'] == 0
    assert not frontend['source_changed_during_run']
    hashes(frontend['sources'])

    reports = {
        'sms_service': ('tests/sms-verification-v075-results.json', 32),
        'sms_provider': ('tests/semaphore-sms-provider-v075-results.json', 34),
        'sms_settings': ('tests/sms-settings-v075-results.json', 12),
        'sms_ui': ('tests/ui/sms-verification-v075-results.json', 38),
        'sms_http': ('tests/sms-http-v075-results.json', 8),
        'owner_http': ('tests/owner-http-v073-results.json', 10),
        'sms_deployment': ('tests/sms-deployment-v075-results.json', 17),
        'css': ('tests/ui/css-redesign-v074-results.json', 15),
        'assets': ('tests/ui/asset-versions-results.json', 3),
        'syntax': ('docs/qa/v0.7.5/source-results.json', 9),
        'upgrader': ('docs/qa/v0.7.5/upgrade-system-results.json', 32),
        'fresh_compose': ('docs/qa/v0.7.5/fresh-compose.json', 25),
        'remote_compose': ('docs/qa/v0.7.5/remote-compose.json', 30),
    }
    evidence = {}
    for label, (name, expected) in reports.items():
        report = read(name)
        assert report['failed'] == 0 and report['passed'] == expected, name
        for key in ['source_sha256', 'sources']:
            if isinstance(report.get(key), dict):
                hashes(report[key])
        if 'stylesheet_hashes' in report:
            hashes(report['stylesheet_hashes'], 'public/assets/')
        if 'shell_sha256' in report:
            assert sha(ROOT / 'views/shell.php') == report['shell_sha256']
        evidence[label] = {'passed': expected, 'failed': 0, 'evidence': name, 'evidence_sha256': sha(ROOT / name), 'scope': report.get('scope', report.get('limitations', []))}
    assert read(reports['upgrader'][0])['modes_exercised'] == ['sh']
    assert 'Docker Compose version' in read(reports['fresh_compose'][0])['runtime']
    assert 'Docker Compose version' in read(reports['remote_compose'][0])['runtime']
    assert read(reports['sms_deployment'][0])['model_mode'].startswith('official Docker Compose')

    required = ['README.md', 'START_HERE.md', 'SETUP_DOCKER_TAILSCALE.md', 'UPDATING_v0.7.5.md',
        'docs/SMS_AND_OWNER_SETUP_v0.7.5.md', 'docs/RELEASE_v0.7.5.md', 'docs/VERIFICATION_v0.7.5.md',
        'docs/OWNER_ACCOUNTS_v0.7.3.md', 'docs/OWNER_DEMO_v0.7.3.md',
        'database/014_sms_verification.php', 'database/014_sms_verification.mysql.sql',
        'config/payment-qr/eclissi-receive-money.webp', 'setup-sms.sh', 'setup-sms.ps1']
    for name in required:
        assert (ROOT / name).is_file(), name
    assert sha(ROOT / 'config/payment-qr/eclissi-receive-money.webp') == QR_SHA

    current = {p.relative_to(ROOT).as_posix(): sha(p) for p in files() if runtime(p.relative_to(ROOT).as_posix())}
    assert current == service['sources'], 'Service suite did not cover this exact runtime snapshot'
    with zipfile.ZipFile(args.baseline) as baseline:
        previous = {name.split('/', 1)[1]: hashlib.sha256(baseline.read(name)).hexdigest() for name in baseline.namelist()
                    if not name.endswith('/') and runtime(name.split('/', 1)[1])}
    changed = sorted(name for name in current.keys() | previous.keys() if current.get(name) != previous.get(name))
    assert set(changed) == EXPECTED_CHANGED, ('Unexpected runtime difference', set(changed) ^ EXPECTED_CHANGED)
    assert not previous.keys() - current.keys(), 'An existing runtime file was removed'
    runtime_rows = [{'path': name, 'sha256': digest, 'size_bytes': (ROOT / name).stat().st_size} for name, digest in sorted(current.items())]
    fingerprint = hashlib.sha256(''.join(row['path'] + '\0' + row['sha256'] + '\n' for row in runtime_rows).encode()).hexdigest()
    now = datetime.datetime.now(datetime.timezone.utc).isoformat()
    delta = {'release': '0.7.5', 'baseline_release': '0.7.4', 'baseline_archive_sha256': BASELINE_SHA,
        'runtime_source_sha256': fingerprint, 'baseline_runtime_file_count': len(previous), 'runtime_file_count': len(current),
        'changed_existing': [name for name in changed if name in previous], 'added': [name for name in changed if name not in previous],
        'unchanged_file_count': sum(current.get(name) == digest for name, digest in previous.items()),
        'removed': [], 'supplied_qr_unchanged': True}
    save(QA / 'runtime-delta.json', delta)
    verification = {'release': '0.7.5', 'generated_at_utc': now, 'runtime_source_sha256': fingerprint,
        'current_acceptance_suites_pass': True, 'source_evidence_hashes_match': True,
        'service': {'suites': 19, 'passed': 356, 'failed': 0, 'evidence': 'docs/qa/v0.7.5/service-results.json'},
        'frontend': {'dom_passed': 150, 'failed': 0, 'duplicate_php_check_not_counted': 1, 'evidence': 'docs/qa/v0.7.5/frontend-results.json'},
        'focused_suites': evidence, 'runtime_delta': 'docs/qa/v0.7.5/runtime-delta.json',
        'supplied_qr_sha256': QR_SHA, 'migration': '014_sms_verification',
        'counting_note': 'SMS service/provider/settings checks are included in the 356 service checks. The frontend runner repeats one PHP filter check; that duplicate is excluded from 150 DOM checks. No cross-suite grand total is claimed.',
        'limitations': ['No native browser, physical device or carrier delivery verification.',
            'No real SMS or email sent; provider account, sender approval, credits and delivery remain deployment checks.',
            'No running Docker engine, image build, live MySQL backup/restore or target MySQL concurrency executed.',
            'Native macOS and Windows execution were not available; shell fixtures and source checks are identified separately.',
            'No live payment, physical printing or production café account changes.',
            'Prior versioned QA and v0.7.4 document renders remain historical and are not current browser evidence.']}
    save(QA / 'verification.json', verification)

    old = read('RELEASE.json')
    stable = ['original_project_version', 'project', 'database_volume', 'remote_state_volume', 'network', 'initial_https_port',
        'requested_tailscale_hostname', 'activated_remote_url', 'inventory_tracking', 'attendance_included', 'pos_controls_enabled',
        'business_tax_status', 'tax_status_source', 'government_registration_verified_by_system', 'new_sdd_or_rtm_issued',
        'first_serving_rule', 'refill_rule', 'multiple_owners_same_cafe', 'multi_business_or_branch_data_isolation',
        'mandatory_owner_mfa', 'two_person_owner_change_approval', 'isolated_owner_demo_port', 'isolated_owner_demo_project']
    metadata = {key: old[key] for key in stable if key in old}
    metadata.update(version='0.7.5', previous_release='0.7.4', date='2026-12-04', display_timezone='Asia/Manila',
        source_zip=output.name, archive_root='EC-IPOMS-v0.7.5', package_kind='complete source with optional SMS registration and password recovery',
        setup_guide='SETUP_DOCKER_TAILSCALE.md', update_guide='UPDATING_v0.7.5.md',
        sms_owner_guide='docs/SMS_AND_OWNER_SETUP_v0.7.5.md', release_guide='docs/RELEASE_v0.7.5.md',
        verification_guide='docs/VERIFICATION_v0.7.5.md', verification='docs/qa/v0.7.5/verification.json',
        owner_account_guide='docs/OWNER_ACCOUNTS_v0.7.3.md', owner_demo_guide='docs/OWNER_DEMO_v0.7.3.md',
        source_manifest='source-manifest.json', runtime_source_sha256=fingerprint, migration='014_sms_verification',
        sms_default_enabled=False, sms_provider_adapter='Semaphore OTP', sms_live_delivery_tested_here=False,
        sms_code_expiry_seconds=300, sms_code_attempt_limit=5, sms_resend_seconds=60,
        sms_requires_previously_verified_recovery_number=True, sms_registration_same_browser_required=True,
        default_application_accounts_created=False, existing_accounts_reset=False, owner_identity_hard_deletion=False,
        current_acceptance_suites_pass=True, current_service_checks=356, frontend_dom_checks=188, owner_http_checks=10,
        sms_http_checks=8, upgrade_orchestration_shell_checks=32, css_contract_checks=15,
        native_browser_tested_here=False, physical_phone_tested_here=False, target_mysql_tested_here=False,
        real_docker_execution_tested_here=False, native_windows_tested_here=False, native_macos_tested_here=False,
        real_gmail_delivery_tested_here=False, live_payment_provider_tested_here=False,
        gcash_qr_asset_included=True, gcash_qr_sha256=QR_SHA, gcash_qr_payload_crc_verified=True,
        all_historical_suites_rerun=False,
        metadata_note='Current evidence is tied to exact source hashes. Older versioned reports and visual renders are historical. No live accounts, credentials or café data are supplied.',
        supported_existing_installations=['0.6.3 completed ec-ipoms-fresh-063', '0.7.0 on the same saved installation',
            '0.7.1 on the same saved installation', '0.7.2 on the same saved installation', '0.7.3 on the same saved installation', '0.7.4 on the same saved installation'])
    save(ROOT / 'RELEASE.json', metadata)
    for name in required:
        if name.endswith('.md'):
            for link in re.findall(r'\]\(([^)]+)\)', (ROOT / name).read_text()):
                if '://' not in link and not link.startswith('#'):
                    assert (ROOT / name).parent.joinpath(link.split('#', 1)[0]).exists(), ('Broken guide link', name, link)
    save(QA / 'packaging-checks.json', {'release': '0.7.5', 'generated_at_utc': now, 'checks_pass': True,
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(current), 'current_evidence_source_hashes_match': True,
        'private_runtime_files_excluded': True, 'required_deliverables_present': required,
        'relative_current_guide_links_valid': True, 'supplied_qr_unchanged': True,
        'scope': 'Exact source, current evidence, guide links and private-file exclusions checked before packaging. Archive CRC, manifest hashes and source bytes are checked after writing.'})
    content = [{'path': p.relative_to(ROOT).as_posix(), 'sha256': sha(p), 'size_bytes': p.stat().st_size}
               for p in files() if p.relative_to(ROOT).as_posix() not in {'source-manifest.json', 'MANIFEST.sha256'}]
    save(ROOT / 'source-manifest.json', {'release': '0.7.5', 'archive_root': 'EC-IPOMS-v0.7.5',
        'runtime_source_sha256': fingerprint, 'runtime_file_count': len(runtime_rows), 'runtime_files': runtime_rows,
        'content_file_count': len(content), 'content_files': content,
        'scope': 'All release content except the two root integrity manifests. Prior versioned evidence is historical.'})
    (ROOT / 'MANIFEST.sha256').write_text(''.join(sha(p) + '  ' + p.relative_to(ROOT).as_posix() + '\n'
        for p in files() if p.relative_to(ROOT).as_posix() != 'MANIFEST.sha256'))
    output.parent.mkdir(parents=True, exist_ok=True)
    entries = files()
    prefix = 'EC-IPOMS-v0.7.5/'
    with zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for p in entries:
            archive.write(p, prefix + p.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(output) as archive:
        assert archive.testzip() is None and len(archive.namelist()) == len(entries)
        for p in entries:
            assert archive.read(prefix + p.relative_to(ROOT).as_posix()) == p.read_bytes()
        for line in archive.read(prefix + 'MANIFEST.sha256').decode().splitlines():
            digest, name = line.split('  ', 1)
            assert hashlib.sha256(archive.read(prefix + name)).hexdigest() == digest, name
        for row in content:
            assert hashlib.sha256(archive.read(prefix + row['path'])).hexdigest() == row['sha256']
    receipt = {'release': '0.7.5', 'archive': str(output), 'files': len(entries), 'size_bytes': output.stat().st_size,
        'sha256': sha(output), 'runtime_source_sha256': fingerprint, 'crc_ok': True, 'exact_source_byte_match': True,
        'all_manifests_verified': True, 'current_evidence_source_hashes_match': True, 'supplied_qr_unchanged': True,
        'completed_at_utc': now}
    save(output.with_suffix('.receipt.json'), receipt)
    print(json.dumps(receipt, indent=2))


if __name__ == '__main__':
    main()
