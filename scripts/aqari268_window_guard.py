"""Bound the explicitly approved isolated SQL window; no production write paths."""
import argparse
from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import subprocess
import sys
import time

SOURCE_SHA = 'd12e38606db3b1c082e8486e16fe7edbbbc7ef72'
PROJECT = 'aqer-yemen'
INSTANCE = 'aqer-doha-load-pg'
REGION = 'me-central1'
GC = ['D:/السوليتور/.doha-tools/cli/google-cloud-sdk/platform/bundledpython/python.exe',
      'D:/السوليتور/.doha-tools/cli/google-cloud-sdk/lib/gcloud.py']


def now():
    return datetime.now(timezone.utc)


def validate_approval(value):
    if value.get('approved') is not True or not value.get('approval_reference'):
        raise ValueError('explicit_aggregated_window_approval_required')
    if value.get('source_sha') != SOURCE_SHA or value.get('instance') != INSTANCE or value.get('region') != REGION:
        raise ValueError('approved_isolated_source_and_target_required')
    minutes = value.get('max_minutes')
    if type(minutes) is not int or not 20 <= minutes <= 120:
        raise ValueError('bounded_window_required')
    if not 0 < value.get('budget_usd', 0) <= 10:
        raise ValueError('bounded_cost_approval_required')
    return minutes


def cloud(*args):
    result = subprocess.run(GC + list(args) + ['--project=' + PROJECT, '--format=json', '--quiet'],
                            capture_output=True, encoding='utf-8', timeout=90,
                            env=dict(os.environ, PYTHONUTF8='1', PYTHONIOENCODING='utf-8'))
    if result.returncode:
        raise RuntimeError('sql_administration_request_failed')
    return json.loads(result.stdout)


def instance():
    result = cloud('sql', 'instances', 'describe', INSTANCE)
    if result.get('name') != INSTANCE or result.get('region') != REGION:
        raise ValueError('isolated_sql_target_mismatch')
    return result


def save(root, name, value):
    (root / name).write_text(json.dumps(value, indent=2) + '\n')


def stop(root, reason):
    journal = json.loads((root / 'sql268-window.json').read_text())
    if journal.get('instance') != INSTANCE or journal.get('source_sha') != SOURCE_SHA:
        raise ValueError('isolated_window_journal_required')
    end = time.monotonic() + 600
    while time.monotonic() < end:
        value = instance()
        policy = value['settings']['activationPolicy']
        if value['state'] == 'STOPPED' and policy == 'NEVER':
            receipt = {'instance': INSTANCE, 'state': 'STOPPED', 'activation': 'NEVER',
                       'verified_utc': now().isoformat(), 'reason': reason}
            save(root, 'sql268-stopped.json', receipt)
            return receipt
        if policy != 'NEVER':
            try:
                op = cloud('sql', 'instances', 'patch', INSTANCE, '--activation-policy=never', '--async')
                if op.get('targetId') != INSTANCE:
                    raise ValueError('stop_operation_target_mismatch')
            except RuntimeError:
                pass  # Starting operations may briefly reject a stop; re-read.
        time.sleep(5)
    raise RuntimeError('stop_not_yet_verified_continue_monitoring')


def watchdog(root):
    plan = json.loads((root / 'sql268-window.json').read_text())
    if plan.get('instance') != INSTANCE or plan.get('source_sha') != SOURCE_SHA:
        raise ValueError('isolated_window_journal_required')
    cutoff = datetime.fromisoformat(plan['stop_request_utc'])
    delay = (cutoff - now()).total_seconds()
    if not 0 < delay <= 120 * 60:
        raise ValueError('valid_stop_deadline_required')
    # This process must outlive the originating Terminal command. Its Windows
    # lifetime was checked locally without touching SQL. Keep the system awake
    # during the bounded window, while allowing the display to sleep normally.
    import ctypes
    if not ctypes.windll.kernel32.SetThreadExecutionState(0x80000001):
        raise RuntimeError('watchdog_cannot_prevent_idle_sleep')
    end = time.monotonic() + delay
    save(root, 'sql268-watchdog-ready.json', {'pid': os.getpid(), 'stop_request_utc': cutoff.isoformat()})
    while time.monotonic() < end:
        if (root / 'sql268-stopped.json').exists():
            return
        time.sleep(min(5, max(0, end - time.monotonic())))
    while not (root / 'sql268-stopped.json').exists():
        try:
            stop(root, 'independent_deadline_watchdog')
        except Exception as error:
            save(root, 'sql268-stop-alert.json', {'utc': now().isoformat(), 'error': type(error).__name__})
            time.sleep(3)


def start(root):
    approval = json.loads((root / 'execution-approval.local.json').read_text())
    minutes = validate_approval(approval)
    if (root / 'sql268-window.json').exists():
        raise ValueError('window_already_recorded_no_automatic_extension')
    current = instance()
    operations = cloud('sql', 'operations', 'list', '--instance=' + INSTANCE, '--limit=10')
    if current['state'] != 'STOPPED' or current['settings']['activationPolicy'] != 'NEVER' or any(op['status'] != 'DONE' for op in operations):
        raise ValueError('stopped_and_idle_test_sql_required')
    started = now()
    plan = {'instance': INSTANCE, 'source_sha': SOURCE_SHA, 'started_utc': started.isoformat(),
            'maximum_utc': (started + timedelta(minutes=minutes)).isoformat(),
            'stop_request_utc': (started + timedelta(minutes=minutes - 10)).isoformat(),
            'approval_reference': approval['approval_reference']}
    save(root, 'sql268-window.json', plan)
    flags = subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP
    command = [sys.executable, '-B', str(Path(__file__).resolve()), 'watchdog', '--root', str(root)]
    # Do not fall back to an attached child: the Terminal job could kill it
    # after start returns and silently remove the automatic stop safeguard.
    guard = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                             stderr=subprocess.DEVNULL,
                             creationflags=flags | subprocess.CREATE_BREAKAWAY_FROM_JOB)
    for _ in range(40):
        if (root / 'sql268-watchdog-ready.json').exists():
            break
        if guard.poll() is not None:
            raise RuntimeError('watchdog_failed_sql_not_started')
        time.sleep(0.25)
    else:
        raise RuntimeError('watchdog_not_ready_sql_not_started')
    try:
        op = cloud('sql', 'instances', 'patch', INSTANCE, '--activation-policy=always', '--async')
        if op.get('targetId') != INSTANCE:
            raise ValueError('start_operation_target_mismatch')
        save(root, 'sql268-start-operation.json', {k: op.get(k) for k in ('name', 'status', 'targetId', 'operationType')})
        print(json.dumps(plan))
    except Exception:
        stop(root, 'failed_start')
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['validate', 'start', 'stop', 'watchdog'])
    parser.add_argument('--root', required=True, type=Path)
    args = parser.parse_args()
    root = args.root.resolve(strict=True)
    if not root.is_relative_to(Path('D:/aqer-tools').resolve()):
        raise ValueError('project_workspace_receipts_required')
    if args.action == 'validate':
        print(json.dumps({'approved_minutes': validate_approval(json.loads((root / 'execution-approval.local.json').read_text()))}))
    elif args.action == 'start':
        start(root)
    elif args.action == 'stop':
        print(json.dumps(stop(root, 'acceptance_complete')))
    else:
        watchdog(root)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('Aqari268 window guard stopped safely: ' + type(error).__name__)
        raise SystemExit(1) from None
