"""Route-boundary tests for the public API front controller, with no DB/network."""
from pathlib import Path
import os,subprocess,unittest,json
ROOT=Path(__file__).resolve().parents[2]
PHP=os.environ.get('AQARI_TEST_PHP','php')
POLICY=ROOT/'infra/doha/android-public-api/path-policy.php'

class PublicEntryTest(unittest.TestCase):
    def test_API_only_root_preserves_Laravel_bearer_authorization(self):
        conf=(ROOT/'infra/doha/android-public-api/apache.conf').read_text()
        self.assertIn('SetEnvIfNoCase Authorization "(.+)" HTTP_AUTHORIZATION=$1',conf)
        self.assertIn('AllowOverride None',conf)

    def allowed(self,paths):
        # Send test paths over stdin; never execute a shell or bootstrap Laravel.
        code='require '+json.dumps(str(POLICY).replace('\\','/'))+'; echo json_encode(array_map("aqariPublicAndroidPathAllowed",json_decode(stream_get_contents(STDIN),true)));'
        p=subprocess.run([PHP,'-r',code],input=json.dumps(paths),capture_output=True,text=True,timeout=15)
        self.assertEqual(p.returncode,0,p.stderr)
        return json.loads(p.stdout)

    def test_discovery_login_and_protected_routes_reach_existing_Laravel_authorization(self):
        paths=['/api/properties','/api/properties?q=%D8%B5%D9%86%D8%B9%D8%A7%D8%A1',
          '/api/marketplace','/api/auth/email/start','/api/auth/email/login','/api/auth/me',
          '/api/properties/8/submit','/api/messages/threads','/api/listing-documents/1',
          '/api/properties/8/price-reduction/quote','/api/properties/8/price-reduction',
          '/api/legal-documents/terms/v1.0.0']
        self.assertEqual(self.allowed(paths),[True]*len(paths))

    def test_private_website_internal_tasks_and_password_beta_are_unavailable(self):
        paths=['/','/index.php','/legal','/.env','/account-deletion','/web-auth.js',
          '/api/internal/cloud-events','/api/INTERNAL/cloud-events',
          '/api/auth/beta-password','/api/auth/web-session','/apix/properties']
        self.assertEqual(self.allowed(paths),[False]*len(paths))

    def test_encoded_and_noncanonical_paths_cannot_reach_other_entrypoints(self):
        paths=['/api/../index.php','/api/./internal/cloud-events','/api//internal/cloud-events',
          '/api/%69nternal/cloud-events','/api/%2e%2e/.env','/api\\internal/cloud-events',
          '/api/properties\x00','//api/properties']
        self.assertEqual(self.allowed(paths),[False]*len(paths))

if __name__=='__main__':unittest.main()
