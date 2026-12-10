"""Compare both synthetic revisions without saving response bodies or credentials."""
from contextlib import closing
import hashlib
import http.client
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlsplit

ROOT=Path(__file__).resolve().parent
receipts={v:json.loads((ROOT/('deployment-'+v+'.json')).read_text()) for v in ('baseline','optimized')}
token=subprocess.run([sys.executable,sys.argv[1],'auth','print-identity-token'],
                     capture_output=True,text=True,check=True,timeout=40).stdout.strip()
results=[]


def normalize(value):
    if isinstance(value,dict):return {key:normalize(item) for key,item in value.items()}
    if isinstance(value,list):return [normalize(item) for item in value]
    if isinstance(value,str) and value.startswith('https://'):
        address=urlsplit(value)
        if address.hostname and address.hostname.endswith('---aqer-doha-preview-focs2w5m6q-ww.a.run.app'):
            return '{same-api}'+address.path+('?' + address.query if address.query else '')
    return value


def differences(left,right,path=''):
    if type(left)!=type(right):return [path]
    if isinstance(left,dict):
        return sum((differences(left.get(k),right.get(k),path+'/'+k) for k in set(left)|set(right)),[])
    if isinstance(left,list):
        if len(left)!=len(right):return [path+'/length']
        return sum((differences(a,b,path+'/'+str(i)) for i,(a,b) in enumerate(zip(left,right))),[])
    return [] if left==right else [path]


for route,path in [('properties','/api/properties?per_page=12'),
                   ('search','/api/properties?search=Doha&per_page=10'),('marketplace','/api/marketplace')]:
    payloads={}
    row={'route':route,'http':{},'body_sha256':{}}
    for variant,receipt in receipts.items():
        host=urlsplit(receipt['url']).hostname
        with closing(http.client.HTTPSConnection(host,timeout=30)) as connection:
            connection.request('GET',path,headers={'X-Serverless-Authorization':'Bearer '+token,
                               'Accept':'application/json','User-Agent':'AqerPhase1ContractParity/1.0',
                               'X-Aqer-Load-Run':'phase1-parity','X-Aqer-Diagnostics':'perf-109'})
            reply=connection.getresponse()
            body=reply.read(1_500_000)
            row['http'][variant]=reply.status
            assert reply.status==200, 'Synthetic response parity HTTP check failed'
            payloads[variant]=normalize(json.loads(body))
            row['body_sha256'][variant]=hashlib.sha256(json.dumps(payloads[variant],ensure_ascii=False,sort_keys=True).encode()).hexdigest()
            del body
    row['equal']=payloads['baseline']==payloads['optimized']
    row['different_paths']=differences(payloads['baseline'],payloads['optimized'])[:20]
    results.append(row)
del token
(ROOT/'response-parity.json').write_text(json.dumps(results,indent=2)+'\n',encoding='utf-8')
print(json.dumps(results,indent=2))
assert all(r['equal'] for r in results),'Response parity requires investigation'
