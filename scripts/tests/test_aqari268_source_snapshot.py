"""Boundaries for a real snapshot tool; no source credentials or network."""
from datetime import datetime, timedelta, timezone
import hashlib
from pathlib import Path
import ssl
import sys
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari268_source_snapshot as tool


class SnapshotBoundaryTests(unittest.TestCase):
    def test_supabase_public_ca_is_pinned_and_hostname_verification_remains_required(self):
        root = Path(__file__).resolve().parents[2]
        cert = root / 'infra/doha/certs/supabase-root-2021.crt'
        fingerprint = hashlib.sha256(ssl.PEM_cert_to_DER_cert(cert.read_text())).hexdigest()
        self.assertEqual(fingerprint, '807025ad50d4ed219d2c9c7d299c004f824eb00cf7f65afef607d07b72e6cafa')
        params = tool.source_parameters('postgresql://postgres.' + tool.SOURCE + ':synthetic@aws-0-eu-central-1.pooler.supabase.com:5432/postgres')
        self.assertEqual(params['sslmode'], 'verify-full')
        self.assertEqual(params['sslrootcert'], '/opt/supabase-root-2021.crt')

    def env(self):
        return {'CLOUD_RUN_JOB': 'aqer-handset-fixture-loader',
                'AQARI268_APPROVED_SOFTWARE': tool.SOFTWARE,
                'AQARI268_APPROVAL_REFERENCE': 'owner-window-approval',
                'AQARI268_OPERATION_DEADLINE_UTC': (datetime.now(timezone.utc) + timedelta(minutes=30)).isoformat()}

    def test_wrong_job_source_missing_approval_and_expired_window_fail_before_credentials(self):
        for key, value in [('CLOUD_RUN_JOB', 'production-job'), ('AQARI268_APPROVED_SOFTWARE', 'old'),
                           ('AQARI268_APPROVAL_REFERENCE', ''), ('AQARI268_OPERATION_DEADLINE_UTC', '2020-01-01T00:00:00+00:00')]:
            with self.subTest(key=key), mock.patch.object(tool, 'runtime_token') as token:
                with self.assertRaises(ValueError):
                    tool.snapshot({**self.env(), key: value})
                token.assert_not_called()

    def test_only_exact_source_and_session_port_with_verified_tls_are_used(self):
        uri = 'postgresql://postgres.' + tool.SOURCE + ':synthetic@aws-0-eu-central-1.pooler.supabase.com:6543/postgres?sslmode=disable'
        params = tool.source_parameters(uri)
        self.assertEqual(params['port'], 5432)
        self.assertEqual(params['sslmode'], 'verify-full')
        self.assertIn('default_transaction_read_only=on', params['options'])
        for wrong in (uri.replace(tool.SOURCE, 'other'), uri.replace('/postgres?', '/other?'),
                      uri.replace('postgresql:', 'https:'), uri.replace(':synthetic@', '@'),
                      uri.replace('.pooler.supabase.com', '.attacker.invalid')):
            with self.subTest(uri=wrong), self.assertRaises(ValueError):
                tool.source_parameters(wrong)

    def test_redirect_refused_before_authorization_or_data_is_forwarded(self):
        with self.assertRaises(ValueError):
            tool.RefuseRedirect().redirect_request(None, None, 307, '', {}, 'https://other.invalid')

    def test_wrong_storage_destination_never_reaches_network(self):
        with mock.patch.object(tool, 'request_json') as request:
            with self.assertRaises(ValueError):
                tool.upload(Path('not-read'), 'other-prefix/object', 'synthetic-token')
            request.assert_not_called()


if __name__ == '__main__':
    unittest.main()
