#!/usr/bin/env python3
"""Run maintained actual-module DOM scenarios with synthetic APIs; no real browser.

Provide --php and --dom-modules (a node_modules directory containing jsdom).
"""
from pathlib import Path
import argparse
import datetime
import hashlib
import json
import os
import subprocess

ROOT=Path(__file__).resolve().parents[3]
QA=Path(__file__).resolve().parent
SUITES=[('frontend-contracts-v070',19),('auth-ux-v071',16),('inventory-reports-v071',13),('workspace-ux-v071',26),('auth-ux-v072',13),('inventory-reports-v072',13),('workspace-ux-v072',27),('auth-ux-v073',24)]

def sources():
    return {str(path.relative_to(ROOT)):hashlib.sha256(path.read_bytes()).hexdigest()
            for path in sorted((ROOT/'public/assets').glob('*')) if path.is_file()}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php',required=True)
    parser.add_argument('--dom-modules',required=True)
    args=parser.parse_args()
    environment=dict(os.environ,ECIPOMS_PHP=args.php,ECIPOMS_DOM_MODULES=args.dom_modules)
    before=sources();results=[]
    for name,expected in SUITES:
        command=['node','--experimental-vm-modules','tests/ui/'+name+'.cjs']
        result_path=ROOT/'tests'/(name+'-results.json')
        previous_time=result_path.stat().st_mtime_ns if result_path.exists() else None
        result=subprocess.run(command,cwd=ROOT,env=environment,text=True,capture_output=True,timeout=180)
        log=QA/(name+'.log');log.write_text(result.stdout+result.stderr)
        fresh=result_path.exists() and result_path.stat().st_mtime_ns!=previous_time
        data=json.loads(result_path.read_text()) if fresh else {}
        row={'suite':name,'command':command,'exit_code':result.returncode,'passed':data.get('passed'),'failed':data.get('failed'),'expected':expected,'fresh_result':fresh,'evidence':str(result_path.relative_to(ROOT)),'log':str(log.relative_to(ROOT))}
        row['pass']=result.returncode==0 and fresh and data.get('failed')==0 and data.get('passed')==expected
        results.append(row);print(json.dumps(row),flush=True)
        if not row['pass']:print((result.stdout+result.stderr)[-3500:],flush=True)
    after=sources();changed=sorted(path for path in before.keys()|after.keys() if before.get(path)!=after.get(path))
    report={'release':'0.7.7','generated_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Actual JavaScript modules in jsdom with synthetic PHP-generated data and mocked HTTP. Not rendered browser or live services. Inventory/report v072 includes one PHP filter check also counted in the service report.','checks_reported':sum(row.get('passed') or 0 for row in results),'frontend_checks_excluding_duplicate_php':sum(row.get('passed') or 0 for row in results)-1,'failed':sum(row.get('failed') or 0 for row in results),'suites_pass':all(row['pass'] for row in results) and not changed,'suites':results,'sources':before,'source_hashes_unchanged':not changed,'source_changed_during_run':changed}
    (QA/'frontend-results.json').write_text(json.dumps(report,indent=2)+'\n')
    return 0 if report['suites_pass'] else 1

if __name__=='__main__':raise SystemExit(main())
