import importlib.util
from pathlib import Path
import unittest

PATH=Path(__file__).resolve().parents[1]/'aqari_doha_ios_personal_ipa.py'
spec=importlib.util.spec_from_file_location('physical_recipe',PATH)
recipe=importlib.util.module_from_spec(spec)
spec.loader.exec_module(recipe)

class PhysicalIdentityTests(unittest.TestCase):
    def identity(self,**overrides):
        return {'CFBundleIdentifier':recipe.BUNDLE,'CFBundleVersion':'2333',
                'CFBundleSupportedPlatforms':['iPhoneOS'],'CFBundlePackageType':'APPL',**overrides}
    def test_real_device_identity(self):recipe.validate_identity(self.identity(),'2333')
    def test_simulator_bundle_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_identity(self.identity(CFBundleSupportedPlatforms=['iPhoneSimulator']),'2333')
    def test_other_bundle_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_identity(self.identity(CFBundleIdentifier='com.example.other'),'2333')
    def test_other_build_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_identity(self.identity(CFBundleVersion='2332'),'2333')
    def test_framework_instead_of_app_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_identity(self.identity(CFBundlePackageType='FMWK'),'2333')
    def test_new_build_number(self):self.assertEqual(recipe.validate_build('2333'),'2333')
    def test_old_build_number_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_build('2332')
    def test_untrusted_build_argument_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_build('2333 --other')

class NativePlatformTests(unittest.TestCase):
    def test_device_arm64(self):recipe.validate_native(['arm64'],' platform IOS\n minos 15.5\n')
    def test_numeric_device_platform(self):recipe.validate_native(['arm64'],' platform 2\n')
    def test_legacy_device_load_command(self):recipe.validate_native(['arm64'],'LC_VERSION_MIN_IPHONEOS')
    def test_intel_simulator_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_native(['x86_64'],' platform IOSSIMULATOR\n')
    def test_arm_simulator_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_native(['arm64'],' platform IOSSIMULATOR\n')
    def test_mixed_architecture_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_native(['arm64','x86_64'],' platform IOS\n')
    def test_macos_binary_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_native(['arm64'],' platform MACOS\n')
    def test_unknown_platform_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_native(['arm64'],'')

class GeneratedFileBoundaryTests(unittest.TestCase):
    def test_only_non_target_generated_registration_is_allowed(self):
        recipe.validate_generated_paths(['mobile_app/windows/flutter/generated_plugins.cmake',
                                         'mobile_app/macos/Flutter/GeneratedPluginRegistrant.swift',
                                         'mobile_app/.metadata'])
    def test_ios_native_change_is_blocked(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_paths(['mobile_app/ios/Runner/GeneratedPluginRegistrant.m'])
    def test_application_logic_change_is_blocked(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_paths(['mobile_app/lib/core/network/api_client.dart'])
    def test_other_platform_source_is_blocked(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_paths(['mobile_app/windows/runner/main.cpp'])
    def test_generated_header_is_required_before_discarding_untracked_file(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_header('mobile_app/windows/flutter/generated_plugins.cmake','ordinary user source')
    def test_sdk_generated_header_is_accepted(self):
        recipe.validate_generated_header('mobile_app/windows/flutter/generated_plugins.cmake','# Generated file, do not edit.\n')
    def test_new_sdk_macos_config_is_classified(self):
        recipe.validate_generated_paths(['mobile_app/macos/Flutter/Flutter-Debug.xcconfig','mobile_app/macos/Podfile'])
        recipe.validate_generated_header('mobile_app/macos/Flutter/Flutter-Debug.xcconfig','#include "ephemeral/Flutter-Generated.xcconfig"\n')
    def test_existing_tracked_macos_config_is_not_discarded(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_change_kind('mobile_app/macos/Podfile',True)
    def test_arbitrary_macos_config_content_is_not_discarded(self):
        with self.assertRaises(SystemExit):recipe.validate_generated_header('mobile_app/macos/Flutter/Flutter-Debug.xcconfig','unknown project data')
    def test_only_pinned_sdk_include_may_change_tracked_macos_config(self):
        original='#include "ephemeral/Flutter-Generated.xcconfig"\n'
        current='#include? "Pods/Target Support Files/Pods-Runner/Pods-Runner.debug.xcconfig"\n'+original
        recipe.validate_tracked_macos_delta('mobile_app/macos/Flutter/Flutter-Debug.xcconfig',original,current)
    def test_other_tracked_macos_delta_is_rejected(self):
        original='#include "ephemeral/Flutter-Generated.xcconfig"\n'
        with self.assertRaises(SystemExit):recipe.validate_tracked_macos_delta('mobile_app/macos/Flutter/Flutter-Debug.xcconfig',original,original+'OTHER_SETTING=YES\n')

class CocoaPodsWorkspaceTests(unittest.TestCase):
    def test_only_runner_and_locked_pods_are_allowed(self):
        recipe.validate_workspace('<Workspace><FileRef location="group:Runner.xcodeproj"/><FileRef location="group:Pods/Pods.xcodeproj"/></Workspace>')
    def test_missing_pods_is_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_workspace('<Workspace><FileRef location="group:Runner.xcodeproj"/></Workspace>')
    def test_unapproved_project_is_rejected(self):
        with self.assertRaises(SystemExit):recipe.validate_workspace('<Workspace><FileRef location="group:Runner.xcodeproj"/><FileRef location="group:Other.xcodeproj"/></Workspace>')

if __name__=='__main__':unittest.main()
