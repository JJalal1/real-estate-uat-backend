"""Synthetic local PostgreSQL experiment. Never connects to a cloud database."""
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import socket
import subprocess
import time

ROOT = Path(__file__).resolve().parent
BIN = ROOT.parent / 'pgsql/bin'
DATA = ROOT / 'local-pg-data-v2'
FLAGS = getattr(subprocess, 'CREATE_NO_WINDOW', 0)

def run(exe, *args, sql=None):
    result = subprocess.run([str(BIN / exe), *args], input=sql, text=True, encoding='utf-8',
                            capture_output=True, timeout=100, creationflags=FLAGS)
    if result.returncode:
        (ROOT / 'local-pg-failure.txt').write_text(result.stderr, encoding='utf-8')
        raise RuntimeError('Local PostgreSQL operation failed; see local-pg-failure.txt')
    return result.stdout.strip()

def percentile(values, fraction=.95):
    import math
    return sorted(values)[max(0, math.ceil(len(values) * fraction) - 1)]

def control(*args):
    # The daemon must not inherit capture_output pipes on Windows.
    with (ROOT / 'local-pg-control.log').open('ab') as log:
        subprocess.run([str(BIN / 'pg_ctl.exe'), '-D', str(DATA), *args],
                       stdin=subprocess.DEVNULL, stdout=log, stderr=log, timeout=60,
                       creationflags=FLAGS, check=True)

def main():
    if DATA.exists():
        raise SystemExit('Local experiment cluster exists; no existing cluster will be overwritten.')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = str(probe.getsockname()[1])
    os.environ['PGCLIENTENCODING'] = 'UTF8'
    for key in list(os.environ):
        if key.startswith('PG') and key != 'PGCLIENTENCODING': os.environ.pop(key)
    run('initdb.exe', '-D', str(DATA), '-U', 'aqer_local_test', '-A', 'trust', '--encoding=UTF8', '--locale=C')
    started = False
    try:
        control('-l', str(ROOT / 'local-pg-v2.log'), '-w', 'start', '-o',
            f'-p {port} -h 127.0.0.1 -c shared_buffers=64MB -c max_connections=30 -c jit=off')
        started = True
        def query(sql):
            return run('psql.exe', '-XAtqnw', '-h', '127.0.0.1', '-p', port, '-U', 'aqer_local_test',
                       '-d', 'postgres', '-v', 'ON_ERROR_STOP=1', sql=sql)
        query("""CREATE EXTENSION pg_trgm;
CREATE TABLE properties(id bigint PRIMARY KEY, title text, description text, address text,
    status text NOT NULL, availability_status text NOT NULL);
INSERT INTO properties
SELECT i, CASE WHEN i%8=0 THEN 'Sanaa camera ' ELSE 'Aden fixture ' END || i,
 repeat('Synthetic property description ', 8), CASE WHEN i%8=0 THEN 'صنعاء حدة' ELSE 'عدن' END,
 CASE WHEN i%11=0 THEN 'draft' ELSE 'published' END, 'available'
FROM generate_series(1,15000) i;
""")
        chars = 'أإآٱىةًٌٍَُِّْٰـ'
        replacements = list('اااايه') + [''] * 10
        optimized = {}
        legacy = {}
        for column in ['title', 'description', 'address']:
            base = f"lower(coalesce({column}, ''))"
            optimized[column] = f"translate({base}, '{chars}', 'اااايه')"
            old = base
            for before, after in zip(chars, replacements): old = f"replace({old}, '{before}', '{after}')"
            legacy[column] = old
            query(f"CREATE INDEX discovery_{column} ON properties USING gin ({optimized[column]} gin_trgm_ops) WHERE status='published' AND availability_status='available';")
        query('ANALYZE properties;')
        def statements(expressions):
            where = "status='published' AND availability_status='available' AND (" + ' OR '.join(f"{expression} LIKE '%sanaa%'" for expression in expressions.values()) + ')'
            rank = f"CASE WHEN {expressions['title']}='sanaa' THEN 0 WHEN {expressions['address']}='sanaa' THEN 1 WHEN {expressions['title']} LIKE 'sanaa%' THEN 2 WHEN {expressions['address']} LIKE 'sanaa%' THEN 3 WHEN {expressions['title']} LIKE '%sanaa%' THEN 4 WHEN {expressions['address']} LIKE '%sanaa%' THEN 5 ELSE 6 END"
            return [f'SELECT count(*) FROM properties WHERE {where}', f'SELECT id FROM properties WHERE {where} ORDER BY {rank}, id DESC LIMIT 15']
        specs = {'legacy': statements(legacy), 'translate': statements(optimized)}
        results = {name: {'count': query(statements[0]), 'ids_sha256': hashlib.sha256(query(statements[1]).encode()).hexdigest(),
                          'execution_ms': [], 'plans': []} for name, statements in specs.items()}
        assert results['legacy']['count'] == results['translate']['count']
        assert results['legacy']['ids_sha256'] == results['translate']['ids_sha256']
        # Interleave ABBA to reduce run-order bias. One connection per EXPLAIN,
        # planning/execution separately measured by PostgreSQL itself.
        for name in ['legacy', 'translate', 'translate', 'legacy'] * 3:
            plans = [json.loads(query('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '+sql))[0] for sql in specs[name]]
            results[name]['execution_ms'].append(round(sum(row['Execution Time'] for row in plans), 3))
            if not results[name]['plans']: results[name]['plans'] = plans
        for item in results.values():
            item['p95_ms'] = percentile(item['execution_ms'])
            item['median_ms'] = sorted(item['execution_ms'])[len(item['execution_ms'])//2]
        output = {'utc': datetime.now(timezone.utc).isoformat(), 'environment': 'Windows local isolated PostgreSQL',
                  'version': query('select version()'), 'rows': 15000, 'jit': 'off', 'cloud_acceptance': False,
                  'result_parity': True, 'results': results}
        (ROOT / 'normalization-local.json').write_text(json.dumps(output, ensure_ascii=False, indent=2)+'\n', encoding='utf-8')
        print(json.dumps({k:v for k,v in output.items() if k!='results'}, ensure_ascii=False))
        print(json.dumps({k:{field:v[field] for field in ['count','p95_ms','median_ms']} for k,v in results.items()}))
    finally:
        if started:
            control('-w', '-m', 'fast', 'stop')
            print('Local PostgreSQL experiment stopped. Cloud resources were not used.')

if __name__ == '__main__': main()
