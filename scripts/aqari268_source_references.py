"""Verify existing migration-secret routing without connecting or exporting values."""
import base64
import json
import os
from pathlib import Path
from urllib.parse import unquote, urlsplit

from aqari_private_build import ROOT, SOFTWARE_SHA, verify_context, verify_source


PROJECTS = {'android_frankfurt': 'ipxsgxsqzthpgthwvdno',
            'independent_ios': 'uyqgopubhdegqtnxtcwj',
            'inactive_legacy': 'xjoeikrzvpnblyiknpdb'}


def database_reference(name, project):
    raw = os.environ.get(name, '')
    if not raw:
        return {'present': False, 'project_matches': False}
    try:
        uri = urlsplit(raw)
        host = uri.hostname or ''
        user = unquote(uri.username or '')
        matches = (host == 'db.' + project + '.supabase.co' or
                   (host.endswith('.pooler.supabase.com') and user == 'postgres.' + project))
        return {'present': True, 'project_matches': matches,
                'postgres_url': uri.scheme in ('postgres', 'postgresql'),
                'password_present': bool(uri.password), 'session_port_available': uri.port in (None, 5432, 6543),
                'transaction_pooler_requires_session_port': uri.port == 6543}
    except ValueError:
        return {'present': True, 'project_matches': False, 'valid': False}


def storage_reference(name, project):
    raw = os.environ.get(name, '')
    result = {'present': bool(raw), 'project_matches': False, 'service_role': False}
    try:
        encoded = raw.split('.')[1]
        payload = json.loads(base64.urlsafe_b64decode(encoded + '=' * (-len(encoded) % 4)))
        result.update(project_matches=payload.get('ref') == project,
                      service_role=payload.get('role') == 'service_role')
    except (ValueError, IndexError, TypeError):
        pass
    return result


def main():
    verify_context(os.environ)
    recipe = verify_source(env=os.environ)
    matrix = {}
    for slot in ('OLD', 'NEW'):
        matrix[slot] = {label: {'database': database_reference(slot + '_SUPABASE_DB_URL', project),
                               'storage': storage_reference(slot + '_SUPABASE_SERVICE_KEY', project)}
                        for label, project in PROJECTS.items()}
    required = ('present', 'project_matches', 'postgres_url', 'password_present', 'session_port_available')
    selected = {}
    for label in ('android_frankfurt', 'independent_ios'):
        selected[label] = next((slot for slot, projects in matrix.items()
                                if all(projects[label]['database'].get(field) for field in required)), None)
    receipt = {'software_commit': SOFTWARE_SHA, 'recipe_commit': recipe,
               'known_project_routing_matrix': matrix, 'matching_database_secret_slot': selected,
               'no_slot_name_assumed_to_be_source_identity': True,
               'database_connected': False, 'data_exported': False, 'secret_values_exported': False}
    (ROOT / 'aqari268-source-references.json').write_text(json.dumps(receipt, indent=2) + '\n')
    print(json.dumps(receipt))
    if selected['android_frankfurt'] is None:
        raise ValueError('existing_android_source_reference_requires_review')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('Aqari268 source reference check stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
