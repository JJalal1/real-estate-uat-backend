"""Reject a stale, mixed, or dirty signed-candidate source before credentials."""
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari_doha_android as android
import aqari_doha_ios_personal_ipa as ios


class CandidateGuards(unittest.TestCase):
    def responses(self, *, source=None, tree=None, dirty=''):
        def git(_root, *args):
            if args == ('rev-parse', 'HEAD'):
                return source or android.APPROVED_PUBLIC_SOURCE
            if args == ('status', '--porcelain'):
                return dirty
            path = args[-1].split(':', 1)[1]
            return tree or android.PUBLIC_TREES[path]
        return git

    def test_exact_clean_candidate_is_accepted(self):
        with patch.object(android, 'git', side_effect=self.responses()):
            android.reviewed_source(Path('.'), android.APPROVED_PUBLIC_SOURCE, 'public')

    def test_prior_source_is_rejected(self):
        old = 'bab2acdc3398d15c284c0ef830976015028580ad'
        with patch.object(android, 'git', side_effect=self.responses(source=old)):
            with self.assertRaises(android.BuildError):
                android.reviewed_source(Path('.'), old, 'public')

    def test_mixed_tree_is_rejected(self):
        with patch.object(android, 'git', side_effect=self.responses(tree='0'*40)):
            with self.assertRaises(android.BuildError):
                android.reviewed_source(Path('.'), android.APPROVED_PUBLIC_SOURCE, 'public')

    def test_dirty_source_is_rejected(self):
        with patch.object(android, 'git', side_effect=self.responses(dirty=' M mobile_app/lib/main.dart')):
            with self.assertRaises(android.BuildError):
                android.reviewed_source(Path('.'), android.APPROVED_PUBLIC_SOURCE, 'public')

    def test_2341_cannot_be_reused_on_either_platform(self):
        with self.assertRaises(android.BuildError):
            android.dart_defines(2341, '', 'public')
        with self.assertRaises(SystemExit):
            ios.validate_build('2341')
        self.assertEqual(ios.validate_build('2342'), '2342')
        self.assertEqual(android.dart_defines(2342, '', 'public')['APP_BUILD_NUMBER'], '2342')


if __name__ == '__main__':
    unittest.main()
