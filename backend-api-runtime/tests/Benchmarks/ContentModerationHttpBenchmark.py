#!/usr/bin/env python3
"""Guarded loopback HTTP benchmark of the actual Laravel comment endpoint.

Run with --php /absolute/path/to/php --output /safe/path/results.json.
Only synthetic local fixtures are created. Secrets stay in a 0700 temporary
directory / process environment and are never printed or placed in the repo.
"""

import argparse
import base64
import collections
import concurrent.futures
import contextlib
import json
import math
import os
from pathlib import Path
import shutil
import signal
import socket
import statistics
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.request


APP = Path(__file__).resolve().parents[2]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, response, code, message, headers, new_url):
        return None


# Loopback credentials must never inherit a host proxy or follow a redirect.
OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
PHP_ROUTER = r'''<?php
define('LARAVEL_START', microtime(true));
$root = realpath((string) getenv('AQER_LOCAL_BENCH_ROOT'));
$database = realpath((string) getenv('DB_DATABASE'));
if (getenv('APP_ENV') !== 'testing' || getenv('AQER_LOCAL_MODERATION_BENCHMARK') !== '1'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || !$root || !$database || !str_starts_with($database, $root.DIRECTORY_SEPARATOR)) {
    http_response_code(403); exit;
}
require getenv('AQER_LOCAL_BENCH_APP').'/vendor/autoload.php';
$app = require getenv('AQER_LOCAL_BENCH_APP').'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['database.connections.sqlite.busy_timeout' => 5000,
    'database.connections.sqlite.journal_mode' => 'WAL',
    'database.connections.sqlite.synchronous' => 'NORMAL',
    'cache.stores.file.path' => getenv('AQER_LOCAL_BENCH_CACHE'),
    'cache.stores.file.lock_path' => getenv('AQER_LOCAL_BENCH_CACHE'),
    'logging.default' => 'null']);
Illuminate\Support\Facades\Http::preventStrayRequests();
$request = Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$response->headers->set('X-Local-Benchmark-Pid', (string) getmypid());
if (isset($response->exception) && $response->exception instanceof Throwable) {
    $response->headers->set('X-Local-Benchmark-Failure-Class', get_class($response->exception));
    $response->headers->set('X-Local-Benchmark-Failure-Source', basename($response->exception->getFile()).':'.$response->exception->getLine());
}
$response->send();
$kernel->terminate($request, $response);
'''


def percentile(values, percentage):
    ordered = sorted(values)
    return round(ordered[max(0, math.ceil(len(ordered) * percentage) - 1)], 3) if ordered else None


def snapshot_processes(process_group):
    """Only numeric CPU/RSS fields are read; never command lines or environments."""
    ticks = os.sysconf('SC_CLK_TCK')
    page_size = os.sysconf('SC_PAGE_SIZE')
    result = {}
    for path in Path('/proc').iterdir():
        if not path.name.isdigit():
            continue
        try:
            raw = (path / 'stat').read_text()
            fields = raw[raw.rfind(')') + 2:].split()
            if int(fields[2]) != process_group:
                continue
            result[int(path.name)] = {
                'cpu_seconds': (int(fields[11]) + int(fields[12])) / ticks,
                'rss_bytes': int(fields[21]) * page_size,
            }
        except (FileNotFoundError, PermissionError, ProcessLookupError, ValueError, IndexError):
            continue
    return result


def payload(index, warmup=False):
    if warmup or index % 10 < 6:
        return 'benign', f'Synthetic {index} شقة جميلة في صنعاء'
    if index % 10 < 8:
        return 'mask', f'Synthetic {index} f.u.c.k you'
    return 'block', f'Synthetic {index} سأقتلك'


def request_one(base, fixture, index, enabled, warmup=False):
    case, body = payload(index, warmup)
    request = urllib.request.Request(
        f'{base}/api/properties/{fixture["property_id"]}/comments',
        data=json.dumps({'body': body}, ensure_ascii=False).encode(),
        headers={'Content-Type': 'application/json', 'Accept': 'application/json',
                 'Authorization': 'Bearer ' + fixture['token'], 'X-Aqer-Diagnostics': 'perf-109'},
        method='POST',
    )
    started = time.perf_counter()
    try:
        response = OPENER.open(request, timeout=30)
    except urllib.error.HTTPError as error:
        response = error
    except (urllib.error.URLError, TimeoutError):
        return {'case': case, 'status': 0, 'ms': (time.perf_counter() - started) * 1000,
                'verified': False, 'reason': 'transport_error', 'queries': None, 'pid': None}
    with response:
        raw = response.read()
        elapsed = (time.perf_counter() - started) * 1000
        status = response.status
        queries = response.headers.get('X-Aqer-DB-Queries')
        pid = response.headers.get('X-Local-Benchmark-Pid')
        failure_class = response.headers.get('X-Local-Benchmark-Failure-Class')
        failure_source = response.headers.get('X-Local-Benchmark-Failure-Source')
    try:
        data = json.loads(raw)
    except (json.JSONDecodeError, UnicodeDecodeError):
        data = {}
    expected = 422 if enabled and case == 'block' else 201
    result_body = data.get('data', {}).get('body') if isinstance(data.get('data'), dict) else None
    if expected == 422:
        verified = status == expected and data.get('code') == 'content_moderation_blocked' and 'body' in data.get('errors', {})
    elif enabled and case == 'mask':
        moderation = data.get('moderation', {})
        verified = (status == expected and isinstance(result_body, str) and '*' in result_body
                    and 'f.u.c.k' not in result_body and moderation.get('action') == 'hide'
                    and 'body' in moderation.get('masked_fields', []))
    else:
        verified = status == expected and result_body == body
    # Never include request/response content or credentials in the result.
    return {'case': case, 'status': status, 'ms': elapsed, 'verified': verified,
            'reason': None if verified else 'unexpected_status_or_body',
            'error_fields': sorted(data.get('errors', {}).keys()) if isinstance(data.get('errors'), dict) else [],
            'failure_class': failure_class, 'failure_source': failure_source,
            'queries': int(queries) if queries and queries.isdigit() else None,
            'pid': int(pid) if pid and pid.isdigit() else None}


def run_batch(php, env, root, template, fixture, enabled, concurrency, count):
    label = f'{"on" if enabled else "off"}-c{concurrency}'
    database = root / (label + '.sqlite')
    shutil.copyfile(template, database)
    database.chmod(0o600)
    cache = root / (label + '-cache')
    cache.mkdir(mode=0o700)
    router = root / (label + '-router.php')
    router.write_text(PHP_ROUTER)
    router.chmod(0o600)
    batch_env = dict(env, DB_DATABASE=str(database), AQER_CONTENT_MODERATION_ENABLED='true' if enabled else 'false',
                     AQER_LOCAL_BENCH_CACHE=str(cache), PHP_CLI_SERVER_WORKERS='4')
    with socket.socket() as reservation:
        reservation.bind(('127.0.0.1', 0))
        port = reservation.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    with (root / (label + '-server.log')).open('wb') as logs:
        server = subprocess.Popen([php, '-S', f'127.0.0.1:{port}', str(router)], cwd=APP,
                                  env=batch_env, stdout=logs, stderr=logs, start_new_session=True)
        try:
            for _ in range(150):
                if server.poll() is not None:
                    raise RuntimeError('Local PHP HTTP server exited before readiness.')
                try:
                    with OPENER.open(base + '/api/health', timeout=.5) as response:
                        if response.status == 200:
                            break
                except (OSError, urllib.error.URLError):
                    time.sleep(.02)
            else:
                raise RuntimeError('Local PHP HTTP server did not become ready.')
            # Same five clean warmups for every matched OFF/ON batch.
            for index in range(5):
                warmup = request_one(base, fixture, index, enabled, warmup=True)
                if not warmup['verified']:
                    raise RuntimeError(f'Synthetic comment fixture failed warmup validation: status={warmup["status"]}, reason={warmup["reason"]}, fields={warmup.get("error_fields", [])}, class={warmup.get("failure_class")}, source={warmup.get("failure_source")}.')
            before = snapshot_processes(server.pid)
            peak_rss = [sum(row['rss_bytes'] for row in before.values())]
            observed = set(before)
            stop = threading.Event()

            def monitor():
                while not stop.wait(.02):
                    snapshot = snapshot_processes(server.pid)
                    observed.update(snapshot)
                    peak_rss[0] = max(peak_rss[0], sum(row['rss_bytes'] for row in snapshot.values()))

            sampler = threading.Thread(target=monitor, daemon=True)
            sampler.start()
            started = time.perf_counter()
            with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as pool:
                results = list(pool.map(lambda i: request_one(base, fixture, i, enabled), range(count)))
            duration = time.perf_counter() - started
            stop.set()
            sampler.join(timeout=1)
            after = snapshot_processes(server.pid)
            cpu_seconds = sum(row['cpu_seconds'] - before.get(pid, {}).get('cpu_seconds', 0) for pid, row in after.items())
            observed.update(after)
            latencies = [result['ms'] for result in results]
            query_counts = [result['queries'] for result in results if result['queries'] is not None]
            by_case = {}
            for case in ['benign', 'mask', 'block']:
                rows = [result for result in results if result['case'] == case]
                by_case[case] = {'requests': len(rows), 'verified': sum(row['verified'] for row in rows),
                                 'status_counts': dict(collections.Counter(str(row['status']) for row in rows)),
                                 'p50_ms': percentile([row['ms'] for row in rows], .50),
                                 'p95_ms': percentile([row['ms'] for row in rows], .95)}
            return {'moderation_enabled': enabled, 'concurrency': concurrency, 'requests': count,
                    'warmup_requests_excluded': 5, 'php_worker_setting': 4, 'observed_server_processes': len(observed),
                    'workers_returning_requests': len({r['pid'] for r in results if r['pid']}),
                    'duration_seconds': round(duration, 3), 'requests_per_second': round(count / duration, 3),
                    'p50_ms': percentile(latencies, .50), 'p95_ms': percentile(latencies, .95), 'p99_ms': percentile(latencies, .99),
                    'max_ms': round(max(latencies), 3), 'status_counts': dict(collections.Counter(str(r['status']) for r in results)),
                    'verified_requests': sum(r['verified'] for r in results),
                    'unexpected_results': sum(not r['verified'] for r in results),
                    'server_cpu_seconds': round(cpu_seconds, 3), 'server_cpu_ms_per_request': round(cpu_seconds * 1000 / count, 3),
                    'server_processes_peak_rss_mib': round(peak_rss[0] / 1048576, 3),
                    'db_queries': {'reported_requests': len(query_counts), 'min': min(query_counts) if query_counts else None,
                                   'max': max(query_counts) if query_counts else None,
                                   'mean': round(statistics.mean(query_counts), 3) if query_counts else None},
                    'by_case': by_case}
        finally:
            with contextlib.suppress(ProcessLookupError):
                os.killpg(server.pid, signal.SIGTERM)
            try:
                server.wait(timeout=3)
            except subprocess.TimeoutExpired:
                with contextlib.suppress(ProcessLookupError):
                    os.killpg(server.pid, signal.SIGKILL)
                server.wait(timeout=3)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True, help='Local PHP executable/wrapper; never a remote executor.')
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--requests', type=int, default=100, choices=range(100, 201), metavar='100..200')
    args = parser.parse_args()
    php = str(Path(args.php).resolve())
    if not Path(php).is_file():
        raise SystemExit('Local PHP executable is missing.')
    output = args.output.resolve()
    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='aqer-local-http-') as temporary:
        root = Path(temporary)
        root.chmod(0o700)
        template = root / 'template.sqlite'
        template.touch(mode=0o600)
        fixture_path = root / 'fixture.json'
        env = dict(os.environ)
        env.update({'APP_ENV': 'testing', 'APP_DEBUG': 'false', 'APP_KEY': 'base64:' + base64.b64encode(os.urandom(32)).decode(),
                    'DB_CONNECTION': 'sqlite', 'DB_DATABASE': str(template), 'DB_URL': '', 'DATABASE_URL': '',
                    'AQER_IOS_UAT_SUPABASE_PROJECT_REF': '', 'CACHE_STORE': 'file', 'SESSION_DRIVER': 'array',
                    'MAIL_MAILER': 'array', 'BROADCAST_CONNECTION': 'null', 'QUEUE_CONNECTION': 'sync',
                    'LOG_CHANNEL': 'null', 'BCRYPT_ROUNDS': '4', 'AQER_WEB_SESSION_ENABLED': 'false',
                    'AQER_CONTENT_MODERATION_ENABLED': 'false', 'AQER_REMINDERS_VIA_SCHEDULER': 'true',
                    'AQER_LOCAL_MODERATION_BENCHMARK': '1', 'AQER_LOCAL_BENCH_ROOT': str(root),
                    'AQER_LOCAL_BENCH_APP': str(APP), 'PUSH_NOTIFICATIONS_ENABLED': 'false',
                    'PULSE_ENABLED': 'false', 'TELESCOPE_ENABLED': 'false', 'NIGHTWATCH_ENABLED': 'false'})
        fixture_run = subprocess.run([php, str(APP / 'tests/Benchmarks/ContentModerationHttpFixture.php'), str(fixture_path)],
                                     cwd=APP, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        if fixture_run.returncode != 0:
            # Do not echo a framework dump that could include generated credentials.
            raise SystemExit('Disposable fixture setup failed; no HTTP load was run.')
        fixture = json.loads(fixture_path.read_text())
        if fixture_path.stat().st_mode & 0o077:
            raise SystemExit('Fixture secret permissions are not private.')
        batches = []
        for concurrency in [1, 20]:
            for enabled in [False, True]:
                batches.append(run_batch(php, env, root, template, fixture, enabled, concurrency, args.requests))
        result = {'kind': 'local_real_http_content_moderation', 'host': '127.0.0.1', 'driver': 'sqlite_temporary_wal',
                  'starter_rules': fixture['rule_count'], 'requests_per_batch': args.requests,
                  'total_measured_requests': sum(batch['requests'] for batch in batches),
                  'all_responses_verified': all(batch['unexpected_results'] == 0 for batch in batches),
                  'privacy': {'temporary_credentials_mode': '0600', 'tokens_or_bodies_in_output': False,
                              'temporary_database_removed': True, 'external_http_prevented_by_laravel_http_fake': True},
                  'notes': ['Real Laravel HTTP endpoint and authentication, not in-process controller calls.',
                            'PHP built-in fork workers; the parent may also serve requests; observed processes are reported.',
                            'SQLite WAL/busy timeout are local fixture settings, not production configuration changes.',
                            'Peak RSS sums the server process group, so shared pages may be counted more than once.',
                            'These results do not measure Google Cloud capacity or physical phones.'], 'batches': batches}
        output.write_text(json.dumps(result, indent=2, ensure_ascii=False) + '\n')
    print(json.dumps({'result': 'passed' if result['all_responses_verified'] else 'failed',
                      'measured_requests': result['total_measured_requests'],
                      'unexpected_results': sum(batch['unexpected_results'] for batch in result['batches'])}))
    return 0 if result['all_responses_verified'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
