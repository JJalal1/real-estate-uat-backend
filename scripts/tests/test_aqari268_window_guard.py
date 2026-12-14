"""No cloud calls: reject unapproved, production or oversized SQL windows."""
import sys
import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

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

    def test_sql_cannot_start_without_a_breakaway_watchdog(self):
        current = {'state': 'STOPPED', 'settings': {'activationPolicy': 'NEVER'}}
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'execution-approval.local.json').write_text(json.dumps(self.approved()))
            with mock.patch.object(guard, 'instance', return_value=current), \
                    mock.patch.object(guard, 'cloud', return_value=[]) as cloud, \
                    mock.patch.object(guard.subprocess, 'DETACHED_PROCESS', 8, create=True), \
                    mock.patch.object(guard.subprocess, 'CREATE_NEW_PROCESS_GROUP', 512, create=True), \
                    mock.patch.object(guard.subprocess, 'CREATE_BREAKAWAY_FROM_JOB', 16777216, create=True), \
                    mock.patch.object(guard.subprocess, 'Popen', side_effect=PermissionError) as child:
                with self.assertRaises(PermissionError):
                    guard.start(root)
                child.assert_called_once()
                self.assertEqual(cloud.call_count, 1)
                self.assertEqual(cloud.call_args.args[:3], ('sql', 'operations', 'list'))


if __name__ == '__main__':
    unittest.main()
