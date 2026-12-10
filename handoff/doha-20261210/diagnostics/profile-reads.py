"""Bounded read-only diagnostic runner for private, synthetic Cloud Run revisions.

Does not start SQL, deploy, change IAM or alter limits. Requires a separately
approved running window, deployment receipt and a current IAM/SQL preflight.
Identity credentials stay in memory. No URLs, bodies or tokens are persisted.
"""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
from datetime import datetime, timezone
import http.client
import gzip
import json
import math
from pathlib import Path
import re
import ssl
import subprocess
import threading
import time
from urllib.parse import urlsplit
import uuid

ROOT = Path(__file__).resolve().parent
PATHS = (
    ('properties','/api/properties?per_page=12'),
    ('search','/api/properties?search=Doha&per_page=10'),
    ('marketplace','/api/marketplace'),
)


class TimedHTTPS(http.client.HTTPSConnection):
    def connect(self):
        started = time.perf_counter()
        self.sock = self._create_connection((self.host,self.port),self.timeout,self.source_address)
        self.last_tcp_ms = (time.perf_counter()-started)*1000
        started = time.perf_counter()
        self.sock = self._context.wrap_socket(self.sock,server_hostname=self.host)
        self.last_tls_ms = (time.perf_counter()-started)*1000


def percentile(values, fraction=.95):
    return sorted(values)[max(0,math.ceil(len(values)*fraction)-1)] if values else None


def timings(header):
    return {name:float(value) for name,value in re.findall(r'(app|db|storage|php);dur=([\d.]+)',header or '')}


def gc(cli,*args):
    output = subprocess.run([__import__('sys').executable,cli,*args,'--project=aqer-yemen','--quiet'],
                            capture_output=True,text=True,encoding='utf-8',timeout=50)
    if output.returncode:
        raise RuntimeError('Cloud read-only preflight failed')
    return output.stdout.strip()


def run(args):
    receipt = json.loads(Path(args.receipt).read_text(encoding='utf-8-sig'))
    # This file must be created after a user-approved SQL start; old phase-one
    # authorization and receipts cannot authorize a fresh running window.
    now = datetime.now(timezone.utc)
    expiry = datetime.fromisoformat(receipt['window_expires_utc'])
    assert now < expiry and (expiry-now).total_seconds() <= 30*60
    assert receipt['test_instance']=='aqer-doha-load-pg' and receipt['test_database']=='aqer_doha_handset_test'
    assert receipt['private_iam'] and receipt['traffic_percent']==0 and receipt['min']==0
    assert receipt['resources']=={'cpu':'2','memory':'4Gi'} and receipt['concurrency']==20
    assert receipt['image'].startswith('me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqer-api@sha256:')
    address = urlsplit(receipt['url'])
    assert address.scheme=='https' and address.hostname.endswith('---aqer-doha-preview-focs2w5m6q-ww.a.run.app')
    sql = json.loads(gc(args.gcloud,'sql','instances','describe','aqer-doha-load-pg','--format=json'))
    policy = json.loads(gc(args.gcloud,'run','services','get-iam-policy','aqer-doha-preview','--region=me-central1','--format=json'))
    assert sql['state']=='RUNNABLE' and sql['settings']['tier']=='db-custom-2-8192'
    assert not any({'allUsers','allAuthenticatedUsers'}.intersection(b.get('members',[])) for b in policy.get('bindings',[]))
    token = gc(args.gcloud,'auth','print-identity-token')
    run_id = 'phase1-'+args.label+'-'+uuid.uuid4().hex[:8]
    rows = []
    barrier = threading.Barrier(args.clients,timeout=20)
    start = [0.0]

    def user(number):
        result=[]
        with closing(TimedHTTPS(address.hostname,timeout=8,context=ssl.create_default_context())) as connection:
            barrier.wait()
            with lock:
                if not start[0]: start[0]=time.monotonic()
            for sequence in range(30):
                if time.monotonic() >= start[0]+args.seconds or datetime.now(timezone.utc)>=expiry:
                    break
                kind,path = PATHS[(number+sequence)%len(PATHS)]
                began=time.perf_counter()
                connection.last_tcp_ms=connection.last_tls_ms=0.0
                record={'route':kind,'worker':number,'sequence':sequence,'utc':datetime.now(timezone.utc).isoformat()}
                trace=uuid.uuid4().hex
                try:
                    connection.request('GET',path,headers={
                        'X-Serverless-Authorization':'Bearer '+token,'Accept':'application/json',
                        'Accept-Encoding':'gzip' if getattr(args,'gzip',False) else 'identity',
                        'X-Aqer-Load-Run':run_id,'X-Aqer-Diagnostics':'perf-109',
                        'X-Cloud-Trace-Context':trace+'/1;o=0','User-Agent':'AqerPhase1Profile/2.0'})
                    response=connection.getresponse()
                    first_byte=time.perf_counter()
                    body=response.read(1_500_000)
                    wire_bytes=len(body)
                    encoding=response.getheader('Content-Encoding','identity')
                    if encoding=='gzip':body=gzip.decompress(body)
                    record.update(status=str(response.status),ttfb_ms=round((first_byte-began)*1000,3),
                                  body_ms=round((time.perf_counter()-first_byte)*1000,3),bytes=wire_bytes,
                                  decoded_bytes=len(body),content_encoding=encoding,
                                  request_id=response.getheader('X-Request-ID'),trace_id=trace,
                                  server_timing=timings(response.getheader('Server-Timing')),
                                  db_queries=response.getheader('X-Aqer-DB-Queries'))
                    del body
                except (OSError,http.client.HTTPException) as issue:
                    record['status']='timeout' if isinstance(issue,TimeoutError) else type(issue).__name__
                    connection.close()
                record.update(total_ms=round((time.perf_counter()-began)*1000,3),
                              tcp_ms=round(connection.last_tcp_ms,3),tls_ms=round(connection.last_tls_ms,3))
                result.append(record)
                time.sleep(.09)
        return result

    lock=threading.Lock()
    samples=[]
    if getattr(args,'sample_sql',False):
        import sys
        sys.argv[1]=args.gcloud  # the reused guarded sampler expects the CLI path here
        sys.path.insert(0,str(ROOT.parent/'doha-phase1-20261209/final-acceptance'))
        import phase1_runtime
        phase1_runtime.ROOT=ROOT
        import measure_20
        measure_20.SQL=(ROOT/'connection-sampling.sql').read_text(encoding='utf-8')
        ready,done=threading.Event(),threading.Event()
        with ThreadPoolExecutor(max_workers=args.clients+1) as pool:
            sampler=pool.submit(measure_20.sample_connections,ready,done)
            try:
                assert ready.wait(15), 'SQL sampler did not become ready'
                for records in pool.map(user,range(args.clients)):
                    rows.extend(records)
            finally:
                done.set()
            samples=sampler.result()
    else:
        with ThreadPoolExecutor(max_workers=args.clients) as pool:
            for records in pool.map(user,range(args.clients)):
                rows.extend(records)
    del token
    summary={'run':run_id,'clients':args.clients,'requests':len(rows),'image':receipt['image'],
             'revision':receipt['revision'],'codes':dict(Counter(r['status'] for r in rows)),
             'routes':{kind:{'requests':len(values:=[r for r in rows if r['route']==kind]),
                             'p95_ms':percentile([r['total_ms'] for r in values]),
                             'codes':dict(Counter(r['status'] for r in values))} for kind,_ in PATHS}}
    assert rows and all(r.get('request_id') and r.get('server_timing') for r in rows if r['status']=='200')
    summary['sql_samples']=len(samples)
    if samples:
        summary['sql_peaks']={key:max(s.get(key,0) for s in samples) for key in (
            'role_total','role_active','role_idle','role_idle_transaction','role_lock_wait','role_io_wait',
            'role_running_no_wait','instance_total_excluding_observer')}
    (ROOT/(run_id+'.json')).write_text(json.dumps(summary|{'records':rows,'connection_samples':samples},indent=2)+'\n',encoding='utf-8')
    print(json.dumps(summary,indent=2))


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--gcloud',required=True)
    parser.add_argument('--receipt',required=True)
    parser.add_argument('--label',required=True,type=lambda x:x if re.fullmatch('[a-z0-9-]{1,30}',x) else parser.error('Invalid label'))
    parser.add_argument('--clients',type=int,choices=(1,20),required=True)
    parser.add_argument('--seconds',type=int,choices=(15,30,45),default=30)
    parser.add_argument('--sample-sql',action='store_true')
    parser.add_argument('--gzip',action='store_true')
    run(parser.parse_args())
