import http.client
import json
import threading
import unittest
from http.server import ThreadingHTTPServer
from association_server import Handler, associations, ASSETLINKS, AASA


class Tests(unittest.TestCase):
    def test_empty_unconfigured(self):
        self.assertEqual(associations({}),{ASSETLINKS:[],AASA:{'applinks':{'details':[]}}})

    def test_valid_pinned_identities(self):
        cert=':'.join(['A2']*32)
        files=associations({'ANDROID_APP_LINK_PACKAGE':'com.example.synthetic','ANDROID_APP_LINK_SHA256_CERT_FINGERPRINTS':cert,'IOS_APP_LINK_TEAM_ID':'ABC123DEF4','IOS_APP_LINK_BUNDLE_ID':'com.example.synthetic.ios'})
        self.assertEqual(files[ASSETLINKS][0]['target']['sha256_cert_fingerprints'],[cert])
        self.assertEqual(files[AASA]['applinks']['details'][0]['appIDs'],['ABC123DEF4.com.example.synthetic.ios'])

    def test_path_allowlist(self):
        server=ThreadingHTTPServer(('127.0.0.1',0),Handler);server.files=associations({})
        th=threading.Thread(target=server.serve_forever,daemon=True);th.start()
        try:
            for path,method,expected in [(ASSETLINKS,'GET',200),(AASA,'GET',200),(AASA,'HEAD',200),('/', 'GET',404),('/api/health','GET',404),('/legal','GET',404),('/.well-known/other','GET',404),(AASA+'?x=1','GET',404),(AASA,'POST',405)]:
                c=http.client.HTTPConnection('127.0.0.1',server.server_port,timeout=5);c.request(method,path);r=c.getresponse();self.assertEqual(r.status,expected);self.assertEqual(r.getheader('content-type'),'application/json');data=r.read();
                if method=='HEAD':self.assertEqual(data,b'')
                else:self.assertIsNotNone(json.loads(data));
                c.close()
        finally:server.shutdown();server.server_close();th.join()


if __name__=='__main__':unittest.main()
