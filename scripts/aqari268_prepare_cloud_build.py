"""Prepare the exact source context and Cloud Build recipe, without submitting it."""
import argparse
import hashlib
import io
import json
from pathlib import Path
import subprocess
import tarfile

from aqari_private_build import ROOT, SOFTWARE_SHA, TREES

BASES = {
    'php:8.4.23-apache-bookworm': 'php@sha256:dfa7fd05d77ba439adb04e085fd9eb4bbe84540f30c66efb09d225650181b5f0',
    'composer:2': 'composer@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f',
}
OVERLAYS = ('infra/doha/Dockerfile.acceptance-site', 'infra/doha/web-acceptance-runtime.js',
            'infra/doha/acceptance-site.conf', 'infra/doha/Dockerfile.source-snapshot',
            'scripts/aqari268_source_snapshot.py', 'infra/doha/certs/supabase-root-2021.crt')
BUILDER = 'projects/aqer-yemen/serviceAccounts/aqer-doha-builder@aqer-yemen.iam.gserviceaccount.com'


def git(*args):
    return subprocess.check_output(['git', '-c', 'safe.directory=' + str(ROOT), *args], cwd=ROOT, timeout=60)


def prepare(destination):
    destination = destination.resolve()
    if destination.exists() or not destination.is_relative_to(Path('D:/aqer-tools').resolve()):
        raise ValueError('new_workspace_context_directory_required')
    for path, expected in TREES.items():
        if git('rev-parse', 'HEAD:' + path).decode().strip() != expected:
            raise ValueError('approved_268_component_required')
    if git('diff', '--name-only', 'HEAD', '--', *TREES).strip():
        raise ValueError('clean_software_required')
    for relative in (*OVERLAYS, 'scripts/aqari268_prepare_cloud_build.py'):
        if git('show', 'HEAD:' + relative).replace(b'\r\n', b'\n') != (ROOT / relative).read_bytes().replace(b'\r\n', b'\n'):
            raise ValueError('committed_recipe_files_required')
    recipe = git('rev-parse', 'HEAD').decode().strip()
    content = git('archive', '--format=tar', SOFTWARE_SHA, 'backend-api-runtime', 'web/aqer-yemen/dist')
    destination.mkdir()
    with tarfile.open(fileobj=io.BytesIO(content)) as archive:
        # No arbitrary worktree/untracked files, env files, credentials or data.
        members = []
        for member in archive.getmembers():
            path = Path(member.name)
            if path.is_absolute() or '..' in path.parts or member.issym() or member.islnk():
                raise ValueError('unsafe_git_archive_entry')
            if path.name.startswith('.env'):
                continue  # Templates are unnecessary; never stage env files.
            if path.suffix.lower() in ('.pem', '.p12', '.jks', '.keystore'):
                public_recipient = 'backend-api-runtime/resources/uat-owner-recipient.pem'
                expected_public_hash = '12f6a686d39cef1b63f90011b979ebaef0a25f431d9f4eb1aa4d114a19c0f5e2'
                data = archive.extractfile(member).read() if member.isfile() else b''
                if (path.as_posix() != public_recipient or
                        not data.startswith(b'-----BEGIN CERTIFICATE-----') or
                        hashlib.sha256(data).hexdigest() != expected_public_hash):
                    raise ValueError('credential_file_in_source_context')
            members.append(member)
        archive.extractall(destination, members=members, filter='data')
    for relative in OVERLAYS:
        target = destination / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes((ROOT / relative).read_bytes())
    original = (destination / 'backend-api-runtime/Dockerfile.uat').read_text()
    rendered = original
    for name, digest in BASES.items():
        if rendered.count(name) != 1:
            raise ValueError('unapproved_backend_base')
        rendered = rendered.replace(name, digest)
    build_dir = destination / '_build'
    build_dir.mkdir()
    (build_dir / 'Dockerfile.backend').write_text(rendered, newline='\n')
    prefix = 'me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/'
    images = {name: prefix + 'aqari268-' + name + ':r' + recipe[:12] for name in ('backend', 'api-site', 'video', 'snapshot')}
    config = {
        'steps': [
            {'name': 'gcr.io/cloud-builders/docker', 'args': ['build', '-f', '_build/Dockerfile.backend', '-t', images['backend'], 'backend-api-runtime']},
            {'name': 'gcr.io/cloud-builders/docker', 'args': ['build', '-f', 'infra/doha/Dockerfile.acceptance-site', '--build-arg', 'AQARI_API_RUNTIME_IMAGE=' + images['backend'], '-t', images['api-site'], '.']},
            {'name': 'gcr.io/cloud-builders/docker', 'args': ['build', '-f', 'backend-api-runtime/Dockerfile.video-worker', '--build-arg', 'AQARI_API_RUNTIME_IMAGE=' + images['api-site'], '-t', images['video'], 'backend-api-runtime']},
            {'name': 'gcr.io/cloud-builders/docker', 'args': ['build', '-f', 'infra/doha/Dockerfile.source-snapshot', '-t', images['snapshot'], '.']},
        ],
        'images': list(images.values()), 'timeout': '2400s', 'serviceAccount': BUILDER,
        'options': {'logging': 'GCS_ONLY'},
        'logsBucket': 'gs://aqer-yemen-doha-build-sources/aqari268-build-logs',
        'tags': ['aqari268', 'private-acceptance', SOFTWARE_SHA[:12]],
    }
    (destination / 'cloudbuild.json').write_text(json.dumps(config, indent=2) + '\n')
    receipt = {'software_commit': SOFTWARE_SHA, 'recipe_commit': recipe, 'component_trees': TREES,
               'base_digests': BASES, 'images_to_build': images, 'build_service_account': BUILDER,
               'region': 'me-central1', 'source_staging': 'gs://aqer-yemen-doha-build-sources/aqari268-source',
               'source_context_sha256': hashlib.sha256(content).hexdigest(),
               'prepared_only': True, 'build_submitted': False, 'deployment_performed': False,
               'approved_public_encryption_recipient_verified': True,
               'target_image_deployment_requires_registry_manifest_digest': True}
    (destination / 'SOURCE_RECEIPT.json').write_text(json.dumps(receipt, indent=2) + '\n')
    print(json.dumps(receipt))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    try:
        prepare(parser.parse_args().output)
    except Exception as error:
        print('Aqari268 build preparation stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
