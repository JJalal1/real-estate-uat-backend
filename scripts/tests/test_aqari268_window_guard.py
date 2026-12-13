"""No cloud calls: reject unapproved, production or oversized SQL windows."""
import sys
from pathlib import Path
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari268_window_guard as guard


class ApprovalGuardTests(unittest.TestCase):
    def approved(self):
        return {'approved': True, 'approval_reference': 'unit-test-only', 'source_sha': guard.SOURCE_SHA,
                'instance': guard.INSTANCE, 'region': guard.REGION, 'max_minutes': 120, 'budget_usd': 10}

    def test_bounded_isolated_approval_is_valid(self):
        self.assertEqual(guard.validate_approval(self.approved()), 120)

    def test_main_old_source_missing_approval_and_extension_are_rejected(self):
        for key, value in [('approved', False), ('approval_reference', ''), ('instance', 'aqer-posttgres'),
                           ('source_sha', '73e2c8ad149ab21d72fdca1998d1c414317f8c74'), ('region', 'europe-central2'),
                           ('max_minutes', 121), ('max_minutes', True), ('budget_usd', 11)]:
            with self.subTest(key=key, value=value):
                proposal = self.approved()
                proposal[key] = value
                with self.assertRaises(ValueError):
                    guard.validate_approval(proposal)


if __name__ == '__main__':
    unittest.main()
