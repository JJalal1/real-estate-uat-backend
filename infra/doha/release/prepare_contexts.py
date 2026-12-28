"""Stage immutable existing-source Docker contexts; never contacts a cloud service."""
import argparse,hashlib,importlib.util,json,re,subprocess,tarfile,io
from pathlib import Path
ROOT=Path(__file__).resolve().parents[3]
WEB_SOURCE='d0fa19f84c964615ca658a7f84e26dcc7b257d1a'
API_SOURCE='2ed5a2329d7acf6f3963afa6eed6e09f3e43a3ff'
def git(*args):return subprocess.check_output(['git','-C',str(ROOT),*args])
def revision(*args):return git('rev-parse',*args).decode().strip()
def main():
    p=argparse.ArgumentParser();p.add_argument('--output',required=True,type=Path);args=p.parse_args()
    output=args.output.resolve()
    if output.exists() or output.is_relative_to(ROOT) or git('status','--porcelain').strip():
        raise SystemExit('Use a clean reviewed checkout and a new output directory outside it')
    web=revision('HEAD:web');laravel=revision('HEAD:backend-api-runtime')
    assert web==revision(WEB_SOURCE+':web') and laravel==revision(API_SOURCE+':backend-api-runtime')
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
    manifest={'source_commit':source,'web_source':WEB_SOURCE,'api_source':API_SOURCE,'web_tree':web,'laravel_tree':laravel,
              'primary_dockerfile':'primary/infra/doha/web-public/Dockerfile','android_dockerfile':'android-public/Dockerfile',
              'required_android_base':'digest of the primary image built from this exact manifest',
              'database':'aqer_yemen','region':'me-central1','db_migration_required':False,
              'cloud_commands_executed':False,'files_sha256':files}
    (output/'RELEASE_MANIFEST.json').write_text(json.dumps(manifest,indent=2)+'\n',encoding='utf-8')
    print(json.dumps({k:v for k,v in manifest.items() if k!='files_sha256'}))
if __name__=='__main__':main()
