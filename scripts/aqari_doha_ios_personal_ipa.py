"""Package the unchanged approved iOS source for local Personal Team signing."""
import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import plistlib
import re
import shutil
import subprocess
import xml.etree.ElementTree as ET

RECIPE = Path(__file__).resolve().parents[1]
SOURCE = 'fdb65277644863bb6774d049b8dd4dcc125839ba'
APPROVED_TREES = {'mobile_app': 'eceaa9da7de67dcd00617d8ba358a9cb7fc5d0df', 'backend-api-runtime': '610ecb268421730d52379c9e07702655e8e9529b', 'web': '545f0b2d7e58e5079e0712e35776fae5e9d71d1b'}
BRANCH = 'work/aqari-c8-candidate-builds-20270101'
BUNDLE = 'com.aqer.yemen.ios.uat'
ORIGIN = 'https://aqariye.com'
POD_LOCK = 'infra/doha/ios311/Podfile.2332.lock'
POD_LOCK_SHA = '6f1dc6743487e596ebaE6229855bcc95da8babd861d39a79a25325fc8e2ddba6'.lower()
SDK_MACOS_SCAFFOLDS = {
    'mobile_app/macos/Flutter/Flutter-Debug.xcconfig',
    'mobile_app/macos/Flutter/Flutter-Release.xcconfig',
    'mobile_app/macos/Podfile',
}
GENERATED_NON_TARGET = SDK_MACOS_SCAFFOLDS | {
    'mobile_app/linux/flutter/generated_plugin_registrant.cc',
    'mobile_app/linux/flutter/generated_plugin_registrant.h',
    'mobile_app/linux/flutter/generated_plugins.cmake',
    'mobile_app/macos/Flutter/GeneratedPluginRegistrant.swift',
    'mobile_app/windows/flutter/generated_plugin_registrant.cc',
    'mobile_app/windows/flutter/generated_plugin_registrant.h',
    'mobile_app/windows/flutter/generated_plugins.cmake',
    'mobile_app/android/app/src/main/java/io/flutter/plugins/GeneratedPluginRegistrant.java',
    'mobile_app/.metadata',
}

def require(condition, reason):
    if not condition:
        raise SystemExit(reason)

def sha(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()

def git(directory, *args):
    return subprocess.check_output(['git', '-C', str(directory), *args], text=True, timeout=60).strip()

def core_module(source):
    specification = importlib.util.spec_from_file_location('aqari_approved_ios_recipe', source/'scripts/aqari_doha_ios_simulator.py')
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    # Retain the approved native configuration/overlays, update only reviewed component pins.
    module.SOURCE_TREES = APPROVED_TREES
    return module

def validate_build(value):
    require(bool(re.fullmatch(r'[1-9][0-9]{3,8}', value)) and int(value)>2341, 'Invalid physical build number')
    return value

def validate_identity(identity, build):
    for key, expected in {'CFBundleIdentifier':BUNDLE, 'CFBundleVersion':build,
                          'CFBundleSupportedPlatforms':['iPhoneOS'], 'CFBundlePackageType':'APPL'}.items():
        require(identity.get(key)==expected, 'Unexpected physical bundle '+key)

def validate_native(cpus, platform):
    require(cpus==['arm64'], 'An iPhoneOS arm64 binary is required')
    require('IOSSIMULATOR' not in platform and not re.search(r'platform\s+7\b',platform), 'Simulator binary is forbidden')
    require(bool(re.search(r'platform\s+(?:IOS|2)\s',platform)) or 'LC_VERSION_MIN_IPHONEOS' in platform,
            'The binary must target iPhoneOS')

def validate_workspace(content):
    root=ET.fromstring(content)
    require(root.tag=='Workspace' and len(root)==2 and
            all(child.tag=='FileRef' for child in root) and
            {child.get('location') for child in root}=={'group:Runner.xcodeproj','group:Pods/Pods.xcodeproj'},
            'Unexpected CocoaPods build workspace references')

def validate_generated_paths(paths):
    require(set(paths)<=GENERATED_NON_TARGET,
            'Unexpected source changes after Flutter pub get: '+', '.join(sorted(set(paths)-GENERATED_NON_TARGET)))

def validate_generated_header(path, content):
    if path in SDK_MACOS_SCAFFOLDS:
        if path.endswith('/Podfile'):
            require('flutter_macos_podfile_setup' in content and 'flutter_install_all_macos_pods' in content,
                    'Unexpected SDK macOS Podfile scaffold')
        else:
            require('ephemeral/Flutter-Generated.xcconfig' in content and
                    all(not line.strip() or line.lstrip().startswith(('#include','//')) for line in content.splitlines()),
                    'Unexpected SDK macOS xcconfig scaffold')
    elif path.endswith('/.metadata'):
        require('This file tracks properties' in content, 'Unexpected Flutter metadata format')
    else:
        require(bool(re.search(r'generated file[.,]?\s+do not edit',content[:1000],re.I)),
                'Non-target file is not an SDK-generated registration file')

def validate_generated_change_kind(path, tracked):
    require(not (tracked and path=='mobile_app/macos/Podfile'), 'Refusing to replace an accepted tracked macOS Podfile')

def validate_tracked_macos_delta(path, original, current):
    mode='debug' if path.endswith('/Flutter-Debug.xcconfig') else 'release'
    include=f'#include? "Pods/Target Support Files/Pods-Runner/Pods-Runner.{mode}.xcconfig"'
    require(current.strip()==(include+'\n'+original.strip()).strip(),
            'Tracked macOS configuration changed beyond the pinned SDK CocoaPods include')

def restore_non_target_generated(source):
    require(not git(source,'diff','--cached','--name-only'), 'Unexpected staged source mutation')
    tracked=git(source,'diff','--name-only').splitlines()
    untracked=git(source,'ls-files','--others','--exclude-standard').splitlines()
    validate_generated_paths(tracked+untracked)
    for path in tracked+untracked:
        validate_generated_change_kind(path,path in tracked)
        actual=source/path
        require(not actual.is_symlink() and actual.resolve().is_relative_to(source.resolve()), 'Generated file escapes the approved checkout')
        validate_generated_header(path,actual.read_text(encoding='utf-8'))
        if path in tracked:
            original=git(source,'show',SOURCE+':'+path)
            validate_generated_header(path,original)
            if path in SDK_MACOS_SCAFFOLDS:
                validate_tracked_macos_delta(path,original,actual.read_text(encoding='utf-8'))
    if tracked:
        subprocess.run(['git','-C',str(source),'restore','--source='+SOURCE,'--worktree','--',*tracked],check=True,timeout=60)
    for path in untracked:
        (source/path).unlink()
    if tracked or untracked:
        print(json.dumps({'restored_tracked_non_target_generated_files':tracked,
                          'discarded_untracked_non_target_generated_files':untracked,'application_source_unchanged':True}))
    require(not git(source,'status','--porcelain=v1'), 'Application checkout did not return to exact approved source')

def preflight(source, require_clean=True):
    require(source.resolve()!=RECIPE.resolve(), 'Recipe and application checkouts must be separate')
    require(git(source,'rev-parse','HEAD')==SOURCE, 'Application source must remain the reviewed C8 candidate SHA')
    require(os.environ.get('GITHUB_REPOSITORY')=='JJalal1/real-estate-uat-backend', 'Unapproved repository')
    require(os.environ.get('GITHUB_REF')=='refs/heads/'+BRANCH, 'Unapproved recipe ref')
    require(os.environ.get('DOHA_ORIGIN')==ORIGIN and os.environ.get('IOS_BUNDLE_ID')==BUNDLE, 'Unapproved Doha origin or bundle')
    if require_clean:
        require(not git(source,'status','--porcelain=v1'), 'The approved application checkout must be clean')
    require(sha(RECIPE/POD_LOCK)==POD_LOCK_SHA, 'The accepted native dependency lock changed')
    core=core_module(source)
    core.verify_source()
    core.verify_configuration()
    return core

def configure(source):
    core=preflight(source,require_clean=False)
    restore_non_target_generated(source)
    core.proof_directory().mkdir(parents=True, exist_ok=True)
    core.configure()
    shutil.copyfile(RECIPE/POD_LOCK, source/'mobile_app/ios/Podfile.lock')
    print('Approved #311 inputs and native lock restored; no Apple credentials are used in CI')

def native_manifest(app):
    result=[]
    magic=(b'\xce\xfa\xed\xfe',b'\xcf\xfa\xed\xfe',b'\xfe\xed\xfa\xce',b'\xfe\xed\xfa\xcf',b'\xca\xfe\xba\xbe',b'\xca\xfe\xba\xbf')
    for path in sorted(app.rglob('*')):
        if not path.is_file() or path.is_symlink():continue
        with path.open('rb') as stream:header=stream.read(4)
        if header not in magic:continue
        cpus=subprocess.check_output(['xcrun','lipo','-archs',str(path)],text=True,timeout=30).strip().split()
        platform=subprocess.check_output(['xcrun','vtool','-show-build',str(path)],text=True,timeout=30)
        if not re.search(r'platform\s+(?:IOS|2)\s',platform):
            platform+='\n'+subprocess.check_output(['xcrun','otool','-l',str(path)],text=True,timeout=30)
        validate_native(cpus,platform)
        result.append({'path':path.relative_to(app).as_posix(),'architectures':cpus,'platform':'iPhoneOS','sha256':sha(path)})
    require(any(x['path']=='Runner' for x in result), 'Missing native app executable')
    require(any(x['path']=='Frameworks/App.framework/App' for x in result), 'Missing release AOT framework')
    return result

def encrypt_private_file(core, source, plaintext, encrypted):
    policy=json.loads((source/'docs/PUBLIC_UAT_DELIVERY.json').read_text())
    subprocess.run([os.environ['AQARI_OPENSSL_BIN'],'cms','-encrypt','-binary','-aes-256-gcm','-outform','DER',
                    '-in',str(plaintext),'-out',str(encrypted),'-recip',str(source/policy['recipient_certificate']),
                    '-keyopt','rsa_padding_mode:oaep','-keyopt','rsa_oaep_md:sha256'],check=True,timeout=120)

def preserve(source):
    core=preflight(source,require_clean=False)
    build=validate_build(os.environ['BUILD_NUMBER']);proof=core.proof_directory()
    app=source/'mobile_app/build/ios/iphoneos/Runner.app'
    require(app.is_dir() and (app/'Info.plist').is_file(), 'No compiled application to preserve')
    manifest=core.bundle_manifest(app)
    archive=proof.parent/f'AQARI-{build}-unverified-compiled-app.zip'
    encrypted=proof/f'AQARI-{build}-unverified-compiled-app.zip.cms'
    subprocess.run(['ditto','-c','-k','--sequesterRsrc','--keepParent',str(app),str(archive)],check=True,timeout=180)
    encrypt_private_file(core,source,archive,encrypted)
    record={'source_commit':SOURCE,'recipe_commit':git(RECIPE,'rev-parse','HEAD'),
            'workflow_run_id':os.environ['GITHUB_RUN_ID'],'build_number':build,
            'status':'UNVERIFIED_COMPILED_APP_NOT_READY_FOR_INSTALL',
            'archive_sha256':sha(archive),'encrypted_archive_sha256':sha(encrypted),
            'bundle_manifest_sha256':manifest,'validation_passed':False,'installed':False}
    (proof/'UNVERIFIED_COMPILED_APP.json').write_text(json.dumps(record,indent=2)+'\n')
    print('Encrypted compiled app retained before post-build validation; no acceptance is claimed')

def package(source):
    core=preflight(source, require_clean=False)
    build=validate_build(os.environ['BUILD_NUMBER'])
    proof=core.proof_directory();app=source/'mobile_app/build/ios/iphoneos/Runner.app'
    identity=plistlib.loads((app/'Info.plist').read_bytes())
    validate_identity(identity,build)
    configuration=core.oauth_configuration()
    core.verify_google_plist(identity,configuration)
    require(not (app/'embedded.mobileprovision').exists(), 'The package must await local Personal Team signing')
    require(not (app/'_CodeSignature').exists(), 'Unexpected pre-signed application')
    services=json.loads((proof/'SERVICE_CONFIGURATION.json').read_text())
    require(sha(app/'GoogleService-Info.plist')==services['firebase_plist_sha256'], 'Unexpected built Firebase configuration')
    require(hashlib.sha256(str(identity.get('AqerGoogleMapsAPIKey','')).encode()).hexdigest()==services['maps_key_sha256'], 'Unexpected built Maps configuration')
    aot=(app/'Frameworks/App.framework/App').read_bytes()
    require((ORIGIN+'/api').encode() in aot and configuration['audience'].encode() in aot, 'Doha API and approved private audience must be present in release AOT')
    require(b'simulator-only.apps.googleusercontent.com' not in aot, 'Simulator OAuth fixture is forbidden')
    require(sha(source/'mobile_app/ios/Podfile.lock')==POD_LOCK_SHA, 'Native dependency lock drifted')
    changed=set(git(source,'diff','--name-only').splitlines())
    allowed={'mobile_app/ios/Podfile','mobile_app/ios/Runner/Info.plist',
             'mobile_app/ios/Runner.xcodeproj/xcshareddata/xcschemes/Runner.xcscheme',
             'mobile_app/ios/Runner.xcodeproj/project.pbxproj',
             'mobile_app/ios/Runner.xcworkspace/contents.xcworkspacedata'}
    require(changed<=allowed, 'Unexpected source mutation during physical build')
    validate_workspace((source/'mobile_app/ios/Runner.xcworkspace/contents.xcworkspacedata').read_bytes())
    binaries=native_manifest(app)
    before=core.bundle_manifest(app)
    staging=proof.parent/'aqari-iphoneos-payload'
    payload=staging/'Payload';payload.mkdir(parents=True)
    subprocess.run(['ditto',str(app),str(payload/'Runner.app')],check=True,timeout=120)
    require(core.bundle_manifest(payload/'Runner.app')==before, 'Staged application differs from compiled application')
    ipa=proof.parent/f'AQARI-{build}-iPhoneOS-unsigned.ipa'
    subprocess.run(['ditto','-c','-k','--sequesterRsrc','--keepParent',str(payload),str(ipa)],check=True,timeout=180)
    extracted=proof.parent/'aqari-iphoneos-ipa-verification'
    subprocess.run(['ditto','-x','-k',str(ipa),str(extracted)],check=True,timeout=180)
    require(core.bundle_manifest(extracted/'Payload/Runner.app')==before, 'Archived application differs from compiled application')
    validate_identity(plistlib.loads((extracted/'Payload/Runner.app/Info.plist').read_bytes()),build)
    encrypted=proof/f'AQARI-{build}-iPhoneOS-unsigned.ipa.cms'
    encrypt_private_file(core,source,ipa,encrypted)
    toolchain=json.loads(subprocess.check_output(['flutter','--version','--machine'],text=True,timeout=60))
    require(toolchain.get('frameworkVersion')=='3.38.10' and toolchain.get('dartSdkVersion','').startswith('3.10.9'), 'Unexpected Flutter or Dart version')
    receipt={'source_commit':SOURCE,'recipe_commit':git(RECIPE,'rev-parse','HEAD'),'workflow_run_id':os.environ['GITHUB_RUN_ID'],
             'simulator_reference_run_id':'51491774103','simulator_reference_build':'2332','build_number':build,
             'bundle_id':BUNDLE,'sdk_platform':'iPhoneOS','architectures':['arm64'],'api_url_embedded':ORIGIN+'/api',
             'native_google_callback_verified':True,'native_google_client_sha256':core.IOS_OAUTH_SHA256,
             'iap_audience_sha256':core.IAP_AUDIENCE_SHA256,'firebase_client_configuration_verified':True,
             'native_maps_key_configuration_verified':True,'dependency_lock_sha256':POD_LOCK_SHA,
             'ipa_sha256':sha(ipa),'encrypted_ipa_sha256':sha(encrypted),'compiled_and_archived_bundle_manifest_sha256':before,
             'verified_exact_archived_payload':True,'signing_state':'UNSIGNED_FOR_LOCAL_ALTSTORE_PERSONAL_TEAM',
             'signed_bundle_identity_verified':False,'installed_on_physical_iphone':False,'physical_journeys_tested':False,
             'Flutter':toolchain,'source_build_overlays':sorted(changed),'app_extensions':len(list(app.rglob('*.appex'))),
             'existing_production_or_DNS_changed':False}
    for name,value in (('BUILD_RECEIPT.json',receipt),('MACHO_MANIFEST.json',binaries)):
        (proof/name).write_text(json.dumps(value,indent=2)+'\n')
    shutil.copyfile(source/'mobile_app/ios/Podfile.lock',proof/'Podfile.lock')
    for fallback in (proof/f'AQARI-{build}-unverified-compiled-app.zip.cms',proof/'UNVERIFIED_COMPILED_APP.json'):
        if fallback.exists():
            require(fallback.resolve().is_relative_to(proof.resolve()), 'Invalid diagnostic cleanup path')
            fallback.unlink()
    print(json.dumps(receipt,indent=2))

if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=('preflight','configure','preserve','package'))
    parser.add_argument('--source-dir',required=True,type=Path)
    args=parser.parse_args()
    {'preflight':preflight,'configure':configure,'preserve':preserve,'package':package}[args.action](args.source_dir.resolve())
