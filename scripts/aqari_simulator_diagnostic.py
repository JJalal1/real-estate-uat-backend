"""Bounded Apple Simulator diagnosis: no application, secrets or cloud calls."""
import json
import os
from pathlib import Path
import re
import subprocess
import time

from aqari_private_build import BRANCH, REPOSITORY, SOFTWARE_SHA, verify_source

ROOT = Path(__file__).resolve().parents[1]
REPORT = ROOT / 'aqari-simulator-environment.json'
STEPS = []


def run(stage, argv, timeout):
    started = time.monotonic()
    try:
        result = subprocess.run(argv, capture_output=True, text=True, timeout=timeout)
        record = {'stage': stage, 'ok': result.returncode == 0,
                  'exit_code': result.returncode, 'seconds': round(time.monotonic() - started, 2)}
        content = result.stdout
    except subprocess.TimeoutExpired:
        record = {'stage': stage, 'ok': False, 'error': 'TimeoutExpired',
                  'seconds': round(time.monotonic() - started, 2)}
        content = ''
    STEPS.append(record)
    print(json.dumps(record), flush=True)
    return record['ok'], content


def main():
    owner = REPOSITORY.split('/')[0]
    expected = {'GITHUB_ACTIONS': 'true', 'GITHUB_REPOSITORY': REPOSITORY,
                'GITHUB_REPOSITORY_OWNER': owner, 'GITHUB_ACTOR': owner,
                'GITHUB_REF': BRANCH, 'GITHUB_EVENT_NAME': 'push',
                'GITHUB_WORKFLOW_REF': REPOSITORY + '/.github/workflows/aqari-simulator-diagnostic.yml@' + BRANCH}
    if any(os.environ.get(key) != value for key, value in expected.items()):
        raise ValueError('owner_diagnostic_workflow_required')
    recipe = verify_source(env=os.environ)
    receipt = {'software_commit': SOFTWARE_SHA, 'recipe_commit': recipe,
               'application_rebuilt': False, 'application_tested': False,
               'secrets_used': False, 'cloud_runtime_acceptance': False,
               'simulator_boot_ready': False, 'steps': STEPS}
    device = None
    try:
        ok, raw = run('available_devices', ['xcrun', 'simctl', 'list', 'devices', 'available', '-j'], 120)
        if not ok:
            return 1
        devices = json.loads(raw)['devices']
        candidates = [(runtime, item) for runtime, items in sorted(devices.items(), reverse=True)
                      if '.iOS-' in runtime for item in items
                      if item.get('isAvailable') and item['name'].startswith('iPhone')]
        if not candidates:
            receipt['reason'] = 'no_available_iphone_simulator'
            return 1
        runtime, device = candidates[0]
        udid = device['udid']
        if not re.fullmatch(r'[0-9A-Fa-f-]{36}', udid):
            raise ValueError('invalid_simulator_identifier')
        receipt.update(device=device['name'], runtime=runtime)
        if device['state'] != 'Booted':
            ok, _ = run('headless_boot', ['xcrun', 'simctl', 'boot', udid], 60)
            if not ok:
                return 1
        ready, _ = run('headless_bootstatus', ['xcrun', 'simctl', 'bootstatus', udid, '-b'], 180)
        if not ready:
            run('open_simulator_gui', ['open', '-a', 'Simulator', '--args', '-CurrentDeviceUDID', udid], 30)
            ready, _ = run('gui_bootstatus', ['xcrun', 'simctl', 'bootstatus', udid, '-b'], 120)
        receipt['simulator_boot_ready'] = ready
        return 0 if ready else 1
    except Exception as error:
        receipt['error'] = type(error).__name__
        return 1
    finally:
        if device:
            run('shutdown', ['xcrun', 'simctl', 'shutdown', device['udid']], 60)
        REPORT.write_text(json.dumps(receipt, indent=2) + '\n')
        print(json.dumps(receipt), flush=True)


if __name__ == '__main__':
    raise SystemExit(main())
