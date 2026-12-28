from pathlib import Path
import hashlib,json,subprocess,sys,tempfile,unittest
ROOT=Path(__file__).resolve().parents[2]
class ReleaseContextsTest(unittest.TestCase):
    def test_exact_staged_contexts_and_shared_runtime(self):
        with tempfile.TemporaryDirectory(prefix='aqari-context-proof-') as directory:
            out=Path(directory)/'contexts'
            p=subprocess.run([sys.executable,'-B',str(ROOT/'infra/doha/release/prepare_contexts.py'),'--output',str(out)],capture_output=True,text=True,timeout=90)
            self.assertEqual(p.returncode,0,p.stderr)
            manifest=json.loads((out/'RELEASE_MANIFEST.json').read_text())
            self.assertFalse(manifest['db_migration_required'])
            self.assertFalse(manifest['cloud_commands_executed'])
            self.assertIn('ARG AQARI_LARAVEL_IMAGE\nFROM ${AQARI_LARAVEL_IMAGE}',(out/'android-public/Dockerfile').read_text())
            self.assertNotIn('8985793b40a7cf4b15844bff9732fa35ddf66d4257c344756ac0ae996354322e',(out/'android-public/Dockerfile').read_text())
            for name,digest in manifest['files_sha256'].items():
                self.assertEqual(hashlib.sha256((out/name).read_bytes()).hexdigest(),digest,name)
            self.assertEqual(manifest['web_tree'],subprocess.check_output(['git','rev-parse','d0fa19f8:web'],cwd=ROOT,text=True).strip())
            self.assertEqual(manifest['laravel_tree'],subprocess.check_output(['git','rev-parse','2ed5a232:backend-api-runtime'],cwd=ROOT,text=True).strip())
    def test_existing_output_is_never_overwritten(self):
        with tempfile.TemporaryDirectory(prefix='aqari-context-denial-') as directory:
            marker=Path(directory)/'keep.txt';marker.write_text('preserve')
            p=subprocess.run([sys.executable,'-B',str(ROOT/'infra/doha/release/prepare_contexts.py'),'--output',directory],capture_output=True,timeout=30)
            self.assertNotEqual(p.returncode,0)
            self.assertEqual(marker.read_text(),'preserve')
if __name__=='__main__':unittest.main()
