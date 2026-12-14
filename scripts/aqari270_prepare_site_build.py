"""Prepare the changed website image only; reuse the verified API runtime.

No source snapshot, database transfer or duplicate backend/video build is part
of this PR270 update. The previous recipe is preserved for historical evidence.
"""
import argparse
import hashlib
import io
import json
from pathlib import Path
import subprocess
import tarfile

from aqari_private_build import ROOT, SOFTWARE_SHA, TREES, verify_source

BASE_API_IMAGE = ('me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/'
 'aqari268-backend@sha256:5a4a1c06aaef09dce929c2d514c5e80b24e9d69235a5662d260ed73318753bcd')
BASE_API_TREE = '741f6c1caa2ebfd81d508f24a052a0ab411d1155'
BUILDER = 'projects/aqer-yemen/serviceAccounts/aqer-doha-builder@aqer-yemen.iam.gserviceaccount.com'
OVERLAYS = ('infra/doha/Dockerfile.acceptance-site','infra/doha/web-acceptance-runtime.js',
            'infra/doha/acceptance-site.conf','infra/doha/cache-bust-acceptance-site.php')


def git(*args):
    return subprocess.check_output(['git','-c','safe.directory='+str(ROOT),*args],cwd=ROOT,timeout=60)


def prepare(destination):
    destination=destination.resolve()
    if destination.exists() or not destination.is_relative_to(Path('D:/aqer-tools').resolve()):
        raise ValueError('new_workspace_context_directory_required')
    recipe=verify_source()
    if TREES['backend-api-runtime']!=BASE_API_TREE:
        raise ValueError('API_runtime_tree_changed_reuse_requires_review')
    for relative in (*OVERLAYS,'scripts/aqari270_prepare_site_build.py'):
        if git('show','HEAD:'+relative).replace(b'\r\n',b'\n')!=(ROOT/relative).read_bytes().replace(b'\r\n',b'\n'):
            raise ValueError('committed_build_recipe_required')
    content=git('archive','--format=tar',SOFTWARE_SHA,'web/aqer-yemen/dist')
    destination.mkdir()
    with tarfile.open(fileobj=io.BytesIO(content)) as archive:
        members=archive.getmembers()
        if any(Path(m.name).is_absolute() or '..' in Path(m.name).parts or m.issym() or m.islnk() or
               Path(m.name).name.startswith('.env') for m in members):
            raise ValueError('unexpected_website_archive_entry')
        archive.extractall(destination,members=members,filter='data')
    for relative in OVERLAYS:
        path=destination/relative;path.parent.mkdir(parents=True,exist_ok=True)
        path.write_bytes(git('show','HEAD:'+relative))
    image='me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari270-api-site:r'+recipe[:12]
    config={'steps':[{'name':'gcr.io/cloud-builders/docker','args':[
        'build','-f','infra/doha/Dockerfile.acceptance-site','--build-arg','AQARI_API_RUNTIME_IMAGE='+BASE_API_IMAGE,
        '--label','org.opencontainers.image.revision='+SOFTWARE_SHA,
        '--label','aqari.api.tree='+BASE_API_TREE,'--label','aqari.web.tree='+TREES['web/aqer-yemen'],
        '--label','aqari.recipe='+recipe,'-t',image,'.']}],
      'images':[image],'timeout':'900s','serviceAccount':BUILDER,
      # Reuse the existing prefix-scoped writer grant; no wider bucket IAM.
      'options':{'logging':'GCS_ONLY'},'logsBucket':'gs://aqer-yemen-doha-build-sources/aqari268-build-logs/aqari270',
      'tags':['aqari270','private-acceptance',SOFTWARE_SHA[:12]]}
    (destination/'cloudbuild.json').write_text(json.dumps(config,indent=2)+'\n',encoding='utf-8')
    receipt={'software_commit':SOFTWARE_SHA,'recipe_commit':recipe,'component_trees':TREES,
      'base_api_image':BASE_API_IMAGE,'base_api_tree':BASE_API_TREE,'image_to_build':image,
      'source_archive_sha256':hashlib.sha256(content).hexdigest(),'source_paths':['web/aqer-yemen/dist',*OVERLAYS],
      'reuses_existing_API_and_video_images':True,'database_copied':False,'media_copied':False,
      'prepared_only':True,'build_submitted':False,'deployment_performed':False}
    (destination/'SOURCE_RECEIPT.json').write_text(json.dumps(receipt,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(receipt))


if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--output',type=Path,required=True)
    try:prepare(p.parse_args().output)
    except Exception as error:
        print('Aqari270 site build preparation stopped safely: '+type(error).__name__)
        raise SystemExit(1) from None
