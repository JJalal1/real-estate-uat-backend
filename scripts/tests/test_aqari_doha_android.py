"""Offline checks for the bound Android Beta profile and installer gates."""

from pathlib import Path
import struct
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari_doha_android as android


FIREBASE = {'projectId': 'synthetic-project', 'senderId': '123456',
            'appId': 'synthetic-app-id', 'apiKey': 'synthetic-client-key'}


def elf(alignment):
    binary = bytearray(120)
    binary[:6] = b'\x7fELF\x02\x01'
    struct.pack_into('<Q', binary, 32, 64)
    struct.pack_into('<HH', binary, 54, 56, 1)
    struct.pack_into('<I', binary, 64, 1)
    struct.pack_into('<Q', binary, 112, alignment)
    return bytes(binary)


def write_archive(path, *, origin=android.API_URL, old_host=b'', alignment=16384, firebase=FIREBASE):
    with zipfile.ZipFile(path, 'w') as apk:
        for abi in android.ABIS:
            native = (b'' if abi == 'armeabi-v7a' else elf(alignment))
            apk.writestr(f'lib/{abi}/libflutter.so', native)
            apk.writestr(f'lib/{abi}/libapp.so', native + origin.encode() + old_host)
        apk.writestr('classes.dex', '\n'.join(firebase.values()))


class DohaAndroidProfileTest(unittest.TestCase):
    def test_profile_pins_doha_and_preserves_private_google_access(self):
        defines = android.dart_defines(2400, 'synthetic-client.apps.googleusercontent.com')
        self.assertEqual(defines['APP_ENVIRONMENT'], 'uat')
        self.assertEqual(defines['API_BASE_URL'], 'https://aqariye.com/api')
        self.assertEqual(defines['APP_SHARE_BASE_URL'], 'https://aqariye.com')
        self.assertEqual(defines['AQARI_PRIVATE_IAP_ORIGIN'], 'https://aqariye.com')
        self.assertEqual(defines['APP_PACKAGE_ID'], 'com.aqer.yemen.uat')
        self.assertNotEqual(defines['APP_PACKAGE_ID'], android.OFFLINE_PACKAGE)
        self.assertEqual(defines['APP_LEGACY_SHARE_ORIGINS'], '')
        for key in ('AQARI_PRIVATE_IAP', 'AQARI_PRIVATE_IAP_GOOGLE', 'AQER_GOOGLE_MAPS_UAT'):
            self.assertEqual(defines[key], 'true')
        for key in ('AQER_TRACE_HTTP', 'AQER_FIREBASE_TELEMETRY', 'AQER_FIREBASE_APP_CHECK_DEBUG',
                    'AQER_FIREBASE_ACCEPTANCE_SMOKE'):
            self.assertEqual(defines[key], 'false')

    def test_profile_requires_a_fresh_version_and_a_google_client_id(self):
        with self.assertRaisesRegex(android.BuildError, 'version code'):
            android.dart_defines(2322, 'synthetic-client.apps.googleusercontent.com')
        with self.assertRaisesRegex(android.BuildError, 'audience'):
            android.dart_defines(2400, 'https://app.aqariye.com')

    def test_overlay_changes_only_the_approved_kotlin_entry(self):
        original = 'plugins {\n    id "org.jetbrains.kotlin.android" version "1.8.22" apply false\n}\n'
        self.assertEqual(android.android_build_settings(original), original.replace('1.8.22', '2.2.20'))
        for metadata in ('', original * 2):
            with self.assertRaises(android.BuildError):
                android.android_build_settings(metadata)

    def test_apk_must_use_the_side_by_side_package_and_release_profile(self):
        good = ("package: name='com.aqer.yemen.uat' versionCode='2400' versionName='0.1.0'\n"
                "sdkVersion:'24'\ntargetSdkVersion:'36'\napplication-label:'عقاري'\n")
        android.android_identity(good, 2400)
        for invalid in (good.replace(android.PACKAGE, android.OFFLINE_PACKAGE),
                        good.replace('2400', '2321'), good.replace('36', '35'),
                        good + 'application-debuggable\n'):
            with self.assertRaises(android.BuildError):
                android.android_identity(invalid, 2400)

    def test_compiled_apk_rejects_wrong_api_legacy_hosts_alignment_and_firebase(self):
        with tempfile.TemporaryDirectory() as test_directory:
            apk = Path(test_directory) / 'synthetic.apk'
            write_archive(apk)
            self.assertEqual(android.verify_archive(apk, FIREBASE), 4)
            cases = ({'origin': 'https://app.aqariye.com/api'},
                     *({'old_host': host} for host in android.LEGACY_HOSTS),
                     {'alignment': 4096}, {'firebase': {**FIREBASE, 'appId': 'different-client'}})
            for case in cases:
                with self.subTest(case=case):
                    write_archive(apk, **case)
                    with self.assertRaises(android.BuildError):
                        android.verify_archive(apk, FIREBASE)


if __name__ == '__main__':
    unittest.main()
