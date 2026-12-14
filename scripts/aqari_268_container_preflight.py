"""Build the approved API/site/video locally in CI; no registry push or cloud call."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess

from aqari_private_build import ROOT, SOFTWARE_SHA, verify_context, verify_source


def run(args, timeout=1800):
    subprocess.run(args, cwd=ROOT, check=True, timeout=timeout)


def read(args):
    return subprocess.check_output(args, cwd=ROOT, text=True, timeout=120).strip()


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main():
    verify_context(os.environ)
    recipe = verify_source(env=os.environ)
    dist = ROOT / 'web/aqer-yemen/dist'
    for protected in ('api', 'legal', 'account-deletion', '.well-known'):
        if (dist / protected).exists():
            raise ValueError('website_bundle_cannot_shadow_protected_routes')
    bases = {}
    for name in ('php:8.4.23-apache-bookworm', 'composer:2'):
        run(['docker', 'pull', name], 900)
        value = read(['docker', 'image', 'inspect', name, '--format', '{{index .RepoDigests 0}}'])
        if not re.fullmatch(r'[a-zA-Z0-9_./-]+@sha256:[a-f0-9]{64}', value):
            raise ValueError('official_base_digest_missing')
        bases[name] = value
    original = ROOT / 'backend-api-runtime/Dockerfile.uat'
    rendered = original.read_text()
    for name, value in bases.items():
        if rendered.count(name) != 1:
            raise ValueError('unexpected_approved_backend_base')
        rendered = rendered.replace(name, value)
    generated = Path(os.environ['RUNNER_TEMP']) / 'Dockerfile.aqari268.rendered'
    generated.write_text(rendered)
    run(['docker', 'build', '-f', str(generated), '-t', 'aqari268-backend:ci', 'backend-api-runtime'])
    run(['docker', 'build', '-f', 'infra/doha/Dockerfile.acceptance-site',
         '--build-arg', 'AQARI_API_RUNTIME_IMAGE=aqari268-backend:ci',
         '-t', 'aqari268-api-site:ci', '.'])
    run(['docker', 'build', '-f', 'backend-api-runtime/Dockerfile.video-worker',
         '--build-arg', 'AQARI_API_RUNTIME_IMAGE=aqari268-api-site:ci',
         '-t', 'aqari268-video:ci', 'backend-api-runtime'])
    run(['docker', 'run', '--rm', '--entrypoint', 'php', 'aqari268-api-site:ci', '-v'])
    run(['docker', 'run', '--rm', '--entrypoint', 'apache2ctl', 'aqari268-api-site:ci', '-t'])
    run(['docker', 'run', '--rm', '--entrypoint', 'ffmpeg', 'aqari268-video:ci', '-version'])
    run(['docker', 'run', '--rm', '--entrypoint', 'ffprobe', 'aqari268-video:ci', '-version'])
    receipt = {'software_commit': SOFTWARE_SHA, 'recipe_commit': recipe, 'base_digests': bases,
               'approved_dockerfile_sha256': digest(original), 'rendered_dockerfile_sha256': digest(generated),
               'images': {name: read(['docker', 'image', 'inspect', name, '--format', '{{.Id}}'])
                          for name in ('aqari268-backend:ci', 'aqari268-api-site:ci', 'aqari268-video:ci')},
               'image_ids_are_not_registry_manifest_digests': True, 'registry_pushed': False,
               'cloud_deployed': False, 'database_started': False, 'website_runtime_same_origin': True}
    (ROOT / 'aqari268-container-preflight.json').write_text(json.dumps(receipt, indent=2) + '\n')
    print(json.dumps(receipt))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('Aqari268 container preflight stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
