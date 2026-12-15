"""Build metadata boundaries; synthetic client values only."""
import base64
from pathlib import Path
import plistlib
import sys
import unittest

sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
import aqari_firebase_profile as profile
import aqari_private_build as build


class FirebaseProfileTests(unittest.TestCase):
    def test_profile_fails_closed_for_other_identities_and_unknown_modes(self):
        env={'AQARI_FIREBASE_PROFILE':profile.PROFILE,'AQER_SIGNING_ENVIRONMENT':'uat',
             'ANDROID_PACKAGE':'com.aqer.yemen.uat','IOS_BUNDLE':'com.aqer.yemen.ios.uat'}
        self.assertTrue(profile.enabled(env))
        self.assertFalse(profile.enabled({}))
        for field,value in (('ANDROID_PACKAGE','com.aqer.yemen.uat.offline'),
                            ('IOS_BUNDLE','com.other.app'),('AQER_SIGNING_ENVIRONMENT','production'),
                            ('AQARI_FIREBASE_PROFILE','production')):
            with self.assertRaises(profile.ProfileError):profile.enabled({**env,field:value})

    def test_android_changes_are_exact_metadata_and_preserve_messaging(self):
        paths=(build.ROOT/'mobile_app/android')
        original=(paths/'app/build.gradle').read_text(encoding='utf-8')
        changed=profile.gradle(original)
        self.assertIn('firebase-messaging:25.0.1',changed)
        self.assertNotIn('firebase-perf"',changed)
        for name,version in profile.ANDROID_SDKS.items():
            changed=changed.replace(f'    implementation "com.google.firebase:{name}:{version}"\n','')
        changed=changed.replace('    id "com.google.gms.google-services"\n','').replace('    id "com.google.firebase.crashlytics"\n','')
        changed=changed.removesuffix(profile.ANDROID_R8_OVERLAY)
        self.assertEqual(changed,original)
        with self.assertRaises(profile.ProfileError):profile.gradle(profile.gradle(original))
        source=(paths/'settings.gradle').read_text(encoding='utf-8')
        with self.assertRaises(profile.ProfileError):profile.settings(source)
        self.assertIn('4.4.4',profile.settings(build.android_build_settings(source)))

    def test_release_reflection_keeps_only_optional_sdk_entry_points(self):
        rules=profile.ANDROID_KEEP_RULES
        for name in profile.ANDROID_REFLECTION_CLASSES:
            self.assertIn('-keep class '+name+' { public *; }',rules)
        self.assertNotIn('com.google.firebase.**',rules)
        self.assertNotIn('-dontobfuscate',rules)
        self.assertNotIn('-dontshrink',rules)
        self.assertIn('project.buildDir',profile.ANDROID_R8_OVERLAY)
        self.assertNotIn('minifyEnabled false',profile.ANDROID_R8_OVERLAY)

    def test_private_manifest_does_not_enable_advertising_or_native_debug_provider(self):
        source=(build.ROOT/profile.ANDROID_FILES[1]).read_text(encoding='utf-8')
        result=profile.manifest(source)
        self.assertIn('android:name="aqer_firebase_app_check" android:value="false"',result)
        self.assertIn('android:name="aqer_firebase_diagnostics" android:value="true"',result)
        self.assertIn('android:name="com.google.android.gms.permission.AD_ID" tools:node="remove"',result)
        self.assertIn('firebase_messaging_auto_init_enabled" android:value="false"',result)
        self.assertIn('firebase_analytics_collection_deactivated" android:value="true"',result)
        with self.assertRaises(profile.ProfileError):profile.manifest(result)

    def test_ios_configuration_is_bound_to_exact_project_app_bundle_and_callback(self):
        client=profile.IOS_CLIENT_ID
        source={'PROJECT_ID':'aqer-yemen','BUNDLE_ID':'com.aqer.yemen.ios.uat',
                'GOOGLE_APP_ID':'1:982331876719:ios:a018233afb28089f58f49a',
                'GCM_SENDER_ID':'982331876719','API_KEY':'AIza'+'a'*35,'CLIENT_ID':client}
        def encoded(value):return base64.b64encode(plistlib.dumps(value)).decode()
        _,selected,reverse=profile.ios_config(encoded(source))
        self.assertEqual(selected,client)
        self.assertEqual(reverse,'com.googleusercontent.apps.982331876719-lbcpmi12okb782jdntf3t16dc43jair6')
        for key,value in (('BUNDLE_ID','com.other.app'),('PROJECT_ID','another-project'),
                          ('GOOGLE_APP_ID','1:982331876719:ios:deadbeef'),
                          ('REVERSED_CLIENT_ID','com.other.callback')):
            with self.assertRaises(profile.ProfileError):profile.ios_config(encoded({**source,key:value}))
        with self.assertRaises(profile.ProfileError):profile.ios_config('')
        with self.assertRaises(profile.ProfileError):profile.ios_config(encoded(source),'982331876719-other.apps.googleusercontent.com')

    def test_ios_preserves_existing_schemes_and_limits_pod_and_info_changes(self):
        client='982331876719-synthetic.apps.googleusercontent.com'
        reverse='com.googleusercontent.apps.982331876719-synthetic'
        source=(build.ROOT/profile.IOS_FILES[0]).read_text(encoding='utf-8')
        before=plistlib.loads(source.encode());after=plistlib.loads(profile.info(source,client,reverse).encode())
        self.assertIs(after['FIREBASE_ANALYTICS_COLLECTION_DEACTIVATED'],True)
        self.assertEqual(after['CFBundleURLTypes'][:-1],before['CFBundleURLTypes'])
        self.assertEqual(after['CFBundleURLTypes'][-1]['CFBundleURLSchemes'],[reverse])
        for key in (*profile.IOS_METADATA,'GIDClientID'):after.pop(key)
        after['CFBundleURLTypes'].pop()
        self.assertEqual(after,before)
        original=(build.ROOT/'mobile_app/ios/Podfile').read_text(encoding='utf-8')
        pods=profile.podfile(original)
        self.assertIn("pod 'FirebaseAnalytics/Core', '11.15.0'",pods)
        for name in profile.IOS_PODS:pods=pods.replace(f"  pod '{name}', '11.15.0'\n",'')
        self.assertEqual(pods,original)
        with self.assertRaises(profile.ProfileError):profile.podfile(profile.podfile(original))


if __name__=='__main__':unittest.main()
