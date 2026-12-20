"""Public, static app-link metadata. No connection to the application or database."""
import json
import os
import re
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

ASSETLINKS='/.well-known/assetlinks.json'
AASA='/.well-known/apple-app-site-association'


def associations(environ):
    package=environ.get('ANDROID_APP_LINK_PACKAGE','')
    certs=[c.strip().upper() for c in environ.get('ANDROID_APP_LINK_SHA256_CERT_FINGERPRINTS','').split(',') if c.strip()]
    android=[]
    if re.fullmatch(r'[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+',package) and 1<=len(certs)<=5 and all(re.fullmatch(r'(?:[A-F0-9]{2}:){31}[A-F0-9]{2}',c) for c in certs):
        android=[{'relation':['delegate_permission/common.handle_all_urls'],'target':{'namespace':'android_app','package_name':package,'sha256_cert_fingerprints':list(dict.fromkeys(certs))}}]
    team=environ.get('IOS_APP_LINK_TEAM_ID','');bundle=environ.get('IOS_APP_LINK_BUNDLE_ID','')
    apple=[]
    if re.fullmatch(r'[A-Z0-9]{10}',team) and len(bundle)<=255 and re.fullmatch(r'[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+',bundle):
        apple=[{'appIDs':[team+'.'+bundle],'components':[{'/':'/l/properties/*'},{'/':'/legal'},{'/':'/legal/*'}]}]
    return {ASSETLINKS:android,AASA:{'applinks':{'details':apple}}}


class Handler(BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*args):pass
    def respond(self,body,status=200,head=False):
        data=json.dumps(body,separators=(',',':')).encode()
        self.send_response(status)
        self.send_header('Content-Type','application/json')
        self.send_header('Cache-Control','public, max-age=300' if status==200 else 'no-store')
        self.send_header('X-Content-Type-Options','nosniff')
        self.send_header('X-Robots-Tag','noindex, nofollow')
        self.send_header('Content-Length',str(len(data)))
        self.end_headers()
        if not head:self.wfile.write(data)
    def do_GET(self):self.read_file(False)
    def do_HEAD(self):self.read_file(True)
    def read_file(self,head):
        if self.path not in self.server.files:
            return self.respond({'error':'not_found'},404,head)
        self.respond(self.server.files[self.path],head=head)
    def do_POST(self):self.respond({'error':'method_not_allowed'},405)
    do_PUT=do_DELETE=do_PATCH=do_OPTIONS=do_POST


if __name__=='__main__':
    server=ThreadingHTTPServer(('0.0.0.0',int(os.environ.get('PORT','8080'))),Handler)
    server.files=associations(os.environ)
    server.serve_forever()
