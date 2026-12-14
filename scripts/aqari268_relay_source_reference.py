"""After explicit approval, relay only a source URI to its regional secret slot."""
import argparse
import base64
import json
import os
import re
import subprocess
from urllib.request import Request, HTTPRedirectHandler, build_opener

from aqari_private_build import ROOT, REPOSITORY, BRANCH, verify_source
from aqari268_source_references import database_reference, storage_reference

SECRET = 'projects/982331876719/locations/me-central1/secrets/aqari268-frankfurt-snapshot-url'
STORAGE_SECRET = 'projects/982331876719/locations/me-central1/secrets/aqari268-frankfurt-storage-reference'
WORKFLOW = '.github/workflows/aqari268-source-transfer.yml'


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise ValueError('secret_reference_redirect_refused')


def guard(env):
    expected = {'GITHUB_REPOSITORY': REPOSITORY, 'GITHUB_REPOSITORY_OWNER': 'JJalal1',
                'GITHUB_REPOSITORY_ID': '1346677714', 'GITHUB_REPOSITORY_OWNER_ID': '214177754',
                'GITHUB_ACTOR': 'JJalal1',
                'GITHUB_REF': BRANCH, 'GITHUB_ACTIONS': 'true',
                'GITHUB_WORKFLOW_REF': REPOSITORY + '/' + WORKFLOW + '@' + BRANCH}
    if any(env.get(key) != value for key, value in expected.items()):
        raise ValueError('trusted_approved_window_dispatch_required')
    event = env.get('GITHUB_EVENT_NAME')
    if (event not in ('push', 'workflow_dispatch') or
            (event == 'push' and env.get('AQARI_SOURCE_RELAY_MARKER') != 'approved-source-relay')):
        raise ValueError('explicit_owner_approved_relay_trigger_required')
    if (not re.fullmatch(r'[a-f0-9]{40}', env.get('APPROVED_RECIPE_SHA', '')) or
            env['APPROVED_RECIPE_SHA'] != env.get('GITHUB_SHA') or
            not re.fullmatch(r'[A-Za-z0-9_./:-]{6,180}', env.get('APPROVAL_REFERENCE', ''))):
        raise ValueError('exact_reviewed_recipe_and_owner_approval_required')
    verify_source(env=env)


def relay(env):
    guard(env)
    source = database_reference('NEW_SUPABASE_DB_URL', 'ipxsgxsqzthpgthwvdno')
    if not all(source.get(field) for field in ('present', 'project_matches', 'postgres_url', 'password_present', 'session_port_available')):
        raise ValueError('approved_frankfurt_reference_required')
    storage = storage_reference('NEW_SUPABASE_SERVICE_KEY', 'ipxsgxsqzthpgthwvdno')
    if not all(storage.get(field) for field in ('present', 'project_matches', 'service_role')):
        raise ValueError('approved_frankfurt_storage_reference_required')
    # Fixed regional target, no global fallback, creation or credential file.
    # The federated identity needs only versions.add on this one secret.
    token = subprocess.check_output(['gcloud', 'auth', 'print-access-token'], text=True, timeout=30).strip()
    for name, secret in (('NEW_SUPABASE_DB_URL', SECRET), ('NEW_SUPABASE_SERVICE_KEY', STORAGE_SECRET)):
        body = json.dumps({'payload': {'data': base64.b64encode(env[name].encode()).decode()}}).encode()
        request = Request('https://secretmanager.me-central1.rep.googleapis.com/v1/' + secret + ':addVersion',
                          data=body, method='POST', headers={'Authorization': 'Bearer ' + token,
                          'Content-Type': 'application/json', 'X-Goog-User-Project': 'aqer-yemen'})
        with build_opener(NoRedirect).open(request, timeout=45) as response:
            result = json.load(response)
        if not re.fullmatch(re.escape(secret) + r'/versions/[1-9][0-9]*', result.get('name', '')):
            raise ValueError('regional_secret_version_not_confirmed')
    print(json.dumps({'regional_references_relayed': 2, 'database_connected': False,
                      'data_exported': False, 'secret_values_logged': False,
                      'plaintext_artifact_created': False}))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['guard', 'relay'])
    try:
        args = parser.parse_args()
        if args.action == 'guard':
            guard(dict(os.environ))
            print('Exact268 window relay guard passed; no credentials used.')
        else:
            relay(dict(os.environ))
    except Exception as error:
        print('Aqari268 source relay stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
