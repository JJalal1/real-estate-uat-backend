import os
from pathlib import Path
import plistlib
import subprocess
import sys
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[1] / "check_ios_google_config.py"
BUNDLE = "com.aqer.yemen.ios.uat"
PROJECT = "synthetic-ios-test-project"
CLIENT_KEY = "synthetic-firebase-client-key"
MAPS_KEY = "AIza" + "M" * 35


def firebase_fixture():
    return {
        "BUNDLE_ID": BUNDLE,
        "PROJECT_ID": PROJECT,
        "GOOGLE_APP_ID": "1:123456789:ios:0123abcdef",
        "GCM_SENDER_ID": "123456789",
        "API_KEY": CLIENT_KEY,
    }


class IosGoogleConfigurationTest(unittest.TestCase):
    def run_preflight(self, *arguments, maps_key=""):
        return subprocess.run(
            [sys.executable, str(SCRIPT), *arguments],
            env={**os.environ, "AQER_IOS_MAPS_API_KEY": maps_key},
            capture_output=True,
            text=True,
        )

    def check_firebase(self, raw, *, expected_project=PROJECT, maps_key=""):
        with tempfile.TemporaryDirectory() as folder:
            plist = Path(folder) / "GoogleService-Info.plist"
            plist.write_bytes(raw)
            arguments = ["--firebase-plist", str(plist), "--bundle-id", BUNDLE,
                         "--expected-firebase-project", expected_project]
            if maps_key:
                arguments.append("--check-maps-key")
            return self.run_preflight(*arguments, maps_key=maps_key)

    def test_xml_and_binary_firebase_configs_plus_maps_key(self):
        for fmt in (plistlib.FMT_XML, plistlib.FMT_BINARY):
            with self.subTest(fmt=fmt):
                result = self.check_firebase(
                    plistlib.dumps(firebase_fixture(), fmt=fmt), maps_key=MAPS_KEY,
                )
                self.assertEqual(0, result.returncode, result.stdout)
                self.assertIn("provider restrictions unchecked", result.stdout)
                self.assertNotIn(CLIENT_KEY, result.stdout + result.stderr)
                self.assertNotIn(MAPS_KEY, result.stdout + result.stderr)

    def test_rejects_cross_platform_or_cross_project_settings(self):
        values = [
            {"BUNDLE_ID": "com.aqer.yemen.uat"},
            {"PROJECT_ID": "different-firebase-project"},
            {"GOOGLE_APP_ID": "1:123456789:android:0123abcdef"},
            {"GCM_SENDER_ID": "9999999"},
        ]
        for mismatch in values:
            with self.subTest(mismatch=mismatch):
                raw = plistlib.dumps(firebase_fixture() | mismatch)
                result = self.check_firebase(raw)
                self.assertEqual(1, result.returncode, result.stdout)
                self.assertNotIn(CLIENT_KEY, result.stdout + result.stderr)

    def test_rejects_malformed_xml_and_embedded_server_credentials_safely(self):
        sensitive = "SENSITIVE_SENTINEL"
        values = [
            b"<?xml version='1.0'?><plist><dict><key>unfinished",
            plistlib.dumps(firebase_fixture() | {"nested": [{"private_key": sensitive}]}),
        ]
        for raw in values:
            result = self.check_firebase(raw)
            self.assertEqual(1, result.returncode, result.stdout)
            self.assertNotIn(sensitive, result.stdout + result.stderr)
            self.assertEqual("", result.stderr)

    def test_checks_maps_independently_and_never_echoes_bad_key(self):
        self.assertEqual(0, self.run_preflight("--check-maps-key", maps_key=MAPS_KEY).returncode)
        candidate = "THIS-KEY-IS-A-SENSITIVE-SENTINEL"
        result = self.run_preflight("--check-maps-key", maps_key=candidate)
        self.assertEqual(1, result.returncode, result.stdout)
        self.assertNotIn(candidate, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
