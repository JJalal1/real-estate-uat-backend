#!/usr/bin/env python3
"""Account-free private build guards and recipient-only artifact delivery.

No cloud/database credentials, deployment, provider calls or store operations.
The mobile, Laravel and website trees must match the owner's approved source.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import struct
import subprocess
import sys
import time
import zipfile
import xml.etree.ElementTree as ET
import aqari_firebase_profile as firebase_profile

ROOT = Path(__file__).resolve().parents[1]
REPOSITORY = 'JJalal1/real-estate-uat-backend'
BRANCH = 'refs/heads/work/aqari-270-doha-private-20261214'
WORKFLOW = '.github/workflows/aqari-private-devices.yml'
SOFTWARE_BASE_SHA = 'b40abcc1af2b291a2e0c3a8c7688fe8647ca8c74'
# Bounded Work #271 follow-up requested for owner Google sign-in and diagnostics.
SOFTWARE_SHA = 'e3a3f174aa39cad5df7e745a0071b27f95feefd7'
TREES = {
    'mobile_app': '43537cb8a9978d70054d3160ba76de0a77b2906c',
    'backend-api-runtime': '741f6c1caa2ebfd81d508f24a052a0ab411d1155',
    'web/aqer-yemen': '5faf7f9e20b3087e0884016708dccf8c5ce481ad',
}
ORIGIN = 'https://app.aqariye.com'
PACKAGE = 'com.aqer.yemen.uat'
IOS_BUNDLE = 'com.aqer.yemen.ios.uat'
IOS_GENERATED_PROJECT = ('mobile_app/ios/Runner.xcodeproj/project.pbxproj',
                         'mobile_app/ios/Runner.xcworkspace/contents.xcworkspacedata')
IOS_SCHEME = 'mobile_app/ios/Runner.xcodeproj/xcshareddata/xcschemes/Runner.xcscheme'
IOS_SCHEME_MIGRATION = ('https://github.com/flutter/flutter/blob/3.38.10/packages/'
                        'flutter_tools/lib/src/ios/migrations/metal_api_validation_migration.dart')
IOS_LLDB_MIGRATION = ('https://github.com/flutter/flutter/blob/3.38.10/packages/'
                      'flutter_tools/lib/src/migrations/lldb_init_migration.dart')
PODSPEC_SHA = '5402fcd309d79e896cc53288c9ca1c1b2629680f5463616f37c9dadd0fcb8eb0'
PODSPEC_SOURCE = ('https://github.com/CocoaPods/Specs/blob/'
                  'af9844056036df213f8f6acdb1f7a265f250fbfc/Specs/7/9/1/'
                  'FirebaseCoreInternal/11.15.0/FirebaseCoreInternal.podspec.json')


class BuildError(ValueError):
    """Fixed, non-secret reason codes only."""


def output(argv, cwd=ROOT, timeout=120):
    command = Path(str(argv[0])).stem
    stage = '_'.join(str(value) for value in argv[1:3]) if command == 'xcrun' else command
    started = time.monotonic()
    try:
        result = subprocess.run([str(a) for a in argv], cwd=cwd, capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired as error:
        raise BuildError('timeout_' + stage) from error
    if command == 'xcrun':
        print(json.dumps({'native_stage': stage, 'seconds': round(time.monotonic() - started, 2),
                          'success': result.returncode == 0}), flush=True)
    if result.returncode:
        raise BuildError('tool_failed_' + stage)
    return result.stdout.strip()


def verify_context(env):
    owner = REPOSITORY.split('/')[0]
    expected = {
        'GITHUB_ACTIONS': 'true', 'GITHUB_REPOSITORY': REPOSITORY,
        'GITHUB_REPOSITORY_OWNER': owner, 'GITHUB_ACTOR': owner,
        'GITHUB_REF': BRANCH, 'GITHUB_EVENT_NAME': 'push',
        'GITHUB_WORKFLOW_REF': f'{REPOSITORY}/{WORKFLOW}@{BRANCH}',
        'AQER_SIGNING_ENVIRONMENT': 'uat', 'DOHA_ORIGIN': ORIGIN,
        'ANDROID_PACKAGE': PACKAGE, 'IOS_BUNDLE': IOS_BUNDLE,
    }
    if any(env.get(k) != v for k, v in expected.items()):
        raise BuildError('private_owner_workflow_context_required')
    run = env.get('GITHUB_RUN_NUMBER', '')
    if not re.fullmatch(r'[1-9][0-9]?', run) or env.get('AQER_BUILD') != str(2300 + int(run)):
        raise BuildError('reserved_private_build_number_required')


def verify_source(root=ROOT, env=None):
    head = output(['git', 'rev-parse', 'HEAD'], root)
    if env is not None and head != env.get('GITHUB_SHA'):
        raise BuildError('checkout_head_mismatch')
    for path, expected in TREES.items():
        if output(['git', 'rev-parse', f'HEAD:{path}'], root) != expected:
            raise BuildError('unapproved_software_tree')
    changed = output(['git', 'diff', '--name-only', 'HEAD', '--', *TREES], root)
    if changed:
        print(json.dumps({'unexpected_tracked_paths': changed.splitlines()}), flush=True)
        raise BuildError('dirty_software_before_build')
    return head


def sha256(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def validate_ios_project_metadata(originals, generated):
    """Only pinned CocoaPods integration metadata; product settings stay fixed."""
    project, workspace = IOS_GENERATED_PROJECT
    protected = r'^\s*(?:PRODUCT_BUNDLE_IDENTIFIER|IPHONEOS_DEPLOYMENT_TARGET|INFOPLIST_FILE|PRODUCT_NAME|SWIFT_VERSION|CODE_SIGN_[A-Z_]+|SDKROOT|TARGETED_DEVICE_FAMILY|ASSETCATALOG_COMPILER_APPICON_NAME)\s*=.*$'
    if sorted(x.strip() for x in re.findall(protected, originals[project], re.M)) != sorted(
            x.strip() for x in re.findall(protected, generated[project], re.M)):
        raise BuildError('ios_product_settings_changed_by_generator')
    sources = r'/\* Begin PBXSourcesBuildPhase section \*/(.*?)/\* End PBXSourcesBuildPhase section \*/'
    before = re.findall(sources, originals[project], re.S)
    after = re.findall(sources, generated[project], re.S)
    if len(before) != 1 or before != after:
        raise BuildError('ios_product_sources_changed_by_generator')
    root = ET.fromstring(generated[workspace])
    if root.tag != 'Workspace' or sorted(e.attrib.get('location') for e in root) != [
            'group:Pods/Pods.xcodeproj', 'group:Runner.xcodeproj'] or any(e.tag != 'FileRef' or list(e) for e in root):
        raise BuildError('unexpected_ios_generated_workspace')


def ios_project_capture(env):
    return Path(env['RUNNER_TEMP']) / 'aqari-ios-generated-project.json'


def capture_ios_project(env):
    if output(['pod', '--version']) != '1.17.0':
        raise BuildError('unapproved_cocoapods_generator')
    restore_tool_metadata()
    changed = output(['git', 'diff', '--name-only', 'HEAD', '--', *TREES]).splitlines()
    expected = ['mobile_app/ios/Podfile', IOS_SCHEME, *IOS_GENERATED_PROJECT]
    if firebase_profile.enabled(env):
        expected.extend(firebase_profile.IOS_FILES)
    if set(changed) != set(expected):
        raise BuildError('unexpected_product_change_before_ios_capture')
    originals = {p: output(['git', 'show', 'HEAD:' + p]) + '\n' for p in IOS_GENERATED_PROJECT}
    generated = {p: (ROOT / p).read_text() for p in IOS_GENERATED_PROJECT}
    validate_ios_project_metadata(originals, generated)
    capture = {'recipe': env['GITHUB_SHA'], 'software': SOFTWARE_SHA, 'generator': 'CocoaPods 1.17.0',
               'files': {p: sha256(ROOT / p) for p in IOS_GENERATED_PROJECT},
               'pod_lock_sha256': sha256(ROOT / 'mobile_app/ios/Podfile.lock')}
    ios_project_capture(env).write_text(json.dumps(capture) + '\n')
    print(json.dumps({'ios_generated_project_captured': list(capture['files'])}))


def verify_ios_project_capture(env):
    capture = json.loads(ios_project_capture(env).read_text())
    if (capture.get('recipe') != env['GITHUB_SHA'] or capture.get('software') != SOFTWARE_SHA or
            capture.get('generator') != 'CocoaPods 1.17.0' or
            set(capture.get('files', {})) != set(IOS_GENERATED_PROJECT) or
            any(sha256(ROOT / p) != digest for p, digest in capture['files'].items()) or
            capture.get('pod_lock_sha256') != sha256(ROOT / 'mobile_app/ios/Podfile.lock')):
        raise BuildError('ios_generated_project_changed_after_capture')
    return capture


def resolve_dependencies():
    lock = ROOT / 'mobile_app/pubspec.lock'
    original = sha256(lock)
    started = time.monotonic()
    process = subprocess.run(['flutter', '--verbose', 'pub', 'get', '--enforce-lockfile'],
                             cwd=ROOT / 'mobile_app', capture_output=True, text=True,
                             timeout=600)
    print(json.dumps({'dependency_resolution_exit_code': process.returncode,
                      'seconds': round(time.monotonic() - started, 2),
                      'approved_lock_unchanged': sha256(lock) == original}), flush=True)
    if process.returncode:
        # Dependency diagnostics only, with provider and URI credential redaction.
        diagnostic = process.stdout + '\n' + process.stderr
        diagnostic = re.sub(r'(?i)(postgres(?:ql)?|https?)://[^\s/@]+:[^\s/@]+@', r'\1://[redacted]@', diagnostic)
        diagnostic = re.sub(r'AIza[A-Za-z0-9_-]{35}|eyJ[A-Za-z0-9_.-]{35,}', '[redacted]', diagnostic)
        lines = [line for line in diagnostic.splitlines()
                 if not re.search(r'(?i)authorization|password|api.?key|cookie|_KEY:', line)]
        print('\n'.join(lines[-90:]), flush=True)
        raise BuildError('approved_dependency_resolution_failed')
    if sha256(lock) != original:
        raise BuildError('approved_dependency_lock_changed')


def elf16k(data):
    if len(data) < 64 or data[:6] != b'\x7fELF\x02\x01':
        raise BuildError('invalid_elf64')
    start = struct.unpack_from('<Q', data, 32)[0]
    size, count = struct.unpack_from('<HH', data, 54)
    if size < 56 or not count or start + size * count > len(data):
        raise BuildError('invalid_elf_headers')
    loads = 0
    for i in range(count):
        pos = start + size * i
        if struct.unpack_from('<I', data, pos)[0] != 1:
            continue
        offset, address = struct.unpack_from('<QQ', data, pos + 8)
        alignment = struct.unpack_from('<Q', data, pos + 48)[0]
        if alignment < 16384 or alignment & (alignment - 1) or offset % 16384 != address % 16384:
            raise BuildError('native_library_not_16kb_aligned')
        loads += 1
    if not loads:
        raise BuildError('no_elf_load_segments')


def seal_file(path, target):
    policy = json.loads((ROOT / 'docs/PUBLIC_UAT_DELIVERY.json').read_text())
    if (policy.get('repository') != REPOSITORY or
            policy.get('apk_delivery') != 'recipient-encrypted-cms-only' or
            policy.get('plaintext_public_artifacts') is not False):
        raise BuildError('private_delivery_policy_required')
    certificate = ROOT / policy['recipient_certificate']
    if certificate.is_symlink() or sha256(certificate) != policy['recipient_sha256']:
        raise BuildError('recipient_certificate_mismatch')
    output([openssl_binary(), 'cms', '-encrypt', '-binary', '-aes-256-gcm', '-outform', 'DER',
            '-recip', certificate, '-keyopt', 'rsa_padding_mode:oaep',
            '-keyopt', 'rsa_oaep_md:sha256', '-in', path, '-out', target])
    return {'file': target.name, 'bytes': target.stat().st_size, 'sha256': sha256(target),
            'cipher': 'CMS-AES256GCM-RSAOAEP-SHA256', 'recipient_sha256': policy['recipient_sha256']}


def openssl_binary():
    # macOS's system LibreSSL is not the archive contract. Prefer the existing
    # runner Homebrew OpenSSL3; Ubuntu already supplies OpenSSL3 on PATH.
    choices = (('/usr/local/opt/openssl@3/bin/openssl', '/opt/homebrew/opt/openssl@3/bin/openssl')
               if sys.platform == 'darwin' else ())
    return next((path for path in choices if Path(path).is_file()), 'openssl')


def base_receipt(env):
    return {'software_commit': SOFTWARE_SHA, 'approved_base_commit': SOFTWARE_BASE_SHA,
            'work_followup_pr': 271, 'recipe_commit': env['GITHUB_SHA'],
            'component_trees': TREES, 'build': int(env['AQER_BUILD']), 'api': ORIGIN + '/api',
            'distribution': 'private_personal_test_only', 'cloud_runtime_acceptance': False,
            'runtime_gate': 'private_IAM_transport_and_approved_SQL_window_required',
            'store_upload': False, 'real_notifications_tested': False,
            'owner_reference_package': 'com.aqer.yemen.uat.offline',
            'side_by_side_package': PACKAGE,
            'owner_android7_api24_decision_accepted': True,
            'effective_lock_sha256': sha256(ROOT / 'mobile_app/pubspec.lock'),
            'firebase_profile': {'enabled': firebase_profile.enabled(env),
                'collection': 'explicit_fixed_name_synthetic_and_existing_signals',
                'http_instrumentation_plugin': False, 'app_check': 'observe_debug_UAT_only',
                'console_delivery_verified': False}}


def ios_configuration(key):
    if key and not re.fullmatch(r'AIza[A-Za-z0-9_-]{35}', key):
        raise BuildError('ios_maps_client_configuration_rejected')
    return ('AQER_IOS_APP_NAME = عقاري\n'
            f'AQER_IOS_ASSOCIATED_DOMAIN = {ORIGIN.removeprefix("https://")}\n'
            f'AQER_IOS_MAPS_API_KEY = {key}\n')


def android_build_settings(original):
    requested = 'id "org.jetbrains.kotlin.android" version "1.8.22" apply false'
    selected = 'id "org.jetbrains.kotlin.android" version "2.2.20" apply false'
    if original.count(requested) != 1:
        raise BuildError('approved_android_settings_overlay_required')
    return original.replace(requested, selected)


def configure_android():
    restore_tool_metadata()
    verify_source(env=os.environ)
    target = ROOT / 'mobile_app/android/settings.gradle'
    value = android_build_settings(target.read_text())
    if firebase_profile.enabled(os.environ):
        value = firebase_profile.settings(value)
        firebase_profile.configure_android(ROOT, os.environ)
    target.write_text(value, newline='\n')
    print(json.dumps({'android_build_tool_overlay': 'Kotlin_2.2.20',
                      'settings_sha256': sha256(target), 'application_code_changed': False}))


def ios_podfile_overlay(original, profile=False):
    # The CDN's 7_9_1 version catalog omitted this existing Firebase 11.15
    # transitive dependency. Use its verbatim official spec, without changing
    # the SDK version or the owner's tracked Podfile/Flutter lock in Git.
    anchor = "  pod 'FirebaseMessaging', '11.15.0'\n"
    if original.count(anchor) != 1 or 'FirebaseCoreInternal' in original:
        raise BuildError('approved_ios_podfile_overlay_required')
    value = original.replace(anchor, anchor +
        "  pod 'FirebaseCoreInternal', :podspec => '../../infra/doha/pods/FirebaseCoreInternal-11.15.0.podspec.json'\n")
    return firebase_profile.podfile(value) if profile else value


def ios_scheme_overlay(original):
    # Apply only the two pinned Flutter 3.38.10 migrations before compilation.
    # Debug Simulator builds also migrate both TestAction and LaunchAction to
    # the generated Flutter LLDB init file; release-only builds do not.
    anchor = '      debugServiceExtension = "internal"\n'
    launcher = '      selectedLauncherIdentifier = "Xcode.DebuggerFoundation.Launcher.LLDB"\n'
    if (original.count(anchor) != 1 or original.count(launcher) != 2 or
            'enableGPUValidationMode' in original or 'customLLDBInitFile' in original):
        raise BuildError('approved_ios_scheme_overlay_required')
    value = original.replace(anchor, anchor + '      enableGPUValidationMode = "1"\n')
    return value.replace(launcher, launcher +
        '      customLLDBInitFile = "$(SRCROOT)/Flutter/ephemeral/flutter_lldbinit"\n')


def configure_ios(env):
    restore_tool_metadata()
    verify_source(env=env)
    spec = ROOT / 'infra/doha/pods/FirebaseCoreInternal-11.15.0.podspec.json'
    metadata = json.loads(spec.read_text())
    if sha256(spec) != PODSPEC_SHA or metadata['name'] != 'FirebaseCoreInternal' or metadata['version'] != '11.15.0':
        raise BuildError('official_firebase_podspec_mismatch')
    podfile = ROOT / 'mobile_app/ios/Podfile'
    original = podfile.read_text()
    profile = firebase_profile.enabled(env)
    podfile.write_text(ios_podfile_overlay(original, profile), newline='\n')
    scheme = ROOT / IOS_SCHEME
    scheme.write_text(ios_scheme_overlay(scheme.read_text()), newline='\n')
    key = env.get('AQER_IOS_MAPS_API_KEY', '')
    (ROOT / 'mobile_app/ios/Flutter/Aqer.local.xcconfig').write_text(ios_configuration(key))
    if profile:
        firebase_profile.configure_ios(ROOT, env)
        profile_capture = {'recipe': env['GITHUB_SHA'], 'software': SOFTWARE_SHA,
                           'files': {p: sha256(ROOT/p) for p in firebase_profile.IOS_FILES}}
        (Path(env['RUNNER_TEMP'])/'aqari-ios-firebase-metadata.json').write_text(json.dumps(profile_capture)+'\n')
    print(json.dumps({'ios_maps_client_configured': bool(key), 'bundle': IOS_BUNDLE,
                      'official_podspec_source': PODSPEC_SOURCE, 'podspec_sha256': PODSPEC_SHA,
                      'podfile_build_overlay_sha256': sha256(podfile),
                      'scheme_build_overlay_sha256': sha256(scheme),
                      'scheme_migration_source': IOS_SCHEME_MIGRATION,
                      'lldb_migration_source': IOS_LLDB_MIGRATION,
                      'software_application_code_changed': False, 'firebase_profile_enabled': profile,
                      'additional_firebase_pods': list(firebase_profile.IOS_PODS) if profile else []}))


def restore_tool_metadata():
    # Flutter pub get refreshes these unused macOS files and SDK bookkeeping.
    # Restore only this exact allowlist to approved HEAD; none of these files
    # compile into the Android/iPhone applications. Other tracked edits still
    # fail verify_source, including changes to either mobile platform's code.
    allowed = {'mobile_app/macos/Flutter/GeneratedPluginRegistrant.swift',
               'mobile_app/macos/Flutter/Flutter-Debug.xcconfig',
               'mobile_app/macos/Flutter/Flutter-Release.xcconfig',
               'mobile_app/.metadata'}
    changed = set(output(['git', 'diff', '--name-only', 'HEAD', '--', *TREES]).splitlines())
    restored = []
    for relative in sorted(changed & allowed):
        approved = output(['git', 'show', 'HEAD:' + relative])
        (ROOT / relative).write_text(approved + '\n', newline='\n')
        restored.append(relative)
    if restored:
        print(json.dumps({'flutter_metadata_restored_to_approved_source': restored}), flush=True)


def ios_simulator():
    devices = json.loads(output(['xcrun', 'simctl', 'list', 'devices', 'available', '-j']))['devices']
    candidates = [device for runtime, rows in sorted(devices.items(), reverse=True)
                  if '.iOS-' in runtime for device in rows
                  if device.get('isAvailable') and device['name'].startswith('iPhone')]
    if not candidates:
        raise BuildError('no_installed_iphone_simulator_runtime')
    return candidates[0]


def prepare_ios():
    version = output([openssl_binary(), 'version'])
    if not version.startswith('OpenSSL 3.'):
        raise BuildError('openssl3_required_for_private_archive_delivery')
    dummy = Path(os.environ['RUNNER_TEMP']) / 'aqari-cms-preflight.txt'
    dummy.write_text('Non-secret archive tool preflight only.\n')
    seal_file(dummy, dummy.with_suffix('.cms'))
    print(json.dumps({'archive_encryption_preflight_passed': True, 'openssl': version}), flush=True)
    if os.environ.get('AQARI_IOS_TARGET') == 'iphone':
        return
    device = ios_simulator()
    if device['state'] != 'Booted':
        output(['xcrun', 'simctl', 'boot', device['udid']], timeout=90)
    print(json.dumps({'simulator_boot_started_before_compile': True, 'device': device['name']}), flush=True)


def smoke_ios(env):
    device = ios_simulator()
    udid = device['udid']
    app = ROOT / 'mobile_app/build/ios/iphonesimulator/Runner.app'
    screenshot = Path(env['RUNNER_TEMP']) / 'AQARI-Simulator-startup.png'
    try:
        if device['state'] != 'Booted':
            output(['xcrun', 'simctl', 'boot', udid])
        output(['xcrun', 'simctl', 'bootstatus', udid, '-b'], timeout=240)
        output(['xcrun', 'simctl', 'install', udid, app], timeout=300)
        launched = output(['xcrun', 'simctl', 'launch', udid, IOS_BUNDLE])
        pid = re.search(r':\s*([1-9][0-9]*)\s*$', launched)
        if not pid:
            raise BuildError('simulator_app_pid_not_observed')
        time.sleep(8)
        # Simulator apps are host processes owned by the runner. Signal zero
        # checks liveness without sending a signal or requiring root privileges.
        os.kill(int(pid[1]), 0)
        output(['xcrun', 'simctl', 'io', udid, 'screenshot', screenshot])
        receipt = {'device': device['name'], 'bundle': IOS_BUNDLE, 'build': int(env['AQER_BUILD']),
                   'installed': True, 'launched': True, 'process_alive_after_seconds': 8,
                   'cloud_runtime_acceptance': False, 'real_notifications_tested': False,
                   'maps_live_provider_tested': False}
        with zipfile.ZipFile(Path(env['RUNNER_TEMP']) / 'AQARI-iOS-Simulator.zip', 'a', zipfile.ZIP_DEFLATED) as archive:
            archive.write(screenshot, 'SIMULATOR_STARTUP.png')
            archive.writestr('SIMULATOR_SMOKE.json', json.dumps(receipt, indent=2) + '\n')
        (ROOT / 'aqari-ios-simulator-smoke.json').write_text(json.dumps(receipt, indent=2) + '\n')
        print(json.dumps(receipt))
    finally:
        subprocess.run(['xcrun', 'simctl', 'shutdown', udid], capture_output=True, timeout=60)


def android_identity(badging, build):
    fields = {'package': r"^package: name='([^']+)'", 'build': r"^package:.* versionCode='([0-9]+)'",
              'min_sdk': r"^sdkVersion:'([0-9]+)'$", 'target_sdk': r"^targetSdkVersion:'([0-9]+)'$",
              'name': r"^application-label:'([^']+)'$"}
    actual = {}
    for field, pattern in fields.items():
        found = re.search(pattern, badging, re.M)
        actual[field] = found[1] if found else None
    # These are public installer metadata, never Firebase values or account data.
    print(json.dumps({'apk_metadata': actual}, ensure_ascii=False))
    expected = {'package': PACKAGE, 'build': build, 'min_sdk': '24', 'target_sdk': '36', 'name': 'عقاري'}
    if actual != expected or 'application-debuggable' in badging:
        raise BuildError('apk_identity_or_sdk_mismatch')
    return actual


def seal_android(env):
    verify_context(env)
    restore_tool_metadata()
    original = output(['git', 'show', 'HEAD:mobile_app/android/settings.gradle'])
    settings = ROOT / 'mobile_app/android/settings.gradle'
    expected_settings = android_build_settings(original)
    profile = firebase_profile.enabled(env)
    if profile:
        expected_settings = firebase_profile.settings(expected_settings)
    if settings.read_text().strip() != expected_settings.strip():
        raise BuildError('unexpected_android_build_overlay')
    allowed = ['mobile_app/android/settings.gradle']
    if profile:
        allowed.extend(firebase_profile.ANDROID_FILES)
        for path, transform in zip(firebase_profile.ANDROID_FILES,(firebase_profile.gradle,firebase_profile.manifest)):
            original_file=output(['git','show','HEAD:'+path])+'\n'
            if (ROOT/path).read_text()!=transform(original_file):
                raise BuildError('unexpected_android_firebase_overlay')
    if set(output(['git', 'diff', '--name-only', 'HEAD', '--', *TREES]).splitlines()) != set(allowed):
        raise BuildError('unexpected_software_change_during_android_build')
    apk = ROOT / 'mobile_app/build/app/outputs/flutter-apk/app-uat-release.apk'
    tools = Path(env['ANDROID_HOME']) / 'build-tools/36.0.0'
    badging = output([tools / 'aapt', 'dump', 'badging', apk])
    actual = android_identity(badging, env['AQER_BUILD'])
    signer = output([tools / 'apksigner', 'verify', '--print-certs', apk])
    match = re.search(r'^Signer #1 certificate SHA-256 digest: ([a-fA-F0-9]{64})$', signer, re.M)
    identity = json.loads((ROOT / 'docs/uat-signing-identity.json').read_text())
    if not match or match[1].lower() != identity['certificate_sha256'] or not identity['approved_for_delivery']:
        raise BuildError('apk_signer_mismatch')
    output([tools / 'zipalign', '-c', '-P', '16', '4', apk])
    native_count = 0
    firebase_classes = []
    with zipfile.ZipFile(apk) as archive:
        if archive.testzip() is not None:
            raise BuildError('apk_crc_failure')
        for abi in ('armeabi-v7a', 'arm64-v8a', 'x86_64'):
            if (ORIGIN + '/api').encode() not in archive.read(f'lib/{abi}/libapp.so'):
                raise BuildError('compiled_api_mismatch')
        for name in archive.namelist():
            if name.startswith(('lib/arm64-v8a/', 'lib/x86_64/')) and name.endswith('.so'):
                elf16k(archive.read(name))
                native_count += 1
        if profile:
            dex=b''.join(archive.read(n) for n in archive.namelist() if re.fullmatch(r'classes[0-9]*\.dex',n))
            firebase_classes=['com/google/firebase/analytics/FirebaseAnalytics',
                              'com/google/firebase/crashlytics/FirebaseCrashlytics',
                              'com/google/firebase/perf/FirebasePerformance',
                              'com/google/firebase/appcheck/FirebaseAppCheck']
            missing = [name for name in firebase_classes if ('L'+name+';').encode() not in dex]
            if missing:
                print(json.dumps({'missing_firebase_sdk_classes': missing}))
                raise BuildError('required_firebase_sdk_missing_from_APK')
    if native_count < 4:
        raise BuildError('missing_64bit_libraries')
    dist = ROOT / 'aqari-private-android-artifact'
    dist.mkdir(mode=0o700)
    receipt = {**base_receipt(env), 'package': PACKAGE, 'name': 'عقاري',
               'apk_sha256': sha256(apk), 'certificate_sha256': match[1].lower(),
               'target_sdk': 36, 'min_sdk': int(actual['min_sdk']),
               'android7_minimum_approved': True,
               'minimum_sdk_decision': 'owner_approved_Android7_API24',
               'build_overlay': {'kotlin': '2.2.20', 'gradle': '8.11.1', 'agp': '8.10.1',
                                 'settings_sha256': sha256(settings), 'software_code_unchanged': True},
               'native_16kb_verified': native_count,
               'firebase_sdk_classes_verified':firebase_classes,
               'installer': seal_file(apk, dist / 'AQARI-PRIVATE.apk.cms')}
    (dist / 'BUILD_RECEIPT.json').write_text(json.dumps(receipt, indent=2, ensure_ascii=False) + '\n')
    # Dependency metadata is encrypted together with the installer, never raw account files.
    lock_zip = Path(env['RUNNER_TEMP']) / 'aqari-android-effective-lock.zip'
    with zipfile.ZipFile(lock_zip, 'w', zipfile.ZIP_DEFLATED) as archive:
        archive.write(ROOT / 'mobile_app/pubspec.lock', 'pubspec.lock')
    seal_file(lock_zip, dist / 'EFFECTIVE_LOCK.zip.cms')
    print(json.dumps(receipt, ensure_ascii=False))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['guard', 'resolve-dependencies', 'configure-android', 'prepare-ios', 'configure-ios', 'bundle-ios-config', 'capture-ios-project', 'smoke-ios', 'seal-android', 'seal-ios'])
    args = parser.parse_args()
    env = dict(os.environ)
    try:
        verify_context(env)
        if args.command == 'guard':
            print(json.dumps({'software_commit': SOFTWARE_SHA, 'recipe_commit': verify_source(env=env),
                              'component_trees': TREES, 'api': ORIGIN + '/api'}))
        elif args.command == 'seal-android':
            seal_android(env)
        elif args.command == 'configure-android':
            configure_android()
        elif args.command == 'configure-ios':
            configure_ios(env)
        elif args.command == 'bundle-ios-config':
            if firebase_profile.enabled(env):
                print(json.dumps({'firebase_config_bundled':firebase_profile.bundle_ios_config(ROOT)}))
        elif args.command == 'resolve-dependencies':
            resolve_dependencies()
        elif args.command == 'smoke-ios':
            smoke_ios(env)
        elif args.command == 'prepare-ios':
            prepare_ios()
        elif args.command == 'capture-ios-project':
            capture_ios_project(env)
        else:
            restore_tool_metadata()
            original_podfile = output(['git', 'show', 'HEAD:mobile_app/ios/Podfile']) + '\n'
            podfile = ROOT / 'mobile_app/ios/Podfile'
            profile = firebase_profile.enabled(env)
            if podfile.read_text() != ios_podfile_overlay(original_podfile, profile):
                raise BuildError('unexpected_ios_podfile_overlay')
            original_scheme = output(['git', 'show', 'HEAD:' + IOS_SCHEME]) + '\n'
            scheme = ROOT / IOS_SCHEME
            if scheme.read_text() != ios_scheme_overlay(original_scheme):
                raise BuildError('unexpected_ios_scheme_overlay')
            changed = output(['git', 'diff', '--name-only', 'HEAD', '--', *TREES]).splitlines()
            allowed={'mobile_app/ios/Podfile', IOS_SCHEME, *IOS_GENERATED_PROJECT}
            if profile:
                allowed.update(firebase_profile.IOS_FILES)
                capture=json.loads((Path(env['RUNNER_TEMP'])/'aqari-ios-firebase-metadata.json').read_text())
                if (capture.get('recipe')!=env['GITHUB_SHA'] or capture.get('software')!=SOFTWARE_SHA or
                        set(capture.get('files',{}))!=set(firebase_profile.IOS_FILES) or
                        any(sha256(ROOT/p)!=digest for p,digest in capture['files'].items())):
                    raise BuildError('ios_firebase_metadata_changed_after_configuration')
            if set(changed) != allowed:
                print(json.dumps({'unexpected_tracked_paths': changed}), flush=True)
                raise BuildError('unexpected_software_change_during_ios_build')
            generated_project = verify_ios_project_capture(env)
            dist = ROOT / 'aqari-private-ios-artifact'
            dist.mkdir(mode=0o700)
            receipt = {**base_receipt(env), 'bundle': IOS_BUNDLE, 'device_signed': False,
                       'device_installable': False, 'owner_local_install_requirement': 'Mac_with_Xcode',
                       'xcode': output(['xcodebuild', '-version']),
                       'iphoneos_sdk': output(['xcrun', '--sdk', 'iphoneos', '--show-sdk-version']),
                       'podfile_sha256': sha256(podfile),
                       'scheme_sha256': sha256(scheme),
                       'scheme_migration_source': IOS_SCHEME_MIGRATION,
                       'lldb_migration_source': IOS_LLDB_MIGRATION,
                       'effective_pod_lock_sha256': sha256(ROOT / 'mobile_app/ios/Podfile.lock'),
                       'cocoapods_generated_project': generated_project,
                       'podspec_catalog_recovery': {'source': PODSPEC_SOURCE, 'sha256': PODSPEC_SHA,
                                                   'sdk_version_changed': False},
                       'archives': []}
            smoke = ROOT / 'aqari-ios-simulator-smoke.json'
            receipt['simulator_smoke'] = json.loads(smoke.read_text()) if smoke.exists() else {'launched': False}
            target=env.get('AQARI_IOS_TARGET','both')
            if target not in ('iphone','simulator','both'):
                raise BuildError('unsupported_ios_build_target')
            filenames=({'iphone':('AQARI-iPhone-unsigned.zip',),
                        'simulator':('AQARI-iOS-Simulator.zip',),
                        'both':('AQARI-iPhone-unsigned.zip','AQARI-iOS-Simulator.zip')}[target])
            receipt['build_target']=target
            for filename in filenames:
                source = Path(env['RUNNER_TEMP']) / filename
                with zipfile.ZipFile(source, 'a', zipfile.ZIP_DEFLATED) as archive:
                    archive.write(ROOT / 'mobile_app/pubspec.lock', 'EFFECTIVE_PUBSPEC.lock')
                    archive.write(ROOT / 'mobile_app/ios/Podfile.lock', 'EFFECTIVE_PODFILE.lock')
                receipt['archives'].append({'plaintext_sha256': sha256(source),
                                           **seal_file(source, dist / (filename + '.cms'))})
            (dist / 'BUILD_RECEIPT.json').write_text(json.dumps(receipt, indent=2) + '\n')
            print(json.dumps(receipt))
    except (BuildError, OSError, KeyError, ValueError, zipfile.BadZipFile, subprocess.SubprocessError) as error:
        reason = str(error) if isinstance(error, (BuildError, firebase_profile.ProfileError)) else type(error).__name__
        print('AQARI private build stopped safely: ' + reason)
        return 1
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
