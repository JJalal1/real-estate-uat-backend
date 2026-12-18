import importlib.util
import os
from pathlib import Path
import subprocess
import sys
import unittest
from urllib.parse import quote

SCRIPT=Path(__file__).resolve().parents[1]/'check_ios_db_secret.py'
SPEC=importlib.util.spec_from_file_location('check_ios_db_secret',SCRIPT)
MODULE=importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MODULE)


class SecretBindingTest(unittest.TestCase):
    project='abcdefghijklmnopqrst'
    marker='SYNTHETIC-SECRET-MUST-NOT-APPEAR'

    def url(self, password=None):
        return 'postgresql://postgres.'+self.project+':'+quote(password or self.marker,safe='')+'@aws-0-eu-central-1.pooler.supabase.com:5432/postgres?sslmode=require'

    def test_missing_secret_fails_clearly(self):
        env=os.environ.copy()
        env.pop('AQER_IOS_UAT_DB_URL',None)
        env.pop('AQER_IOS_UAT_SUPABASE_PROJECT_REF',None)
        result=subprocess.run([sys.executable,'-B',str(SCRIPT)],env=env,capture_output=True,text=True)
        self.assertEqual(result.returncode,1)
        self.assertIn('AQER_IOS_UAT_DB_URL is required',result.stderr)

    def test_encoded_delimiters_are_valid(self):
        self.assertIsNone(MODULE.validate(self.url('synthetic#?/@+%'),self.project))

    def test_wrong_project_and_missing_binding_rejected(self):
        self.assertIsNotNone(MODULE.validate(self.url(),'foreignproject000000'))
        self.assertIsNotNone(MODULE.validate(self.url(),''))

    def test_target_overrides_and_unsafe_transport_rejected(self):
        for value in [self.url().replace('sslmode=require','sslmode=disable'),self.url()+'&host=example.invalid',self.url()+'&sslmode=require',self.url().replace('5432','6543'),self.url().replace('/postgres?','/another?'),self.url().replace('pooler.supabase.com','example.invalid'),self.url()+'#fragment']:
            with self.subTest(case='invalid binding'):
                self.assertIsNotNone(MODULE.validate(value,self.project))

    def test_missing_placeholder_and_control_password_rejected(self):
        for password in ['PUT_PASSWORD_HERE','[YOUR-DATABASE-PASSWORD]','synthetic\nline']:
            self.assertIsNotNone(MODULE.validate(self.url(password),self.project))

    def test_success_and_failure_never_log_the_secret(self):
        for value in [self.url(),self.url().replace(':5432/',':bad/')]:
            env={**os.environ,'AQER_IOS_UAT_DB_URL':value,'AQER_IOS_UAT_SUPABASE_PROJECT_REF':self.project}
            result=subprocess.run([sys.executable,'-B',str(SCRIPT)],env=env,capture_output=True,text=True)
            self.assertNotIn(self.marker,result.stdout+result.stderr)
            self.assertNotIn(value,result.stdout+result.stderr)
            self.assertEqual(result.returncode,0 if value==self.url() else 1)


if __name__=='__main__':
    unittest.main()
