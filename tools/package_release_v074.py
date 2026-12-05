#!/usr/bin/env python3
"""Build the v0.7.4 complete source ZIP only from hash-matched current evidence."""
from pathlib import Path
import argparse,datetime,hashlib,json,re,zipfile

ROOT=Path(__file__).resolve().parents[1]
QA=ROOT/'docs/qa/v0.7.4'
EXCLUDED={'.git','node_modules','vendor','storage','__pycache__','.pytest_cache'}

def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()
def read(name): return json.loads((ROOT/name).read_text())
def save(path,data): path.write_text(json.dumps(data,indent=2,ensure_ascii=False)+'\n')
def files():
    result=[]
    for path in ROOT.rglob('*'):
        rel=path.relative_to(ROOT)
        if any(part in EXCLUDED for part in rel.parts): continue
        if path.name in {'.env','.DS_Store'} or path.suffix=='.pyc': continue
        if path.name.endswith('.env') and not path.name.endswith('.example.env'): continue
        if path.is_symlink(): raise RuntimeError('Unexpected source symlink: '+str(rel))
        if path.is_file(): result.append(path)
    return sorted(result,key=lambda p:p.relative_to(ROOT).as_posix())
def runtime(path):
    rel=path.relative_to(ROOT);name=rel.as_posix()
    if rel.parts[0] in {'app','bin','config','database','deploy','public','views','deployment'}: return True
    return len(rel.parts)==1 and (name in {'.dockerignore','.env.example','Dockerfile','Dockerfile.lan','VERSION','bootstrap.php','composer.json','composer.lock'} or bool(re.fullmatch(r'compose.*\.yaml',name)) or bool(re.fullmatch(r'(setup|start|stop|upgrade).*\.(sh|ps1)',name)))
def hashes(entries,prefix=''):
    for name,digest in entries.items():
        assert sha(ROOT/prefix/name)==digest,('Source changed after verification',prefix+name)

def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('--output',type=Path,required=True);args=parser.parse_args()
    out=args.output.resolve();prefix='EC-IPOMS-v0.7.4/'
    assert out.suffix=='.zip'
    assert ROOT not in out.parents,'Write the archive outside its source tree'
    assert (ROOT/'VERSION').read_text().strip()=='0.7.4'
    frontend=read('docs/qa/v0.7.4/frontend-results.json')
    css=read('tests/ui/css-redesign-v074-results.json')
    controls=read('tests/control-inventory-v072-results.json')
    delta=read('docs/qa/v0.7.4/presentation-delta.json')
    receipt=read('docs/qa/v0.7.4/receipt-html-results.json')
    syntax=read('docs/qa/v0.7.4/source-results.json')
    assets=read('tests/ui/asset-versions-results.json')
    snapshots=read('docs/qa/v0.7.4/design-snapshots/manifest.json')
    previews=read('docs/qa/v0.7.4/static-visuals/manifest.json')
    assert frontend['suites_pass'] and frontend['frontend_checks_excluding_duplicate_php']==150
    assert css['failed']==0 and css['passed']>=16
    assert controls['error_count']==controls['review_count']==controls['failure_count']==0 and controls['screen_count']==104
    assert not controls['source_changed_during_execution']
    assert delta['checks_pass'] and delta['runtime_file_count']==192 and delta['changed_file_count']==13 and delta['unchanged_file_count']==179
    assert receipt['failed']==0 and receipt['passed']==13
    assert syntax['failed']==0 and assets['failed']==0
    hashes(frontend['sources']);hashes(css['stylesheet_hashes'],'public/assets/')
    hashes(controls['source_hashes_after'],'public/assets/');hashes(receipt['source_sha256'])
    assert sha(ROOT/'views/shell.php')==assets['shell_sha256']
    hashes(snapshots['source_sha256'],'public/assets/');hashes(previews['source_sha256'],'public/assets/')
    assert not snapshots['source_changed_during_capture'] and snapshots['snapshot_count']==12
    assert len(previews['renders'])==24 and not previews['blocked_resources']
    assert sha(QA/'design-snapshots/manifest.json')==previews['snapshot_manifest_sha256']
    for row in snapshots['snapshots']:
        assert sha(QA/'design-snapshots'/row['file'])==row['sha256']
    for row in previews['renders']:
        assert sha(QA/'static-visuals'/row['pdf'])==row['pdf_sha256']
        assert sha(QA/'design-snapshots'/(row['name']+'.html'))==row['snapshot_sha256']
        assert (QA/'static-visuals'/row['png_first_page']).is_file()
    required=['README.md','START_HERE.md','SETUP_DOCKER_TAILSCALE.md','UPDATING_v0.7.4.md','docs/RELEASE_v0.7.4.md','docs/VERIFICATION_v0.7.4.md','docs/OWNER_ACCOUNTS_v0.7.3.md','docs/OWNER_DEMO_v0.7.3.md','config/payment-qr/eclissi-receive-money.webp','public/assets/flavor-picker-v072.js','database/013_owner_access.php','database/013_owner_access.mysql.sql','tools/check_presentation_delta_v074.py','tests/ui/css-redesign-v074.cjs','tests/ui/design-snapshots-v074.cjs','tests/ui/render-design-v074.py']
    for name in required: assert (ROOT/name).is_file(),name
    runtime_files=[p for p in files() if runtime(p)]
    rows=[{'path':p.relative_to(ROOT).as_posix(),'sha256':sha(p),'size_bytes':p.stat().st_size} for p in runtime_files]
    fingerprint=hashlib.sha256(''.join(x['path']+'\0'+x['sha256']+'\n' for x in rows).encode()).hexdigest()
    assert fingerprint==delta['runtime_source_sha256'],'Refresh the presentation delta after source changes'
    qr_sha=sha(ROOT/'config/payment-qr/eclissi-receive-money.webp')
    assert qr_sha=='d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f'
    now=datetime.datetime.now(datetime.timezone.utc).isoformat()
    evidence={
      'release':'0.7.4','generated_at_utc':now,'runtime_source_sha256':fingerprint,'current_acceptance_suites_pass':True,
      'scope':'Current presentation source/CSSOM/actual-module DOM checks and offline document inspection. No native browser, device, live database, deployment, SMTP, payment provider or physical printing claim.',
      'frontend':{'dom_passed':150,'runner_checks_reported':frontend['checks_reported'],'failed':0,'suites':len(frontend['suites']),'evidence':'frontend-results.json'},
      'css':{'passed':css['passed'],'failed':0,'rules':css['source_rules'],'declarations':css['source_declarations'],'evidence':'../../../tests/ui/css-redesign-v074-results.json'},
      'controls':{k:controls[k] for k in ['screen_count','unique_role_view_count','button_instances','field_instances','enumeration_instances','executed_interaction_count','error_count','review_count','failure_count','limitations']},
      'syntax':{'passed':syntax['passed'],'failed':0,'php_files':syntax['php_files'],'evidence':'source-results.json'},
      'asset_versions':{'passed':assets['passed'],'failed':0,'all_six_stylesheets_verified_in_css_suite':True},
      'receipt_html':{'passed':13,'failed':0,'actual_pdf_rendered':False,'evidence':'receipt-html-results.json'},
      'runtime_preservation':{'runtime_files':192,'byte_identical':179,'permitted_presentation_changes':13,'evidence':'presentation-delta.json'},
      'offline_previews':{'snapshots':12,'renders':24,'renderer':previews['renderer'],'external_resource_attempts':0,'browser_equivalence':False,'evidence':'static-visuals/manifest.json'},
      'supplied_qr_sha256':qr_sha,'schema_migrations_added_since_v073':False,
      'limitations':['Native browser geometry, focus/scroll/touch and device appearance remain unverified.','Offline document previews have recorded flex/grid, SVG, placeholder, dialog and print differences.','The actual Dompdf dependency was not installed here; only receipt HTML and unchanged PDF geometry are verified.','Production account, database, payment, SMTP and deployment operations were not executed.'],
      'historical_evidence':'../v0.7.3/verification.json'
    }
    save(QA/'verification.json',evidence)
    meta=read('RELEASE.json');meta['runtime_source_sha256']=fingerprint;meta['current_acceptance_suites_pass']=True;meta['css_contract_checks']=css['passed'];meta['control_review_states']=controls['screen_count'];meta['offline_design_renders']=24;save(ROOT/'RELEASE.json',meta)
    for name in required[:8]:
        p=ROOT/name
        for link in re.findall(r'\]\(([^)]+)\)',p.read_text()):
            if '://' in link or link.startswith('#'): continue
            assert (p.parent/link.split('#',1)[0]).exists(),('Broken document link',name,link)
    save(QA/'packaging-checks.json',{'release':'0.7.4','generated_at_utc':now,'checks_pass':True,'runtime_source_sha256':fingerprint,'runtime_file_count':len(rows),'current_evidence_source_hashes_match':True,'required_deliverables_present':required,'relative_current_guide_links_valid':True,'private_runtime_files_excluded':True,'scope':'Current acceptance evidence and exact source hashes checked before archive creation. Archive CRC and all checksums are verified immediately after writing.'})
    content=[{'path':p.relative_to(ROOT).as_posix(),'sha256':sha(p),'size_bytes':p.stat().st_size} for p in files() if p.name not in {'source-manifest.json','MANIFEST.sha256'} or len(p.relative_to(ROOT).parts)!=1]
    save(ROOT/'source-manifest.json',{'release':'0.7.4','archive_root':'EC-IPOMS-v0.7.4','runtime_source_sha256':fingerprint,'runtime_file_count':len(rows),'runtime_files':rows,'content_file_count':len(content),'content_files':content,'scope':'Complete release content excluding the two root integrity manifests. Earlier versioned evidence is historical.'})
    (ROOT/'MANIFEST.sha256').write_text(''.join(sha(p)+'  '+p.relative_to(ROOT).as_posix()+'\n' for p in files() if p.relative_to(ROOT).as_posix()!='MANIFEST.sha256'))
    all_files=files();out.parent.mkdir(parents=True,exist_ok=True)
    with zipfile.ZipFile(out,'w',compression=zipfile.ZIP_DEFLATED,compresslevel=9) as archive:
        for p in all_files: archive.write(p,prefix+p.relative_to(ROOT).as_posix())
    with zipfile.ZipFile(out) as archive:
        assert archive.testzip() is None
        assert len(archive.namelist())==len(all_files)
        for p in all_files: assert archive.read(prefix+p.relative_to(ROOT).as_posix())==p.read_bytes()
        for line in archive.read(prefix+'MANIFEST.sha256').decode().splitlines():
            want,name=line.split('  ',1);assert hashlib.sha256(archive.read(prefix+name)).hexdigest()==want,name
        for row in content: assert hashlib.sha256(archive.read(prefix+row['path'])).hexdigest()==row['sha256']
    result={'release':'0.7.4','archive':str(out),'files':len(all_files),'size_bytes':out.stat().st_size,'sha256':sha(out),'runtime_source_sha256':fingerprint,'crc_ok':True,'exact_source_byte_match':True,'all_manifests_verified':True,'current_evidence_source_hashes_match':True,'supplied_qr_unchanged':True,'completed_at_utc':now}
    save(out.with_suffix('.receipt.json'),result);print(json.dumps(result,indent=2))

if __name__=='__main__':main()
