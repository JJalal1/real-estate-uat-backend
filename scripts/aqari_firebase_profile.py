"""Deterministic, UAT-only native SDK metadata for the approved private build.

Application source is untouched. Every tracked overlay is compared again before
delivery. Client values are generated only in ignored files, never in receipts.
"""
import base64
import json
from pathlib import Path
import plistlib
import re

from prepare_uat_firebase import validate

PROFILE = 'private-monitor'
GOOGLE_SERVICES = '4.4.4'
CRASHLYTICS_PLUGIN = '3.0.6'
IOS_CLIENT_ID = '982331876719-lbcpmi12okb782jdntf3t16dc43jair6.apps.googleusercontent.com'
ANDROID_SDKS = {
    'firebase-analytics': '23.0.0',
    'firebase-crashlytics': '20.0.2',
    'firebase-perf': '22.0.2',
    'firebase-appcheck': '19.0.1',
    'firebase-appcheck-playintegrity': '19.0.1',
}
IOS_PODS = ('FirebaseAnalytics/Core', 'FirebaseCrashlytics', 'FirebasePerformance', 'FirebaseAppCheck')
# Work's optional SDK bridge uses reflection. Preserve just its public entry
# points in release builds; keep R8 enabled for the application and other SDKs.
ANDROID_REFLECTION_CLASSES = (
    'com.google.firebase.analytics.FirebaseAnalytics',
    'com.google.firebase.crashlytics.FirebaseCrashlytics',
    'com.google.firebase.perf.FirebasePerformance',
    'com.google.firebase.perf.metrics.Trace',
    'com.google.firebase.appcheck.FirebaseAppCheck',
    'com.google.firebase.appcheck.AppCheckProviderFactory',
    'com.google.firebase.appcheck.playintegrity.PlayIntegrityAppCheckProviderFactory',
)
ANDROID_KEEP_RULES = ''.join(
    '-keep class ' + name + ' { public *; }\n'
    for name in ANDROID_REFLECTION_CLASSES
) + ('-keep class * extends com.google.firebase.appcheck.FirebaseAppCheck { public *; }\n'
     '-keep class * extends com.google.firebase.appcheck.AppCheckToken { public *; }\n')
ANDROID_R8_OVERLAY = (
    '\n// Isolated acceptance profile: reflection entry points, not a global R8 bypass.\n'
    'def aqariFirebaseKeep = new File(project.buildDir, "aqari-private-firebase.pro")\n'
    'aqariFirebaseKeep.parentFile.mkdirs()\n'
    'aqariFirebaseKeep.setText("""\n' + ANDROID_KEEP_RULES + '""", "UTF-8")\n'
    'android.buildTypes.release.proguardFile(aqariFirebaseKeep)\n'
)
ANDROID_FILES = ('mobile_app/android/app/build.gradle',
                 'mobile_app/android/app/src/main/AndroidManifest.xml')
IOS_FILES = ('mobile_app/ios/Runner/Info.plist',)
ANDROID_METADATA = {
    'aqer_firebase_diagnostics': True,
    # The private emulator profile uses Work's explicit in-memory debug exchange.
    # It never installs a provider which generates/logs a debug secret.
    'aqer_firebase_app_check': False,
    'firebase_analytics_collection_enabled': False,
    # Owner deferred Analytics. Runtime smoke controls cannot re-enable it in
    # this acceptance build; Crashlytics and Performance remain independent.
    'firebase_analytics_collection_deactivated': True,
    'google_analytics_automatic_screen_reporting_enabled': False,
    'google_analytics_adid_collection_enabled': False,
    'google_analytics_default_allow_ad_personalization_signals': False,
    'google_analytics_default_allow_ad_user_data': False,
    'firebase_crashlytics_collection_enabled': False,
    'firebase_performance_collection_enabled': False,
}
IOS_METADATA = {
    'AqerFirebaseDiagnostics': True,
    'AqerFirebaseAppCheck': False,
    'FIREBASE_ANALYTICS_COLLECTION_ENABLED': False,
    'FIREBASE_ANALYTICS_COLLECTION_DEACTIVATED': True,
    'FirebaseAutomaticScreenReportingEnabled': False,
    'GOOGLE_ANALYTICS_IDFV_COLLECTION_ENABLED': False,
    'GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_PERSONALIZATION_SIGNALS': False,
    'GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_USER_DATA': False,
    'FirebaseCrashlyticsCollectionEnabled': False,
    'firebase_performance_collection_enabled': False,
}


class ProfileError(ValueError):
    """Non-secret reason code."""


def enabled(env):
    value = env.get('AQARI_FIREBASE_PROFILE', '')
    if value not in ('', PROFILE):
        raise ProfileError('unknown_firebase_build_profile')
    if value and (env.get('AQER_SIGNING_ENVIRONMENT') != 'uat' or
                  env.get('ANDROID_PACKAGE') != 'com.aqer.yemen.uat' or
                  env.get('IOS_BUNDLE') != 'com.aqer.yemen.ios.uat'):
        raise ProfileError('isolated_uat_identity_required_for_firebase_profile')
    return bool(value)


def settings(original):
    anchor = '    id "org.jetbrains.kotlin.android" version "2.2.20" apply false\n'
    if original.count(anchor) != 1 or 'com.google.gms.google-services' in original:
        raise ProfileError('unexpected_android_plugin_metadata')
    return original.replace(anchor, anchor +
        f'    id "com.google.gms.google-services" version "{GOOGLE_SERVICES}" apply false\n'
        f'    id "com.google.firebase.crashlytics" version "{CRASHLYTICS_PLUGIN}" apply false\n')


def gradle(original):
    anchor = '    id "dev.flutter.flutter-gradle-plugin"\n'
    dependency = '    implementation "com.google.firebase:firebase-messaging:25.0.1"\n'
    if original.count(anchor) != 1 or original.count(dependency) != 1 or 'firebase-crashlytics:' in original:
        raise ProfileError('unexpected_android_dependency_metadata')
    value = original.replace(anchor, anchor +
        '    id "com.google.gms.google-services"\n'
        '    id "com.google.firebase.crashlytics"\n')
    return value.replace(dependency, dependency + ''.join(
        f'    implementation "com.google.firebase:{name}:{version}"\n'
        for name, version in ANDROID_SDKS.items())) + ANDROID_R8_OVERLAY


def manifest(original):
    anchor = '        <meta-data android:name="firebase_messaging_auto_init_enabled" android:value="false" />\n'
    header = '<manifest xmlns:android="http://schemas.android.com/apk/res/android">'
    if original.count(anchor) != 1 or original.count(header) != 1 or 'aqer_firebase_diagnostics' in original:
        raise ProfileError('unexpected_android_manifest_metadata')
    value = original.replace(header, header[:-1] + ' xmlns:tools="http://schemas.android.com/tools">')
    # These SDK manifest permissions are unnecessary for non-advertising telemetry.
    permissions = ('com.google.android.gms.permission.AD_ID',
                   'android.permission.ACCESS_ADSERVICES_AD_ID',
                   'android.permission.ACCESS_ADSERVICES_ATTRIBUTION')
    value = value.replace('    <application\n', ''.join(
        f'    <uses-permission android:name="{name}" tools:node="remove" />\n'
        for name in permissions) + '\n    <application\n')
    return value.replace(anchor, anchor + ''.join(
        f'        <meta-data android:name="{name}" android:value="{str(flag).lower()}" />\n'
        for name, flag in ANDROID_METADATA.items()))


def podfile(original):
    anchor = "  pod 'FirebaseMessaging', '11.15.0'\n"
    if original.count(anchor) != 1 or 'FirebaseCrashlytics' in original:
        raise ProfileError('unexpected_ios_firebase_pods')
    return original.replace(anchor, anchor + ''.join(
        f"  pod '{name}', '11.15.0'\n" for name in IOS_PODS))


def ios_config(encoded, client_id=''):
    if not encoded or len(encoded) > 90000:
        raise ProfileError('matching_ios_firebase_configuration_required')
    try:
        raw = base64.b64decode(encoded, validate=True)
        config = plistlib.loads(raw)
    except Exception:
        raise ProfileError('invalid_ios_firebase_configuration') from None
    if (config.get('PROJECT_ID') != 'aqer-yemen' or
            config.get('BUNDLE_ID') != 'com.aqer.yemen.ios.uat' or
            config.get('GOOGLE_APP_ID') != '1:982331876719:ios:a018233afb28089f58f49a' or
            str(config.get('GCM_SENDER_ID')) != '982331876719' or
            not re.fullmatch(r'AIza[A-Za-z0-9_-]{35}', str(config.get('API_KEY', '')))):
        raise ProfileError('ios_firebase_identity_mismatch')
    selected = client_id or config.get('CLIENT_ID', '')
    if selected != IOS_CLIENT_ID:
        raise ProfileError('matching_ios_google_oauth_client_required')
    if config.get('CLIENT_ID') and config['CLIENT_ID'] != selected:
        raise ProfileError('ios_google_oauth_client_mismatch')
    reverse = '.'.join(reversed(selected.split('.')))
    if config.get('REVERSED_CLIENT_ID') and config['REVERSED_CLIENT_ID'] != reverse:
        raise ProfileError('ios_google_callback_mismatch')
    return raw, selected, reverse


def info(original, selected, reverse):
    value = plistlib.loads(original.encode())
    if any(key in value for key in (*IOS_METADATA, 'GIDClientID')):
        raise ProfileError('unexpected_ios_collection_metadata')
    value.update(IOS_METADATA)
    value['GIDClientID'] = selected
    schemes = value.setdefault('CFBundleURLTypes', [])
    if any(reverse in row.get('CFBundleURLSchemes', []) for row in schemes):
        raise ProfileError('duplicate_google_callback')
    schemes.append({'CFBundleTypeRole': 'Editor', 'CFBundleURLSchemes': [reverse]})
    return plistlib.dumps(value,sort_keys=False).decode()


def configure_android(root, env):
    encoded = env.get('AQER_UAT_GOOGLE_SERVICES_JSON_BASE64', '')
    if not encoded or len(encoded) > 90000:
        raise ProfileError('matching_android_firebase_configuration_required')
    try:
        raw = base64.b64decode(encoded, validate=True)
        validate(raw, package='com.aqer.yemen.uat')
    except Exception:
        raise ProfileError('android_firebase_identity_mismatch') from None
    target = root/'mobile_app/android/app/src/uat/google-services.json'
    target.parent.mkdir(parents=True,exist_ok=True)
    target.write_bytes(raw)
    for path, transform in zip(ANDROID_FILES,(gradle,manifest)):
        target=root/path
        target.write_text(transform(target.read_text()),newline='\n')


def configure_ios(root, env):
    raw, selected, reverse = ios_config(env.get('AQER_UAT_GOOGLE_SERVICE_INFO_PLIST_BASE64',''),
                                      env.get('AQARI_GOOGLE_IOS_CLIENT_ID',''))
    target=root/IOS_FILES[0]
    target.write_text(info(target.read_text(),selected,reverse),newline='\n')
    target=root/'mobile_app/ios/Runner/GoogleService-Info.plist'
    target.write_bytes(raw)


def bundle_ios_config(root):
    import shutil
    source=root/'mobile_app/ios/Runner/GoogleService-Info.plist'
    raw=source.read_bytes()
    config=plistlib.loads(raw)
    if config.get('BUNDLE_ID')!='com.aqer.yemen.ios.uat':
        raise ProfileError('ios_firebase_bundle_identity_mismatch')
    bundled=[]
    for platform in ('iphoneos','iphonesimulator'):
        app=root/'mobile_app/build/ios'/platform/'Runner.app'
        if app.exists():
            info=plistlib.loads((app/'Info.plist').read_bytes())
            if info.get('CFBundleIdentifier')!='com.aqer.yemen.ios.uat':
                raise ProfileError('ios_product_bundle_mismatch')
            shutil.copyfile(source,app/'GoogleService-Info.plist')
            bundled.append(platform)
    if not bundled:raise ProfileError('built_ios_product_required')
    return bundled
