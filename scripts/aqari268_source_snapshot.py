"""Bounded read-only Frankfurt snapshot, private Doha objects; never a restore."""
import argparse
import base64
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
from urllib.parse import quote, unquote, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
import uuid

SOFTWARE = 'd12e38606db3b1c082e8486e16fe7edbbbc7ef72'
SOURCE = 'ipxsgxsqzthpgthwvdno'
IDENTITY = 'aqer-doha-load-loader@aqer-yemen.iam.gserviceaccount.com'
SECRET = 'projects/982331876719/locations/me-central1/secrets/aqari268-frankfurt-snapshot-url'
BUCKET = 'aqer-yemen-doha-build-sources'
PREFIX = 'aqari268/snapshots/'


class RefuseRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise ValueError('snapshot_redirect_refused')


def guard(env, now=None):
    if (env.get('CLOUD_RUN_JOB') != 'aqer-handset-fixture-loader' or
            env.get('AQARI268_APPROVED_SOFTWARE') != SOFTWARE or
            not re.fullmatch(r'[A-Za-z0-9_./:-]{6,180}', env.get('AQARI268_APPROVAL_REFERENCE', ''))):
        raise ValueError('approved_isolated_snapshot_job_required')
    deadline = datetime.fromisoformat(env.get('AQARI268_OPERATION_DEADLINE_UTC', ''))
    now = now or datetime.now(timezone.utc)
    if deadline.tzinfo is None or not 0 < (deadline - now).total_seconds() <= 120 * 60:
        raise ValueError('bounded_snapshot_operation_deadline_required')


def source_parameters(raw):
    uri = urlsplit(raw)
    host = uri.hostname or ''
    user = unquote(uri.username or '')
    direct = host == 'db.' + SOURCE + '.supabase.co' and user == 'postgres'
    pooler = host.endswith('.pooler.supabase.com') and user == 'postgres.' + SOURCE
    if (uri.scheme not in ('postgres', 'postgresql') or not (direct or pooler) or
            uri.port not in (None, 5432, 6543) or uri.path != '/postgres' or not uri.password):
        raise ValueError('exact_frankfurt_source_required')
    # PostgreSQL tools need a session connection, never transaction port 6543.
    # Do not pass URI query options through, including any sslmode downgrade.
    return {'host': host, 'port': 5432, 'user': user, 'password': unquote(uri.password),
            'dbname': 'postgres', 'sslmode': 'verify-full',
            'sslrootcert': '/etc/ssl/certs/ca-certificates.crt', 'connect_timeout': 15,
            'options': '-c default_transaction_read_only=on -c statement_timeout=60000 -c lock_timeout=10000',
            'application_name': 'aqari268-read-only-snapshot'}


def request_json(url, token=None, data=None, headers=None):
    values = dict(headers or {})
    if token:
        values['Authorization'] = 'Bearer ' + token
    request = Request(url, data=data, headers=values)
    with build_opener(RefuseRedirect).open(request, timeout=60) as response:
        return json.load(response)


def runtime_token():
    metadata = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/'
    headers = {'Metadata-Flavor': 'Google'}
    with build_opener(RefuseRedirect).open(Request(metadata + 'email', headers=headers), timeout=10) as response:
        if response.read().decode().strip() != IDENTITY:
            raise ValueError('isolated_existing_loader_identity_required')
    return request_json(metadata + 'token', headers=headers)['access_token']


def source_reference(token):
    result = request_json('https://secretmanager.me-central1.rep.googleapis.com/v1/' + SECRET + '/versions/latest:access', token)
    return base64.b64decode(result['payload']['data'], validate=True).decode()


def upload(path, name, token):
    if not name.startswith(PREFIX) or not re.fullmatch(r'[A-Za-z0-9_./-]+', name) or '..' in name.split('/'):
        raise ValueError('private_doha_snapshot_prefix_required')
    with path.open('rb') as stream:
        digest = hashlib.file_digest(stream, 'md5').digest()  # GCS transport integrity; separate SHA256 manifest.
    url = ('https://storage.googleapis.com/upload/storage/v1/b/' + BUCKET +
           '/o?uploadType=media&ifGenerationMatch=0&name=' + quote(name, safe=''))
    with path.open('rb') as stream:
        result = request_json(url, token, stream, {'Content-Type': 'application/octet-stream',
                              'Content-Length': str(path.stat().st_size)})
    if (result.get('bucket') != BUCKET or result.get('name') != name or
            result.get('md5Hash') != base64.b64encode(digest).decode() or
            int(result.get('size', -1)) != path.stat().st_size):
        raise ValueError('private_snapshot_upload_integrity_failed')
    return str(result['generation'])


def snapshot(env):
    # Must fail before obtaining an identity, a source secret or connecting.
    guard(env)
    token = runtime_token()
    params = source_parameters(source_reference(token))
    import psycopg2
    from psycopg2 import sql
    with tempfile.TemporaryDirectory(prefix='aqari268-source-') as directory:
        archive = Path(directory) / 'source-public.dump'
        connection = psycopg2.connect(**params)
        try:
            connection.set_session(readonly=True, isolation_level='REPEATABLE READ')
            with connection.cursor() as cursor:
                cursor.execute("SELECT current_database(),current_setting('server_version_num')::int,current_setting('transaction_read_only')")
                database, version, readonly = cursor.fetchone()
                if database != 'postgres' or not 170000 <= version < 180000 or readonly != 'on':
                    raise ValueError('postgres17_read_only_source_required')
                cursor.execute("SELECT extname FROM pg_extension WHERE extname IN ('postgis','pgcrypto','uuid-ossp')")
                if set(row[0] for row in cursor.fetchall()) != {'postgis', 'pgcrypto', 'uuid-ossp'}:
                    raise ValueError('expected_source_extensions_required')
                cursor.execute("SELECT c.relname,c.relrowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind IN ('r','p') ORDER BY c.relname")
                tables = cursor.fetchall()
                names = {row[0] for row in tables}
                if not {'users', 'properties', 'property_images', 'migrations'} <= names or not all(row[1] for row in tables):
                    raise ValueError('expected_application_schema_and_rls_required')
                cursor.execute('SELECT pg_export_snapshot()')
                exported = cursor.fetchone()[0]
                if not re.fullmatch(r'[0-9A-Fa-f-]+', exported):
                    raise ValueError('invalid_read_only_snapshot_identifier')
                counts = {}
                for table, _ in tables:
                    cursor.execute(sql.SQL('SELECT count(*) FROM public.{}').format(sql.Identifier(table)))
                    counts[table] = cursor.fetchone()[0]
                process_env = {key: value for key, value in os.environ.items() if not key.startswith('PG')}
                for key, parameter in (('PGHOST', 'host'), ('PGPORT', 'port'), ('PGUSER', 'user'),
                                       ('PGPASSWORD', 'password'), ('PGDATABASE', 'dbname'),
                                       ('PGSSLMODE', 'sslmode'), ('PGSSLROOTCERT', 'sslrootcert'),
                                       ('PGCONNECT_TIMEOUT', 'connect_timeout'), ('PGOPTIONS', 'options'),
                                       ('PGAPPNAME', 'application_name')):
                    process_env[key] = str(params[parameter])
                result = subprocess.run(['pg_dump', '--no-password', '--format=custom', '--schema=public',
                    '--no-owner', '--no-privileges', '--lock-wait-timeout=10s', '--snapshot=' + exported,
                    '--file=' + str(archive)], env=process_env, capture_output=True, timeout=600)
                if result.returncode:
                    raise RuntimeError('source_dump_failed_no_database_changes')
            connection.rollback()
        finally:
            connection.close()
        if not 0 < archive.stat().st_size <= 512 * 1024 * 1024:
            raise ValueError('bounded_snapshot_size_required')
        contents = subprocess.run(['pg_restore', '--list', str(archive)], capture_output=True, timeout=30)
        if contents.returncode or b'public users ' not in contents.stdout or b'public properties ' not in contents.stdout:
            raise ValueError('snapshot_archive_scope_not_confirmed')
        guard(env)  # Do not upload data after an expired operation deadline.
        token = runtime_token()
        name = PREFIX + datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ-') + uuid.uuid4().hex[:12]
        generation = upload(archive, name + '/source-public.dump', token)
        with archive.open('rb') as stream:
            archive_hash = hashlib.file_digest(stream, 'sha256').hexdigest()
        manifest = {'source_ref': SOURCE, 'software_commit': SOFTWARE, 'source_read_only': True,
                    'same_exported_snapshot_used_for_counts_and_dump': True,
                    'archive_sha256': archive_hash,
                    'archive_bytes': archive.stat().st_size, 'archive_generation': generation,
                    'tables': counts, 'restore_performed': False}
        receipt = Path(directory) / 'manifest.private.json'
        receipt.write_text(json.dumps(manifest, indent=2) + '\n')
        upload(receipt, name + '/manifest.private.json', token)
        # Only non-personal status; row counts and source data stay in Doha GCS.
        print(json.dumps({'source_snapshot_saved': True, 'target_bucket': BUCKET,
                          'object_prefix': name, 'restore_performed': False,
                          'source_modified': False, 'secret_values_logged': False}))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['self-check', 'snapshot'])
    try:
        if parser.parse_args().action == 'snapshot':
            snapshot(dict(os.environ))
        else:
            result = subprocess.check_output(['pg_dump', '--version'], text=True, timeout=10).strip()
            if not re.fullmatch(r'pg_dump \(PostgreSQL\) 17\.[^\r\n]+', result):
                raise ValueError('postgres17_tools_required')
            import psycopg2
            print(json.dumps({'postgres17_tools': True, 'driver_importable': True,
                              'network_used': False, 'database_connected': False}))
    except Exception as error:
        reason = str(error) if isinstance(error, ValueError) and re.fullmatch(r'[a-z0-9_]+', str(error)) else type(error).__name__
        print('Aqari268 source snapshot stopped safely: ' + reason)
        raise SystemExit(1) from None
