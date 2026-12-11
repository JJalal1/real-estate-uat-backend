"""Regression tests for accidental execution, source drift and production targeting."""
import copy
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from types import SimpleNamespace

from check_aqari_private_preparation import canonical_digest, validate

ROOT = Path(__file__).resolve().parents[1]


class PrivatePreparationTest(unittest.TestCase):
    def setUp(self):
        self.manifest = json.loads((ROOT / "infra/doha/aqari-private-acceptance-20261211.json")
                                   .read_text(encoding="utf-8"))

    def check(self):
        return validate(self.manifest, ROOT, verify_source=False)

    def test_preparation_is_guarded_but_not_authorized(self):
        self.assertEqual([], self.check())
        self.assertTrue(all(value is False for value in self.manifest["authorization"].values()))

    def test_any_execution_authorization_requires_another_review(self):
        for key in self.manifest["authorization"]:
            with self.subTest(key=key):
                candidate = copy.deepcopy(self.manifest)
                candidate["authorization"][key] = True
                self.assertIn("execution remains unapproved", validate(candidate, ROOT, verify_source=False))

    def test_production_database_cannot_be_substituted(self):
        self.manifest["api_environment"]["DB_HOST"] = "/cloudsql/aqer-yemen:me-central1:aqer-posttgres"
        self.assertIn("environment mismatch: DB_HOST", self.check())

    def test_public_iam_or_warm_capacity_is_rejected(self):
        self.manifest["api_profile"].update(public_iam=True, min_instances=1)
        self.assertIn("API profile mismatch: public_iam", self.check())
        self.assertIn("API profile mismatch: min_instances", self.check())

    def test_provider_send_or_boot_migration_is_rejected(self):
        for key in ("GEMINI_ENABLED", "PUSH_NOTIFICATIONS_ENABLED", "UAT_RUN_MIGRATIONS"):
            with self.subTest(key=key):
                candidate = copy.deepcopy(self.manifest)
                candidate["api_environment"][key] = "true"
                self.assertIn("disabled flag changed: " + key,
                              validate(candidate, ROOT, verify_source=False))

    def test_missing_source_pin_is_rejected(self):
        del self.manifest["source"]["file_sha256"]["mobile_app/pubspec.lock"]
        self.assertIn("required source pins missing", self.check())

    def test_digest_cannot_be_rewritten_to_hide_unapproved_source(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            relative = "backend-api-runtime/Dockerfile.uat"
            path = root / relative
            path.parent.mkdir(parents=True)
            path.write_text("changed local source\n", encoding="utf-8")
            self.manifest["source"]["file_sha256"] = {relative: canonical_digest(path.read_bytes())}
            with patch("check_aqari_private_preparation.subprocess.run", return_value=SimpleNamespace(
                    returncode=0, stdout=b"approved source\n")):
                self.assertIn("digest differs from approved blob: " + relative,
                              validate(self.manifest, root))

    def test_embedded_credentials_are_rejected_without_echo(self):
        self.manifest["unapproved_value"] = "postgresql://fixture:dummy-secret@invalid.example/test"
        errors = self.check()
        self.assertIn("credential-shaped literal found", errors)
        self.assertNotIn("dummy-secret", json.dumps(errors))

    def test_both_worker_gates_are_required(self):
        self.manifest["bindings"].update(oidc_required=False, hmac_required=False)
        self.assertIn("worker OIDC gate removed", self.check())
        self.assertIn("worker HMAC gate removed", self.check())

    def test_canonical_digest_is_stable_across_windows_line_endings(self):
        self.assertEqual(canonical_digest(b"a\r\nb\r\n"), canonical_digest(b"a\nb\n"))


if __name__ == "__main__":
    unittest.main()
