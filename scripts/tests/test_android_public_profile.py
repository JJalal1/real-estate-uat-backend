from pathlib import Path
import sys,tempfile,unittest
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
import aqari_doha_android as android
from test_aqari_doha_android import write_archive,FIREBASE

class PublicAndroidProfileTest(unittest.TestCase):
    def test_public_recipe_has_no_Google_gate_or_developer_controls(self):
        flags=android.dart_defines(2326,'',profile='public')
        self.assertEqual(flags['API_BASE_URL'],android.PUBLIC_API_URL)
        self.assertEqual(flags['APP_ENVIRONMENT'],'production')
        self.assertEqual(flags['APP_SHARE_BASE_URL'],'https://aqariye.com')
        self.assertEqual(flags['AQARI_ANDROID_PUBLIC_API'],'true')
        for key in ('AQARI_PRIVATE_IAP','AQARI_PRIVATE_IAP_GOOGLE','AQER_TRACE_HTTP',
                    'AQER_FIREBASE_APP_CHECK_DEBUG','AQER_FIREBASE_ACCEPTANCE_SMOKE'):
            self.assertEqual(flags[key],'false',key)
        self.assertEqual(flags['AQARI_PRIVATE_IAP_AUDIENCE'],'')

    def test_private_recipe_continues_to_require_approved_Google_entry(self):
        with self.assertRaises(android.BuildError):android.dart_defines(2326,'')
        flags=android.dart_defines(2326,'synthetic.apps.googleusercontent.com')
        self.assertEqual(flags['AQARI_PRIVATE_IAP'],'true')
        self.assertEqual(flags['API_BASE_URL'],'https://aqariye.com/api')

    def test_public_archive_must_contain_the_public_endpoint_in_every_ABI(self):
        with tempfile.TemporaryDirectory() as d:
            apk=Path(d)/'synthetic.apk'
            write_archive(apk,origin=android.PUBLIC_API_URL)
            self.assertEqual(android.verify_archive(apk,FIREBASE,'public'),4)
            for wrong in (android.API_URL,'https://unrelated.run.app/api'):
                write_archive(apk,origin=wrong)
                with self.assertRaises(android.BuildError):android.verify_archive(apk,FIREBASE,'public')

if __name__=='__main__':unittest.main()
