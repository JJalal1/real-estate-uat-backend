"""Offline review of a preparation manifest. Does not deploy or authorize execution.

This check is deliberately not connected to any workflow. Passing it means that
the preparation remains guarded, not that an acceptance environment is running.
"""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess


APPROVED_SHA = "73e2c8ad149ab21d72fdca1998d1c414317f8c74"
DEFAULT_MANIFEST = "infra/doha/aqari-private-acceptance-20261211.json"
AUTHORIZATIONS = {
    "operating_window_approved", "build_authorized", "test_sql_start_authorized",
    "data_copy_authorized", "service_activation_authorized", "provider_send_authorized",
    "public_release_authorized", "production_traffic_authorized",
}
REQUIRED_PINS = {
    "infra/doha/c04-build-recipe.json",
    "backend-api-runtime/composer.lock", "backend-api-runtime/Dockerfile.uat",
    "backend-api-runtime/docker/uat-entrypoint.sh",
    "backend-api-runtime/config/cloud_events.php",
    "backend-api-runtime/config/gemini.php",
    "mobile_app/pubspec.lock", "mobile_app/android/app/build.gradle",
    "mobile_app/ios/Podfile", "mobile_app/ios/Runner/PrivacyInfo.xcprivacy",
    ".github/workflows/apple-ios.yml", "scripts/check_ios_db_secret.py",
    "web/aqer-yemen/dist/web-auth.js", "web/aqer-yemen/dist/web-live.js",
}
DISABLED_FLAGS = {
    "APP_DEBUG", "DB_PERSISTENT", "UAT_RUN_MIGRATIONS", "UAT_DEMO_SEED_ENABLED",
    "UAT_CITY_DEMO_SEED_ENABLED", "PUSH_NOTIFICATIONS_ENABLED", "GEMINI_ENABLED",
    "AQER_WEB_SESSION_ENABLED", "AQER_CLOUD_EVENTS_DISPATCH",
    "AQER_CLOUD_EVENTS_RECEIVE", "AQER_CLOUD_EVENTS_WORKER_ONLY",
    "AQER_GCS_DRAFT_UPLOADS", "AQER_CLOUD_PUSH", "AQER_CLOUD_AVAILABILITY",
    "AQER_CLOUD_AVAILABILITY_PER_LISTING", "AQER_SEMANTIC_EXPERIMENT",
    "AQER_MANAGER_ASSISTANT_ENABLED", "GEMINI_PRIVATE_SUPPORT_TEXT_APPROVED",
    "GEMINI_PRIVATE_SUPPORT_IMAGES_APPROVED", "FCM_WEB_PUSH_ENABLED",
    "UAT_TEST_OTP_ENABLED",
}


def canonical_digest(content: bytes) -> str:
    text = content.decode("utf-8-sig").replace("\r\n", "\n")
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def validate(manifest: dict, root: Path, *, verify_source: bool = True) -> list[str]:
    """Return safe field/path errors without including potential secret values."""
    errors: list[str] = []

    def require(condition: bool, message: str) -> None:
        if not condition:
            errors.append(message)

    require(manifest.get("purpose") == "private-acceptance-preparation-only", "invalid purpose")
    source = manifest.get("source", {})
    require(source.get("approved_sha") == APPROVED_SHA, "approved source SHA differs")
    require(source.get("approved_pr") == 261, "approved source PR differs")
    auth = manifest.get("authorization", {})
    require(set(auth) == AUTHORIZATIONS, "authorization guard set differs")
    require(all(auth.get(k) is False for k in AUTHORIZATIONS), "execution remains unapproved")

    resources = manifest.get("resources", {})
    required_resources = {
        "project": "aqer-yemen", "region": "me-central1",
        "api_service": "aqer-doha-preview", "proposed_worker_service": "aqer-handset-test",
        "test_sql_instance": "aqer-doha-load-pg", "test_database": "aqer_doha_handset_test",
        "test_media_bucket": "aqer-yemen-doha-handset-test",
        "protected_main_sql_instance": "aqer-posttgres",
        "protected_main_media_bucket": "aqer-yemen-media",
        "new_run_or_sql_or_bucket_resources": False,
    }
    for key, expected in required_resources.items():
        require(resources.get(key) == expected, "protected resource mismatch: " + key)

    profile = manifest.get("api_profile", {})
    for key, expected in {
        "cpu": 2, "memory_gib": 4, "min_instances": 0, "max_instances": 8,
        "concurrency": 20, "apache_workers": 20, "request_based_billing": True,
        "public_iam": False, "candidate_traffic_percent": 0,
    }.items():
        require(profile.get(key) == expected, "API profile mismatch: " + key)
    worker = manifest.get("worker_profile", {})
    for key, expected in {"min_instances": 0, "max_instances": 1, "concurrency": 2,
                          "public_iam": False, "request_based_billing": True}.items():
        require(worker.get(key) == expected, "worker profile mismatch: " + key)

    environment = manifest.get("api_environment", {})
    for key in DISABLED_FLAGS:
        require(environment.get(key) == "false", "disabled flag changed: " + key)
    for key, expected in {
        "APP_ENV": "staging", "DB_CONNECTION": "pgsql",
        "DB_HOST": "/cloudsql/aqer-yemen:me-central1:aqer-doha-load-pg",
        "DB_DATABASE": "aqer_doha_handset_test", "DB_USERNAME": "aqer_doha_preview_api",
        "MAIL_MAILER": "array", "AQER_APACHE_MAX_REQUEST_WORKERS": "20",
        "AQER_FIREBASE_APP_CHECK_MODE": "off",
    }.items():
        require(environment.get(key) == expected, "environment mismatch: " + key)

    database = manifest.get("database", {})
    require(database.get("engine") == "POSTGRES_17", "database engine changed")
    require(database.get("tier") == "db-custom-2-8192", "database size changed")
    require(database.get("persistent_connections") is False, "persistent DB connections enabled")
    require(database.get("repeat_restore_on_software_update") is False, "repeat restores enabled")
    require(database.get("migration_automatic_on_boot") is False, "boot migration enabled")
    require(database.get("vector_index_approved") is False, "unmeasured vector index approved")
    guards = manifest.get("guards", {})
    for key, expected in {"test_sql": "STOPPED/NEVER", "queue": "PAUSED",
                          "scheduler": "PAUSED", "legacy_worker_instances": 0,
                          "keep_render_and_supabase": True}.items():
        require(guards.get(key) == expected, "operating guard mismatch: " + key)

    bindings = manifest.get("bindings", {})
    require(bindings.get("oidc_required") is True, "worker OIDC gate removed")
    require(bindings.get("hmac_required") is True, "worker HMAC gate removed")
    require(bindings.get("hmac_min_bytes", 0) >= 32, "HMAC entropy requirement weakened")
    require(bindings.get("secret_payloads_in_recipe") is False, "secret payloads allowed")
    release = manifest.get("release_pipeline", {})
    require(release.get("pull_request_secrets") is False, "PR secrets allowed")
    require(release.get("new_workflow_dispatched_now") is False, "workflow dispatch claimed")
    require(release.get("oidc_no_service_account_key") is True, "service-account key allowed")
    require(release.get("source_allowlist_exact_sha_required") is True, "source gate removed")
    require(manifest.get("mobile_build", {}).get("source_sha") == APPROVED_SHA,
            "mobile source SHA differs")
    require(manifest.get("mobile_build", {}).get("android", {}).get("debug_signing_fallback")
            is False, "debug signing fallback enabled")
    require(bool(manifest.get("acceptance_blockers")), "pending acceptance blockers omitted")

    # Reject embedded credential forms, but report only the category, never a value.
    serialized = json.dumps(manifest)
    for pattern in (r"(?:postgres(?:ql)?|https?)://[^\s\"/]+:[^\s\"/]+@",
                    r"-----BEGIN [A-Z ]*PRIVATE KEY-----", r"AIza[0-9A-Za-z_-]{30,}"):
        require(re.search(pattern, serialized) is None, "credential-shaped literal found")

    pins = source.get("file_sha256", {})
    require(REQUIRED_PINS <= set(pins), "required source pins missing")
    if verify_source:
        for relative, expected in pins.items():
            path = (root / relative).resolve()
            if not path.is_relative_to(root.resolve()) or not path.is_file():
                errors.append("pinned source file missing or outside repository")
                continue
            if not re.fullmatch(r"[0-9a-f]{64}", str(expected)):
                errors.append("invalid source digest: " + relative)
                continue
            require(canonical_digest(path.read_bytes()) == expected, "source drift: " + relative)
            result = subprocess.run(
                ["git", "-c", "safe.directory=" + root.as_posix(), "-C", str(root),
                 "show", APPROVED_SHA + ":" + relative], capture_output=True, check=False,
            )
            require(result.returncode == 0, "approved source blob unavailable: " + relative)
            if result.returncode == 0:
                require(canonical_digest(result.stdout) == expected,
                        "digest differs from approved blob: " + relative)
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", default=DEFAULT_MANIFEST)
    parser.add_argument("--require-acceptance-ready", action="store_true")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    try:
        manifest = json.loads((root / args.manifest).read_text(encoding="utf-8"))
        errors = validate(manifest, root)
    except (OSError, ValueError, TypeError) as error:
        print(json.dumps({"preparation_valid": False, "error_type": type(error).__name__}))
        return 1
    print(json.dumps({
        "preparation_valid": not errors, "source_sha": APPROVED_SHA,
        "pinned_files_checked": len(manifest.get("source", {}).get("file_sha256", {})),
        "acceptance_ready": False, "operational_actions_performed": False,
        "errors": errors, "pending": manifest.get("acceptance_blockers", []),
        "scope": "offline check only; not wired to a deployment workflow",
    }, ensure_ascii=False, indent=2))
    return 1 if errors else (2 if args.require_acceptance_ready else 0)


if __name__ == "__main__":
    raise SystemExit(main())
