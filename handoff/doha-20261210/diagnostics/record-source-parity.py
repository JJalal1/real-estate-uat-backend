"""Compare built runtime sources to the published platform commit, locally only."""
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parent
CHECKOUT = ROOT.parent/'doha-phase1-20261209/phase1-git'
CODE = '0120d7b26d44ab29ddd8fa06eb58439608a8c7ef'
build = json.loads((ROOT/'comparison-build.json').read_text(encoding='utf-8-sig'))
matches = {}
for name, expected in build['file_sha256'].items():
    result = subprocess.run(['git','-c','safe.directory='+CHECKOUT.as_posix(),'-C',str(CHECKOUT),
                             'show',CODE+':backend-api-runtime/'+name],capture_output=True,check=True)
    digest = hashlib.sha256(result.stdout).hexdigest()
    assert digest==expected, 'A built runtime file differs from the published code: '+name
    matches[name] = digest
proof = {
    'utc':datetime.now(timezone.utc).isoformat(),
    'build':build['build'],'build_source_commit':build['commit'],'published_code_commit':CODE,
    'runtime_files_match':True,'runtime_file_sha256':matches,
    'later_migration_not_in_images':'2026_12_10_000000_cover_support_foreign_keys.php',
    'sql_started':False,'deployed':False,
    'apache_probe':{'build':'f38765e7-9a4b-4b55-8a27-f43cf33a4186','status':'SUCCESS',
                    'profile_20_workers':20,'profile_12_workers':3,'both_static_http':200,
                    'database_used':False,'network':'none','cpu':2,'memory':'4g',
                    'reject_20_outside_cloud_run':True},
    'cloud_build_compute_estimate_usd':0.0071,
    'estimate_excludes':'credits, storage, network, tax; not invoice data',
}
(ROOT/'runtime-source-parity.json').write_text(json.dumps(proof,indent=2)+'\n',encoding='utf-8')
print(json.dumps({k:proof[k] for k in ('published_code_commit','runtime_files_match','sql_started','deployed')},indent=2))
