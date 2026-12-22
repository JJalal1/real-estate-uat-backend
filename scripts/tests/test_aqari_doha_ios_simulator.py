import copy
import hashlib
import importlib.util
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location("ios_simulator", Path(__file__).parents[1] / "aqari_doha_ios_simulator.py")
ios = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ios)


class SimulatorAcceptanceGuards(unittest.TestCase):
    def setUp(self):
        self.native = "982331876719-native-test.apps.googleusercontent.com"
        self.server = "982331876719-server-test.apps.googleusercontent.com"
        self.values = {"AQARI_IOS_OAUTH_CLIENT_ID": self.native, "AQARI_DOHA_IAP_AUDIENCE": self.server}
        self.native_pin = patch.object(ios, "IOS_OAUTH_SHA256", hashlib.sha256(self.native.encode()).hexdigest())
        self.server_pin = patch.object(ios, "IAP_AUDIENCE_SHA256", hashlib.sha256(self.server.encode()).hexdigest())
        self.native_pin.start(); self.server_pin.start()
        self.addCleanup(self.native_pin.stop); self.addCleanup(self.server_pin.stop)

    def config(self):
        return ios.oauth_configuration(self.values)

    def test_existing_approved_clients_have_a_native_callback(self):
        self.assertEqual(self.config()["callback"], "com.googleusercontent.apps.982331876719-native-test")

    def test_missing_native_reference_fails_closed(self):
        with self.assertRaisesRegex(SystemExit, "AQARI_IOS_OAUTH_CLIENT_ID"):
            ios.oauth_configuration({"AQARI_DOHA_IAP_AUDIENCE": self.server})

    def test_missing_audience_fails_closed(self):
        with self.assertRaisesRegex(SystemExit, "AQARI_DOHA_IAP_AUDIENCE"):
            ios.oauth_configuration({"AQARI_IOS_OAUTH_CLIENT_ID": self.native})

    def test_old_simulator_only_audience_is_rejected(self):
        with self.assertRaises(SystemExit):
            ios.oauth_configuration({**self.values, "AQARI_DOHA_IAP_AUDIENCE": "simulator-only.apps.googleusercontent.com"})

    def test_unapproved_well_formed_client_is_rejected(self):
        with self.assertRaisesRegex(SystemExit, "approved client pin"):
            ios.oauth_configuration({**self.values, "AQARI_IOS_OAUTH_CLIENT_ID": self.server})

    def test_binding_is_added_without_changing_existing_links_or_other_fields(self):
        before = {"CFBundleURLTypes": [{"CFBundleURLSchemes": ["realestate"]}], "Unrelated": ["preserve"]}
        frozen = copy.deepcopy(before)
        after = ios.google_plist(before, self.config())
        self.assertEqual(before, frozen)
        self.assertEqual(after["Unrelated"], ["preserve"])
        self.assertEqual(after["GIDClientID"], self.native)
        self.assertEqual(after["GIDServerClientID"], self.server)
        ios.verify_google_plist(after, self.config())

    def test_existing_different_client_is_not_replaced(self):
        with self.assertRaisesRegex(SystemExit, "Refusing to replace"):
            ios.google_plist({"GIDClientID": self.server}, self.config())

    def test_repeated_binding_does_not_duplicate_google_callback(self):
        one = ios.google_plist({"CFBundleURLTypes": [{"CFBundleURLSchemes": ["realestate"]}]}, self.config())
        self.assertEqual(ios.google_plist(one, self.config()), one)

    def test_built_app_missing_callback_is_rejected(self):
        info = {"GIDClientID": self.native, "GIDServerClientID": self.server, "CFBundleURLTypes": [{"CFBundleURLSchemes": ["realestate"]}]}
        with self.assertRaises(SystemExit):
            ios.verify_google_plist(info, self.config())

    def test_built_app_that_loses_existing_link_is_rejected(self):
        info = ios.google_plist({}, self.config())
        with self.assertRaises(SystemExit):
            ios.verify_google_plist(info, self.config())

    def test_manifest_detects_a_changed_installer_file(self):
        with tempfile.TemporaryDirectory() as folder:
            app = Path(folder) / "Runner.app"; app.mkdir()
            (app / "Runner").write_bytes(b"original simulated binary")
            before = ios.bundle_manifest(app)
            (app / "Runner").write_bytes(b"modified simulated binary")
            self.assertNotEqual(before, ios.bundle_manifest(app))

    @unittest.skipIf(os.name == "nt", "Symlink creation requires host permissions on Windows")
    def test_manifest_rejects_a_symbolic_link_outside_the_app(self):
        with tempfile.TemporaryDirectory() as folder:
            app = Path(folder) / "Runner.app"; app.mkdir()
            outside = Path(folder) / "outside"; outside.write_bytes(b"must not be read")
            (app / "escape").symlink_to(outside)
            with self.assertRaises(SystemExit):
                ios.bundle_manifest(app)


if __name__ == "__main__":
    unittest.main()
