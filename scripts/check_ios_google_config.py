#!/usr/bin/env python3
"""Check iOS Google setup files locally without contacting Google or printing keys."""

import argparse
import json
import os
from pathlib import Path
import plistlib
import re
from xml.parsers.expat import ExpatError


_MAX_PLIST_BYTES = 65536
_CLIENT_KEY = re.compile(r"[A-Za-z0-9_-]{20,200}")
_MAPS_KEY = re.compile(r"AIza[A-Za-z0-9_-]{35}")
_FIREBASE_APP_ID = re.compile(r"1:([0-9]+):ios:[a-fA-F0-9]{8,64}")
_SERVER_FIELDS = {"private_key", "private_key_id", "client_secret", "refresh_token"}


class ConfigError(ValueError):
    """Safe validation error that contains no source content or input path."""


class _UniquePlistKeys(dict):
    def __setitem__(self, key, value):
        if not isinstance(key, str):
            raise ConfigError("Firebase plist dictionary keys must be strings.")
        if key in self:
            raise ConfigError("Firebase plist contains a duplicate key.")
        super().__setitem__(key, value)


def _contains_server_credentials(value):
    if isinstance(value, dict):
        return bool(_SERVER_FIELDS & {key.lower() for key in value}) or any(
            _contains_server_credentials(child) for child in value.values()
        )
    if isinstance(value, list):
        return any(_contains_server_credentials(child) for child in value)
    return False


def validate_firebase_plist(path, *, bundle_id, project_id=None):
    try:
        with path.open("rb") as source:
            raw = source.read(_MAX_PLIST_BYTES + 1)
    except OSError:
        raise ConfigError("Firebase plist could not be read.") from None
    if not 0 < len(raw) <= _MAX_PLIST_BYTES:
        raise ConfigError("Firebase plist is empty or exceeds the supported size.")
    try:
        config = plistlib.loads(raw, dict_type=_UniquePlistKeys)
        if not isinstance(config, dict):
            raise ConfigError("Firebase plist must contain a dictionary.")
        if _contains_server_credentials(config):
            raise ConfigError("Server credentials are forbidden in an iOS client plist.")
    except ConfigError:
        raise
    except (plistlib.InvalidFileException, ExpatError, ValueError, TypeError,
            OverflowError, RecursionError):
        raise ConfigError("Firebase plist is malformed.") from None

    if not bundle_id or config.get("BUNDLE_ID") != bundle_id:
        raise ConfigError("Firebase plist does not match the selected iOS bundle ID.")
    project = config.get("PROJECT_ID")
    if not isinstance(project, str) or not project or project.strip() != project:
        raise ConfigError("Firebase project ID is missing or invalid.")
    if project_id is not None and project != project_id:
        raise ConfigError("Firebase plist does not match the server FCM project.")
    app_id = config.get("GOOGLE_APP_ID")
    ios_app_id = _FIREBASE_APP_ID.fullmatch(app_id) if isinstance(app_id, str) else None
    if ios_app_id is None or ios_app_id[1] != config.get("GCM_SENDER_ID"):
        raise ConfigError("Firebase iOS app ID does not match its sender.")
    key = config.get("API_KEY")
    if not isinstance(key, str) or _CLIENT_KEY.fullmatch(key) is None:
        raise ConfigError("Firebase client API key is missing or invalid.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--firebase-plist", type=Path)
    parser.add_argument("--bundle-id", help="The iOS Bundle ID used by Xcode")
    parser.add_argument("--expected-firebase-project", help="The server FCM_PROJECT_ID")
    parser.add_argument("--check-maps-key", action="store_true",
                        help="Check the format of AQER_IOS_MAPS_API_KEY from the environment")
    options = parser.parse_args()
    if options.firebase_plist and not options.bundle_id:
        parser.error("--firebase-plist requires --bundle-id.")
    if options.expected_firebase_project and not options.firebase_plist:
        parser.error("--expected-firebase-project requires --firebase-plist.")
    if not (options.firebase_plist or options.check_maps_key):
        parser.error("Select --firebase-plist, --check-maps-key, or both.")

    checks = {}
    try:
        if options.firebase_plist:
            validate_firebase_plist(
                options.firebase_plist,
                bundle_id=options.bundle_id,
                project_id=options.expected_firebase_project,
            )
            checks["firebase_plist"] = (
                "valid format, bundle ID and server project"
                if options.expected_firebase_project
                else "valid format and bundle ID"
            )
        if options.check_maps_key:
            if not _MAPS_KEY.fullmatch(os.environ.get("AQER_IOS_MAPS_API_KEY", "")):
                raise ConfigError(
                    "AQER_IOS_MAPS_API_KEY is missing or has invalid Google API key format."
                )
            checks["maps_key"] = "format valid; provider restrictions unchecked"
    except ConfigError as error:
        print(json.dumps({"status": "rejected", "reason": str(error)}))
        return 1
    print(json.dumps({"status": "validated", **checks}))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
