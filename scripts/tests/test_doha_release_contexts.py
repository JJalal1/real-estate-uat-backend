from pathlib import Path
import hashlib,importlib.util,json,subprocess,sys,tempfile,unittest
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('release_contexts',ROOT/'infra/doha/release/prepare_contexts.py')
release=importlib.util.module_from_spec(spec);spec.loader.exec_module(release)
class ReleaseContextsTest(unittest.TestCase):
    def test_runtime_shell_is_committed_with_unix_newlines(self):
        script=subprocess.check_output(['git','show','HEAD:infra/doha/web-public/entrypoint.sh'],cwd=ROOT)
        self.assertTrue(script.startswith(b'#!/bin/sh\n'))
        self.assertNotIn(b'\r',script)
    def test_exact_staged_contexts_and_shared_runtime(self):
        with tempfile.TemporaryDirectory(prefix='aqari-context-proof-') as directory:
            out=Path(directory)/'contexts'
            p=subprocess.run([sys.executable,'-B',str(ROOT/'infra/doha/release/prepare_contexts.py'),'--output',str(out)],capture_output=True,text=True,timeout=90)
            self.assertEqual(p.returncode,0,p.stderr)
            manifest=json.loads((out/'RELEASE_MANIFEST.json').read_text())
            self.assertFalse(manifest['db_migration_required'])
            self.assertFalse(manifest['cloud_commands_executed'])
            self.assertNotIn(b'\r',(out/'primary/infra/doha/web-public/entrypoint.sh').read_bytes())
            self.assertIn('ARG AQARI_LARAVEL_IMAGE\nFROM ${AQARI_LARAVEL_IMAGE}',(out/'android-public/Dockerfile').read_text())
            self.assertIn('ENTRYPOINT ["/bin/sh", "/var/www/html/docker/uat-entrypoint.sh"]',(out/'android-public/Dockerfile').read_text())
            self.assertNotIn('8985793b40a7cf4b15844bff9732fa35ddf66d4257c344756ac0ae996354322e',(out/'android-public/Dockerfile').read_text())
            for name,digest in manifest['files_sha256'].items():
                self.assertEqual(hashlib.sha256((out/name).read_bytes()).hexdigest(),digest,name)
            self.assertEqual(manifest['web_tree'],subprocess.check_output(['git','rev-parse','d0fa19f8:web'],cwd=ROOT,text=True).strip())
            self.assertEqual(manifest['laravel_tree'],subprocess.check_output(['git','rev-parse','HEAD:backend-api-runtime'],cwd=ROOT,text=True).strip())
            self.assertEqual(manifest['runtime_api_source'],release.RUNTIME_API_SOURCE)
            self.assertEqual(manifest['laravel_tree'],subprocess.check_output(['git','rev-parse',release.RUNTIME_API_SOURCE+':backend-api-runtime'],cwd=ROOT,text=True).strip())
            self.assertEqual(subprocess.check_output(['git','diff','--name-only','2ed5a232','HEAD','--','backend-api-runtime'],cwd=ROOT,text=True).splitlines(),release.RUNTIME_API_PATHS)
            self.assertEqual(manifest['runtime_api_changed_paths'],release.RUNTIME_API_PATHS)
            self.assertEqual({p['name'] for p in manifest['runtime_security_patches']},set(release.RUNTIME_SECURITY_PATCHES))
    def test_existing_output_is_never_overwritten(self):
        with tempfile.TemporaryDirectory(prefix='aqari-context-denial-') as directory:
            marker=Path(directory)/'keep.txt';marker.write_text('preserve')
            p=subprocess.run([sys.executable,'-B',str(ROOT/'infra/doha/release/prepare_contexts.py'),'--output',directory],capture_output=True,timeout=30)
            self.assertNotEqual(p.returncode,0)
            self.assertEqual(marker.read_text(),'preserve')

class SecurityLockBoundaryTest(unittest.TestCase):
    def setUp(self):
        self.before=json.loads(subprocess.check_output(['git','show','2ed5a232:backend-api-runtime/composer.lock'],cwd=ROOT))
        self.after=json.loads((ROOT/'backend-api-runtime/composer.lock').read_text(encoding='utf-8'))
    def test_exact_audited_lock_is_accepted(self):
        self.assertEqual(len(release.validate_lock_overlay(self.before,self.after)),5)
    def test_unrelated_runtime_update_is_rejected(self):
        next(p for p in self.after['packages'] if p['name']=='laravel/framework')['version']='13.999.0'
        with self.assertRaises(AssertionError):release.validate_lock_overlay(self.before,self.after)
    def test_development_update_is_rejected(self):
        self.after['packages-dev'][0]['version']='99.0.0'
        with self.assertRaises(AssertionError):release.validate_lock_overlay(self.before,self.after)
    def test_project_constraints_are_not_rewritten(self):
        self.after['content-hash']='different'
        with self.assertRaises(AssertionError):release.validate_lock_overlay(self.before,self.after)
    def test_unexpected_security_package_version_is_rejected(self):
        next(p for p in self.after['packages'] if p['name']=='nesbot/carbon')['version']='3.999.0'
        with self.assertRaises(AssertionError):release.validate_lock_overlay(self.before,self.after)
if __name__=='__main__':unittest.main()
