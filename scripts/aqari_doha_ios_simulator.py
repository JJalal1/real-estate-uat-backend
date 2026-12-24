"""Build-time iOS simulator overlays and startup evidence for the Doha source."""

import argparse
import base64
import binascii
import hashlib
import json
import os
import plistlib
import re
import subprocess
import time
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
IOS = ROOT / "mobile_app/ios"
IOS_BASELINE = "d53482ca4cac350fb1c0c9e7327a3e50d24d7553"
FLUTTER_SOURCE = "01292477d65d2477e524f551b267769875cfcc83"
SOURCE_TREES = {
    "mobile_app": "78be4b68667252f81378aede1e09b6810fe5e15c",
    "backend-api-runtime": "610ecb268421730d52379c9e07702655e8e9529b",
    "web": "545f0b2d7e58e5079e0712e35776fae5e9d71d1b",
}
PODSPEC = "infra/doha/pods/FirebaseCoreInternal-11.15.0.podspec.json"
PODSPEC_SHA = "5402fcd309d79e896cc53288c9ca1c1b2629680f5463616f37c9dadd0fcb8eb0"
PODSPEC_SOURCE = (
    "https://github.com/CocoaPods/Specs/blob/af9844056036df213f8f6acdb1f7a265f250fbfc"
    "/Specs/7/9/1/FirebaseCoreInternal/11.15.0/FirebaseCoreInternal.podspec.json"
)
IOS_OAUTH_SHA256 = "c7446d11ea7fed58229a61a0da80988083fcad68230edb2e00978174a4dc9d47"
IAP_AUDIENCE_SHA256 = "326a5493b29b550688e82a4701b002025bc712417dff847c336cdb9780e32ec1"


def service_configuration(environment=None):
    values = os.environ if environment is None else environment
    encoded = values.get("AQER_UAT_GOOGLE_SERVICE_INFO_PLIST_BASE64", "")
    if not encoded or len(encoded) > 131072:
        raise SystemExit("Missing approved configuration reference: AQER_UAT_GOOGLE_SERVICE_INFO_PLIST_BASE64")
    try:
        raw = base64.b64decode("".join(encoded.split()), validate=True)
        if len(raw) > 65536:
            raise ValueError("oversized plist")
        client = plistlib.loads(raw)
    except (binascii.Error, ValueError, plistlib.InvalidFileException):
        raise SystemExit("Invalid approved Firebase plist reference") from None
    if (not isinstance(client, dict) or client.get("BUNDLE_ID") != "com.aqer.yemen.ios.uat" or
            client.get("PROJECT_ID") != "aqer-yemen" or client.get("GCM_SENDER_ID") != "982331876719" or
            not str(client.get("GOOGLE_APP_ID", "")).startswith("1:982331876719:ios:") or
            not re.fullmatch(r"AIza[A-Za-z0-9_-]{35}", str(client.get("API_KEY", "")))):
        raise SystemExit("The client does not match the approved iOS Firebase identity")
    maps_key = values.get("AQER_UAT_GOOGLE_MAPS_IOS_KEY", "")
    if not re.fullmatch(r"AIza[A-Za-z0-9_-]{35}", maps_key):
        raise SystemExit("Missing or invalid approved configuration reference: AQER_UAT_GOOGLE_MAPS_IOS_KEY")
    return {"firebase_bytes": raw, "maps_key": maps_key}


def sha256_file(path):
    with Path(path).open("rb") as source:
        return hashlib.file_digest(source, "sha256").hexdigest()


def oauth_configuration(environment=None):
    values = os.environ if environment is None else environment
    names = ("AQARI_IOS_OAUTH_CLIENT_ID", "AQARI_DOHA_IAP_AUDIENCE")
    expected = (IOS_OAUTH_SHA256, IAP_AUDIENCE_SHA256)
    clients = []
    for name, digest in zip(names, expected):
        value = values.get(name, "")
        if not re.fullmatch(r"982331876719-[a-zA-Z0-9_-]+\.apps\.googleusercontent\.com", value):
            raise SystemExit(f"Missing or invalid approved configuration reference: {name}")
        if hashlib.sha256(value.encode()).hexdigest() != digest:
            raise SystemExit(f"Configuration reference does not match the approved client pin: {name}")
        clients.append(value)
    if clients[0] == clients[1]:
        raise SystemExit("Native and server OAuth clients must be distinct")
    return {"client": clients[0], "audience": clients[1], "callback": ".".join(reversed(clients[0].split(".")))}


def google_plist(original, configuration):
    # Add Google's existing client without replacing the application's links.
    result = dict(original)
    for key, value in (("GIDClientID", configuration["client"]), ("GIDServerClientID", configuration["audience"])):
        if key in result and result[key] != value:
            raise SystemExit(f"Refusing to replace a different native OAuth binding: {key}")
        result[key] = value
    groups = list(result.get("CFBundleURLTypes", []))
    callbacks = [scheme for group in groups for scheme in group.get("CFBundleURLSchemes", [])]
    if configuration["callback"] not in callbacks:
        groups.append({"CFBundleTypeRole": "Editor", "CFBundleURLName": "aqari-approved-google-sign-in", "CFBundleURLSchemes": [configuration["callback"]]})
    result["CFBundleURLTypes"] = groups
    return result


def verify_google_plist(identity, configuration):
    schemes = [scheme for row in identity.get("CFBundleURLTypes", []) for scheme in row.get("CFBundleURLSchemes", [])]
    if (identity.get("GIDClientID") != configuration["client"] or
            identity.get("GIDServerClientID") != configuration["audience"] or
            configuration["callback"] not in schemes or "realestate" not in schemes):
        raise SystemExit("Built native Google configuration or existing deep link did not match")


def verify_configuration():
    oauth_configuration()
    policy = json.loads((ROOT / "docs/PUBLIC_UAT_DELIVERY.json").read_text())
    recipient = ROOT / policy["recipient_certificate"]
    if (policy.get("repository") != "JJalal1/real-estate-uat-backend" or
            policy.get("plaintext_public_artifacts") is not False or recipient.is_symlink() or
            not recipient.resolve().is_relative_to(ROOT) or sha256_file(recipient) != policy["recipient_sha256"]):
        raise SystemExit("Approved encrypted-delivery recipient is required")
    print("Approved native OAuth, IAP audience and delivery recipient verified; no client secret is needed")


def command(*args, timeout=60):
    return subprocess.check_output(args, cwd=ROOT, timeout=timeout, text=True).strip()


def proof_directory():
    return Path(os.environ["RUNNER_TEMP"]) / "aqari-ios-proof"


def verify_source():
    for path, expected in SOURCE_TREES.items():
        if command("git", "rev-parse", f"HEAD:{path}") != expected:
            raise SystemExit(f"Unexpected Doha source tree for {path}")
    print(f"Verified simulator trees from iOS baseline {IOS_BASELINE} and Flutter source {FLUTTER_SOURCE}")


def insert_after(content, anchor, addition, count=1):
    if content.count(anchor) != count or addition in content:
        raise SystemExit(f"Unexpected iOS build configuration at {anchor.strip()}")
    return content.replace(anchor, anchor + addition)


def configure():
    configuration = oauth_configuration()
    services = service_configuration()
    spec = ROOT / PODSPEC
    actual = hashlib.sha256(spec.read_bytes()).hexdigest()
    if actual != PODSPEC_SHA:
        raise SystemExit("The official Firebase 11.15.0 fallback spec changed")

    # The CocoaPods CDN omitted this existing transitive dependency in the
    # previous build. Reuse the verified official spec at the same version.
    podfile = IOS / "Podfile"
    podfile.write_text(
        insert_after(
            podfile.read_text(),
            "  pod 'FirebaseMessaging', '11.15.0'\n",
            f"  pod 'FirebaseCoreInternal', :podspec => '../../{PODSPEC}'\n",
        )
    )

    # Preapply the two migrations made by the pinned Flutter SDK in this build.
    scheme = IOS / "Runner.xcodeproj/xcshareddata/xcschemes/Runner.xcscheme"
    contents = insert_after(
        scheme.read_text(),
        '      debugServiceExtension = "internal"\n',
        '      enableGPUValidationMode = "1"\n',
    )
    scheme.write_text(
        insert_after(
            contents,
            '      selectedLauncherIdentifier = "Xcode.DebuggerFoundation.Launcher.LLDB"\n',
            '      customLLDBInitFile = "$(SRCROOT)/Flutter/ephemeral/flutter_lldbinit"\n',
            count=2,
        )
    )
    domain = os.environ["DOHA_ORIGIN"].removeprefix("https://")
    inputs = proof_directory().parent / "aqari-ios-private-inputs"
    inputs.mkdir(mode=0o700)
    firebase = inputs / "GoogleService-Info.plist"
    firebase.write_bytes(services["firebase_bytes"])
    firebase.chmod(0o600)
    (IOS / "Flutter/Aqer.local.xcconfig").write_text(
        f"AQER_IOS_ASSOCIATED_DOMAIN = {domain}\n"
        f"AQER_IOS_FIREBASE_PLIST = {firebase}\n"
        f"AQER_IOS_MAPS_API_KEY = {services['maps_key']}\n"
    )
    info = IOS / "Runner/Info.plist"
    identity = google_plist(plistlib.loads(info.read_bytes()), configuration)
    info.write_bytes(plistlib.dumps(identity, sort_keys=False))
    expected = {"bundle_id": "com.aqer.yemen.ios.uat", "project_id": "aqer-yemen",
                "firebase_plist_sha256": sha256_file(firebase),
                "maps_key_sha256": hashlib.sha256(services["maps_key"].encode()).hexdigest(),
                "OAuth_and_IAP_bindings_changed": False, "APNs_delivery_tested": False}
    (proof_directory() / "SERVICE_CONFIGURATION.json").write_text(json.dumps(expected, indent=2) + "\n")


def boot():
    devices = json.loads(command("xcrun", "simctl", "list", "devices", "available", "-j"))
    for runtime, rows in sorted(devices["devices"].items(), reverse=True):
        if ".iOS-" not in runtime:
            continue
        for device in rows:
            if device["name"].startswith("iPhone") and device["isAvailable"]:
                if device["state"] != "Booted":
                    command("xcrun", "simctl", "boot", device["udid"], timeout=90)
                path = proof_directory().parent / "aqari-ios-device.json"
                path.write_text(json.dumps({**device, "runtime": runtime}))
                print(f'Boot started for {device["name"]} on {runtime}')
                return
    raise SystemExit("No iPhone Simulator runtime is available")


def bundle_manifest(app):
    root = Path(app).resolve()
    records = []
    for path in sorted(root.rglob("*")):
        relative = path.relative_to(root).as_posix()
        if path.is_symlink():
            if not path.resolve().is_relative_to(root):
                raise SystemExit("App bundle contains an escaping symbolic link")
            records.append((relative, "link", os.readlink(path)))
        elif path.is_file():
            records.append((relative, "file", sha256_file(path)))
    return hashlib.sha256(json.dumps(records, separators=(",", ":")).encode()).hexdigest()


def archive_app(app, proof, build):
    archive = proof.parent / f"AQARI-{build}-iOS-Simulator.zip"
    if archive.exists():
        raise SystemExit("Refusing to replace an existing simulator archive")
    before = bundle_manifest(app)
    command("ditto", "-c", "-k", "--sequesterRsrc", "--keepParent", str(app), str(archive), timeout=180)
    destination = proof.parent / f"aqari-install-exact-{build}"
    if destination.exists():
        raise SystemExit("An exact-install directory already exists")
    destination.mkdir(mode=0o700)
    command("ditto", "-x", "-k", str(archive), str(destination), timeout=180)
    extracted = destination / "Runner.app"
    if bundle_manifest(extracted) != before:
        raise SystemExit("Archived simulator app does not match the app being installed")
    return archive, extracted, before


def seal_archive(archive, proof):
    policy = json.loads((ROOT / "docs/PUBLIC_UAT_DELIVERY.json").read_text())
    recipient = ROOT / policy["recipient_certificate"]
    if recipient.is_symlink() or not recipient.resolve().is_relative_to(ROOT) or sha256_file(recipient) != policy["recipient_sha256"]:
        raise SystemExit("Approved delivery recipient changed")
    binary = os.environ.get("AQARI_OPENSSL_BIN", "openssl")
    if not command(binary, "version").startswith("OpenSSL 3."):
        raise SystemExit("OpenSSL 3 is required for the approved encrypted delivery format")
    sealed = proof / "AQARI-iOS-Simulator.zip.cms"
    command(binary, "cms", "-encrypt", "-binary", "-aes-256-gcm", "-outform", "DER", "-recip", str(recipient),
            "-keyopt", "rsa_padding_mode:oaep", "-keyopt", "rsa_oaep_md:sha256", "-in", str(archive), "-out", str(sealed), timeout=180)
    return sealed


def smoke():
    proof = proof_directory()
    configuration = oauth_configuration()
    build = os.environ["BUILD_NUMBER"]
    bundle = os.environ["IOS_BUNDLE_ID"]
    api_url = os.environ["DOHA_ORIGIN"] + "/api"
    app = ROOT / "mobile_app/build/ios/iphonesimulator/Runner.app"
    identity = plistlib.loads((app / "Info.plist").read_bytes())
    expected = {
        "CFBundleIdentifier": bundle,
        "CFBundleVersion": build,
        "CFBundleSupportedPlatforms": ["iPhoneSimulator"],
    }
    for key, value in expected.items():
        if identity.get(key) != value:
            raise SystemExit(f"Simulator app has an unexpected {key}")
    verify_google_plist(identity, configuration)
    if (app / "embedded.mobileprovision").exists():
        raise SystemExit("Simulator app unexpectedly contains a device profile")
    services = json.loads((proof / "SERVICE_CONFIGURATION.json").read_text())
    firebase = app / "GoogleService-Info.plist"
    if not firebase.is_file() or sha256_file(firebase) != services["firebase_plist_sha256"]:
        raise SystemExit("Built Firebase client does not match the approved build input")
    if hashlib.sha256(str(identity.get("AqerGoogleMapsAPIKey", "")).encode()).hexdigest() != services["maps_key_sha256"]:
        raise SystemExit("Built Maps reference does not match the approved build input")
    kernel = next(app.rglob("kernel_blob.bin"), None)
    if kernel is None or api_url.encode() not in kernel.read_bytes():
        raise SystemExit("Build does not contain the Doha API setting")
    if configuration["audience"].encode() not in kernel.read_bytes() or b"simulator-only.apps.googleusercontent.com" in kernel.read_bytes():
        raise SystemExit("Built private IAP audience does not match the approved binding")
    archive, install_app, manifest = archive_app(app, proof, build)
    encrypted = seal_archive(archive, proof)

    device = json.loads((proof.parent / "aqari-ios-device.json").read_text())
    udid = device["udid"]
    command("xcrun", "simctl", "bootstatus", udid, "-b", timeout=240)
    command("xcrun", "simctl", "install", udid, install_app, timeout=180)
    launch = command("xcrun", "simctl", "launch", udid, bundle)
    process = re.fullmatch(re.escape(bundle) + r":\s*([1-9][0-9]*)", launch)
    if not process:
        raise SystemExit(f"No app process reported by Simulator: {launch}")
    time.sleep(8)
    os.kill(int(process[1]), 0)
    screenshot = proof / "SIMULATOR_STARTUP.png"
    command("xcrun", "simctl", "io", udid, "screenshot", screenshot)

    receipt = {
        "source_commit": command("git", "rev-parse", "HEAD"),
        "ios_baseline_commit": IOS_BASELINE,
        "flutter_update_source_commit": FLUTTER_SOURCE,
        "source_trees": SOURCE_TREES,
        "workflow_commit": command("git", "rev-parse", "HEAD"),
        "workflow_run_id": os.environ["GITHUB_RUN_ID"],
        "bundle_id": bundle,
        "build_number": build,
        "sdk_platform": "iPhoneSimulator",
        "simulator_model": device["name"],
        "simulator_runtime": device["runtime"],
        "api_url_embedded": api_url,
        "native_google_client_sha256": IOS_OAUTH_SHA256,
        "iap_audience_sha256": IAP_AUDIENCE_SHA256,
        "native_google_callback_verified": True,
        "firebase_client_configuration_verified": True,
        "native_maps_key_configuration_verified": True,
        "firebase_plist_sha256": services["firebase_plist_sha256"],
        "maps_key_sha256": services["maps_key_sha256"],
        "simulator_archive_sha256": sha256_file(archive),
        "encrypted_archive_sha256": sha256_file(encrypted),
        "installed_bundle_manifest_sha256": manifest,
        "installed_from_exact_archive": True,
        "podspec_source": PODSPEC_SOURCE,
        "podspec_sha256": PODSPEC_SHA,
        "podfile_lock_sha256": hashlib.sha256((proof / "Podfile.lock").read_bytes()).hexdigest(),
        "startup_image_sha256": hashlib.sha256(screenshot.read_bytes()).hexdigest(),
        "installed": True,
        "launched": True,
        "process_alive_after_seconds": 8,
        "doha_sign_in_tested": False,
        "live_maps_tested": False,
        "real_notifications_tested": False,
        "physical_iphone_tested": False,
    }
    evidence = json.dumps(receipt, indent=2) + "\n"
    (proof / "SIMULATOR_SMOKE.json").write_text(evidence)
    (proof / "BUILD_RECEIPT.json").write_text(evidence)
    print(evidence, end="")


def google_ui_probe():
    proof = proof_directory()
    receipt = json.loads((proof / "BUILD_RECEIPT.json").read_text())
    if not receipt.get("installed_from_exact_archive"):
        raise SystemExit("Install the exact archived app before the UI probe")
    device = json.loads((proof.parent / "aqari-ios-device.json").read_text())
    directory = proof.parent / "aqari-google-ui-probe"
    command("ruby", str(ROOT / "scripts/ios_google_ui_probe.rb"), str(directory))
    result_bundle = directory / "GoogleProbe.xcresult"
    arguments = ["xcodebuild", "test", "-project", str(directory / "AqariGoogleProbe.xcodeproj"),
                 "-scheme", "AqariGoogleProbe", "-destination", "id=" + device["udid"],
                 "-derivedDataPath", str(directory / "DerivedData"), "-resultBundlePath", str(result_bundle),
                 "-parallel-testing-enabled", "NO", "CODE_SIGNING_ALLOWED=NO"]
    run = subprocess.run(arguments, cwd=ROOT, capture_output=True, text=True, timeout=360)
    transcript = run.stdout + run.stderr
    # Retain build diagnostics on the private runner, not public raw UI logs.
    (directory / "probe-build.log").write_text(transcript)
    reached = run.returncode == 0 and "AQARI_GOOGLE_AUTH_UI_REACHED_NO_CREDENTIALS_ENTERED" in transcript
    category = "GOOGLE_ACCOUNT_INPUT_REQUIRED" if reached else (
        "PROVIDER_CONFIGURATION_REJECTED" if "AQARI_GOOGLE_PROVIDER_CONFIGURATION_REJECTED" in transcript else
        "AUTH_UI_NOT_REACHED" if "AQARI_GOOGLE_AUTH_UI_NOT_REACHED" in transcript else "UI_DRIVER_OR_LAUNCH_FAILED")
    record = {"source_commit": receipt["source_commit"], "build_number": receipt["build_number"],
              "native_ui_driver": "XCUITest", "uses_exact_installed_archive": True,
              "google_auth_ui_reached": reached, "classification": category,
              "google_account_authenticated": False, "laravel_email_login_tested": False,
              "credentials_entered": False, "advertisement_journey": "BLOCKED_BEFORE_EMAIL_LOGIN"}
    (proof / "GOOGLE_UI_PROBE.json").write_text(json.dumps(record, indent=2) + "\n")
    print(json.dumps(record, indent=2))
    if reached:
        subprocess.run(["xcrun", "xcresulttool", "export", "attachments", "--path", str(result_bundle),
                        "--output-path", str(proof / "google-before-credentials")], capture_output=True, timeout=60)
    if not reached:
        # Surface bounded compiler/configuration diagnostics to diagnose this
        # driver; no account or OTP has been provided to this job.
        safe = [row for row in transcript.splitlines() if "error:" in row or "AQARI_" in row]
        print("\n".join(safe[-12:]))
        raise SystemExit("Google UI probe did not reach the account input gate")


if __name__ == "__main__":
    actions = {
        "verify-source": verify_source,
        "verify-configuration": verify_configuration,
        "boot": boot,
        "configure": configure,
        "smoke": smoke,
        "google-ui-probe": google_ui_probe,
    }
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=actions)
    actions[parser.parse_args().action]()
