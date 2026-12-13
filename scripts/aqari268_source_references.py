"""Verify existing migration-secret routing without connecting or exporting values."""
import base64
import json
import os
from pathlib import Path
from urllib.parse import unquote, urlsplit

from aqari_private_build import ROOT, SOFTWARE_SHA, verify_context, verify_source


def database_reference(name, project):
    raw = os.environ.get(name, '')
    if not raw:
        return {'present': False, 'project_matches': False}
    try:
        uri = urlsplit(raw)
        matches = project in (uri.hostname or '') or project in unquote(uri.username or '')
        return {'present': True, 'project_matches': matches,
                'postgres_url': uri.scheme in ('postgres', 'postgresql'),
                'password_present': bool(uri.password), 'session_port_available': uri.port in (None, 5432, 6543),
                'transaction_pooler_requires_session_port': uri.port == 6543}
    except ValueError:
        return {'present': True, 'project_matches': False, 'valid': False}


def main():
    verify_context(os.environ)
    recipe = verify_source(env=os.environ)
    source = database_reference('OLD_SUPABASE_DB_URL', 'ipxsgxsqzthpgthwvdno')
    ios = database_reference('NEW_SUPABASE_DB_URL', 'uyqgopubhdegqtnxtcwj')
    receipt = {'software_commit': SOFTWARE_SHA, 'recipe_commit': recipe,
               'source_android': source, 'independent_ios': ios,
               'source_storage_reference_present': bool(os.environ.get('OLD_SUPABASE_SERVICE_KEY')),
               'independent_ios_storage_reference_present': bool(os.environ.get('NEW_SUPABASE_SERVICE_KEY')),
               'database_connected': False, 'data_exported': False, 'secret_values_exported': False}
    (ROOT / 'aqari268-source-references.json').write_text(json.dumps(receipt, indent=2) + '\n')
    print(json.dumps(receipt))
    required = ('present', 'project_matches', 'postgres_url', 'password_present', 'session_port_available')
    if not all(source.get(field) for field in required):
        raise ValueError('existing_android_source_reference_requires_review')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('Aqari268 source reference check stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
