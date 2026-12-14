"""Trust boundaries for private signing; no real keys, cloud or providers."""
import os
import contextlib
import io
from pathlib import Path
import struct
import sys
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari_private_build as build
import import_ci_uat_signing as signing


def environment():
    return {'GITHUB_ACTIONS': 'true', 'GITHUB_REPOSITORY': build.REPOSITORY,
            'GITHUB_REPOSITORY_OWNER': 'JJalal1', 'GITHUB_ACTOR': 'JJalal1',
            'GITHUB_REF': build.BRANCH, 'GITHUB_EVENT_NAME': 'push',
            'GITHUB_WORKFLOW_REF': f'{build.REPOSITORY}/{build.WORKFLOW}@{build.BRANCH}',
            'AQER_SIGNING_ENVIRONMENT': 'uat', 'DOHA_ORIGIN': build.ORIGIN,
            'ANDROID_PACKAGE': build.PACKAGE, 'IOS_BUNDLE': build.IOS_BUNDLE,
            'GITHUB_RUN_NUMBER': '1', 'AQER_BUILD': '2301', 'GITHUB_SHA': 'a' * 40}


class PrivateBuildGuardTests(unittest.TestCase):
    def test_cocoapods_metadata_cannot_change_product_settings_or_sources(self):
        project, workspace = build.IOS_GENERATED_PROJECT
        pbx = 'PRODUCT_BUNDLE_IDENTIFIER = com.example.app;\n/* Begin PBXSourcesBuildPhase section */\nfixed source\n/* End PBXSourcesBuildPhase section */\n'
        original = {project: pbx}
        generated = {project: pbx + '// generated Pods framework integration\n',
                     workspace: '<Workspace><FileRef location="group:Runner.xcodeproj"/><FileRef location="group:Pods/Pods.xcodeproj"/></Workspace>'}
        build.validate_ios_project_metadata(original, generated)
        for change in (pbx.replace('com.example.app', 'com.other.app'), pbx.replace('fixed source', 'other source')):
            with self.assertRaises(build.BuildError):
                build.validate_ios_project_metadata(original, {**generated, project: change})
        with self.assertRaises(build.BuildError):
            build.validate_ios_project_metadata(original, {**generated, workspace: '<Workspace><FileRef location="https://untrusted/project"/></Workspace>'})

    def test_captured_metadata_rejects_later_edits_or_a_different_recipe(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for path in (*build.IOS_GENERATED_PROJECT, 'mobile_app/ios/Podfile.lock'):
                file = root / path
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_text('pinned\n')
            env = {**environment(), 'RUNNER_TEMP': temporary}
            capture = {'recipe': env['GITHUB_SHA'], 'software': build.SOFTWARE_SHA,
                       'generator': 'CocoaPods 1.17.0',
                       'files': {p: build.sha256(root / p) for p in build.IOS_GENERATED_PROJECT},
                       'pod_lock_sha256': build.sha256(root / 'mobile_app/ios/Podfile.lock')}
            import json
            build.ios_project_capture(env).write_text(json.dumps(capture))
            with mock.patch.object(build, 'ROOT', root):
                self.assertEqual(build.verify_ios_project_capture(env), capture)
                with self.assertRaises(build.BuildError):
                    build.verify_ios_project_capture({**env, 'GITHUB_SHA': 'b' * 40})
                (root / build.IOS_GENERATED_PROJECT[0]).write_text('edited after capture')
                with self.assertRaises(build.BuildError):
                    build.verify_ios_project_capture(env)

    def test_ios_scheme_overlay_allows_only_the_two_pinned_flutter_migrations(self):
        source = (build.ROOT / build.IOS_SCHEME).read_text()
        value = build.ios_scheme_overlay(source)
        self.assertEqual(value.count('enableGPUValidationMode = "1"'), 1)
        self.assertEqual(value.count('customLLDBInitFile = "$(SRCROOT)/Flutter/ephemeral/flutter_lldbinit"'), 2)
        reverted = value.replace('      enableGPUValidationMode = "1"\n', '').replace(
            '      customLLDBInitFile = "$(SRCROOT)/Flutter/ephemeral/flutter_lldbinit"\n', '')
        self.assertEqual(reverted, source)
        for mutated in (value, source + source, source.replace('internal', 'external'),
                        source.replace('Launcher.LLDB', 'Launcher.Other'),
                        source + '\n<!-- customLLDBInitFile -->'):
            with self.assertRaises(build.BuildError):
                build.ios_scheme_overlay(mutated)

    def test_generated_macos_restore_cannot_hide_mobile_product_edits(self):
        allowed = 'mobile_app/macos/Flutter/Flutter-Debug.xcconfig'
        product = 'mobile_app/lib/main.dart'
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for name in (allowed, product):
                path = root / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('changed\n')
            with mock.patch.object(build, 'ROOT', root), \
                    mock.patch.object(build, 'output', side_effect=[allowed + '\n' + product, 'approved']), \
                    contextlib.redirect_stdout(io.StringIO()):
                build.restore_tool_metadata()
            self.assertEqual((root / allowed).read_text(), 'approved\n')
            self.assertEqual((root / product).read_text(), 'changed\n')

    def test_podspec_recovery_preserves_sdk_version_and_rejects_unknown_podfile(self):
        source = "target 'Runner' do\n  pod 'FirebaseMessaging', '11.15.0'\nend\n"
        value = build.ios_podfile_overlay(source)
        self.assertIn("pod 'FirebaseMessaging', '11.15.0'", value)
        self.assertIn("FirebaseCoreInternal-11.15.0.podspec.json", value)
        for changed in (value, source.replace('11.15.0', '11.16.0'), source + source):
            with self.assertRaises(build.BuildError):
                build.ios_podfile_overlay(changed)

    def test_kotlin_tool_overlay_is_one_explicit_build_setting_only(self):
        line = 'id "org.jetbrains.kotlin.android" version "1.8.22" apply false'
        self.assertEqual(build.android_build_settings(line), line.replace('1.8.22', '2.2.20'))
        for changed in (line + '\n' + line, line.replace('1.8.22', '1.9.0')):
            with self.assertRaises(build.BuildError):
                build.android_build_settings(changed)

    def test_261_software_and_owner_reference_package_are_rejected(self):
        self.assertEqual(build.SOFTWARE_BASE_SHA, 'b40abcc1af2b291a2e0c3a8c7688fe8647ca8c74')
        self.assertEqual(build.SOFTWARE_SHA, 'e3a3f174aa39cad5df7e745a0071b27f95feefd7')
        self.assertNotEqual(build.PACKAGE, 'com.aqer.yemen.uat.offline')
        previous = ['a' * 40, '7d09ad435790b6e5a7f43cc61fda5086085b9389',
                    '4eaf92b511a05e401ca916d6da1f199aa5196313',
                    '79fd9436f272f7c4d697e8fe9cabd61a99ff21f4', '']
        with mock.patch.object(build, 'output', side_effect=previous):
            with self.assertRaisesRegex(build.BuildError, 'unapproved_software_tree'):
                build.verify_source(env=environment())

    def test_ios_existing_client_key_cannot_inject_xcode_settings(self):
        expected = 'AIza' + 'x' * 35
        self.assertIn('AQER_IOS_MAPS_API_KEY = ' + expected, build.ios_configuration(expected))
        for value in (expected + '\nOTHER_SETTING=unsafe', expected + '\r', 'not-a-maps-key'):
            with self.subTest(value=value), self.assertRaises(build.BuildError):
                build.ios_configuration(value)

    def test_personal_apk_enforces_owner_approved_android7_api24(self):
        badging = (f"package: name='{build.PACKAGE}' versionCode='2202'\n"
                   "sdkVersion:'24'\ntargetSdkVersion:'36'\napplication-label:'عقاري'\n")
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(build.android_identity(badging, '2202')['min_sdk'], '24')
            for mutated in (badging.replace("sdkVersion:'24'", "sdkVersion:'25'"),
                            badging.replace("targetSdkVersion:'36'", "targetSdkVersion:'35'"),
                            badging.replace(build.PACKAGE, 'com.example.unapproved'),
                            badging.replace("versionCode='2202'", "versionCode='1868'"),
                            badging + 'application-debuggable\n'):
                with self.subTest(badging=mutated), self.assertRaises(build.BuildError):
                    build.android_identity(mutated, '2202')

    def test_owner_push_is_accepted_before_source_check(self):
        env = environment()
        build.verify_context(env)
        with mock.patch.object(build, 'verify_source') as source:
            signing.guard(env)
        source.assert_called_once()

    def test_other_actor_event_workflow_source_and_api_are_rejected(self):
        env = environment()
        cases = {'GITHUB_ACTOR': 'someone', 'GITHUB_REPOSITORY_OWNER': 'someone',
                 'GITHUB_EVENT_NAME': 'pull_request_target', 'GITHUB_REF': 'refs/heads/main',
                 'GITHUB_WORKFLOW_REF': 'untrusted', 'AQER_SIGNING_ENVIRONMENT': 'production',
                 'DOHA_ORIGIN': 'https://aqer-api-982331876719.me-central1.run.app',
                 'ANDROID_PACKAGE': 'com.example.other', 'AQER_BUILD': '1868'}
        for key, value in cases.items():
            with self.subTest(key=key), self.assertRaises(build.BuildError):
                build.verify_context({**env, key: value})

    def test_signing_never_accepts_a_changed_software_tree(self):
        with mock.patch.object(build, 'verify_source', side_effect=build.BuildError('unapproved_software_tree')):
            with self.assertRaises(signing.SigningError):
                signing.guard(environment())

    def test_checkout_head_must_equal_event_head(self):
        with mock.patch.object(build, 'output', return_value='b' * 40):
            with self.assertRaisesRegex(build.BuildError, 'checkout_head_mismatch'):
                build.verify_source(env=environment())

    def test_tree_mismatch_is_rejected(self):
        with mock.patch.object(build, 'output', side_effect=['a' * 40, 'b' * 40]):
            with self.assertRaisesRegex(build.BuildError, 'unapproved_software_tree'):
                build.verify_source(env=environment())

    def test_dirty_checkout_rejected(self):
        values = ['a' * 40, *build.TREES.values(), 'mobile_app/lib/main.dart']
        with mock.patch.object(build, 'output', side_effect=values):
            with self.assertRaisesRegex(build.BuildError, 'dirty_software_before_build'):
                build.verify_source(env=environment())

    def test_16k_rejects_a_4k_load_and_invalid_header(self):
        data = bytearray(120)
        data[:6] = b'\x7fELF\x02\x01'
        struct.pack_into('<Q', data, 32, 64)
        struct.pack_into('<HH', data, 54, 56, 1)
        struct.pack_into('<I', data, 64, 1)
        struct.pack_into('<Q', data, 112, 16384)
        build.elf16k(data)
        struct.pack_into('<Q', data, 112, 4096)
        with self.assertRaisesRegex(build.BuildError, 'native_library_not_16kb_aligned'):
            build.elf16k(data)
        with self.assertRaises(build.BuildError):
            build.elf16k(b'invalid')


if __name__ == '__main__':
    unittest.main()
