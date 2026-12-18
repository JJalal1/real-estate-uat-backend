import plistlib
import unittest
from pathlib import Path
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
ANDROID = ROOT / 'mobile_app/android/app/src'
NAMESPACE = '{http://schemas.android.com/apk/res/android}'
IOS = ROOT / 'mobile_app/ios/Runner'
PRIVATE_DOMAINS = {
    'root', 'file', 'database', 'sharedpref', 'external',
    'device_root', 'device_file', 'device_database', 'device_sharedpref',
}
BROAD_MEDIA_PERMISSIONS = {
    'READ_EXTERNAL_STORAGE', 'WRITE_EXTERNAL_STORAGE', 'READ_MEDIA_IMAGES',
    'READ_MEDIA_VIDEO', 'READ_MEDIA_VISUAL_USER_SELECTED', 'MANAGE_EXTERNAL_STORAGE',
}


class StorePrivacyTest(unittest.TestCase):
    def test_backup_and_transfer_exclude_application_data(self):
        app = ET.parse(ANDROID / 'main/AndroidManifest.xml').getroot().find('application')
        self.assertEqual(app.attrib[NAMESPACE + 'allowBackup'], 'false')
        for attribute, sections in [('fullBackupContent', ()), ('dataExtractionRules', ('cloud-backup', 'device-transfer'))]:
            resource = app.attrib[NAMESPACE + attribute].removeprefix('@xml/')
            rules = ET.parse(ANDROID / 'main/res/xml' / (resource + '.xml')).getroot()
            for section in [rules.find(s) for s in sections] if sections else [rules]:
                self.assertEqual({row.attrib['domain'] for row in section if row.attrib['path'] == '.'}, PRIVATE_DOMAINS)
                self.assertTrue(all(row.tag == 'exclude' for row in section))

    def test_app_manifests_use_narrow_media_pickers(self):
        for manifest in ANDROID.rglob('AndroidManifest.xml'):
            root = ET.parse(manifest).getroot()
            for permission in root.findall('uses-permission'):
                name = permission.attrib[NAMESPACE + 'name'].removeprefix('android.permission.')
                self.assertNotIn(name, BROAD_MEDIA_PERMISSIONS, str(manifest))
        with (IOS / 'Info.plist').open('rb') as plist:
            info = plistlib.load(plist)
        for permission in ('NSCameraUsageDescription', 'NSMicrophoneUsageDescription', 'NSLocationWhenInUseUsageDescription'):
            self.assertRegex(info[permission], '[\u0600-\u06ff]')
        self.assertNotIn('NSPhotoLibraryUsageDescription', info)

    def test_ios_declares_local_space_checks_for_video(self):
        with (IOS / 'PrivacyInfo.xcprivacy').open('rb') as plist:
            reasons = {row['NSPrivacyAccessedAPIType']: row['NSPrivacyAccessedAPITypeReasons']
                       for row in plistlib.load(plist)['NSPrivacyAccessedAPITypes']}
        self.assertIn('E174.1', reasons['NSPrivacyAccessedAPICategoryDiskSpace'])
