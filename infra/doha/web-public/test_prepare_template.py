import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('prepare_template', Path(__file__).with_name('prepare_template.py'))
template = importlib.util.module_from_spec(spec)
spec.loader.exec_module(template)


class PrepareTemplateTest(unittest.TestCase):
    def test_utf8_text_and_remote_assets_survive_exactly(self):
        source = '<html lang="ar"><head></head><body><h1>عقاري</h1><p>المساعد الذكي</p><script src="app.js"></script><script src="https://example.test/a.js"></script></body></html>'.encode('utf-8')
        result = template.render(source, 'a' * 40)
        self.assertIn('<h1>عقاري</h1>'.encode('utf-8'), result)
        self.assertIn('<p>المساعد الذكي</p>'.encode('utf-8'), result)
        self.assertIn(b'app.js?aqari_build=' + b'a' * 40, result)
        self.assertIn(b'src="https://example.test/a.js"', result)
        self.assertEqual(result.count(b'/aqari-beta-runtime.js'), 1)

    def test_invalid_utf8_is_rejected_instead_of_replaced(self):
        with self.assertRaises(UnicodeDecodeError):
            template.render(b'<head>\xff</head>', 'a' * 40)

    def test_unpinned_source_or_reinjection_is_rejected(self):
        with self.assertRaises(ValueError):
            template.render(b'<head></head>', 'latest')
        with self.assertRaises(ValueError):
            template.render(b'<head><script src="/aqari-beta-runtime.js"></script></head>', 'a' * 40)


if __name__ == '__main__':
    unittest.main()
