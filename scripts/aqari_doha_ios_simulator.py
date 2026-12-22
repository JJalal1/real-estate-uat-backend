"""Build-time iOS simulator overlays and startup evidence for the Doha source."""

import argparse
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
    "mobile_app": "85b173a0a0386bca4a232d569adaf9a9b8f1bc4f",
    "backend-api-runtime": "610ecb268421730d52379c9e07702655e8e9529b",
    "web": "545f0b2d7e58e5079e0712e35776fae5e9d71d1b",
}
PODSPEC = "infra/doha/pods/FirebaseCoreInternal-11.15.0.podspec.json"
PODSPEC_SHA = "5402fcd309d79e896cc53288c9ca1c1b2629680f5463616f37c9dadd0fcb8eb0"
PODSPEC_SOURCE = (
    "https://github.com/CocoaPods/Specs/blob/af9844056036df213f8f6acdb1f7a265f250fbfc"
    "/Specs/7/9/1/FirebaseCoreInternal/11.15.0/FirebaseCoreInternal.podspec.json"
)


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
    (IOS / "Flutter/Aqer.local.xcconfig").write_text(
        f"AQER_IOS_ASSOCIATED_DOMAIN = {domain}\n"
        "AQER_IOS_FIREBASE_PLIST =\n"
        "AQER_IOS_MAPS_API_KEY =\n"
    )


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


def smoke():
    proof = proof_directory()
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
    if (app / "embedded.mobileprovision").exists() or (app / "GoogleService-Info.plist").exists():
        raise SystemExit("Simulator app unexpectedly contains a device profile or Firebase client")
    kernel = next(app.rglob("kernel_blob.bin"), None)
    if kernel is None or api_url.encode() not in kernel.read_bytes():
        raise SystemExit("Build does not contain the Doha API setting")

    device = json.loads((proof.parent / "aqari-ios-device.json").read_text())
    udid = device["udid"]
    command("xcrun", "simctl", "bootstatus", udid, "-b", timeout=240)
    command("xcrun", "simctl", "install", udid, app, timeout=180)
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
    print(evidence, end="")


if __name__ == "__main__":
    actions = {
        "verify-source": verify_source,
        "boot": boot,
        "configure": configure,
        "smoke": smoke,
    }
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=actions)
    actions[parser.parse_args().action]()
