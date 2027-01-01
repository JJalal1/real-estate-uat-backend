#!/usr/bin/env python3
"""Prepare, build and seal the signed, side-by-side Doha Android Beta."""

import argparse
import base64
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import re
import struct
import subprocess
import sys
import tempfile
import zipfile

from import_ci_uat_signing import SigningError, clean_single_line, validate_keystore
from prepare_uat_firebase import OFFLINE_PACKAGE, PACKAGE, validate, write_properties
from uat_signing_identity import IdentityError, load_public_identity


RECIPE = Path(__file__).resolve().parents[1]
ROOT = RECIPE
APPROVED_PUBLIC_SOURCE = '7a9b6d40c448118267c5e89274c0187a324b01a2'
REPOSITORY = 'JJalal1/real-estate-uat-backend'
ORIGIN = 'https://aqariye.com'
HOST = 'aqariye.com'
API_URL = ORIGIN + '/api'
PUBLIC_API_URL = 'https://aqari-android-api-focs2w5m6q-ww.a.run.app/api'
TREES = {
    'mobile_app': '85b173a0a0386bca4a232d569adaf9a9b8f1bc4f',
    'backend-api-runtime': 'eb979d3bc63d7cdedd15c8216e5ab109a2227f10',
}
PUBLIC_TREES = {'mobile_app': 'b9139695b01f17a1cb2f2387b3b60eecc0ae754a', 'backend-api-runtime': 'eb979d3bc63d7cdedd15c8216e5ab109a2227f10'}

ABIS = ('armeabi-v7a', 'arm64-v8a', 'x86_64')
TARGETS = 'android-arm,android-arm64,android-x64'
SDK_PACKAGES = ('platforms;android-36', 'build-tools;36.0.0', 'ndk;28.1.13356709')
BUILD_TOOLS = '36.0.0'
SDK_VERSION = ('3.38.10', '3.10.9')
LAST_APPROVED_BETA_BUILD = 2342
LEGACY_HOSTS = (b'real-estate-uat-api-frankfurt.onrender.com', b'app.aqariye.com')
EXPECTED_OVERLAY = 'mobile_app/android/settings.gradle'
FLUTTER_METADATA = {
    'mobile_app/.metadata',
    'mobile_app/macos/Flutter/GeneratedPluginRegistrant.swift',
    'mobile_app/macos/Flutter/Flutter-Debug.xcconfig',
    'mobile_app/macos/Flutter/Flutter-Release.xcconfig',
}


class BuildError(ValueError):
    """Use fixed error messages that can be shared without credentials."""


def run(args, *, stage, cwd=None, env=None, timeout=120):
    try:
        result = subprocess.run(args, cwd=cwd or ROOT, env=env, timeout=timeout,
                                stdin=subprocess.DEVNULL, capture_output=True, text=True)
    except (OSError, subprocess.SubprocessError):
        raise BuildError(f'{stage}: command unavailable or timed out') from None
    if result.returncode:
        raise BuildError(f'{stage}: exited with status {result.returncode}')
    return result.stdout


def git(root, *args):
    return run(['git', *args], stage='source verification', cwd=root).strip()


def sha256(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def reviewed_source(root, source, profile='private'):
    if not re.fullmatch(r'[0-9a-f]{40}', source) or git(root, 'rev-parse', 'HEAD') != source:
        raise BuildError('Checkout must match the requested full commit SHA')
    if profile == 'public' and source != APPROVED_PUBLIC_SOURCE:
        raise BuildError('The public application must match the reviewed C8 candidate SHA')
    for path, expected in (PUBLIC_TREES if profile == 'public' else TREES).items():
        if git(root, 'rev-parse', f'HEAD:{path}') != expected:
            raise BuildError(f'Unreviewed source tree: {path}')
    if git(root, 'status', '--porcelain'):
        raise BuildError('Use a clean checkout of the reviewed source')


def dart_defines(version, audience, profile='private'):
    if not LAST_APPROVED_BETA_BUILD < version <= 2_100_000_000:
        raise BuildError('Use a fresh Android version code above the prior Beta build')
    if profile not in ('private', 'public'):
        raise BuildError('Unknown Android entry profile')
    if profile == 'private' and not re.fullmatch(r'[A-Za-z0-9_-]+\.apps\.googleusercontent\.com', audience):
        raise BuildError('The approved IAP Google OAuth audience is required')
    defines = {
        'APP_ENVIRONMENT': 'uat', 'APP_BUILD_NUMBER': str(version), 'APP_PACKAGE_ID': PACKAGE,
        'API_BASE_URL': API_URL, 'APP_SHARE_BASE_URL': ORIGIN,
        'APP_LEGACY_SHARE_ORIGINS': '', 'AQARI_PRIVATE_IAP': 'true',
        'AQARI_PRIVATE_IAP_ORIGIN': ORIGIN, 'AQARI_PRIVATE_IAP_AUDIENCE': audience,
        'AQARI_PRIVATE_IAP_GOOGLE': 'true', 'AQER_GOOGLE_MAPS_UAT': 'true',
        'AQER_RANKED_DISCOVERY': 'true', 'AQER_TRACE_HTTP': 'false',
        'AQER_FIREBASE_TELEMETRY': 'false', 'AQER_FIREBASE_APP_CHECK': 'false',
        'AQER_FIREBASE_APP_CHECK_DEBUG': 'false', 'AQER_FIREBASE_ACCEPTANCE_SMOKE': 'false',
    }
    if profile == 'public':
        defines.update({
            'APP_ENVIRONMENT': 'production', 'API_BASE_URL': PUBLIC_API_URL,
            'AQARI_ANDROID_PUBLIC_API': 'true', 'AQARI_PRIVATE_IAP': 'false',
            'AQARI_PRIVATE_IAP_ORIGIN': '', 'AQARI_PRIVATE_IAP_AUDIENCE': '',
            'AQARI_PRIVATE_IAP_GOOGLE': 'false',
        })
    return defines


def android_build_settings(original):
    # The Kotlin-only overlay used for the signed build in PR #272.
    old = 'id "org.jetbrains.kotlin.android" version "1.8.22" apply false'
    new = 'id "org.jetbrains.kotlin.android" version "2.2.20" apply false'
    if original.count(old) != 1:
        raise BuildError('The reviewed Kotlin metadata did not match the build overlay')
    return original.replace(old, new)


def restore_flutter_metadata(checkout):
    # Flutter refreshes these SDK bookkeeping files in a disposable worktree.
    changed = set(git(checkout, 'diff', '--name-only', 'HEAD').splitlines())
    metadata = sorted(changed & FLUTTER_METADATA)
    if metadata:
        git(checkout, 'restore', '--source=HEAD', '--worktree', '--', *metadata)


def android_identity(badging, version):
    expected = {'package': (r"^package: name='([^']+)'", PACKAGE),
                'version': (r"^package:.* versionCode='([0-9]+)'", str(version)),
                'min SDK': (r"^sdkVersion:'(\d+)'$", '24'),
                'target SDK': (r"^targetSdkVersion:'(\d+)'$", '36'),
                'label': (r"^application-label:'([^']+)'$", 'ط¹ظ‚ط§ط±ظٹ')}
    for field, (pattern, value) in expected.items():
        actual = re.search(pattern, badging, re.M)
        if not actual or actual[1] != value:
            raise BuildError(f'Unexpected APK {field}')
    if 'application-debuggable' in badging:
        raise BuildError('Debuggable APK rejected')


def elf16k(data):
    # The PT_LOAD alignment check used for the signed build in PR #272.
    if len(data) < 64 or data[:6] != b'\x7fELF\x02\x01':
        raise BuildError('Invalid ELF64 library')
    offset = struct.unpack_from('<Q', data, 32)[0]
    size, count = struct.unpack_from('<HH', data, 54)
    if size < 56 or not count or offset + size * count > len(data):
        raise BuildError('Invalid ELF64 program headers')
    loads = 0
    for index in range(count):
        pos = offset + size * index
        if struct.unpack_from('<I', data, pos)[0] == 1:
            file_offset, address = struct.unpack_from('<QQ', data, pos + 8)
            alignment = struct.unpack_from('<Q', data, pos + 48)[0]
            if alignment < 16384 or alignment & (alignment - 1) or (file_offset - address) % 16384:
                raise BuildError('Native library fails 16 KiB alignment')
            loads += 1
    if not loads:
        raise BuildError('ELF library has no load segments')


def verify_archive(apk, firebase, profile='private'):
    count = 0
    with zipfile.ZipFile(apk) as archive:
        files = archive.namelist()
        if len(files) != len(set(files)) or archive.testzip():
            raise BuildError('Invalid APK archive')
        if {name.split('/')[1] for name in files if name.startswith('lib/') and name.endswith('.so')} != set(ABIS):
            raise BuildError('Unexpected APK architectures')
        for abi in ABIS:
            binary = archive.read(f'lib/{abi}/libapp.so')
            expected_api = PUBLIC_API_URL if profile == 'public' else API_URL
            if f'lib/{abi}/libflutter.so' not in files or expected_api.encode() not in binary:
                raise BuildError('Compiled Flutter APK does not match the Doha API profile')
            if any(host in binary for host in LEGACY_HOSTS):
                raise BuildError('Legacy API or private preview host found in the compiled app')
        for name in files:
            if name.startswith(('lib/arm64-v8a/', 'lib/x86_64/')) and name.endswith('.so'):
                elf16k(archive.read(name))
                count += 1
        dex = b''.join(archive.read(name) for name in files if re.fullmatch(r'classes[0-9]*\.dex', name))
        if any(firebase[field].encode() not in dex for field in ('projectId', 'senderId', 'apiKey', 'appId')):
            raise BuildError('Compiled Firebase client does not match the validated configuration')
        if b'-----BEGIN PRIVATE KEY-----' in dex:
            raise BuildError('Server key marker found in Android bytecode')
    return count


def sdk_tools(env):
    root = env.get('ANDROID_SDK_ROOT') or env.get('ANDROID_HOME')
    if not root:
        raise BuildError('Set ANDROID_SDK_ROOT or ANDROID_HOME to the installed SDK')
    sdk = Path(root).resolve()
    tools = sdk / 'build-tools' / BUILD_TOOLS
    required = [sdk / 'platforms/android-36/android.jar',
                sdk / 'ndk/28.1.13356709/source.properties',
                *(tools / name for name in ('aapt', 'apksigner', 'zipalign'))]
    if not all(path.is_file() for path in required):
        raise BuildError('Android SDK 36, build-tools 36.0.0 or NDK 28.1.13356709 is missing')
    return tools


def private_inputs(root, env):
    signer = load_public_identity(root / 'docs/uat-signing-identity.json', require_approval=True)
    keystore = Path(env.get('AQER_RELEASE_STORE_FILE', ''))
    if (not keystore.is_absolute() or not keystore.is_file() or keystore.is_symlink() or
            keystore.resolve().is_relative_to(root)):
        raise BuildError('Supply the approved keystore using a private absolute path outside the checkout')
    config = {'store_password': env.get('AQER_RELEASE_STORE_PASSWORD'),
              'key_password': env.get('AQER_RELEASE_KEY_PASSWORD'),
              'alias': env.get('AQER_RELEASE_KEY_ALIAS'), 'fingerprint': signer['certificate_sha256']}
    if not all(clean_single_line(config[key]) for key in ('store_password', 'key_password', 'alias')):
        raise BuildError('Approved release signing inputs are missing')
    pin = env.get('AQER_UAT_SIGNING_CERT_SHA256', '').replace(':', '').lower()
    if pin != signer['certificate_sha256']:
        raise BuildError('The signing certificate must match the approved public pin')
    maps_key = env.get('AQER_UAT_GOOGLE_MAPS_ANDROID_KEY', '')
    if not re.fullmatch(r'AIza[A-Za-z0-9_-]{35}', maps_key):
        raise BuildError('The restricted Android Maps key is required')
    try:
        encoded = env.get('AQER_UAT_GOOGLE_SERVICES_JSON_BASE64', '')
        if not 0 < len(encoded) <= 90000:
            raise ValueError('invalid length')
        firebase = validate(base64.b64decode(encoded, validate=True), package=PACKAGE)
    except ValueError:
        raise BuildError('Firebase configuration must match the side-by-side Android client') from None
    validate_keystore(keystore, config)
    return config['fingerprint'], maps_key, firebase


@contextmanager
def build_checkout(source):
    with tempfile.TemporaryDirectory(prefix='aqari-doha-android-') as directory:
        checkout = Path(directory) / 'source'
        git(ROOT, 'worktree', 'add', '--detach', str(checkout), source)
        try:
            yield checkout
        finally:
            # Only the disposable worktree created above is removed.
            git(ROOT, 'worktree', 'remove', '--force', str(checkout))


def seal(root, apk, output, source, version, fingerprint, verified_libraries, profile='private'):
    policy = json.loads((root / 'docs/PUBLIC_UAT_DELIVERY.json').read_text())
    if (policy.get('repository') != REPOSITORY or policy.get('apk_delivery') != 'recipient-encrypted-cms-only' or
            policy.get('plaintext_public_artifacts') is not False):
        raise BuildError('Repository encrypted delivery policy required')
    recipient = root / policy['recipient_certificate']
    if (recipient.is_symlink() or not recipient.resolve().is_relative_to(root) or
            sha256(recipient) != policy['recipient_sha256']):
        raise BuildError('Approved delivery recipient certificate did not match')
    with tempfile.TemporaryDirectory(prefix='.aqari-doha-android-', dir=output.parent) as directory:
        staging = Path(directory) / 'verified'
        staging.mkdir(mode=0o700)
        sealed = staging / 'AQARI-DOHA-ANDROID.apk.cms'
        run(['openssl', 'cms', '-encrypt', '-binary', '-aes-256-gcm', '-outform', 'DER',
             '-recip', str(recipient), '-keyopt', 'rsa_padding_mode:oaep', '-keyopt', 'rsa_oaep_md:sha256',
             '-in', str(apk), '-out', str(sealed)], stage='encrypt installer', timeout=180)
        receipt = {'source_commit': source, 'recipe_commit': git(RECIPE, 'rev-parse', 'HEAD'), 'component_trees': PUBLIC_TREES if profile == 'public' else TREES,
                   'package': PACKAGE, 'version_code': version, 'entry_profile': profile,
                   'private_iap': profile == 'private', 'min_sdk': 24, 'target_sdk': 36,
                   'abis': ABIS, 'api': PUBLIC_API_URL if profile == 'public' else API_URL,
                   'apk_sha256': sha256(apk), 'certificate_sha256': fingerprint,
                   'native_16kb_libraries': verified_libraries, 'encrypted_sha256': sha256(sealed),
                   'runtime_acceptance': 'pending'}
        (staging / 'BUILD_RECEIPT.json').write_text(json.dumps(receipt, indent=2) + '\n')
        output.mkdir(mode=0o700, exist_ok=False)
        for artifact in staging.iterdir():
            artifact.rename(output / artifact.name)
    return receipt


def build(source, version, output, profile='private'):
    if output.exists() or output.is_symlink() or output.is_relative_to(ROOT) or not output.parent.is_dir():
        raise BuildError('Use a new output directory outside the checkout with an existing parent')
    defines = dart_defines(version, os.environ.get('AQARI_PRIVATE_IAP_AUDIENCE', ''), profile)
    tools = sdk_tools(os.environ)
    # Avoid sending the signing and provider inputs to dependency resolution.
    secret_prefixes = ('AQER_RELEASE_', 'AQER_UAT_KEYSTORE_', 'AQER_UAT_GOOGLE_', 'AQARI_PRIVATE_IAP_')
    public_env = {name: value for name, value in os.environ.items() if not name.startswith(secret_prefixes)}
    sdk_root = str(tools.parents[1])
    public_env.update({'ANDROID_HOME': sdk_root, 'ANDROID_SDK_ROOT': sdk_root})
    sdk = json.loads(run(['flutter', '--version', '--machine'], env=public_env, stage='Flutter SDK version'))
    if (sdk.get('frameworkVersion'), sdk.get('dartSdkVersion')) != SDK_VERSION:
        raise BuildError('Use Flutter 3.38.10 and Dart 3.10.9')
    pin, maps_key, firebase = private_inputs(ROOT, os.environ)
    env = {**public_env, **{name: os.environ[name] for name in ('AQER_RELEASE_STORE_FILE',
           'AQER_RELEASE_STORE_PASSWORD', 'AQER_RELEASE_KEY_ALIAS', 'AQER_RELEASE_KEY_PASSWORD')}}
    env.update({'AQER_ALLOW_DEBUG_RELEASE_SIGNING': 'false', 'AQER_PHASE1_RELEASE_UI_TEST': 'false',
                'AQER_UAT_GOOGLE_MAPS_ANDROID_KEY': maps_key,
                'ORG_GRADLE_PROJECT_AQER_UAT_APPLICATION_ID': PACKAGE,
                'ORG_GRADLE_PROJECT_AQER_UAT_APP_NAME': 'ط¹ظ‚ط§ط±ظٹ',
                'ORG_GRADLE_PROJECT_AQER_UAT_COMPRESS_NATIVE_LIBS': 'true',
                'ORG_GRADLE_PROJECT_AQER_APP_LINK_HOST': HOST,
                'ORG_GRADLE_PROJECT_AQER_APP_LINK_AUTO_VERIFY': 'true'})
    with build_checkout(source) as checkout:
        reviewed_source(checkout, source, profile)
        mobile = checkout / 'mobile_app'
        lock_hash = sha256(mobile / 'pubspec.lock')
        run(['flutter', 'pub', 'get', '--enforce-lockfile'], cwd=mobile, env=public_env,
            stage='locked Flutter dependencies', timeout=600)
        restore_flutter_metadata(checkout)
        if sha256(mobile / 'pubspec.lock') != lock_hash:
            raise BuildError('Flutter dependency lock changed')
        if git(checkout, 'diff', '--name-only', 'HEAD'):
            raise BuildError('Unexpected source changes after dependency resolution')
        if profile == 'public':
            run(['flutter', 'test', '--no-pub',
                 'test/c2_doha_media_headers_test.dart', 'test/wave1_public_photo_cache_test.dart', 'test/c2_public_photo_retry_test.dart', 'test/private_listing_card_photo_test.dart', 'test/offline_photo_and_draft_test.dart'],
                cwd=mobile, env=public_env, stage='candidate media privacy regressions', timeout=600)
            print('Candidate media privacy regressions PASS', flush=True)
        settings = checkout / EXPECTED_OVERLAY
        overlay = android_build_settings(settings.read_text())
        settings.write_text(overlay)
        write_properties(firebase, mobile / 'android/firebase-uat.properties', True)
        run(['flutter', 'build', 'apk', '--no-pub', '--release', '--flavor', 'uat',
             f'--build-number={version}', f'--target-platform={TARGETS}',
             *(f'--dart-define={key}={value}' for key, value in defines.items())],
            cwd=mobile, env=env, stage='signed Android release build', timeout=2400)
        restore_flutter_metadata(checkout)
        if (settings.read_text() != overlay or
                git(checkout, 'diff', '--name-only', 'HEAD').splitlines() != [EXPECTED_OVERLAY]):
            raise BuildError('Unexpected tracked source changes during Android build')
        apk = mobile / 'build/app/outputs/flutter-apk/app-uat-release.apk'
        android_identity(run([tools / 'aapt', 'dump', 'badging', apk], stage='APK metadata'), version)
        manifest = run([tools / 'aapt', 'dump', 'xmltree', apk, 'AndroidManifest.xml'], stage='APK manifest')
        if f'"{HOST}"' not in manifest or maps_key not in manifest:
            raise BuildError('Compiled App Links host or Android Maps configuration did not match')
        sign = run([tools / 'apksigner', 'verify', '--print-certs', apk], stage='APK signature')
        pins = re.findall(r'^Signer #\d+ certificate SHA-256 digest: ([0-9a-fA-F]{64})$', sign, re.M)
        if [value.lower() for value in pins] != [pin]:
            raise BuildError('APK does not have the single approved release signer')
        run([tools / 'zipalign', '-c', '-P', '16', '4', apk], stage='APK ZIP alignment')
        libraries = verify_archive(apk, firebase, profile)
        return seal(checkout, apk, output, source, version, pin, libraries, profile)


def main():
    global ROOT
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('preflight', 'build'))
    parser.add_argument('--source-dir', type=Path, default=RECIPE)
    parser.add_argument('--source', required=True, help='Full SHA of the reviewed checkout')
    parser.add_argument('--profile', choices=('private', 'public'), default='private')
    parser.add_argument('--version-code', type=int)
    parser.add_argument('--output-dir', type=Path)
    args = parser.parse_args()
    ROOT = args.source_dir.resolve()
    try:
        reviewed_source(ROOT, args.source, args.profile)
        if args.action == 'preflight':
            print(json.dumps({'source_commit': args.source,
                              'component_trees': PUBLIC_TREES if args.profile == 'public' else TREES,
                              'api': PUBLIC_API_URL if args.profile == 'public' else API_URL,
                              'entry_profile': args.profile,
                              'package': PACKAGE, 'legacy_package': OFFLINE_PACKAGE,
                              'sdk_packages': SDK_PACKAGES, 'runtime_acceptance': 'pending'}, indent=2))
        else:
            if args.version_code is None or args.output_dir is None:
                raise BuildError('Build requires --version-code and --output-dir')
            if args.output_dir.is_symlink():
                raise BuildError('The build output directory must not be a symlink')
            print(json.dumps(build(args.source, args.version_code, args.output_dir.resolve(), args.profile), indent=2))
    except (BuildError, IdentityError, SigningError) as error:
        print(str(error), file=sys.stderr)
        raise SystemExit(1) from None
    except (OSError, ValueError, KeyError, zipfile.BadZipFile):
        print('Android build input or artifact could not be verified', file=sys.stderr)
        raise SystemExit(1) from None


if __name__ == '__main__':
    main()
