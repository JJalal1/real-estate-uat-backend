"""Join request-level client, Laravel, Apache and Cloud Run numeric evidence."""
from collections import Counter,defaultdict
import json
import math
from pathlib import Path

ROOT=Path(__file__).resolve().parent


def percentile(values,fraction=.95):
    values=sorted(values)
    return round(values[max(0,math.ceil(len(values)*fraction)-1)],3) if values else None


def distribution(values):
    return {'n':len(values),'p50_ms':percentile(values,.5),'p95_ms':percentile(values),'max_ms':round(max(values),3) if values else None}


telemetry=json.loads((ROOT/'cloud-telemetry.json').read_text()) if (ROOT/'cloud-telemetry.json').exists() else {}
logs=telemetry.get('logs',{})
apache={r['request_id']:r for r in logs.get('apache',[])}
profiles={r['request_id']:r for r in logs.get('profiles',[])}
cloud={r['trace_id']:r for r in logs.get('requests',[]) if r.get('trace_id')}
groups=defaultdict(list)
runs=[]
samples=defaultdict(list)
for label,variant in [('a1','baseline'),('b1','optimized'),('b2','optimized'),('a2','baseline'),
                      ('gzip-a','baseline-gzip'),('gzip-b','optimized-gzip')]:
    paths=list(ROOT.glob('phase1-'+label+'-*.json'))
    for path in paths:
        run=json.loads(path.read_text())
        runs.append({k:run[k] for k in ('run','clients','requests','revision','codes','routes','sql_peaks')})
        for sample in run.get('connection_samples',[]):samples[variant].append(sample)
        for row in run['records']:
            row['profile']=profiles.get(row.get('request_id'))
            row['apache']=apache.get(row.get('request_id'))
            row['cloud']=cloud.get(row.get('trace_id'))
            groups[(variant,row['route'])].append(row)
summary=[]
for (variant,route),rows in groups.items():
    okay=[r for r in rows if r['status']=='200']
    entry={'variant':variant,'route':route,'requests':len(rows),'codes':dict(Counter(r['status'] for r in rows)),
           'client':distribution([r['total_ms'] for r in rows]),
           'server_timing':{name:distribution([r.get('server_timing',{}).get(name,0) for r in okay])
                            for name in ('app','db','storage','php')},
           'tcp':distribution([r['tcp_ms'] for r in okay if r['tcp_ms']>0]),
           'tls':distribution([r['tls_ms'] for r in okay if r['tls_ms']>0]),
           'body':distribution([r['body_ms'] for r in okay]),
           'content_encodings':dict(Counter(r.get('content_encoding','identity') for r in okay)),
           'wire_bytes_p50':percentile([r['bytes'] for r in okay],.5),
           'decoded_bytes_p50':percentile([r.get('decoded_bytes',r['bytes']) for r in okay],.5),
           'cloud':distribution([r['cloud']['latency_ms'] for r in okay if r.get('cloud')]),
           'apache':distribution([int(r['apache']['duration_us'])/1000 for r in okay if r.get('apache')]),
           'php_bootstrap':distribution([max(0,r['server_timing']['php']-r['server_timing']['app']) for r in okay]),
           'laravel_other':distribution([max(0,r['server_timing']['app']-r['server_timing']['db']-r['server_timing']['storage']) for r in okay]),
           'container_outside_php':distribution([max(0,int(r['apache']['duration_us'])/1000-r['server_timing']['php'])
                        for r in okay if r.get('apache')]),
           'cloud_outside_apache':distribution([max(0,r['cloud']['latency_ms']-int(r['apache']['duration_us'])/1000)
                        for r in okay if r.get('apache') and r.get('cloud')]),
           'client_outside_cloud':distribution([r['total_ms']-r['cloud']['latency_ms'] for r in okay if r.get('cloud')]),
           'instances':sorted({r['cloud']['instance'] for r in okay if r.get('cloud')}),
           'query_groups':{}}
    families=defaultdict(lambda: {'count':0,'total_ms':0.,'max_ms':0.})
    for row in okay:
        for name,value in (row.get('profile') or {}).get('query_groups',{}).items():
            families[name]['count']+=value['count']
            families[name]['total_ms']+=value['total_ms']
            families[name]['max_ms']=max(families[name]['max_ms'],value['max_ms'])
    entry['query_groups']={name:{k:round(v,3) for k,v in value.items()} for name,value in families.items()}
    summary.append(entry)
statements=[]
for label,variant in [('a1','baseline'),('b1','optimized'),('b2','optimized'),('a2','baseline')]:
    before=ROOT/('statements-'+label+'-before.json')
    after=ROOT/('statements-'+label+'-after.json')
    if not before.exists() or not after.exists():continue
    initial={r['queryid']:r for r in json.loads(before.read_text())['counters'] if r['kind']=='statement'}
    final=[r for r in json.loads(after.read_text())['counters'] if r['kind']=='statement']
    for row in final:
        old=initial.get(row['queryid'],{})
        delta={name:round(row.get(name,0)-old.get(name,0),4) for name in (
            'calls','execution_ms','planning_ms','rows','shared_hit_blocks','shared_read_blocks','temp_read_blocks','temp_write_blocks')}
        if delta['calls']>0:statements.append({'round':label,'variant':variant,'queryid':row['queryid'],'family':row['family'],**delta})
result={'runs':runs,'routes':summary,'postgres_statements_deltas':statements,
        'sql_peaks':{v:{k:max(r.get(k,0) for r in rows) for k in ('role_total','role_active','role_lock_wait','role_io_wait',
            'role_idle_transaction','instance_total_excluding_observer')} for v,rows in samples.items()},
        'notes':['PDO wall time is not PostgreSQL executor time.','Residuals are computed per request, not by subtracting percentiles.',
                 'Cloud metric distributions are retained separately; no false per-request pending attribution.']}
(ROOT/'comparison-analysis.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8')
print(json.dumps({'routes':[{k:r[k] for k in ('variant','route','requests','codes','client','server_timing','cloud','apache','instances')} for r in summary],
                 'sql_peaks':result['sql_peaks'],'statement_rows':len(statements)},indent=2))
