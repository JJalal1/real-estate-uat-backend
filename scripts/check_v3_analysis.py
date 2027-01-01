#!/usr/bin/env python3
"""Run Flutter analysis with INFO exceptions tied to approved file contents."""

import argparse
import hashlib
import json
import re
import shutil
import subprocess
from pathlib import Path

BASELINE_FILE = "lib/features/support/presentation/support_tasks_screen.dart"
BASELINE_BLOB = "6a405e928a77b70584a74712c0bf1e7aeaea8932"
BASELINE_CODE = "prefer_interpolation_to_compose_strings"
BASELINE_INFOS = {(BASELINE_FILE, line, column, BASELINE_CODE)
                  for line, column in ((543, 24), (544, 24), (545, 24), (547, 26))}


def assess(output, returncode, file_unchanged, allowed_infos=BASELINE_INFOS):
    clean = re.sub(r"\x1b\[[0-?]*[ -/]*[@-~]", "", output)
    records = []
    for line in clean.splitlines():
        match = re.match(r"\s*(info|warning|error)\s+(?:•|-)\s+.*?\s+(?:•|-)\s+(.*):(\d+):(\d+)\s+(?:•|-)\s+([a-z_0-9]+)\s*$", line)
        if match:
            severity, path, number, column, code = match.groups()
            records.append((severity, path.replace('\\', '/'), int(number), int(column), code))
        elif re.match(r"\s*(info|warning|error)\s+(?:•|-)\s+", line):
            raise ValueError("Unrecognized analyzer diagnostic format")
    reported = re.search(r"(\d+) issues? found\.", clean)
    if reported and int(reported.group(1)) != len(records):
        raise ValueError("Analyzer diagnostic count mismatch")
    if returncode != 0:
        raise ValueError("Flutter analysis command failed")
    for severity, path, line, column, code in records:
        key = (path, line, column, code)
        if severity != "info" or not file_unchanged or key not in allowed_infos:
            raise ValueError(f"Unaccepted analyzer diagnostic: {severity} {path}:{line}:{column} {code}")
    return len(records)


def git_blob(path):
    payload = path.read_bytes()
    return hashlib.sha1(b"blob " + str(len(payload)).encode() + b"\0" + payload).hexdigest()


def baseline_infos(baseline, root=Path(".")):
    return {
        (path, line, column, code)
        for path, entry in baseline["files"].items()
        if (root / path).is_file() and git_blob(root / path) == entry["blob"]
        for line, column, code in entry["infos"]
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--info-baseline", type=Path)
    args = parser.parse_args()
    command = [shutil.which("flutter") or "flutter", "analyze", "--no-fatal-infos"]
    if args.info_baseline:
        allowed = baseline_infos(json.loads(args.info_baseline.read_text()))
        unchanged = True
        command.append("--no-pub")
    else:
        allowed = BASELINE_INFOS
        unchanged = git_blob(Path(BASELINE_FILE)) == BASELINE_BLOB
    result = subprocess.run(command,
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    print(result.stdout, end="")
    try:
        count = assess(result.stdout, result.returncode, unchanged, allowed)
    except ValueError as error:
        print("V3 analysis gate FAILED: " + str(error))
        return 1
    print(f"Flutter analysis gate OK; {count} pre-existing INFOs retained on unchanged files.")
    print("Errors, warnings, new INFOs and INFO waivers on a modified file remain forbidden.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
