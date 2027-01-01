"""Stage immutable existing-source Docker contexts; never contacts a cloud service."""
import argparse,hashlib,importlib.util,json,re,subprocess,tarfile,io
from pathlib import Path
ROOT=Path(__file__).resolve().parents[3]
WEB_SOURCE='fac358c11dfec795f5a32b6a395c29d0ac39b35a'
WORK_W1_SOURCE='d1cc47a65335d0d0852e068d92a36a5f929ca6b6'
API_SOURCE='2ed5a2329d7acf6f3963afa6eed6e09f3e43a3ff'
RUNTIME_API_SOURCE='65a8d8e3d8009548919847e3890e6c4744d51326'
RUNTIME_API_PATHS=[
    'backend-api-runtime/app/Http/Controllers/Api/PropertyController.php',
    'backend-api-runtime/app/Http/Controllers/Concerns/SerializesPropertyCards.php',
    'backend-api-runtime/app/Services/PropertySaiService.php',
    'backend-api-runtime/composer.lock',
    'backend-api-runtime/tests/Feature/DohaPriceReductionTest.php',
]
RUNTIME_SECURITY_PATCHES={
    'doctrine/lexer':('3.0.1','3.0.3'),
    'egulias/email-validator':('4.0.4','4.0.7'),
    'league/commonmark':('2.11.1','2.12.1'),
    'nesbot/carbon':('3.15.2','3.17.0'),
    'nette/utils':('v4.1.5','v4.1.7'),
}

def validate_lock_overlay(before,after):
    """Permit only the audited five-package lock delta."""
    assert {k:v for k,v in before.items() if k!='packages'}=={k:v for k,v in after.items() if k!='packages'}
    old={p['name']:p for p in before['packages']};new={p['name']:p for p in after['packages']}
    assert set(old)==set(new)
    changed={name for name in old if old[name]!=new[name]}
    assert changed==set(RUNTIME_SECURITY_PATCHES)
    for name,(prior,current) in RUNTIME_SECURITY_PATCHES.items():
        assert old[name]['version']==prior and new[name]['version']==current
    assert new['egulias/email-validator']['require']['doctrine/lexer']=='^3.0.3'
    return [{'name':name,'from':old[name]['version'],'to':new[name]['version']} for name in sorted(changed)]
def git(*args):return subprocess.check_output(['git','-C',str(ROOT),*args])
def revision(*args):return git('rev-parse',*args).decode().strip()
def main():
    p=argparse.ArgumentParser();p.add_argument('--output',required=True,type=Path);args=p.parse_args()
    output=args.output.resolve()
    if output.exists() or output.is_relative_to(ROOT) or git('status','--porcelain').strip():
        raise SystemExit('Use a clean reviewed checkout and a new output directory outside it')
    web=revision('HEAD:web');laravel=revision('HEAD:backend-api-runtime')
    assert web==revision(WEB_SOURCE+':web')
    git('merge-base','--is-ancestor',WORK_W1_SOURCE,'HEAD')
    assert laravel==revision(RUNTIME_API_SOURCE+':backend-api-runtime'),'Unreviewed Laravel application tree'
    changed=git('diff','--name-only',API_SOURCE,'HEAD','--','backend-api-runtime').decode().splitlines()
    assert changed==RUNTIME_API_PATHS,'Unreviewed Laravel application delta'
    patches=validate_lock_overlay(json.loads(git('show',API_SOURCE+':backend-api-runtime/composer.lock')),
                                  json.loads(git('show','HEAD:backend-api-runtime/composer.lock')))
    source=revision('HEAD');main_context=output/'primary';android=output/'android-public'
    main_context.mkdir(parents=True);android.mkdir()
    archive=git('archive','HEAD','backend-api-runtime','web/aqer-yemen/dist','infra/doha/web-public')
    with tarfile.open(fileobj=io.BytesIO(archive)) as bundle:bundle.extractall(main_context,filter='data')
    spec=importlib.util.spec_from_file_location('aqari_template',ROOT/'infra/doha/web-public/prepare_template.py')
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    (main_context/'index.template.html').write_bytes(module.render((main_context/'web/aqer-yemen/dist/index.html').read_bytes(),web))
    for name in ('Dockerfile','apache.conf','path-policy.php','index.php'):
        (android/name).write_bytes(git('show','HEAD:infra/doha/android-public-api/'+name))
    files={str(f.relative_to(output)).replace('\\','/'):hashlib.sha256(f.read_bytes()).hexdigest() for f in output.rglob('*') if f.is_file()}
    manifest={'source_commit':source,'web_source':WEB_SOURCE,'work_w1_source':WORK_W1_SOURCE,'api_source':API_SOURCE,'runtime_api_source':RUNTIME_API_SOURCE,
              'runtime_api_changed_paths':changed,'web_tree':web,'laravel_tree':laravel,
              'runtime_security_patches':patches,
              'primary_dockerfile':'primary/infra/doha/web-public/Dockerfile','android_dockerfile':'android-public/Dockerfile',
              'required_android_base':'digest of the primary image built from this exact manifest',
              'database':'aqer_yemen','region':'me-central1','db_migration_required':False,
              'cloud_commands_executed':False,'files_sha256':files}
    (output/'RELEASE_MANIFEST.json').write_text(json.dumps(manifest,indent=2)+'\n',encoding='utf-8')
    print(json.dumps({k:v for k,v in manifest.items() if k!='files_sha256'}))
if __name__=='__main__':main()
