"""Reject an unapproved workflow before consulting or relaying any secret."""
from pathlib import Path
import sys
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import aqari268_relay_source_reference as relay


def context():
    return {'GITHUB_ACTIONS': 'true', 'GITHUB_REPOSITORY': relay.REPOSITORY,
            'GITHUB_REPOSITORY_OWNER': 'JJalal1', 'GITHUB_ACTOR': 'JJalal1',
            'GITHUB_REPOSITORY_ID': '1346677714', 'GITHUB_REPOSITORY_OWNER_ID': '214177754',
            'GITHUB_EVENT_NAME': 'workflow_dispatch', 'GITHUB_REF': relay.BRANCH,
            'GITHUB_WORKFLOW_REF': relay.REPOSITORY + '/' + relay.WORKFLOW + '@' + relay.BRANCH,
            'GITHUB_SHA': 'a' * 40, 'APPROVED_RECIPE_SHA': 'a' * 40,
            'APPROVAL_REFERENCE': 'owner-chat-window-approval'}


class SourceRelayTests(unittest.TestCase):
    def test_exact_reviewed_owner_dispatch_reaches_source_verification(self):
        with mock.patch.object(relay, 'verify_source') as source:
            relay.guard(context())
            source.assert_called_once()

    def test_push_fork_actor_changed_sha_or_empty_approval_never_reaches_secrets(self):
        cases = {'GITHUB_EVENT_NAME': 'push', 'GITHUB_ACTOR': 'other',
                 'GITHUB_REPOSITORY_ID': '1', 'GITHUB_REPOSITORY_OWNER_ID': '1',
                 'GITHUB_REF': 'refs/heads/main', 'GITHUB_WORKFLOW_REF': 'other',
                 'APPROVED_RECIPE_SHA': 'b' * 40, 'APPROVAL_REFERENCE': ''}
        for name, value in cases.items():
            with self.subTest(name=name), mock.patch.object(relay, 'database_reference') as secret:
                with self.assertRaises(ValueError):
                    relay.relay({**context(), name: value})
                secret.assert_not_called()

    def test_owner_push_requires_marker_as_well_as_exact_sha_and_approval(self):
        env = {**context(), 'GITHUB_EVENT_NAME': 'push',
               'AQARI_SOURCE_RELAY_MARKER': 'approved-source-relay'}
        with mock.patch.object(relay, 'verify_source') as source:
            relay.guard(env)
            source.assert_called_once()
        with self.assertRaises(ValueError):
            relay.guard({**env, 'APPROVED_RECIPE_SHA': 'b' * 40})

    def test_wrong_source_database_cannot_get_a_cloud_token(self):
        with mock.patch.object(relay, 'verify_source'), mock.patch.object(relay, 'database_reference',
                return_value={'present': True, 'project_matches': False}), mock.patch.object(relay.subprocess, 'check_output') as token:
            with self.assertRaises(ValueError):
                relay.relay(context())
            token.assert_not_called()

    def test_wrong_source_storage_cannot_add_even_a_database_secret_version(self):
        database = dict.fromkeys(('present', 'project_matches', 'postgres_url',
                                  'password_present', 'session_port_available'), True)
        with mock.patch.object(relay, 'verify_source'), \
                mock.patch.object(relay, 'database_reference', return_value=database), \
                mock.patch.object(relay, 'storage_reference', return_value={'project_matches': False}), \
                mock.patch.object(relay.subprocess, 'check_output') as token, \
                mock.patch.object(relay, 'build_opener') as network:
            with self.assertRaises(ValueError):
                relay.relay(context())
            token.assert_not_called()
            network.assert_not_called()

    def test_redirect_cannot_forward_the_secret_payload(self):
        with self.assertRaises(ValueError):
            relay.NoRedirect().redirect_request(None, None, 307, '', {}, 'https://other.invalid')


if __name__ == '__main__':
    unittest.main()
